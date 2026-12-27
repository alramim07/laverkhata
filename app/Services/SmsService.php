<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Owner;
use App\Models\SmsLog;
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
            'api_key' => $raw['api_key'] ?? null,
            'sender_id' => $raw['sender_id'] ?? null,
            'message_template' => ! empty($raw['message_template']) ? $raw['message_template'] : self::DEFAULT_TEMPLATE,
        ];
    }

    /**
     * @return string sent|failed|skipped
     */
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
                'alphasms' => Http::timeout(10)->acceptJson()->post('https://api.sms.net.bd/sendsms', [
                    'api_key' => $settings['api_key'],
                    'msg' => $message,
                    'to' => $mobile,
                ]),
                'custom' => $this->sendCustom($settings, $mobile, $message),
                default => Http::timeout(10)->get('https://bulksmsbd.net/api/smsapi', [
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
        if (empty($settings['api_url'])) {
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

        return Http::timeout(10)->get($url);
    }
}
