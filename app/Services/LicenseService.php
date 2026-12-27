<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CheckLicense;
use App\Models\Owner;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Laverkhata POS SaaS license client.
 *
 * Talks to the Laverkhata admin (Tools) site:
 *   POST {admin}/api/pos/register      {domain, company_name, phone}
 *   POST {admin}/api/pos/license-check {domain}   (404 = unknown domain)
 * Both return {data: {domain, company_name, phone, store_slots,
 * subscription_type, opening_date, expire_date, renewal_date, status}}.
 *
 * Requests are signed: X-Laverkhata-Timestamp carries the unix time
 * and X-Laverkhata-Signature is the HMAC-SHA256 of
 * "{timestamp}.{raw_json_body}" with the shared master secret (the
 * admin verifies a 5-minute window, so captured requests cannot be
 * replayed later). X-Laverkhata-Domain carries this client's domain.
 * The secret itself is never sent and never logged.
 *
 * Behaviour:
 *  - Local bypass: no admin URL / secret, or a localhost domain, means
 *    the license is inactive and never blocks the POS.
 *  - The last good admin response is cached (default cache store:
 *    file/database) with its checked_at time. Normal requests
 *    (middleware, license-status) only read that cache; background
 *    HTTP check/register runs in the queued CheckLicense job (owner
 *    login, branding save, stale-cache recheck, hourly schedule).
 *    The one exception is an explicit forced check
 *    (status(force: true), the renew-page "Check again" button):
 *    the user is waiting for that answer, so it runs synchronously
 *    and returns the fresh status in the same response.
 *  - Fail-open grace: if the admin site is unreachable, a last-known
 *    active license keeps working for grace_days (7) after the last
 *    successful check, and a client that has never been checked is
 *    never locked out by a network problem. An admin answer of
 *    expired/disabled is cached and blocks the POS.
 *  - store_slots from the admin is synced to owners.store_limit.
 *
 * Nothing here throws to the caller: license problems must never break
 * login or a page load.
 */
final class LicenseService
{
    /** Admin statuses that block the POS. */
    private const BLOCKED_STATUSES = [
        'expired', 'disabled', 'suspended', 'inactive', 'cancelled', 'canceled',
    ];

    private const LOCAL_DOMAINS = ['localhost', '127.0.0.1', '::1'];

    /**
     * Current license status.
     *
     * Normal call (middleware, page loads): cache only, never calls
     * the admin site, so requests stay fast even when it is slow or
     * down. A missing/stale cache queues a background CheckLicense
     * job after the response and 'checking' is true in the result.
     *
     * Forced call (renew-page "Check again", ?force=1): the user
     * explicitly asked and is waiting, so the admin-site check (or
     * register, for an unknown domain) runs synchronously and the
     * fresh status is returned in this response, including grace /
     * grace-expired handling when the admin site is unreachable.
     *
     * @return array{enabled: bool, active: bool, blocked: bool, status: string, domain: ?string, company_name: ?string, phone: ?string, store_slots: ?int, subscription_type: ?string, opening_date: ?string, expire_date: ?string, renewal_date: ?string, checked_at: ?string, grace: bool, checking: bool}
     */
    public function status(bool $force = false, ?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        if ($force) {
            $status = $this->refresh(owner: $owner);
            unset($status['_reachable']);
            $status['checking'] = false;

            return $status;
        }

        $cached = $this->cached();
        $stale = $cached === null || ! $this->isFresh($cached['checked_at']);

        $status = $this->graceStatus($cached);
        $status['checking'] = $stale ? $this->queueCheck($owner) : false;

        return $status;
    }

    /**
     * Queue a license recheck after the response. Throttled with a
     * cache lock so a burst of requests queues at most one job per
     * window (forced checks use a shorter window). Returns true when
     * a check is queued or was queued very recently.
     */
    public function queueCheck(?Owner $owner = null, bool $force = false, string $action = 'check'): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        try {
            $window = $force ? now()->addMinute() : now()->addMinutes(15);
            if (! Cache::add($this->dispatchKey($action), now()->toIso8601String(), $window)) {
                return true; // A check is already queued.
            }
        } catch (Throwable) {
            // Throttling is best-effort; still queue the check.
        }

        try {
            CheckLicense::dispatch($action, $owner?->id)->afterResponse();
        } catch (Throwable $e) {
            Log::warning('Could not queue license check.', ['error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * Check with the admin site now (HTTP). Called by the queued
     * CheckLicense job, the scheduler, and an explicit forced
     * status() ("Check again") — never by normal page loads.
     * The result carries an internal '_reachable' flag so the job can
     * retry when the admin site is down.
     *
     * @return array<string, mixed> same shape as status(), plus _reachable
     */
    public function refresh(bool $force = true, ?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        $cached = $this->cached();

        if (! $force && $cached !== null && $this->isFresh($cached['checked_at'])) {
            return [...$this->present($cached['data'], $cached['checked_at']), '_reachable' => true];
        }

        // Do not hammer an unreachable admin site: after a failed
        // attempt, non-forced checks reuse the grace result for an
        // hour. Queued jobs force the check and retry with backoff.
        if (! $force && $this->recentlyAttempted()) {
            return [...$this->graceStatus($cached), '_reachable' => false];
        }

        $result = $this->post('/api/pos/license-check', ['domain' => $this->domain()]);

        if ($result['outcome'] === 'ok') {
            return [...$this->remember($result['data'], $owner), '_reachable' => true];
        }

        if ($result['outcome'] === 'unknown') {
            // The admin site does not know this domain yet: register it
            // (first owner login / fresh client deployment).
            $registered = $this->remoteRegister($owner);
            if ($registered !== null) {
                return [...$this->remember($registered, $owner), '_reachable' => true];
            }
        }

        $this->markAttempted();

        return [...$this->graceStatus($cached), '_reachable' => false];
    }

    /**
     * Register (or re-register) this client with the admin site now
     * (HTTP). Called by the queued CheckLicense job and by a forced
     * status() when the admin site does not know this domain yet.
     *
     * @return array<string, mixed> same shape as status(), plus _reachable
     */
    public function register(?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        $data = $this->remoteRegister($owner);
        if ($data !== null) {
            return [...$this->remember($data, $owner), '_reachable' => true];
        }

        $this->markAttempted();

        return [...$this->graceStatus($this->cached()), '_reachable' => false];
    }

    /**
     * Owner login hook: queue a register (first login) or recheck.
     * The HTTP call happens in the CheckLicense job after the login
     * response, never inside the login request. Never throws.
     */
    public function onOwnerLogin(Owner $owner): void
    {
        try {
            $this->queueCheck($owner, force: true, action: 'login');
        } catch (Throwable $e) {
            Log::warning('License check on owner login failed.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Job-side owner-login sync: register on first login, otherwise
     * force a fresh license check.
     *
     * @return array<string, mixed>
     */
    public function refreshOnOwnerLogin(?Owner $owner): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        return $this->cached() === null
            ? $this->register($owner)
            : $this->refresh(owner: $owner);
    }

    /**
     * Branding hook: when the owner saves company name / notification
     * number, queue a sync so the admin site gets the same company
     * and phone. HTTP happens in the CheckLicense job, never inside
     * the branding-save request. Never throws.
     */
    public function onBrandingSaved(Owner $owner): void
    {
        try {
            $this->queueCheck($owner, force: true, action: 'branding');
        } catch (Throwable $e) {
            Log::warning('License sync on branding save failed.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Job-side branding sync: register when company/phone changed
     * (or nothing is cached yet), otherwise force a fresh check.
     *
     * @return array<string, mixed>
     */
    public function refreshOnBrandingSaved(?Owner $owner): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        $cached = $this->cached();
        $company = $this->companyName($owner);
        $phone = $this->phone($owner);

        if ($cached === null
            || ($cached['data']['company_name'] ?? null) !== $company
            || ($cached['data']['phone'] ?? null) !== $phone) {
            return $this->register($owner);
        }

        return $this->refresh(owner: $owner);
    }

    public function isEnabled(): bool
    {
        $domain = $this->domain();

        return $this->adminUrl() !== null
            && $this->secret() !== null
            && $domain !== null
            && ! in_array($domain, self::LOCAL_DOMAINS, true)
            && ! str_ends_with($domain, '.localhost');
    }

    public function domain(): ?string
    {
        $configured = $this->normalizeDomain((string) (config('license.domain') ?? ''));
        if ($configured !== null) {
            return $configured;
        }

        // Fallback: the request host, or the APP_URL host in console.
        if (! app()->runningInConsole()) {
            try {
                $host = request()->getHost();
                if (is_string($host) && $host !== '') {
                    return $this->normalizeDomain($host);
                }
            } catch (Throwable) {
                // fall through to APP_URL
            }
        }

        return $this->normalizeDomain((string) (config('app.url') ?? ''));
    }

    // ------------------------------------------------------------------
    // Admin site calls
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null admin data, or null when the
     *         registration did not succeed (unreachable / rejected)
     */
    private function remoteRegister(?Owner $owner): ?array
    {
        $owner ??= $this->firstOwner();

        $result = $this->post('/api/pos/register', [
            'domain' => $this->domain(),
            'company_name' => $this->companyName($owner),
            'phone' => $this->phone($owner),
        ]);

        return $result['outcome'] === 'ok' ? $result['data'] : null;
    }

    /**
     * Signed POST to the admin site.
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: 'ok'|'unknown'|'unreachable', data: array<string, mixed>}
     */
    private function post(string $path, array $payload): array
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($rawBody === false) {
            return ['outcome' => 'unreachable', 'data' => []];
        }

        $timestamp = (string) time();

        try {
            $response = Http::timeout(max(1, (int) config('license.timeout', 5)))
                ->acceptJson()
                ->withHeaders([
                    'X-Laverkhata-Timestamp' => $timestamp,
                    'X-Laverkhata-Signature' => hash_hmac('sha256', $timestamp.'.'.$rawBody, (string) $this->secret()),
                    'X-Laverkhata-Domain' => (string) $this->domain(),
                ])
                ->withBody($rawBody, 'application/json')
                ->post($this->adminUrl().$path);
        } catch (Throwable $e) {
            Log::warning('License admin site unreachable.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            return ['outcome' => 'unreachable', 'data' => []];
        }

        if ($response->status() === 404) {
            return ['outcome' => 'unknown', 'data' => []];
        }

        $data = $response->json('data');
        if ($response->successful() && is_array($data)) {
            return ['outcome' => 'ok', 'data' => $data];
        }

        Log::warning('License admin site returned an unexpected response.', [
            'path' => $path,
            'status' => $response->status(),
        ]);

        return ['outcome' => 'unreachable', 'data' => []];
    }

    // ------------------------------------------------------------------
    // Cache, grace and presentation
    // ------------------------------------------------------------------

    /**
     * Store a good admin response, sync store slots, present status.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function remember(array $data, ?Owner $owner): array
    {
        $checkedAt = now()->toIso8601String();

        try {
            Cache::forever($this->cacheKey(), ['data' => $data, 'checked_at' => $checkedAt]);
            Cache::forget($this->attemptKey());
        } catch (Throwable $e) {
            Log::warning('Could not cache license status.', ['error' => $e->getMessage()]);
        }

        $this->syncStoreLimit($data, $owner);

        return $this->present($data, $checkedAt);
    }

    /**
     * @return array{data: array<string, mixed>, checked_at: string}|null
     */
    private function cached(): ?array
    {
        try {
            $cached = Cache::get($this->cacheKey());
        } catch (Throwable) {
            return null;
        }

        if (is_array($cached) && is_array($cached['data'] ?? null) && is_string($cached['checked_at'] ?? null)) {
            return $cached;
        }

        return null;
    }

    /**
     * Fail-open result when the admin site cannot be reached.
     *
     * @param  array{data: array<string, mixed>, checked_at: string}|null  $cached
     * @return array<string, mixed>
     */
    private function graceStatus(?array $cached): array
    {
        if ($cached === null) {
            // Never checked and admin unreachable: do not lock the
            // client out because of a network problem; retry later.
            return $this->present([], null, statusOverride: 'unknown', grace: true);
        }

        $data = $cached['data'];

        if ($this->isBlockedData($data)) {
            // The admin already said expired/disabled; that stays.
            return $this->present($data, $cached['checked_at']);
        }

        if ($this->isFresh($cached['checked_at'])) {
            // Recent successful check: normal cached status, no grace.
            return $this->present($data, $cached['checked_at']);
        }

        $graceDays = max(0, (int) config('license.grace_days', 7));
        $checkedAt = $this->parseTime($cached['checked_at']);

        if ($checkedAt !== null && $checkedAt->gte(now()->subDays($graceDays))) {
            return $this->present($data, $cached['checked_at'], grace: true);
        }

        // Last good check is older than the grace window and the admin
        // site still cannot be reached.
        return $this->present($data, $cached['checked_at'], statusOverride: 'grace_expired', blockedOverride: true, grace: true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function present(
        array $data,
        ?string $checkedAt,
        ?string $statusOverride = null,
        ?bool $blockedOverride = null,
        bool $grace = false,
    ): array {
        $blocked = $blockedOverride ?? $this->isBlockedData($data);
        $status = $statusOverride
            ?? (is_string($data['status'] ?? null) && $data['status'] !== '' ? strtolower($data['status']) : 'unknown');

        // A known expire date in the past is expired, even if the last
        // admin answer still said active.
        if ($blocked && $status === 'active') {
            $status = 'expired';
        }

        return [
            'enabled' => true,
            'active' => ! $blocked,
            'blocked' => $blocked,
            'status' => $status,
            'domain' => is_string($data['domain'] ?? null) ? $data['domain'] : $this->domain(),
            'company_name' => $data['company_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'store_slots' => isset($data['store_slots']) && is_numeric($data['store_slots'])
                ? (int) $data['store_slots']
                : null,
            'subscription_type' => $data['subscription_type'] ?? null,
            'opening_date' => $data['opening_date'] ?? null,
            'expire_date' => $data['expire_date'] ?? null,
            'renewal_date' => $data['renewal_date'] ?? null,
            'checked_at' => $checkedAt,
            'grace' => $grace,
            'checking' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inactiveStatus(): array
    {
        return [
            'enabled' => false,
            'active' => true,
            'blocked' => false,
            'status' => 'inactive',
            'domain' => $this->domain(),
            'company_name' => null,
            'phone' => null,
            'store_slots' => null,
            'subscription_type' => null,
            'opening_date' => null,
            'expire_date' => null,
            'renewal_date' => null,
            'checked_at' => null,
            'grace' => false,
            'checking' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isBlockedData(array $data): bool
    {
        $status = is_string($data['status'] ?? null) ? strtolower(trim($data['status'])) : '';
        if (in_array($status, self::BLOCKED_STATUSES, true)) {
            return true;
        }

        $expire = $data['expire_date'] ?? null;
        if (is_string($expire) && trim($expire) !== '') {
            try {
                $expireAt = Carbon::parse($expire);
                // A plain date is valid through that whole day.
                $isDateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($expire)) === 1;

                return $isDateOnly
                    ? $expireAt->startOfDay()->lt(now()->startOfDay())
                    : $expireAt->lt(now());
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }

    private function isFresh(string $checkedAt): bool
    {
        $checked = $this->parseTime($checkedAt);
        $hours = max(1, (int) config('license.check_interval_hours', 24));

        return $checked !== null && $checked->gt(now()->subHours($hours));
    }

    private function parseTime(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function recentlyAttempted(): bool
    {
        try {
            return Cache::has($this->attemptKey());
        } catch (Throwable) {
            return false;
        }
    }

    private function markAttempted(): void
    {
        try {
            Cache::put($this->attemptKey(), now()->toIso8601String(), now()->addHour());
        } catch (Throwable) {
            // Throttling is best-effort only.
        }
    }

    private function cacheKey(): string
    {
        return 'laverkhata.license.'.sha1((string) $this->domain());
    }

    private function attemptKey(): string
    {
        return $this->cacheKey().'.attempt';
    }

    private function dispatchKey(string $action): string
    {
        return $this->cacheKey().'.queued.'.$action;
    }

    // ------------------------------------------------------------------
    // Owner data and store-limit sync
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncStoreLimit(array $data, ?Owner $owner): void
    {
        if (! isset($data['store_slots']) || ! is_numeric($data['store_slots'])) {
            return;
        }

        $slots = max(0, (int) $data['store_slots']);

        try {
            Owner::query()->where('store_limit', '!=', $slots)->update(['store_limit' => $slots]);
            if ($owner !== null) {
                $owner->store_limit = $slots;
            }
        } catch (Throwable $e) {
            Log::warning('Could not sync store limit from license.', ['error' => $e->getMessage()]);
        }
    }

    private function firstOwner(): ?Owner
    {
        try {
            return Owner::query()->orderBy('created_at')->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function companyName(?Owner $owner): string
    {
        $branding = $owner !== null && is_array($owner->branding_json) ? $owner->branding_json : [];
        $company = trim((string) ($branding['company_name'] ?? ''));
        if ($company !== '') {
            return $company;
        }

        $name = trim((string) ($owner?->name ?? ''));

        return $name !== '' ? $name : (string) config('app.name', 'Laverkhata');
    }

    private function phone(?Owner $owner): string
    {
        return trim((string) ($owner?->notification_number ?? ''));
    }

    // ------------------------------------------------------------------
    // Config helpers
    // ------------------------------------------------------------------

    private function adminUrl(): ?string
    {
        $url = trim((string) (config('license.admin_url') ?? ''));
        if ($url === '') {
            return null;
        }

        if (! str_contains($url, '://')) {
            $url = 'https://'.$url;
        }

        return rtrim($url, '/');
    }

    private function secret(): ?string
    {
        $secret = (string) (config('license.secret') ?? '');

        return $secret !== '' ? $secret : null;
    }

    private function normalizeDomain(string $value): ?string
    {
        $value = trim(strtolower($value));
        if ($value === '') {
            return null;
        }

        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            $value = is_string($host) ? $host : '';
        } else {
            $value = explode('/', $value)[0];
            // Strip a port, but keep a bare IPv6 localhost intact.
            if ($value !== '::1' && str_contains($value, ':')) {
                $value = explode(':', $value)[0];
            }
        }

        $value = trim($value, " \t\n\r\0\x0B.");

        return $value !== '' ? $value : null;
    }
}
