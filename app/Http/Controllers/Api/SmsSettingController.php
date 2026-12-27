<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Services\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SmsSettingController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof Owner, 403);

        return response()->json(['data' => $this->present($owner)]);
    }

    public function update(Request $request): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof Owner, 403);

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'provider' => ['sometimes', 'string', 'in:bulksmsbd,alphasms,custom'],
            'api_url' => ['nullable', 'string', 'max:1000'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'sender_id' => ['nullable', 'string', 'max:50'],
            'message_template' => ['nullable', 'string', 'max:500'],
        ]);

        $current = SmsService::settingsFor($owner);

        $settings = [
            'enabled' => array_key_exists('enabled', $validated) ? (bool) $validated['enabled'] : $current['enabled'],
            'provider' => $validated['provider'] ?? $current['provider'],
            'api_url' => array_key_exists('api_url', $validated) ? $validated['api_url'] : $current['api_url'],
            // Empty api_key keeps the existing one (GET never returns it
            // in full). Stored encrypted, never plaintext; saving also
            // migrates a legacy plaintext key to encrypted form.
            'api_key' => SmsService::encryptApiKey(
                ! empty($validated['api_key']) ? $validated['api_key'] : $current['api_key']
            ),
            'sender_id' => array_key_exists('sender_id', $validated) ? $validated['sender_id'] : $current['sender_id'],
            'message_template' => ! empty($validated['message_template']) ? $validated['message_template'] : $current['message_template'],
        ];

        // SSRF guard: a custom gateway URL must be a public https URL.
        if ($settings['provider'] === 'custom'
            && ! SmsService::isSafeCustomUrl($settings['api_url'])) {
            return response()->json([
                'message' => 'The custom SMS API URL must be a public https URL.',
                'errors' => ['api_url' => ['The custom SMS API URL must be a public https URL.']],
            ], 422);
        }

        $owner->sms_settings_json = $settings;
        $owner->save();

        return response()->json(['data' => $this->present($owner->fresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Owner $owner): array
    {
        $settings = SmsService::settingsFor($owner);
        $apiKey = (string) ($settings['api_key'] ?? '');

        return [
            'enabled' => $settings['enabled'],
            'provider' => $settings['provider'],
            'api_url' => $settings['api_url'],
            'has_api_key' => $apiKey !== '',
            'api_key_last4' => $apiKey !== '' ? substr($apiKey, -4) : null,
            'sender_id' => $settings['sender_id'],
            'message_template' => $settings['message_template'],
        ];
    }
}
