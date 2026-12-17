<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\AuditLogger;
use Illuminate\Console\Command;

final class VerifyAuditChain extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Verify the SHA-256 hash chain of the append-only audit log';

    public function handle(AuditLogger $logger): int
    {
        if ($logger->verifyChain()) {
            $this->info('Audit chain is intact.');

            return self::SUCCESS;
        }

        $this->error('Audit chain verification failed.');

        return self::FAILURE;
    }
}
