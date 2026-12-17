<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ProvisionOwnerAccount;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class ProvisionOwner extends Command
{
    protected $signature = 'owner:provision {email} {subdomain} {--limit=1}';

    protected $description = 'Provision a new owner account with a temporary password';

    public function handle(ProvisionOwnerAccount $action): int
    {
        $email = (string) $this->argument('email');
        $subdomain = (string) $this->argument('subdomain');
        $limit = (int) $this->option('limit');

        try {
            $result = $action->execute($email, $subdomain, $limit);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Owner provisioned.');
        $this->line('Email:      '.$result['owner']->email);
        $this->line('Subdomain:  '.$result['owner']->subdomain);
        $this->line('Store limit: '.$result['owner']->store_limit);
        $this->line('Temporary password: '.$result['password']);
        $this->warn('The temporary password is shown once. The owner must change it on first login.');

        return self::SUCCESS;
    }
}
