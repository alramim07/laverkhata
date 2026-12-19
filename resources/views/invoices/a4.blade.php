<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: notosansbengali, sans-serif; font-size: 10pt; color: #111; }
        h1 { font-size: 16pt; margin: 0 0 4mm; }
        table { width: 100%; border-collapse: collapse; margin-top: 6mm; }
        th, td { border: 1px solid #444; padding: 2mm; text-align: left; }
        th { background: #f0f0f0; }
        .meta { margin-bottom: 4mm; }
        .totals { margin-top: 6mm; width: 60%; margin-left: auto; }
        .totals td { border: none; padding: 1mm; }
        .grand { font-weight: bold; }
    </style>
</head>
<body>
    <h1>{{ $store->name }}</h1>
    <div class="meta">
        <div>{{ __('Invoice') }}: {{ $invoice->invoice_number }}</div>
        <div>{{ __('Date') }}: {{ $invoice->created_at?->format('Y-m-d H:i') }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ __('Item') }}</th>
                <th>{{ __('Qty') }}</th>
                <th>{{ __('Unit price') }}</th>
                <th>{{ __('Net') }}</th>
                <th>{{ __('VAT') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->product?->name }}</td>
                    <td>{{ $item->quantity }}</td>
                    <td>{{ $item->unit_price }}</td>
                    <td>{{ $item->net_amount }}</td>
                    <td>{{ $item->vat_amount }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>{{ __('Net') }}</td><td>{{ $invoice->net_amount }}</td></tr>
        <tr><td>{{ __('VAT') }}</td><td>{{ $invoice->vat_amount }}</td></tr>
        <tr class="grand"><td>{{ __('Total') }}</td><td>{{ $invoice->total_amount }}</td></tr>
    </table>
</body>
</html>
