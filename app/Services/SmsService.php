<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Owner;
use App\Models\SmsLog;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends SMS through the owner's configured gateway.
 * Never throws to the caller: every attempt is recorded in sms_logs
 * with status sent / failed / skipped.
 */
final class SmsService
{
    public const DEFAULT_TEMPLATE = 'Thank you for shopping at {store}. Your invoice {invoice_no}: {link}';

    /**
     * @return array{enabled: bool, provider: string, api_url: ?string, api_key: ?string, sender_id: ?string, message_template: string}
     */
    public static function settingsFor(Owner $owner): array
    {
        $raw = is_array($owner->sms_settings_json) ? $owner->sms_settings_json : [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'provider' => in_array($raw['provider'] ?? null, ['bulksmsbd', 'alphasms', 'custom'], true)
                ? $raw['provider']
                : 'bulksmsbd',
            'api_url' => $raw['api_url'] ?? null,
            'api_key' => self::decryptApiKey($raw['api_key'] ?? null),
            'sender_id' => $raw['sender_id'] ?? null,
            'message_template' => ! empty($raw['message_template']) ? $raw['message_template'] : self::DEFAULT_TEMPLATE,
        ];
    }

    /**
     * @return string sent|failed|skipped
     */
    /**
     * API keys are stored encrypted (APP_KEY), never in plaintext.
     * Legacy plaintext values still read back and are re-encrypted on
     * the next settings save.
     */
    public static function encryptApiKey(?string $apiKey): ?string
    {
        return $apiKey === null || $apiKey === '' ? null : Crypt::encryptString($apiKey);
    }

    private static function decryptApiKey(mixed $stored): ?string
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return $stored; // legacy plaintext, migrated on next save
        }
    }

    /**
     * SSRF guard for the owner-supplied custom gateway URL: https only,
     * no credentials, standard port, and the host must resolve only to
     * public addresses (never localhost, LAN, link-local or cloud
     * metadata ranges). Checked on save and again before sending.
     */
    public static function isSafeCustomUrl(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return false;
        }
        $parts = parse_url(trim($url));
        if ($parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $resolved = gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $record) {
                    if (! empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            $flags = str_contains($ip, ':')
                ? FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                : FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
            if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
                return false;
            }
        }

        return true;
    }

    public function send(Owner $owner, string $mobile, string $message, ?string $storeId = null, ?string $invoiceId = null): string
    {
        $settings = self::settingsFor($owner);
        $mobile = trim($mobile);

        $log = function (string $status, ?string $response = null) use ($owner, $mobile, $message, $storeId, $invoiceId): string {
            try {
                SmsLog::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $storeId,
                    'sale_invoice_id' => $invoiceId,
                    'mobile' => $mobile,
                    'message' => $message,
                    'status' => $status,
                    'provider_response' => $response !== null ? mb_substr($response, 0, 2000) : null,
                ]);
            } catch (Throwable) {
                // Logging must never break the caller either.
            }

            return $status;
        };

        if (! $settings['enabled'] || empty($settings['api_key']) || $mobile === '') {
            return $log('skipped', 'SMS disabled or API key not configured.');
        }

        try {
            $response = match ($settings['provider']) {
                'alphasms' => Http::timeout(5)->withoutRedirecting()->acceptJson()->post('https://api.sms.net.bd/sendsms', [
                    'api_key' => $settings['api_key'],
                    'msg' => $message,
                    'to' => $mobile,
                ]),
                'custom' => $this->sendCustom($settings, $mobile, $message),
                default => Http::timeout(5)->withoutRedirecting()->get('https://bulksmsbd.net/api/smsapi', [
                    'api_key' => $settings['api_key'],
                    'type' => 'text',
                    'number' => $mobile,
                    'senderid' => $settings['sender_id'] ?? '',
                    'message' => $message,
                ]),
            };

            if ($response === null) {
                return $log('failed', 'Custom API URL is not configured.');
            }

            return $log($response->successful() ? 'sent' : 'failed', $response->body());
        } catch (Throwable $e) {
            return $log('failed', $e->getMessage());
        }
    }

    /**
     * @param  array{api_url: ?string, api_key: ?string, sender_id: ?string}  $settings
     */
    private function sendCustom(array $settings, string $mobile, string $message): mixed
    {
        if (empty($settings['api_url']) || ! self::isSafeCustomUrl($settings['api_url'])) {
            return null;
        }

        $url = str_replace(
            ['{api_key}', '{sender}', '{number}', '{message}'],
            [
                urlencode((string) $settings['api_key']),
                urlencode((string) ($settings['sender_id'] ?? '')),
                urlencode($mobile),
                urlencode($message),
            ],
            $settings['api_url'],
        );

        // No redirects: a public gateway must not bounce the request
        // (with the API key in it) to an internal address.
        return Http::timeout(5)->withoutRedirecting()->get($url); 
    }
}
