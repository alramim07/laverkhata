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
        ]);

        $branding = is_array($owner->branding_json) ? $owner->branding_json : [];
        foreach (['company_name', 'logo_url'] as $key) {
            if (array_key_exists($key, $validated)) {
                $value = $validated[$key];
                $branding[$key] = ($value === null || trim($value) === '') ? null : trim($value);
            }
        }

        $owner->branding_json = $branding;
        $owner->save();

        return response()->json(['data' => $this->present($owner->fresh())]);
    }

    /**
     * @return array{company_name: ?string, logo_url: ?string}
     */
    private function present(Owner $owner): array
    {
        $branding = is_array($owner->branding_json) ? $owner->branding_json : [];

        return [
            'company_name' => $branding['company_name'] ?? null,
            'logo_url' => $branding['logo_url'] ?? null,
        ];
    }
}
