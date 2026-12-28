<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Laverkhata POS SaaS license client (per-POS activation)
    |--------------------------------------------------------------------------
    |
    | Each client deployment activates with the Laverkhata admin
    | (Tools) site. There is no shared secret to configure: on first
    | owner login this POS generates a sodium keypair, sends an
    | activation request, and after approval receives its own secret
    | sealed to that keypair. The secret is stored encrypted in the
    | database (platform_configs) and signs license checks.
    |
    | Activation mode is on when admin_url is set AND either:
    |  - domain is explicitly set to a non-localhost name (production
    |    shop.example.com, or store1.localhost for a local test), or
    |  - the request / APP_URL host is non-localhost.
    | Plain localhost without an explicit domain is a bypass: the
    | license stays inactive, never blocks and never calls the admin
    | site. Leave admin_url empty for local development.
    |
    | admin_url  Base URL of the admin site, e.g. https://example.com
    |            (local test: http://localhost:8000)
    | domain     This client's domain, e.g. shop.example.com. When
    |            empty, the request host (or APP_URL host) is used.
    |
    */

    'admin_url' => env('LAVERKHATA_ADMIN_URL'),

    'domain' => env('LAVERKHATA_DOMAIN'),

    // Seconds to wait for the admin site before falling back to grace.
    'timeout' => (int) env('LAVERKHATA_LICENSE_TIMEOUT', 3), // short: login must stay fast

    // Normal re-check interval. Owner login always forces a fresh check.
    'check_interval_hours' => 24,

    // If the admin site is unreachable, a last-known active license keeps
    // the POS running for this many days after the last successful check.
    'grace_days' => 7,

    // How often the waiting-for-activation screen polls (seconds).
    // Polling runs only while the POS is waiting for activation.
    'activation_poll_seconds' => 30,

    // Shown on the waiting / rejected / subscription-expired pages.
    'contact_mobile' => '01590015140',
    'contact_email' => 'alramim@yahoo.com',
];
