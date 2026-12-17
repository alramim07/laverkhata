<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class FrontendBuildTest extends TestCase
{
    public function test_build_output_exists_and_has_no_remote_asset_urls(): void
    {
        $indexPath = public_path('build/index.html');

        $this->assertFileExists($indexPath, 'Run npm run build from frontend/ before this test.');

        $html = file_get_contents($indexPath);

        $this->assertIsString($html);
        $this->assertDoesNotMatchRegularExpression('/(?:src|href)="https?:\/\//i', $html);
        $this->assertDoesNotMatchRegularExpression('/https?:\/\/[^"\']+\.(?:js|css|woff2?|ttf|png|svg)/i', $html);
    }

    public function test_laravel_route_serves_the_built_spa(): void
    {
        $this->get('/')->assertOk()->assertSee('Laverkhata', false);
    }

    public function test_source_contains_no_remote_asset_urls(): void
    {
        $paths = [base_path('frontend/index.html')];

        foreach (['frontend/src', 'resources'] as $directory) {
            foreach (self::filesUnder($directory) as $path) {
                $paths[] = $path;
            }
        }

        foreach ($paths as $path) {
            $contents = file_get_contents($path);

            $this->assertIsString($contents);
            $this->assertDoesNotMatchRegularExpression('/https?:\/\//i', $contents, "Remote URL found in {$path}");
        }
    }
    /**
     * @return array<int, string>
     */
    private static function filesUnder(string $relativeDirectory): array
    {
        $base = base_path($relativeDirectory);

        if (! is_dir($base)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        );

        return array_map(
            static fn (\SplFileInfo $file): string => $file->getPathname(),
            array_values(iterator_to_array($iterator)),
        );
    }
}
