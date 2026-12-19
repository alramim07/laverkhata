<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;

final class IntegrityManifest
{
    private const MANIFEST_PATH = 'storage/app/integrity.manifest.json';
    private const EXCLUDED_DIRS = ['storage', 'vendor', 'node_modules', 'public/build', '.git', 'bootstrap/cache'];

    public function __construct(private readonly Filesystem $files)
    {
    }

    public function generate(): array
    {
        $manifest = [
            'generated_at' => now()->toISOString(),
            'files' => [],
        ];

        $dirs = [
            'app' => base_path('app'),
            'config' => base_path('config'),
            'routes' => base_path('routes'),
            'database/migrations' => base_path('database/migrations'),
            'database/seeders' => base_path('database/seeders'),
            'tests' => base_path('tests'),
        ];

        foreach ($dirs as $label => $dir) {
            if (! $this->files->isDirectory($dir)) {
                continue;
            }

            $allFiles = File::allFiles($dir);
            foreach ($allFiles as $file) {
                $relativePath = $label . '/' . $file->getRelativePathname();
                $hash = hash_file('sha256', $file->getRealPath());
                $manifest['files'][$relativePath] = [
                    'hash' => $hash,
                    'size' => $file->getSize(),
                ];
            }
        }

        // Include built frontend assets if they exist
        $buildDir = public_path('build');
        if ($this->files->isDirectory($buildDir)) {
            $allFiles = File::allFiles($buildDir);
            foreach ($allFiles as $file) {
                $relativePath = 'public/build/' . $file->getRelativePathname();
                $hash = hash_file('sha256', $file->getRealPath());
                $manifest['files'][$relativePath] = [
                    'hash' => $hash,
                    'size' => $file->getSize(),
                ];
            }
        }

        $this->files->put(self::MANIFEST_PATH, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $manifest;
    }

    public function verify(): bool
    {
        $manifestPath = $this->files->exists(self::MANIFEST_PATH) ? self::MANIFEST_PATH : null;
        if (! $manifestPath) {
            // No manifest yet, generate it
            $this->generate();
            return true;
        }

        $manifest = json_decode($this->files->get($manifestPath), true);
        if (! $manifest || ! isset($manifest['files'])) {
            return false;
        }

        foreach ($manifest['files'] as $relativePath => $info) {
            $fullPath = $this->resolveFullPath($relativePath);
            if (! $this->files->exists($fullPath)) {
                // File was deleted
                return false;
            }
            $currentHash = hash_file('sha256', $fullPath);
            if ($currentHash !== $info['hash']) {
                // File was modified
                return false;
            }
        }

        return true;
    }

    private function resolveFullPath(string $relativePath): string
    {
        if (str_starts_with($relativePath, 'public/')) {
            return public_path(substr($relativePath, 7));
        }
        return base_path($relativePath);
    }
}
