<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Manager;
use App\Models\Owner;
use App\Services\LicenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BrandingController extends Controller
{
    public function __construct(private readonly LicenseService $license)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user instanceof Owner) {
            return response()->json(['data' => $this->present($user)]);
        }

        // Managers need the company name/logo for the sidebar and
        // header, but not the owner's notification number or SMS
        // settings. Updating branding stays owner-only.
        if ($user instanceof Manager) {
            $owner = $user->owner;
            abort_unless($owner instanceof Owner, 403);
            $branding = $this->present($owner);

            return response()->json(['data' => [
                'company_name' => $branding['company_name'],
                'logo_url' => $branding['logo_url'],
            ]]);
        }

        abort(403);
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

        // Logo must be a raster data URL or an http(s) URL. Reject
        // javascript:/data:text/html/SVG payloads (stored XSS surface
        // when the logo is rendered or opened outside an <img>).
        if (! empty($validated['logo_url'])) {
            $logo = trim($validated['logo_url']);
            $isRasterDataUrl = preg_match('#^data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=\s]+$#', $logo) === 1;
            $isHttpUrl = preg_match('#^https?://[^\s]+$#i', $logo) === 1;
            if (! $isRasterDataUrl && ! $isHttpUrl) {
                return response()->json([
                    'message' => 'The logo must be a PNG, JPG, WebP or GIF image.',
                    'errors' => ['logo_url' => ['The logo must be a PNG, JPG, WebP or GIF image.']],
                ], 422);
            }
        }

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

        // Keep the Laverkhata admin license in sync with the
        // company name / notification number (non-blocking). While
        // waiting for activation this re-sends the activation
        // request with the fresh values.
        $this->license->onBrandingSaved($owner);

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
