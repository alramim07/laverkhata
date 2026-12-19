<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\IntegrityManifest;
use Illuminate\Console\Command;

class VerifyIntegrity extends Command
{
    protected $signature = 'integrity:verify';
    protected $description = 'Verify code integrity against manifest';

    public function __construct(private readonly IntegrityManifest $manifest)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Verifying code integrity...');
        
        if ($this->manifest->verify()) {
            $this->info('Integrity check passed.');
            return self::SUCCESS;
        }

        $this->error('Integrity check FAILED: files have been modified or are missing.');
        return self::FAILURE;
    }
}
