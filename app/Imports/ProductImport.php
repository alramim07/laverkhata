<?php

declare(strict_types=1);

namespace App\Imports;

use App\Actions\CreateProduct;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Row;
use Throwable;

final class ProductImport implements OnEachRow, WithHeadingRow, SkipsEmptyRows
{
    /** @var array<int, array{row:int,message:string}> */
    public array $errors = [];

    public int $created = 0;

    /** @var array<int, string> */
    private const ALLOWED = [
        'name',
        'category_id',
        'brand_id',
        'purchase_price',
        'sale_price',
        'serialization_policy',
        'low_stock_threshold',
        'barcode',
        'imei',
        'serial',
        'variant_name',
        'sku',
    ];

    public function __construct(
        private readonly Owner $owner,
        private readonly Store $store,
        private readonly CreateProduct $createProduct,
        private readonly bool $dryRun = false,
    ) {
    }

    public function onRow(Row $row): void
    {
        $index = $row->getIndex();
        /** @var Collection<string, mixed> $values */
        $values = $row->toCollection();
        $data = [];

        foreach (self::ALLOWED as $key) {
            if ($values->has($key)) {
                $data[$key] = $values->get($key);
            }
        }

        try {
            $this->validateRequired($data);
            if (! $this->dryRun) {
                $this->createProduct->handle($this->owner, $this->store, $data);
            }
            $this->created++;
        } catch (Throwable $e) {
            $this->errors[] = [
                'row' => $index,
                'message' => $this->messageFor($e),
            ];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateRequired(array $data): void
    {
        foreach (['name', 'category_id', 'brand_id', 'purchase_price', 'sale_price'] as $field) {
            $value = $data[$field] ?? null;
            if ($value === null || trim((string) $value) === '') {
                $label = $field === 'sale_price' ? 'MRP' : $field;
                throw new \InvalidArgumentException("The {$label} field is required.");
            }
        }
    }

    private function messageFor(Throwable $e): string
    {
        if ($e instanceof \Illuminate\Validation\ValidationException) {
            $messages = collect($e->errors())->flatten();

            return (string) ($messages->first() ?? 'Validation failed.');
        }

        return $e->getMessage();
    }
}
