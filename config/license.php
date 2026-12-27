<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Laverkhata POS SaaS license client
    |--------------------------------------------------------------------------
    |
    | Each client deployment reports to the Laverkhata admin (Tools) site.
    | Leave admin_url / secret empty on local development machines: the
    | license then stays inactive and never blocks the POS. The same
    | bypass applies automatically when the domain is localhost/127.0.0.1.
    |
    | admin_url  Base URL of the admin site, e.g. https://example.com
    | secret     Shared master secret; must match the admin site exactly.
    |            It only ever signs request bodies (HMAC-SHA256) and is
    |            never sent over the wire.
    | domain     This client's subdomain, e.g. shop.example.com. When
    |            empty, the request host (or APP_URL host) is used.
    |
    */

    'admin_url' => env('LAVERKHATA_ADMIN_URL'),

    'secret' => env('LAVERKHATA_LICENSE_SECRET'),

    'domain' => env('LAVERKHATA_DOMAIN'),

    // Seconds to wait for the admin site before falling back to grace.
    'timeout' => (int) env('LAVERKHATA_LICENSE_TIMEOUT', 3), // short: login must stay fast

    // Normal re-check interval. Owner login always forces a fresh check.
    'check_interval_hours' => 24,

    // If the admin site is unreachable, a last-known active license keeps
    // the POS running for this many days after the last successful check.
    'grace_days' => 7,

    // Shown on the subscription-expired page.
    'contact_mobile' => '01590015140',
    'contact_email' => 'alramim@yahoo.com',
];
