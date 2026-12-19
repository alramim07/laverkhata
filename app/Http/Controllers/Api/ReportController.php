<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Store;
use App\Services\ReportService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports)
    {
    }

    public function profit(Request $request): JsonResponse
    {
        $store = $this->resolveOwnedStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('per_page', 50);

        $report = $this->reports->profitReport($store, $page, $perPage);

        return response()->json(['data' => $report->items()]);
    }

    public function sales(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('per_page', 50);

        $report = $this->reports->salesReport($store, $page, $perPage);

        return response()->json(['data' => $report->items()]);
    }

    public function export(Request $request): Response
    {
        $store = $this->resolveOwnedStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $type = (string) $request->query('type', 'sales');
        $csv = match ($type) {
            'sales' => $this->reports->exportSalesCsv($store),
            default => throw new \InvalidArgumentException('Unknown export type.'),
        };

        return response($csv, 200)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="report-'.$type.'-'.$store->id.'-'.date('Ymd').'.csv"');
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if ($storeId === '') {
            abort(422, 'store_id is required.');
        }

        $store = Store::query()->find($storeId);
        if ($store === null) {
            abort(404);
        }
        if ($user instanceof Owner) {
            if ($store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }
        if ((string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }
}
