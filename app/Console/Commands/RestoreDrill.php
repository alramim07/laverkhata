<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

final class RestoreDrill extends Command
{
    protected $signature = 'restore:drill {--store= : Store ULID to list backups for}';
    protected $description = 'List available backups for a store (restore drill)';

    public function handle(): int
    {
        $storeId = $this->option('store');
        
        if ($storeId === null) {
            $this->error('Store ULID is required (--store=...)');
            return self::FAILURE;
        }

        $store = Store::query()->find($storeId);
        if ($store === null) {
            $this->error("Store not found: {$storeId}");
            return self::FAILURE;
        }

        $this->info("Available backups for store {$store->name} ({$storeId}):");
        
        $backups = Storage::disk('local')->files('backups');
        $storeBackups = array_filter($backups, fn ($f) => str_contains($f, "store_{$storeId}_"));
        
        if (empty($storeBackups)) {
            $this->warn('No backups found for this store.');
            return self::SUCCESS;
        }

        // Sort by date (newest first)
        usort($storeBackups, function ($a, $b) {
            return strcmp($b, $a);
        });

        $this->table(
            ['Backup File', 'Size', 'Created'],
            array_map(function ($backup) {
                $size = Storage::disk('local')->size($backup);
                $time = Storage::disk('local')->lastModified($backup);
                return [
                    basename($backup),
                    $this->formatBytes($size),
                    $time ? date('Y-m-d H:i:s', $time) : 'unknown',
                ];
            }, $storeBackups)
        );

        return self::SUCCESS;
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return round($bytes, 2) . ' ' . $units[$i];
    }
}
