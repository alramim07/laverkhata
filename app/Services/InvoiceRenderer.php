<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SaleInvoice;
use App\Models\Store;
use InvalidArgumentException;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

final class InvoiceRenderer
{
    private const FORMATS = [
        'a4' => 'invoices.a4',
        'thermal80' => 'invoices.thermal80',
    ];

    public function render(SaleInvoice $invoice, Store $store, string $format): string
    {
        if (! isset(self::FORMATS[$format])) {
            throw new InvalidArgumentException('Unsupported invoice format.');
        }

        $tempDir = storage_path('framework/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $html = view(self::FORMATS[$format], [
            'invoice' => $invoice,
            'store' => $store,
            'items' => $invoice->items()->with('product')->get(),
        ])->render();

        $config = (new ConfigVariables())->getDefaults();
        $fonts = (new FontVariables())->getDefaults();

        $mpdf = new Mpdf([
            'tempDir' => $tempDir,
            'fontDir' => array_merge($config['fontDir'], [public_path('fonts')]),
            'fontdata' => $fonts['fontdata'] + [
                'notosansbengali' => [
                    'R' => 'noto-bengali.ttf',
                    'useOTL' => 0,
                ],
            ],
            'default_font' => 'notosansbengali',
            'format' => $format === 'thermal80' ? [80, 297] : 'A4',
            'margin_left' => $format === 'thermal80' ? 3 : 12,
            'margin_right' => $format === 'thermal80' ? 3 : 12,
            'margin_top' => $format === 'thermal80' ? 3 : 12,
            'margin_bottom' => $format === 'thermal80' ? 3 : 12,
        ]);

        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }
}
