<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

class CheckSqlSafety extends Command
{
    protected $signature = 'sql:safety';
    protected $description = 'Scan app/ for unsafe query patterns (DB::raw, whereRaw, orderByRaw, selectRaw)';

    private const UNSAFE_PATTERNS = [
        'DB::raw(',
        'whereRaw(',
        'orderByRaw(',
        'selectRaw(',
        'havingRaw(',
        'groupByRaw(',
        'fromRaw(',
        'joinRaw(',
    ];

    public function __construct(private readonly Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Scanning for unsafe SQL patterns...');

        $appPath = base_path('app');
        $violations = [];

        foreach ($this->files->allFiles($appPath) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $content = $this->files->get($file->getRealPath());
            $relativePath = $file->getRelativePathname();

            foreach (self::UNSAFE_PATTERNS as $pattern) {
                if (str_contains($content, $pattern)) {
                    // Find line numbers
                    $lines = explode("\n", $content);
                    foreach ($lines as $i => $line) {
                        if (str_contains($line, $pattern)) {
                            $violations[] = [
                                'file' => $relativePath,
                                'line' => $i + 1,
                                'pattern' => $pattern,
                                'code' => trim($line),
                            ];
                        }
                    }
                }
            }
        }

        if ($violations === []) {
            $this->info('No unsafe SQL patterns found.');
            return self::SUCCESS;
        }

        $this->error('Unsafe SQL patterns detected:');
        foreach ($violations as $v) {
            $this->line("  {$v['file']}:{$v['line']} - {$v['pattern']} - {$v['code']}");
        }

        return self::FAILURE;
    }
}
