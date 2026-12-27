<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\PlatformConfig;
use Exception;

final class StoreLimitReachedException extends Exception
{
    public function __construct(
        public readonly int $count,
        public readonly int $limit,
    ) {
        parent::__construct('Please Pay Laverkhata for Another Store');
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'code' => 'STORE_LIMIT_REACHED',
            'message' => 'Please Pay Laverkhata for Another Store',
            'count' => $this->count,
            'limit' => $this->limit,
            'contact_number' => PlatformConfig::get('upgrade_contact_number') ?? '01590015140',
        ];
    }
}
