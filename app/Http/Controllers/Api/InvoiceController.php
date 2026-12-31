<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateContact;
use App\Actions\Sale\CreateInvoice;
use App\Actions\Stock\PostMovement;
use App\Domain\Pricing\VatMode;
use App\Http\Controllers\Controller;
use App\Jobs\SendInvoiceSms;
use App\Models\Customer;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Product;
use App\Models\ReturnProduct;
use App\Models\StockBalance;
use App\Models\SaleInvoice;
use App\Models\SerializedUnit;
use App\Models\Store;
use App\Services\JournalService;
use App\Services\SmsService;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class InvoiceController extends Controller
{
    public function __construct(
        private readonly CreateInvoice $createInvoice,
        private readonly CreateContact $contacts,
        private readonly PostMovement $postMovement,
        private readonly JournalService $journal,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $branding = $this->brandingFor($store);
        // Latest invoices only: loading every invoice ever sold (with
        // items and payments) gets slower every month a shop trades.
        $invoices = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->with(['customer', 'payments', 'items'])
            ->latest()
            ->limit($validated['limit'] ?? 200)
            ->get()
            ->map(fn (SaleInvoice $invoice): array => [
                ...$this->serializeInvoice($invoice),
                'company_name' => $branding['company_name'],
                'logo_url' => $branding['logo_url'],
                'store_name' => $branding['store_name'], 'store_retail_address' => $branding['store_retail_address'], 'store_email' => $branding['store_email'], 'store_phone' => $branding['store_phone'], 'branding' => $branding,
            ])
            ->values();

        return response()->json(['data' => $invoices]);
    }

    public function show(Request $request, string $invoiceId): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $invoice = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->with(['customer', 'payments', 'store', 'items.product', 'items.variant', 'items.serializedUnit'])
            ->find($invoiceId);

        if ($invoice === null) {
            abort(404);
        }

        $branding = $this->brandingFor($invoice->store ?? $store);

        return response()->json(['data' => [
            ...$this->serializeInvoice($invoice),
            'company_name' => $branding['company_name'],
            'logo_url' => $branding['logo_url'],
            'store_name' => $branding['store_name'],
            'branding' => $branding,
            'store_retail_address' => $branding['store_retail_address'], 'store_email' => $branding['store_email'], 'store_phone' => $branding['store_phone'], 'store' => ['name' => $invoice->store?->name ?? $store->name, 'slug' => $invoice->store?->slug ?? $store->slug, 'retail_address' => $branding['store_retail_address'], 'email' => $branding['store_email'], 'phone' => $branding['store_phone']],
            'customer' => $invoice->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name,
                'mobile' => $invoice->customer->mobile,
                'address' => $invoice->customer->address,
            ] : null,
            'items' => $invoice->items->map(static fn ($item): array => [
                'product_name' => $item->product?->name,
                'variant_name' => $item->variant?->name,
                'imei' => $item->serializedUnit?->imei ?? $item->serializedUnit?->serial,
                'serial' => $item->serializedUnit?->serial,
                'quantity' => (int) $item->quantity,
                'unit_price' => $item->unit_price,
                'net_amount' => $item->net_amount,
            ])->values(),
            'payments' => $invoice->payments->map(static fn ($payment): array => [
                'method' => $payment->method,
                'payment_account_id' => $payment->payment_account_id ?? null,
                'amount' => $payment->amount,
                'created_at' => $payment->created_at,
            ])->values(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'customer_id' => ['nullable', 'string'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_number' => ['nullable', 'string', 'max:50'],
            'customer_address' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array', 'min:1', 'max:200'],
            'items.*.imei' => ['nullable', 'string', 'required_without_all:items.*.product_id,items.*.serial'],
            'items.*.serial' => ['nullable', 'string', 'required_without_all:items.*.product_id,items.*.imei'],
            'items.*.product_id' => ['nullable', 'string', 'required_without_all:items.*.imei,items.*.serial'],
            'items.*.qty' => ['nullable', 'integer', 'min:1'],
            'items.*.warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'lines' => ['required_without:items', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required_with:lines', 'string'],
            'lines.*.quantity' => ['required_with:lines', 'integer', 'min:1'],
            'lines.*.serialized_unit_ids' => ['nullable', 'array'],
            'lines.*.serialized_unit_ids.*' => ['string'],
            'payments' => ['required_without:payment_method', 'array', 'min:1', 'max:20'],
            'payments.*.method' => ['required_with:payments', 'string', 'max:50'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'payments.*.payment_account_id' => ['nullable', 'string'],
            'payment_account_id' => ['nullable', 'string'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'warranty_time' => ['nullable', 'integer', 'min:0', 'max:120'],
            'lines.*.warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'vat_mode' => ['nullable', 'string', 'in:inclusive,exclusive'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        // POS UI payload: items by IMEI -> canonical lines.
        $lines = $validated['lines'] ?? null;
        if (! empty($validated['items'])) {
            $lines = [];
            foreach ($validated['items'] as $item) {
                // Product Name search sale: {product_id, qty} without IMEI.
                if (! empty($item['product_id']) && empty($item['imei']) && empty($item['serial'])) {
                    $product = Product::query()
                        ->where('store_id', $store->id)
                        ->find($item['product_id']);
                    if ($product === null) {
                        return response()->json(['message' => 'Product was not found in this store.'], 422);
                    }
                    if ($product->serialization_policy !== 'none') {
                        return response()->json([
                            'message' => "This product needs an IMEI/Serial: {$product->name}. Scan or enter its IMEI or SL code to sell it.",
                        ], 422);
                    }
                    $qty = max(1, (int) ($item['qty'] ?? 1));
                    $onHand = (float) (StockBalance::query()
                        ->where('store_id', $store->id)
                        ->where('product_id', $product->id)
                        ->value('quantity_on_hand') ?? 0);
                    if ($qty > $onHand) {
                        return response()->json([
                            'message' => "Insufficient stock for {$product->name}: {$onHand} available, {$qty} requested.",
                        ], 422);
                    }
                    $lines[] = [
                        'product_id' => $product->id,
                        'quantity' => $qty,
                        'serialized_unit_ids' => [],
                        'warranty_months' => $item['warranty_months'] ?? null,
                    ];
                    continue;
                }
                // IMEI field accepts an IMEI or an SL/serial code.
                $code = trim((string) ($item['imei'] ?? $item['serial'] ?? ''));
                $unit = SerializedUnit::query()
                    ->where('store_id', $store->id)
                    ->where(fn ($q) => $q->where('imei', $code)->orWhere('serial', $code))
                    ->first();
                if ($unit === null) {
                    return response()->json([
                        'message' => "IMEI/Serial {$code} was not found in this store or is not in stock.",
                    ], 422);
                }
                if ($unit->status !== 'in_stock') {
                    return response()->json([
                        'message' => "IMEI/Serial {$code} is not in stock (status: {$unit->status}).",
                    ], 422);
                }
                // One IMEI = one physical unit, quantity capped at 1.
                $lines[] = [
                    'product_id' => $unit->product_id,
                    'quantity' => 1,
                    'serialized_unit_ids' => [$unit->id],
                    'warranty_months' => $item['warranty_months'] ?? null,
                ];
            }
        }

        $payments = $validated['payments'] ?? null;
        if (! empty($validated['payment_method'])) {
            $payments = [[
                'method' => $validated['payment_method'],
                'amount' => $validated['paid_amount'] ?? 0,
                'payment_account_id' => $validated['payment_account_id'] ?? null,
            ]];
        }

        // Customer auto-create from invoice details (appears in Customer List).
        $customerId = $validated['customer_id'] ?? null;
        $customer = null;
        $customerCreated = false;
        $customerName = $this->nullableString($validated['customer_name'] ?? null);
        $customerNumber = $this->nullableString($validated['customer_number'] ?? null);
        $customerAddress = $this->nullableString($validated['customer_address'] ?? null);

        if ($customerId === null && ($customerName !== null || $customerNumber !== null)) {
            $customer = $customerNumber !== null
                ? Customer::query()->where('store_id', $store->id)->where('mobile', $customerNumber)->first()
                : null;
            $customer ??= $customerName !== null
                ? Customer::query()->where('store_id', $store->id)->where('name', $customerName)->first()
                : null;

            if ($customer === null) {
                $owner = Owner::query()->findOrFail($store->owner_id);
                $customer = $this->contacts->customer($owner, $store, [
                    'name' => $customerName ?? 'Walk-in Customer',
                    'mobile' => $customerNumber,
                    'address' => $customerAddress,
                    'notes' => $this->nullableString($validated['remarks'] ?? null),
                ]);
                $customerCreated = true;
            } elseif ($customerAddress !== null && empty($customer->address)) {
                $customer->update(['address' => $customerAddress]);
            }
            $customerId = $customer->id;
        }

        try {
            $invoice = $this->createInvoice->execute(
                $lines,
                $customerId,
                $payments,
                isset($validated['discount']) ? (string) $validated['discount'] : null,
                VatMode::from($validated['vat_mode'] ?? 'exclusive'),
                [
                    'actor_role' => $request->user() instanceof Owner ? 'owner' : 'manager',
                    'actor_id' => (string) $request->user()->getAuthIdentifier(),
                    'allow_below_cost' => !($request->user() instanceof Owner), // managers can trigger owner approval
                    'warranty_months' => $validated['warranty_months'] ?? $validated['warranty_time'] ?? null,
                ],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $customer ??= $customerId !== null ? Customer::query()->find($customerId) : null;
        $paidAmount = collect($payments)->sum(fn ($payment): float => (float) ($payment['amount'] ?? 0));

        // Public invoice link + auto SMS to customer. The SMS itself
        // is queued (SendInvoiceSms, after the response) so a slow or
        // down gateway never delays or fails invoice creation; the
        // job records sent/failed/skipped in sms_logs with retries.
        // sms_status is therefore 'queued' here, or 'skipped' when
        // there is no customer mobile to send to.
        $smsStatus = 'skipped';
        try {
            if (empty($invoice->public_token)) {
                $invoice->public_token = Str::random(32);
                $invoice->save();
            }
            $mobile = $customer?->mobile ?? $customerNumber;
            if (! empty($mobile)) {
                $owner = Owner::query()->find($store->owner_id);
                if ($owner !== null) {
                    $template = SmsService::settingsFor($owner)['message_template'];
                    $message = str_replace(
                        ['{store}', '{invoice_no}', '{link}', '{total}', '{customer}'],
                        [
                            $store->name,
                            (string) $invoice->invoice_number,
                            url('/'.rawurlencode((string) $invoice->invoice_number)),
                            number_format((float) $invoice->total_amount, 2, '.', ''),
                            $customer?->name ?? $customerName ?? 'Customer',
                        ],
                        $template,
                    );
                    SendInvoiceSms::dispatch($owner->id, (string) $mobile, $message, $store->id, $invoice->id)
                        ->afterResponse();
                    $smsStatus = 'queued';
                }
            }
        } catch (\Throwable) {
            $smsStatus = 'failed';
        }

        return response()->json(['data' => [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'gross_amount' => number_format((float) $invoice->net_amount + (float) ($validated['discount'] ?? 0), 2, '.', ''),
            'discount_amount' => number_format((float) ($validated['discount'] ?? 0), 2, '.', ''),
            'net_amount' => $invoice->net_amount,
            'vat_amount' => $invoice->vat_amount,
            'total_amount' => $invoice->total_amount,
            'paid_amount' => number_format($paidAmount, 2, '.', ''),
            'due_amount' => number_format(max(0, (float) $invoice->total_amount - $paidAmount), 2, '.', ''),
            'status' => $invoice->status,
            'warranty_months' => $validated['warranty_months'] ?? $validated['warranty_time'] ?? null,
            'customer' => $customer ? [
                'id' => $customer->id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
            ] : null,
            'customer_created' => $customerCreated,
            'sms_status' => $smsStatus,
            'company_name' => $this->brandingFor($store)['company_name'],
            'logo_url' => $this->brandingFor($store)['logo_url'],
            'store_name' => $store->name, 'store_retail_address' => $store->retail_address, 'store_email' => $store->email, 'store_phone' => $store->phone, 'branding' => $this->brandingFor($store),
            'public_link' => ! empty($invoice->invoice_number)
                ? url('/'.rawurlencode((string) $invoice->invoice_number))
                : null,
        ]], 201);
    }

    /**
     * Public invoice view by invoice number (SMS link
     * domain/{invoice_number}, e.g. domain/INV-000001, no auth).
     * Legacy domain/invoice/{public_token} links keep working too.
     * Returned invoices stay viewable with their status, including
     * while the POS subscription is expired: the customer receipt
     * must keep working. Owner decision (2026-12-27): the short
     * invoice-number link is the chosen format.
     */
    public function publicShow(string $token): JsonResponse
    {
        $key = trim(urldecode($token));
        if ($key === '') {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }
        // Invoice numbers are globally unique for new invoices; legacy
        // duplicates resolve latest-match-wins. A legacy public_token
        // still resolves so old SMS links never break.
        $invoice = SaleInvoice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where(function ($query) use ($key): void {
                $query->where('invoice_number', $key)
                    ->orWhere('public_token', $key);
            })
            ->with(['customer', 'payments', 'store', 'items.product', 'items.variant', 'items.serializedUnit'])
            ->latest()
            ->first();

        if ($invoice === null) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        $branding = $this->brandingFor($invoice->store);

        $warrantyMonths = null;
        foreach ($invoice->items as $item) {
            if ($item->warranty_start_date && $item->warranty_end_date) {
                $warrantyMonths = (int) round(\Carbon\Carbon::parse($item->warranty_start_date)->diffInMonths(\Carbon\Carbon::parse($item->warranty_end_date)));
                break;
            }
        }

        return response()->json(['data' => [
            ...$this->serializeInvoice($invoice),
            'store_retail_address' => $branding['store_retail_address'], 'store_email' => $branding['store_email'], 'store_phone' => $branding['store_phone'], 'store' => ['name' => $invoice->store?->name, 'slug' => $invoice->store?->slug, 'retail_address' => $branding['store_retail_address'], 'email' => $branding['store_email'], 'phone' => $branding['store_phone']],
            'store_name' => $invoice->store?->name,
            'company_name' => $branding['company_name'],
            'logo_url' => $branding['logo_url'],
            'branding' => $branding,
            'customer' => $invoice->customer ? [
                'name' => $invoice->customer->name,
                'mobile' => $invoice->customer->mobile,
                'address' => $invoice->customer->address,
            ] : null,
            'items' => $invoice->items->map(static fn ($item): array => [
                'product_name' => $item->product?->name,
                'variant_name' => $item->variant?->name,
                'imei' => $item->serializedUnit?->imei ?? $item->serializedUnit?->serial,
                'serial' => $item->serializedUnit?->serial,
                'quantity' => (int) $item->quantity,
                'unit_price' => $item->unit_price,
                'net_amount' => $item->net_amount,
                'warranty_end_date' => $item->warranty_end_date,
            ])->values(),
            'payments' => $invoice->payments->map(static fn ($payment): array => [
                'method' => $payment->method,
                'amount' => $payment->amount,
                'created_at' => $payment->created_at,
            ])->values(),
            'warranty_months' => $warrantyMonths,
        ]]);
    }

    /**
     * Delete invoice = customer return/refund. Remarks are required and
     * return_action decides the product's fate:
     *  - add_to_stock: restocked (serialized unit back in_stock)
     *  - return_product: kept as return only, NOT counted in stock
     *    (serialized unit status 'returned', no stock movement)
     * Either way a return_products row is recorded and the owner gets
     * a notification. Invoice row is kept as 'returned'.
     */
    public function destroy(Request $request, string $invoiceId): JsonResponse
    {
        // Accept legacy 'reason' as remarks, but remarks end up required.
        if (! $request->filled('remarks') && $request->filled('reason')) {
            $request->merge(['remarks' => $request->input('reason')]);
        }
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'remarks' => ['required', 'string', 'min:1', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'return_action' => ['required', 'string', 'in:return_product,add_to_stock'],
        ]);
        $remarks = trim($validated['remarks']);
        if ($remarks === '') {
            return response()->json(['message' => 'Remarks are required.', 'errors' => ['remarks' => ['Remarks are required.']]], 422);
        }
        $returnAction = $validated['return_action']; 
        $actor = $request->user();
        $deletedByName = $actor?->name ?? 'Unknown';
        $deletedByRole = $actor instanceof Owner ? 'owner' : 'manager';

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $invoice = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->with(['items.product', 'items.serializedUnit'])
            ->find($invoiceId);
        if ($invoice === null) {
            abort(404);
        }
        if (in_array($invoice->status, ['returned', 'void', 'cancelled'], true)) {
            return response()->json(['message' => 'Invoice already returned.'], 422);
        }

        try {
            $returns = DB::transaction(function () use ($invoice, $store, $remarks, $returnAction, $deletedByName, $deletedByRole): array {
            // Re-check inside transaction with lock (double-delete guard).
            $locked = SaleInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['returned', 'void', 'cancelled'], true)) {
                throw new InvalidArgumentException('Invoice already returned.');
            }

            $created = [];
            foreach ($invoice->items as $item) {
                $product = $item->product;
                if ($returnAction === 'add_to_stock') {
                    if ($product !== null) {
                        $this->postMovement->execute(
                            'return_in',
                            $product,
                            (int) $item->quantity,
                            'invoice_return',
                            $invoice->id,
                            ['unit_cost' => (string) ($product->purchase_price ?? '0')],
                        );
                    }
                    if ($item->serializedUnit !== null) {
                        $item->serializedUnit->status = 'in_stock';
                        $item->serializedUnit->sold_at = null;
                        $item->serializedUnit->save();
                    }
                } elseif ($item->serializedUnit !== null) {
                    // Kept as return product only: no stock movement,
                    // unit stays out of sellable stock.
                    $item->serializedUnit->status = 'returned';
                    $item->serializedUnit->sold_at = null;
                    $item->serializedUnit->save();
                }
                $created[] = ReturnProduct::query()->create([
                    'owner_id' => $store->owner_id,
                    'store_id' => $store->id,
                    'sale_invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'product_id' => $item->product_id,
                    'product_name' => $product?->name ?? 'Unknown Product',
                    'imei' => $item->serializedUnit?->imei ?? $item->serializedUnit?->serial,
                    'quantity' => (int) $item->quantity,
                    'amount' => number_format((float) $item->net_amount + (float) $item->vat_amount, 2, '.', ''),
                    'reason' => $remarks,
                    'remarks' => $remarks,
                    'action' => $returnAction,
                    'deleted_by_name' => $deletedByName,
                    'deleted_by_role' => $deletedByRole,
                    'returned_at' => now(),
                ]);
            }

            $locked->status = 'returned';
            $locked->save();

            // Return journal in the same transaction: refund the paid
            // part, cancel the due part against AR, reverse VAT, and
            // reverse COGS only when restocked (add_to_stock). Kept in
            // Return Products = no COGS reversal.
            $this->journal->postReturn($locked, $store, $returnAction === 'add_to_stock', [
                'created_by' => null,
                'created_by_type' => $deletedByRole,
            ]);

            // Notify the owner (admin) about the return.
            $productNames = collect($created)->map(fn (ReturnProduct $r): string => $r->product_name.' x'.$r->quantity)->implode(', ');
            Notification::query()->create([
                'owner_id' => $store->owner_id,
                'store_id' => $store->id,
                'type' => 'invoice_return',
                'message' => "Invoice {$invoice->invoice_number} deleted by {$deletedByName} ({$deletedByRole}) at {$store->name}: "
                    .($returnAction === 'add_to_stock' ? 'product returned to stock' : 'product kept in Return Products')
                    .($productNames !== '' ? " ({$productNames})" : '').". Remarks: {$remarks}",
                'meta_json' => [
                    'audience' => 'owner',
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'return_action' => $returnAction,
                    'remarks' => $remarks,
                    'deleted_by_name' => $deletedByName,
                    'deleted_by_role' => $deletedByRole,
                ],
            ]); 

                return $created;
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'status' => 'returned',
            'return_action' => $returnAction,
            'remarks' => $remarks,
            'returned_products' => collect($returns)->map(fn (ReturnProduct $r): array => [
                'id' => $r->id,
                'product_name' => $r->product_name,
                'imei' => $r->imei,
                'quantity' => (int) $r->quantity,
                'amount' => $r->amount,
                'action' => $r->action,
                'remarks' => $r->remarks,
            ])->values(), 
        ]]);
    }

    public function returnProducts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['nullable', 'string'],
            'period' => ['nullable', 'string', 'in:daily,monthly,yearly'],
        ]);
        $period = $validated['period'] ?? null;

        $user = $request->user();
        $base = ReturnProduct::query();

        if ($user instanceof Owner) {
            $base->where('owner_id', $user->id);
            if (! empty($validated['store_id'])) {
                $store = $this->resolveStore($request, $validated['store_id']);
                $base->where('store_id', $store->id);
            }
        } else {
            // Manager: only own store.
            if (! empty($validated['store_id']) && (string) $validated['store_id'] !== (string) $user?->store_id) {
                abort(403);
            }
            $base->where('store_id', $user?->store_id);
        }

        $rangeFor = static fn (?string $p): ?array => match ($p) {
            'daily' => [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()],
            'monthly' => [Carbon::today()->startOfMonth(), Carbon::today()->endOfMonth()],
            'yearly' => [Carbon::today()->startOfYear(), Carbon::today()->endOfYear()],
            default => null,
        };
        $summarize = static function ($query): array {
            $row = $query->selectRaw('COALESCE(SUM(quantity),0) as total_count, COALESCE(SUM(amount),0) as total_amount, COUNT(*) as total_rows')->first();

            return [
                'total_count' => (int) ($row->total_count ?? 0),
                'total_rows' => (int) ($row->total_rows ?? 0),
                'total_amount' => number_format((float) ($row->total_amount ?? 0), 2, '.', ''),
            ];
        };

        // Summary cards for every period (same store scope as the list).
        $periods = [];
        foreach (['daily', 'monthly', 'yearly'] as $p) {
            [$from, $to] = $rangeFor($p);
            $periods[$p] = $summarize((clone $base)->whereBetween('returned_at', [$from, $to]));
        }

        $query = (clone $base)->with('store')->latest('returned_at');
        if ($period !== null) {
            [$from, $to] = $rangeFor($period);
            $query->whereBetween('returned_at', [$from, $to]);
        }

        $rows = $query->get()->map(fn (ReturnProduct $r): array => [
            'id' => $r->id,
            'invoice_number' => $r->invoice_number,
            'store_id' => $r->store_id,
            'store_name' => $r->store?->name,
            'product_name' => $r->product_name,
            'imei' => $r->imei,
            'quantity' => (int) $r->quantity,
            'amount' => $r->amount,
            'reason' => $r->reason,
            'remarks' => $r->remarks ?? $r->reason,
            'action' => $r->action ?? 'add_to_stock',
            'deleted_by_name' => $r->deleted_by_name,
            'deleted_by_role' => $r->deleted_by_role,
            'returned_at' => $r->returned_at,
        ])->values();

        $summary = $period !== null ? $periods[$period] : $summarize(clone $base);

        return response()->json([
            'data' => $rows,
            'summary' => [
                'period' => $period ?? 'all',
                ...$summary,
                'periods' => $periods,
            ],
        ]);
    } 

    /**
     * Sell Report: daily (each day of anchor month up to anchor),
     * monthly (each month of anchor year), yearly (each year with sales).
     * Owner: all stores combined + per-store rows, or one store.
     * Manager: own store only.
     */
    public function sellReport(Request $request): JsonResponse
    {
        // Calendar filters (all optional; invalid values fail validation
        // with 422 like the rest of the API):
        //   daily:   daily_mode=date|month|year with date / year+month / year
        //   monthly: year (default current year) + optional month 1-12
        //   yearly:  optional year (absent = all years) + optional month
        //            1-12 (that month's sales grouped by year)
        $validated = $request->validate([
            'period' => ['nullable', 'string', 'in:daily,monthly,yearly'],
            'store_id' => ['nullable', 'string'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'daily_mode' => ['nullable', 'string', 'in:date,month,year'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $period = $validated['period'] ?? 'daily';
        $today = Carbon::today();
        $anchor = isset($validated['date']) ? Carbon::parse($validated['date']) : $today->copy();
        $filterYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $filterMonth = isset($validated['month']) ? (int) $validated['month'] : null;
        $dailyMode = $validated['daily_mode'] ?? 'month';
        // Backwards compatibility: a bare ?date= on the daily tab (no
        // daily_mode) keeps the old month-to-that-date behaviour. The
        // frontend always sends daily_mode explicitly.
        $legacyDailyAnchor = $period === 'daily'
            && ! isset($validated['daily_mode'])
            && isset($validated['date']);
        $user = $request->user();

        if ($user instanceof Owner) {
            $stores = ! empty($validated['store_id'])
                ? collect([$this->resolveStore($request, $validated['store_id'])])
                : Store::query()->where('owner_id', $user->id)->orderBy('name')->get();
        } else {
            if (! empty($validated['store_id']) && (string) $validated['store_id'] !== (string) $user?->store_id) {
                abort(403);
            }
            $stores = collect([Store::query()->findOrFail($user?->store_id)]);
        }
        $storeIds = $stores->pluck('id')->all();

        // Resolve the calendar filter into an invoice date range (or a
        // month-of-year constraint for yearly+month across all years),
        // the pre-filled zero buckets, and the effective filter echoed
        // back to the frontend. Summary cards, payment breakdown and
        // exports all derive from this same invoice set, so they always
        // follow the filter exactly.
        $rangeStart = null;
        $rangeEnd = null;
        $monthConstraint = null;
        $buckets = [];
        $effectiveYear = null;
        $effectiveMonth = null;
        $effectiveDate = null;

        if ($period === 'daily' && $dailyMode === 'date') {
            $day = isset($validated['date']) ? Carbon::parse($validated['date']) : $today->copy();
            $rangeStart = $day->copy()->startOfDay();
            $rangeEnd = $day->copy()->endOfDay();
            $buckets[$day->format('Y-m-d')] = $day->format('Y-m-d');
            $effectiveDate = $day->format('Y-m-d');
            $effectiveYear = $day->year;
            $effectiveMonth = $day->month;
        } elseif ($period === 'daily' && $dailyMode === 'year') {
            $effectiveYear = $filterYear ?? (isset($validated['date']) ? $anchor->year : $today->year);
            $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
            $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
            // Current year stops at today (no future zero days); past and
            // future years show the whole year.
            $bucketEnd = $effectiveYear === $today->year ? $today->copy() : $rangeEnd->copy()->startOfDay();
            for ($d = $rangeStart->copy(); $d->lte($bucketEnd); $d->addDay()) {
                $buckets[$d->format('Y-m-d')] = $d->format('Y-m-d');
            }
        } elseif ($period === 'daily') {
            // Month mode (default): days of the chosen month. A bare
            // legacy ?date= keeps month-to-that-date (see above).
            $effectiveYear = $filterYear ?? $anchor->year;
            $effectiveMonth = $filterMonth ?? $anchor->month;
            if ($legacyDailyAnchor) {
                $effectiveYear = $anchor->year;
                $effectiveMonth = $anchor->month;
                $rangeStart = $anchor->copy()->startOfMonth();
                $rangeEnd = $anchor->copy()->endOfDay();
                $bucketEnd = $anchor->copy();
                $effectiveDate = $anchor->format('Y-m-d');
            } else {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
                // Current month stops at today; other months are whole.
                $bucketEnd = ($effectiveYear === $today->year && $effectiveMonth === $today->month)
                    ? $today->copy()
                    : $monthStart->copy()->endOfMonth()->startOfDay();
            }
            for ($d = $rangeStart->copy()->startOfDay(); $d->lte($bucketEnd); $d->addDay()) {
                $buckets[$d->format('Y-m-d')] = $d->format('Y-m-d');
            }
        } elseif ($period === 'monthly') {
            $effectiveYear = $filterYear ?? $anchor->year;
            $effectiveMonth = $filterMonth;
            if ($effectiveMonth !== null) {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
                $buckets[$monthStart->format('Y-m')] = $monthStart->format('F Y');
            } else {
                $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
                $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
                for ($m = 1; $m <= 12; $m++) {
                    $d = Carbon::create($effectiveYear, $m, 1);
                    $buckets[$d->format('Y-m')] = $d->format('F Y');
                }
            }
        } else {
            // Yearly: optional year (absent = all years) and optional
            // month. With a month, rows are that month's sales grouped
            // by year (labelled e.g. "December 2026").
            $effectiveYear = $filterYear;
            $effectiveMonth = $filterMonth;
            if ($effectiveYear !== null && $effectiveMonth !== null) {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
                $buckets[(string) $effectiveYear] = $monthStart->format('F Y');
            } elseif ($effectiveYear !== null) {
                $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
                $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
                $buckets[(string) $effectiveYear] = (string) $effectiveYear;
            } elseif ($effectiveMonth !== null) {
                $monthConstraint = $effectiveMonth;
            }
        }

        $invoices = SaleInvoice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('store_id', $storeIds)
            ->whereNotIn('status', ['returned', 'void', 'voided', 'cancelled'])
            ->when($rangeStart !== null, fn ($q) => $q->whereBetween('created_at', [$rangeStart, $rangeEnd]))
            ->when($monthConstraint !== null, fn ($q) => $q->whereMonth('created_at', $monthConstraint))
            ->withSum('payments', 'amount')
            ->with(['items', 'payments'])
            ->orderBy('created_at')
            ->get();

        // Years the year selects can offer: every year with a counted
        // invoice in the selected store scope, plus the current year.
        $availableYears = SaleInvoice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('store_id', $storeIds)
            ->whereNotIn('status', ['returned', 'void', 'voided', 'cancelled'])
            ->pluck('created_at')
            ->map(fn ($createdAt): int => Carbon::parse($createdAt)->year)
            ->push($today->year)
            ->unique()
            ->sortDesc()
            ->values();

        $bucketOf = static function (Carbon $date) use ($period, $effectiveMonth): array {
            return match ($period) {
                'daily' => [$date->format('Y-m-d'), $date->format('Y-m-d')],
                'monthly' => [$date->format('Y-m'), $date->format('F Y')],
                default => $effectiveMonth !== null
                    ? [$date->format('Y'), $date->format('F Y')]
                    : [$date->format('Y'), $date->format('Y')],
            };
        };

        $rows = [];
        foreach ($stores as $store) {
            foreach ($buckets as $key => $label) {
                $rows[$store->id.'|'.$key] = [
                    'label' => $label,
                    'bucket' => $key,
                    'store_id' => $store->id,
                    'store_name' => $store->name,
                    'invoices' => 0,
                    'total_sales' => 0.0,
                    'total_paid' => 0.0,
                    'total_due' => 0.0,
                    'total_discount' => 0.0,
                ];
            }
        }

        $summary = ['total_invoices' => 0, 'total_sales' => 0.0, 'total_paid' => 0.0, 'total_due' => 0.0, 'total_discount' => 0.0];
        $storeNames = $stores->pluck('name', 'id');

        foreach ($invoices as $invoice) {
            [$key, $label] = $bucketOf(Carbon::parse($invoice->created_at));
            $rowKey = $invoice->store_id.'|'.$key;
            $rows[$rowKey] ??= [
                'label' => $label,
                'bucket' => $key,
                'store_id' => $invoice->store_id,
                'store_name' => $storeNames[$invoice->store_id] ?? null,
                'invoices' => 0,
                'total_sales' => 0.0,
                'total_paid' => 0.0,
                'total_due' => 0.0,
                'total_discount' => 0.0,
            ];
            $total = (float) $invoice->total_amount;
            $paid = (float) ($invoice->payments_sum_amount ?? 0);
            $due = max(0, $total - $paid);
            $gross = (float) $invoice->items->sum(fn ($item): float => (float) $item->unit_price * (int) $item->quantity);
            $discount = max(0, $gross - (float) $invoice->net_amount);

            $rows[$rowKey]['invoices']++;
            $rows[$rowKey]['total_sales'] += $total;
            $rows[$rowKey]['total_paid'] += $paid;
            $rows[$rowKey]['total_due'] += $due;
            $rows[$rowKey]['total_discount'] += $discount;

            $summary['total_invoices']++;
            $summary['total_sales'] += $total;
            $summary['total_paid'] += $paid;
            $summary['total_due'] += $due;
            $summary['total_discount'] += $discount;
        }

        $money = static fn (float $v): string => number_format($v, 2, '.', '');
        $formatRow = static fn (array $row): array => [
            ...$row,
            'total_sales' => $money($row['total_sales']),
            'total_paid' => $money($row['total_paid']),
            'total_due' => $money($row['total_due']),
            'total_discount' => $money($row['total_discount']),
        ];

        // Newest period first (recent date on top); store name A-Z within a date.
        $sortedRows = collect($rows)->values()
            ->sortBy([['bucket', 'desc'], ['store_name', 'asc']])
            ->map($formatRow)->values();

        // Payment method breakdown, aggregated from the exact same invoice
        // set as the rows above, so period, store filter and the
        // returned/void/cancelled exclusion always match the report.
        // Method names are free strings (Cash, Bank, Bkash, ...), grouped
        // case-insensitively so "Cash" and "cash" count as one method.
        $paymentGroups = [];
        foreach ($invoices as $invoice) {
            foreach ($invoice->payments as $payment) {
                $method = trim((string) $payment->method);
                if ($method === '') {
                    $method = 'Unknown';
                }
                $key = mb_strtolower($method);
                $paymentGroups[$key] ??= [
                    'method' => $method,
                    'amount' => 0.0,
                    'transactions' => 0,
                    'invoice_ids' => [],
                ];
                $paymentGroups[$key]['amount'] += (float) $payment->amount;
                $paymentGroups[$key]['transactions']++;
                $paymentGroups[$key]['invoice_ids'][(string) $invoice->id] = true;
            }
        }
        $paymentTotal = array_sum(array_column($paymentGroups, 'amount'));
        // Distinct invoices across all methods (a split-payment invoice
        // counts once here, but once per method in the rows above).
        $paymentInvoiceIds = [];
        foreach ($paymentGroups as $group) {
            $paymentInvoiceIds += $group['invoice_ids'];
        }
        $paymentBreakdown = collect($paymentGroups)->values()
            ->sortBy([['amount', 'desc'], ['method', 'asc']])
            ->map(fn (array $group): array => [
                'method' => $group['method'],
                'amount' => $money($group['amount']),
                'share_percent' => $paymentTotal > 0
                    ? round($group['amount'] / $paymentTotal * 100, 2)
                    : 0.0,
                'transactions' => $group['transactions'],
                'invoices' => count($group['invoice_ids']),
            ])
            ->values();

        return response()->json(['data' => [
            'period' => $period,
            'date' => $anchor->format('Y-m-d'),
            'filter' => [
                'daily_mode' => $period === 'daily' ? $dailyMode : null,
                'date' => $effectiveDate,
                'year' => $effectiveYear,
                'month' => $effectiveMonth,
            ],
            'available_years' => $availableYears,
            'store_id' => $stores->count() === 1 ? $stores->first()->id : null,
            'store_name' => $stores->count() === 1 ? $stores->first()->name : 'All Stores',
            'stores' => $stores->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->values(),
            'summary' => [
                'total_invoices' => $summary['total_invoices'],
                'total_sales' => $money($summary['total_sales']),
                'total_paid' => $money($summary['total_paid']),
                'total_due' => $money($summary['total_due']),
                'total_discount' => $money($summary['total_discount']),
            ],
            'rows' => $sortedRows,
            'payment_breakdown' => $paymentBreakdown,
            'payment_breakdown_total' => $money($paymentTotal),
            'payment_breakdown_invoices' => count($paymentInvoiceIds), 
        ]]);
    }

    /**
     * Company branding for invoice payloads: owner branding_json first
     * (server-side, reaches the customer's phone), fallback store
     * settings, then owner name. Store name stays separate — invoice
     * header shows company logo + store name.
     *
     * @return array{company_name: ?string, logo_url: ?string, store_name: ?string}
     */
    private function brandingFor(?Store $store): array
    {
        $owner = $store !== null ? Owner::query()->find($store->owner_id) : null;
        $branding = $owner !== null && is_array($owner->branding_json) ? $owner->branding_json : [];
        $storeSettings = $store !== null && is_array($store->settings_json) ? $store->settings_json : [];

        return [
            'company_name' => $branding['company_name'] ?? $storeSettings['company_name'] ?? $owner?->name,
            'logo_url' => $branding['logo_url'] ?? $storeSettings['logo_url'] ?? $storeSettings['logo'] ?? null,
            'store_name' => $store?->name, 'store_retail_address' => $store?->retail_address, 'store_email' => $store?->email, 'store_phone' => $store?->phone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInvoice(SaleInvoice $invoice): array
    {
        $paid = (float) $invoice->payments->sum(fn ($payment): float => (float) $payment->amount);
        $total = (float) $invoice->total_amount;
        // No discount column: gross = sum(unit_price * qty), discount = gross - net
        // (CreateInvoice sets net = gross - discount before VAT, both VAT modes).
        $gross = $invoice->relationLoaded('items')
            ? (float) $invoice->items->sum(fn ($item): float => (float) $item->unit_price * (int) $item->quantity)
            : (float) $invoice->net_amount;
        $discount = max(0, $gross - (float) $invoice->net_amount);

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status,
            'gross_amount' => number_format($gross, 2, '.', ''),
            'discount_amount' => number_format($discount, 2, '.', ''),
            'net_amount' => $invoice->net_amount,
            'vat_amount' => $invoice->vat_amount,
            'total_amount' => $invoice->total_amount,
            'paid_amount' => number_format($paid, 2, '.', ''),
            'due_amount' => number_format(max(0, $total - $paid), 2, '.', ''),
            'customer_name' => $invoice->customer?->name,
            'customer_number' => $invoice->customer?->mobile,
            'customer_address' => $invoice->customer?->address,
            'created_at' => $invoice->created_at,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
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
}
