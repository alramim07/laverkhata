<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BrandingController extends Controller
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
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Data URL (base64, ~2MB image ≈ 2.8M chars) or plain URL.
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2800000'],
            'notification_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[+0-9][0-9\s\-()]*$/'],
            'sms_alerts_enabled' => ['sometimes', 'boolean'],
        ]);

        $branding = is_array($owner->branding_json) ? $owner->branding_json : [];
        foreach (['company_name', 'logo_url'] as $key) {
            if (array_key_exists($key, $validated)) {
                $value = $validated[$key];
                $branding[$key] = ($value === null || trim($value) === '') ? null : trim($value);
            }
        }

        $owner->branding_json = $branding;
        if (array_key_exists('notification_number', $validated)) {
            $number = $validated['notification_number'];
            $owner->notification_number = ($number === null || trim($number) === '') ? null : trim($number);
        }
        if (array_key_exists('sms_alerts_enabled', $validated)) {
            $owner->sms_alerts_enabled = (bool) $validated['sms_alerts_enabled'];
        }
        $owner->save();

        return response()->json(['data' => $this->present($owner->fresh())]);
    }

    /**
     * @return array{company_name: ?string, logo_url: ?string, notification_number: ?string, sms_alerts_enabled: bool}
     */
    private function present(Owner $owner): array
    {
        $branding = is_array($owner->branding_json) ? $owner->branding_json : [];

        return [
            'company_name' => $branding['company_name'] ?? null,
            'logo_url' => $branding['logo_url'] ?? null,
            'notification_number' => $owner->notification_number,
            'sms_alerts_enabled' => (bool) ($owner->sms_alerts_enabled ?? true),
        ];
    }
}
