<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: notosansbengali, sans-serif; font-size: 8pt; color: #000; }
        h1 { font-size: 11pt; margin: 0 0 2mm; text-align: center; }
        .center { text-align: center; }
        table { width: 100%; border-collapse: collapse; margin-top: 3mm; }
        td, th { border: none; padding: 1mm 0; text-align: left; }
        .line { border-bottom: 1px dashed #000; }
        .grand { font-weight: bold; font-size: 9pt; }
    </style>
</head>
<body>
    <h1>{{ $store->name }}</h1>
    <div class="center">{{ $invoice->invoice_number }}</div>
    <div class="center">{{ $invoice->created_at?->format('Y-m-d H:i') }}</div>

    <table>
        @foreach ($items as $item)
            <tr class="line">
                <td>{{ $item->product?->name }} x{{ $item->quantity }}</td>
                <td>{{ $item->net_amount }}</td>
            </tr>
        @endforeach
    </table>

    <table style="margin-top: 3mm;">
        <tr><td>{{ __('Net') }}</td><td>{{ $invoice->net_amount }}</td></tr>
        <tr><td>{{ __('VAT') }}</td><td>{{ $invoice->vat_amount }}</td></tr>
        <tr class="grand"><td>{{ __('Total') }}</td><td>{{ $invoice->total_amount }}</td></tr>
    </table>
</body>
</html>
