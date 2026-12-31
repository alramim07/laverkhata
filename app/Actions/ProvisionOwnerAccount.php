<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Owner;
use App\Services\JournalService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ProvisionOwnerAccount
{
    private const RESERVED_SUBDOMAINS = [
        'admin', 'api', 'app', 'assets', 'billing', 'cdn', 'dashboard', 'ftp',
        'help', 'localhost', 'mail', 'platform', 'root', 'static', 'support', 'www',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly JournalService $journal,
    )
    {
    }

    /**
     * @return array{owner: Owner, password: string}
     */
    public function execute(string $email, string $subdomain, int $storeLimit = 2): array
    {
        $email = strtolower(trim($email));
        $subdomain = $this->normalizeSubdomain($subdomain);
        $storeLimit = max(1, $storeLimit);

        if (Owner::query()->where('email', $email)->exists()) {
            throw new InvalidArgumentException('An owner with this email already exists.');
        }

        if (Owner::query()->where('subdomain', $subdomain)->exists()) {
            throw new InvalidArgumentException('This subdomain is already taken.');
        }

        $password = Str::password(20);

        $owner = Owner::query()->create([
            'name' => Str::headline($subdomain),
            'email' => $email,
            'password' => Hash::make($password),
            'subdomain' => $subdomain,
            'store_limit' => $storeLimit,
            'must_change_password' => true,
        ]);

        // Default chart of accounts for the new owner (no-op until
        // the journal migration has run; also ensured lazily on first
        // accounting access).
        $this->journal->ensureChart($owner);

        $this->auditLogger->record(
            'owner.provisioned',
            'owner',
            $owner->id,
            null,
            ['email' => $email, 'subdomain' => $subdomain, 'store_limit' => $storeLimit],
        );

        return ['owner' => $owner, 'password' => $password];
    }

    private function normalizeSubdomain(string $subdomain): string
    {
        $normalized = strtolower(rtrim(trim($subdomain), '.'));

        if ($normalized === '' || strlen($normalized) > 63 || ! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $normalized)) {
            throw new InvalidArgumentException('The subdomain must be a valid single DNS label.');
        }

        if (in_array($normalized, self::RESERVED_SUBDOMAINS, true)) {
            throw new InvalidArgumentException('This subdomain is reserved.');
        }

        return $normalized;
    }
}
