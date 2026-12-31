<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CheckLicense;
use App\Models\Owner;
use App\Models\PlatformConfig;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Laverkhata POS SaaS license client (per-POS activation, no shared secret).
 *
 * Activation flow (first owner login / setup on a client subdomain):
 *   1. This POS generates a sodium sealed-box keypair
 *      (sodium_crypto_box_keypair) and a random poll token. The private
 *      key and the poll token are stored encrypted with Crypt in the
 *      platform_configs table; the public key is stored as base64.
 *   2. POST {admin}/api/pos/activation-request
 *        {domain, app_url, company_name, phone, public_key, poll_token_hash}
 *      where poll_token_hash is the sha256 hex of the poll token. The
 *      POS is then blocked with a "Waiting for activation" screen.
 *   3. While waiting, the SPA polls this POS every 30 seconds and this
 *      service polls the admin server-side:
 *      POST {admin}/api/pos/activation-status {domain, poll_token}
 *      Answers: pending / rejected / approved. An approved answer
 *      carries encrypted_secret: the per-POS secret sealed to this
 *      POS public key (sodium_crypto_box_seal). Only this POS can open
 *      it (sodium_crypto_box_seal_open); the secret is then stored
 *      encrypted with Crypt and the keypair / poll token are deleted.
 *      A rejected answer blocks with an "Activation rejected" screen;
 *      the owner may re-request, which generates a fresh keypair and
 *      poll token and sends a new activation request.
 *
 * License check (after approval):
 *   POST {admin}/api/pos/license-check {domain}
 *   Signed with this POS own secret: signing_key is the sha256 hex of
 *   the secret, X-Laverkhata-Timestamp carries the unix time and
 *   X-Laverkhata-Signature is hash_hmac('sha256',
 *   "{timestamp}.{raw_json_body}", signing_key).
 *   X-Laverkhata-Domain carries this client domain. The secret itself
 *   is never sent and never logged. A 403 "revoked" answer (or an
 *   unknown domain) clears the stored secret and returns the POS to
 *   the activation request / waiting state with fresh keys.
 *
 * Activation mode: LAVERKHATA_ADMIN_URL is set AND either an explicit
 * LAVERKHATA_DOMAIN that is not plain localhost (for example
 * store1.localhost for a local test, or shop.example.com in
 * production), or a non-localhost request / APP_URL host. Plain
 * localhost without an explicit domain is a bypass: the license is
 * inactive, never blocks and never calls the admin site.
 *
 * Behaviour after approval is unchanged from the previous client:
 * daily cached status, owner-login recheck, synchronous forced check
 * ("Check again"), 7-day fail-open grace when the admin site is
 * unreachable, expired/disabled blocks the POS, and store_slots from
 * the admin is synced to owners.store_limit. Normal requests only
 * read the cached status / stored activation state; HTTP work runs in
 * the queued CheckLicense job, on the explicit waiting-screen poll,
 * and on a forced check.
 *
 * If ext-sodium is missing, activation stops in a clear error state
 * (blocked screen + log) instead of crashing the app. An already
 * approved POS keeps working without sodium, because license checks
 * only need the stored secret.
 *
 * Nothing here throws to the caller: license problems must never break
 * login or a page load.
 */
final class LicenseService
{
    /** Admin statuses that block the POS after approval. */
    private const BLOCKED_STATUSES = [
        'expired', 'disabled', 'suspended', 'inactive', 'cancelled', 'canceled',
    ];

    /** Exact hosts that are always local development. */
    private const LOCAL_DOMAINS = ['localhost', '127.0.0.1', '::1'];

    // platform_configs keys holding the per-POS activation state.
    private const KEY_DOMAIN = 'license.domain';
    private const KEY_STATE = 'license.activation_state';
    private const KEY_PUBLIC_KEY = 'license.public_key';
    private const KEY_PRIVATE_KEY = 'license.private_key_encrypted';
    private const KEY_POLL_TOKEN = 'license.poll_token_encrypted';
    private const KEY_SECRET = 'license.secret_encrypted';
    private const KEY_REQUEST_SENT_AT = 'license.request_sent_at';
    private const KEY_ERROR = 'license.error';

    private const STATE_KEYS = [
        self::KEY_DOMAIN,
        self::KEY_STATE,
        self::KEY_PUBLIC_KEY,
        self::KEY_PRIVATE_KEY,
        self::KEY_POLL_TOKEN,
        self::KEY_SECRET,
        self::KEY_REQUEST_SENT_AT,
        self::KEY_ERROR,
    ];

    private const SODIUM_MISSING_MESSAGE = 'Activation cannot continue because the PHP sodium extension is missing on this server. Please contact Laverkhata support.';

    /** @var array<string, ?string>|null */
    private ?array $stateCache = null;

    private bool $stateLoadFailed = false;

    /**
     * Current license status.
     *
     * Normal call (middleware, page loads): reads the stored
     * activation state / cached license status only, never calls the
     * admin site. Before approval that means a blocked waiting /
     * rejected / error status; a missing activation request queues a
     * background CheckLicense job after the response.
     *
     * Forced call (renew-page "Check again", ?force=1): runs
     * synchronously. Before approval it polls the activation status
     * (sending the activation request first if needed); after
     * approval it rechecks the license. A rejected activation is not
     * polled or re-requested automatically.
     *
     * @return array<string, mixed>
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

        $state = $this->state();
        if ($this->stateLoadFailed) {
            return $this->activationStatus('error', 'License storage is not ready on this server. Please contact Laverkhata support.');
        }

        if (! $this->hasUsableSecret($state)) {
            if (($state[self::KEY_SECRET] ?? null) !== null) {
                // A secret is stored but cannot be decrypted (for
                // example APP_KEY changed): clear error, owner can
                // re-request activation with fresh keys.
                return $this->activationStatus('error', 'The stored license secret could not be decrypted on this server. Please contact Laverkhata support.');
            }

            $activationState = $this->activationState($state);
            $status = $this->activationStatus($activationState, $state[self::KEY_ERROR] ?? null);

            // No request sent yet (fresh install, or the admin site
            // was unreachable on first login): queue the background
            // job that sends it. The waiting screen also polls, so
            // activation still proceeds if the queue is not running.
            if ($activationState === 'waiting' && ($state[self::KEY_REQUEST_SENT_AT] ?? null) === null) {
                $status['checking'] = $this->queueCheck($owner);
            }

            return $status;
        }

        $cached = $this->cached();

        // The registered license lives in this POS database: while
        // its expire date is in the future the local record decides
        // and TMS is not called at all. TMS is contacted again only
        // when there is no local record, or the license has expired
        // / been blocked — that is when a renewal must be picked up.
        $status = $this->graceStatus($cached);
        $status['checking'] = $this->needsRemoteCheck($cached) ? $this->queueCheck($owner) : false;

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
     * Talk to the admin site now (HTTP). Called by the queued
     * CheckLicense job, the scheduler, and an explicit forced
     * status() ("Check again") — never by normal page loads.
     *
     * Before approval this polls the activation status (sending the
     * activation request first when needed). After approval it runs
     * the signed license check. The result carries an internal
     * '_reachable' flag so the job can retry when the admin site is
     * down.
     *
     * @return array<string, mixed> same shape as status(), plus _reachable
     */
    public function refresh(bool $force = true, ?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        return $this->withActivationLock(fn (): array => $this->refreshLocked($owner, $force));
    }

    /**
     * Poll the activation status now (waiting-screen poll, called by
     * the SPA through LicenseController). Sends the activation
     * request first when it has not been sent yet. Only meaningful
     * before approval; after approval it returns the current status,
     * and a rejected / error state is returned without calling the
     * admin site (re-request is an explicit owner action).
     *
     * @return array<string, mixed> same shape as status(), plus _reachable
     */
    public function pollActivation(?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        return $this->withActivationLock(fn (): array => $this->pollActivationLocked($owner));
    }

    /**
     * Owner action on the rejected / error screen: generate a fresh
     * keypair and poll token and send a new activation request.
     * While a request is already waiting this is a no-op, so keys are
     * never rotated under a pending approval.
     *
     * @return array<string, mixed> same shape as status(), plus _reachable
     */
    public function reRequestActivation(?Owner $owner = null): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        return $this->withActivationLock(function () use ($owner): array {
            $state = $this->state(true);

            if ($this->hasUsableSecret($state)) {
                return [...$this->graceStatus($this->cached()), '_reachable' => true];
            }

            if ($this->activationState($state) === 'waiting'
                && ($state[self::KEY_REQUEST_SENT_AT] ?? null) !== null) {
                return [...$this->activationStatus('waiting'), '_reachable' => true];
            }

            return $this->sendActivationRequestLocked($owner, freshKeys: true);
        });
    }

    /**
     * Owner login hook: queue activation (first login), an activation
     * poll (waiting), or a license recheck (approved). The HTTP call
     * happens in the CheckLicense job after the login response, never
     * inside the login request. Never throws.
     */
    public function onOwnerLogin(Owner $owner): void
    {
        try {
            $state = $this->state();
            if ($this->hasUsableSecret($state) && ! $this->needsRemoteCheck($this->cached())) {
                return;
            }
            $this->queueCheck($owner, force: true, action: 'login');
        } catch (Throwable $e) {
            Log::warning('License check on owner login failed.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Job-side owner-login sync.
     *
     * @return array<string, mixed>
     */
    public function refreshOnOwnerLogin(?Owner $owner): array
    {
        return $this->refresh(owner: $owner);
    }

    /**
     * Branding hook: queue a license sync after the owner saves
     * company name / notification number. HTTP happens in the
     * CheckLicense job, never inside the branding-save request.
     * Never throws.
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
     * Job-side branding sync. The activation request carries the
     * company name / phone, so a branding save before approval
     * re-sends it with the fresh values; after approval this is a
     * normal signed license check (store-slot sync).
     *
     * @return array<string, mixed>
     */
    public function refreshOnBrandingSaved(?Owner $owner): array
    {
        if (! $this->isEnabled()) {
            return $this->inactiveStatus();
        }

        return $this->withActivationLock(function () use ($owner): array {
            $state = $this->state(true);

            if (! $this->hasUsableSecret($state)
                && $this->activationState($state) === 'waiting'
                && ($state[self::KEY_REQUEST_SENT_AT] ?? null) !== null) {
                // Same keypair and poll token, fresh company/phone.
                $this->setStateValue(self::KEY_REQUEST_SENT_AT, null);

                return $this->sendActivationRequestLocked($owner, freshKeys: false);
            }

            return $this->refreshLocked($owner);
        });
    }

    /**
     * Activation mode: an admin URL is configured and this install is
     * a real client domain. An explicit LAVERKHATA_DOMAIN counts even
     * when it is a *.localhost name (local activation test); plain
     * localhost / 127.0.0.1 never activates. Without an explicit
     * domain, any localhost-ish request / APP_URL host is a bypass.
     */
    public function isEnabled(): bool
    {
        if ($this->adminUrl() === null) {
            return false;
        }

        $explicit = $this->explicitDomain();
        if ($explicit !== null) {
            return ! in_array($explicit, self::LOCAL_DOMAINS, true);
        }

        $domain = $this->domain();

        return $domain !== null && ! $this->isLocalHost($domain);
    }

    public function domain(): ?string
    {
        $configured = $this->explicitDomain();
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

    /**
     * The actual hosted URL of this POS (APP_URL), reported to the
     * admin on activation and every license-check so the POS list
     * shows where the shop really runs, e.g. http://127.0.0.1:8080
     * locally or https://shop.example.com in production. Set APP_URL
     * in .env to the real address; null when unset/invalid.
     */
    public function appUrl(): ?string
    {
        $appUrl = rtrim(trim((string) (config('app.url') ?? '')), '/');
        if ($appUrl === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($appUrl, PHP_URL_SCHEME));
        $host = parse_url($appUrl, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && is_string($host) && $host !== ''
            ? $appUrl
            : null;
    }

    // ------------------------------------------------------------------
    // Activation (callers hold the activation lock)
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function pollActivationLocked(?Owner $owner): array
    {
        $state = $this->state(true);
        if ($this->stateLoadFailed) {
            return [...$this->activationStatus('error', 'License storage is not ready on this server. Please contact Laverkhata support.'), '_reachable' => false];
        }

        if ($this->hasUsableSecret($state)) {
            return [...$this->graceStatus($this->cached()), '_reachable' => true];
        }

        if (($state[self::KEY_SECRET] ?? null) !== null) {
            return [...$this->activationStatus('error', 'The stored license secret could not be decrypted on this server. Please contact Laverkhata support.'), '_reachable' => true];
        }

        $activationState = $this->activationState($state);
        if ($activationState === 'rejected' || $activationState === 'error') {
            // No automatic polling or re-request after a rejection or
            // a hard error; the owner uses the Re-request button.
            return [...$this->activationStatus($activationState, $state[self::KEY_ERROR] ?? null), '_reachable' => true];
        }

        if (($state[self::KEY_REQUEST_SENT_AT] ?? null) === null
            || ($state[self::KEY_PUBLIC_KEY] ?? null) === null
            || ($state[self::KEY_POLL_TOKEN] ?? null) === null) {
            return $this->sendActivationRequestLocked($owner, freshKeys: false);
        }

        $pollToken = $this->decryptStateValue($state[self::KEY_POLL_TOKEN]);
        if ($pollToken === null) {
            return $this->failActivation('The stored activation token could not be decrypted on this server. Please contact Laverkhata support.');
        }

        $result = $this->post('/api/pos/activation-status', [
            'domain' => $this->domain(),
            'poll_token' => $pollToken,
        ]);

        if ($result['outcome'] === 'unknown') {
            // The admin site does not know this request (for example
            // its database was reset): send the request again with
            // the same keypair and poll token.
            $this->setStateValue(self::KEY_REQUEST_SENT_AT, null);

            return $this->sendActivationRequestLocked($owner, freshKeys: false);
        }

        return $this->handleActivationResponse($result, $owner);
    }

    /**
     * Generate keys when needed and POST the activation request.
     *
     * @return array<string, mixed>
     */
    private function sendActivationRequestLocked(?Owner $owner, bool $freshKeys): array
    {
        $owner ??= $this->firstOwner();
        $state = $this->state(true);

        if (! $this->sodiumAvailable()) {
            return $this->failActivation(self::SODIUM_MISSING_MESSAGE);
        }

        $needsKeys = $freshKeys
            || ($state[self::KEY_PUBLIC_KEY] ?? null) === null
            || ($state[self::KEY_PRIVATE_KEY] ?? null) === null
            || ($state[self::KEY_POLL_TOKEN] ?? null) === null;

        if ($needsKeys) {
            try {
                $keypair = sodium_crypto_box_keypair();
                $publicKey = sodium_crypto_box_publickey($keypair);
                $privateKey = sodium_crypto_box_secretkey($keypair);
                sodium_memzero($keypair);
                $pollToken = bin2hex(random_bytes(32));
            } catch (Throwable $e) {
                Log::error('Could not generate activation keypair.', ['error' => $e->getMessage()]);

                return $this->failActivation('Activation keys could not be generated on this server. Please contact Laverkhata support.');
            }

            // A fresh keypair invalidates any previously stored
            // secret: it was sealed to the old key (or revoked).
            $this->clearStateValues([
                self::KEY_SECRET,
                self::KEY_REQUEST_SENT_AT,
                self::KEY_ERROR,
            ]);
            $this->setStateValue(self::KEY_DOMAIN, $this->domain());
            $this->setStateValue(self::KEY_PUBLIC_KEY, base64_encode($publicKey));
            $this->setStateValue(self::KEY_PRIVATE_KEY, Crypt::encryptString(base64_encode($privateKey)));
            $this->setStateValue(self::KEY_POLL_TOKEN, Crypt::encryptString($pollToken));
            $this->setStateValue(self::KEY_STATE, 'waiting');
            sodium_memzero($privateKey);
            $state = $this->state(true);
        }

        $pollToken = $this->decryptStateValue($state[self::KEY_POLL_TOKEN] ?? null);
        if ($pollToken === null) {
            return $this->failActivation('The stored activation token could not be decrypted on this server. Please contact Laverkhata support.');
        }

        $result = $this->post('/api/pos/activation-request', [
            'domain' => $this->domain(),
            // Actual hosted URL so the admin sees where this POS lives
            // (e.g. http://127.0.0.1:8080 locally), not just the
            // LAVERKHATA_DOMAIN license identity.
            'app_url' => $this->appUrl(), 
            'company_name' => $this->companyName($owner),
            'phone' => $this->phone($owner),
            'public_key' => (string) $state[self::KEY_PUBLIC_KEY],
            'poll_token_hash' => hash('sha256', $pollToken),
        ]);

        if ($result['outcome'] === 'ok') {
            $this->setStateValue(self::KEY_REQUEST_SENT_AT, now()->toIso8601String());
            $this->setStateValue(self::KEY_ERROR, null);
        }

        return $this->handleActivationResponse($result, $owner);
    }

    /**
     * Shared handling of activation-request / activation-status
     * answers: pending, rejected, or approved with encrypted_secret.
     *
     * @param  array{outcome: string, data: array<string, mixed>}  $result
     * @return array<string, mixed>
     */
    private function handleActivationResponse(array $result, ?Owner $owner): array
    {
        if ($result['outcome'] === 'unreachable') {
            // Stay waiting; the waiting screen keeps polling and the
            // queued job retries with backoff.
            return [...$this->activationStatus('waiting'), '_reachable' => false];
        }

        $data = $result['data'];
        $answer = strtolower(trim((string) ($data['activation_status'] ?? $data['status'] ?? '')));

        if ($result['outcome'] === 'revoked' || $answer === 'rejected') {
            $this->setStateValue(self::KEY_STATE, 'rejected');
            $this->setStateValue(self::KEY_ERROR, null);
            Log::warning('POS activation was rejected by the admin site.', ['domain' => $this->domain()]);

            return [...$this->activationStatus('rejected'), '_reachable' => true];
        }

        if ($answer === 'approved' || $answer === 'active' || isset($data['encrypted_secret'])) {
            return $this->processApproval($data, $owner);
        }

        // pending / waiting / no explicit status: still waiting.
        $this->setStateValue(self::KEY_STATE, 'waiting');

        return [...$this->activationStatus('waiting'), '_reachable' => true];
    }

    /**
     * Open the sealed per-POS secret, store it encrypted, drop the
     * activation keypair and poll token, and present the license.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function processApproval(array $data, ?Owner $owner): array
    {
        $owner ??= $this->firstOwner();
        $state = $this->state(true);

        if (! $this->sodiumAvailable()) {
            return $this->failActivation(self::SODIUM_MISSING_MESSAGE);
        }

        $encryptedSecret = $data['encrypted_secret'] ?? null;
        $cipher = is_string($encryptedSecret) ? base64_decode($encryptedSecret, true) : false;
        $publicKey = base64_decode((string) ($state[self::KEY_PUBLIC_KEY] ?? ''), true);
        $privateKeyEncoded = $this->decryptStateValue($state[self::KEY_PRIVATE_KEY] ?? null);
        $privateKey = $privateKeyEncoded !== null ? base64_decode($privateKeyEncoded, true) : false;

        $secret = false;
        if ($cipher !== false && $cipher !== '' && $publicKey !== false && $privateKey !== false) {
            try {
                $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($privateKey, $publicKey);
                $secret = sodium_crypto_box_seal_open($cipher, $keypair);
                sodium_memzero($keypair);
            } catch (Throwable $e) {
                Log::error('Activation secret decryption failed.', ['error' => $e->getMessage()]);
                $secret = false;
            }
        }

        if (! is_string($secret) || $secret === '') {
            // Sealed to a different key, or corrupt: never store it.
            // The owner can re-request with a fresh keypair.
            Log::error('Activation secret could not be opened with this POS keypair.', [
                'domain' => $this->domain(),
            ]);

            return $this->failActivation('Activation could not be completed on this server. Please contact Laverkhata support.');
        }

        $this->setStateValue(self::KEY_DOMAIN, $this->domain());
        $this->setStateValue(self::KEY_SECRET, Crypt::encryptString($secret));
        $this->setStateValue(self::KEY_STATE, 'approved');
        $this->clearStateValues([
            self::KEY_PUBLIC_KEY,
            self::KEY_PRIVATE_KEY,
            self::KEY_POLL_TOKEN,
            self::KEY_REQUEST_SENT_AT,
            self::KEY_ERROR,
        ]);
        sodium_memzero($secret);

        $data['status'] = 'active';
        $data['domain'] = is_string($data['domain'] ?? null) ? $data['domain'] : $this->domain();
        $data['company_name'] = $data['company_name'] ?? $this->companyName($owner);
        $data['phone'] = $data['phone'] ?? $this->phone($owner);
        unset($data['encrypted_secret']);

        Log::info('POS activation approved; per-POS license secret stored.', ['domain' => $this->domain()]);

        return [...$this->remember($data, $owner), '_reachable' => true];
    }

    /**
     * Revoked / unknown domain after approval: clear the secret and
     * cached status, then send a fresh activation request.
     *
     * @return array<string, mixed>
     */
    private function reactivateLocked(?Owner $owner, string $reason): array
    {
        Log::warning('POS license revoked or unknown; returning to activation.', [
            'domain' => $this->domain(),
            'reason' => $reason,
        ]);

        try {
            Cache::forget($this->cacheKey());
            Cache::forget($this->attemptKey());
        } catch (Throwable) {
            // Best-effort; the stored secret is cleared below either way.
        }

        return $this->sendActivationRequestLocked($owner, freshKeys: true);
    }

    /**
     * refresh() body for callers that already hold the lock.
     *
     * @return array<string, mixed>
     */
    private function refreshLocked(?Owner $owner, bool $force = true): array
    {
        $state = $this->state(true);
        if ($this->stateLoadFailed) {
            return [...$this->activationStatus('error', 'License storage is not ready on this server. Please contact Laverkhata support.'), '_reachable' => false];
        }

        if (! $this->hasUsableSecret($state)) {
            return $this->pollActivationLocked($owner);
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

        // app_url rides inside the signed body, so the admin's hosted
        // URL stays current if this POS moves host/port.
        $result = $this->post('/api/pos/license-check', [
            'domain' => $this->domain(),
            'app_url' => $this->appUrl(),
        ], $this->signingKey($state));

        if ($result['outcome'] === 'ok') {
            if (strtolower((string) ($result['data']['status'] ?? '')) === 'revoked') {
                return $this->reactivateLocked($owner, 'revoked');
            }

            return [...$this->remember($result['data'], $owner), '_reachable' => true];
        }

        if ($result['outcome'] === 'revoked' || $result['outcome'] === 'unknown') {
            return $this->reactivateLocked($owner, $result['outcome']);
        }

        $this->markAttempted();

        return [...$this->graceStatus($cached), '_reachable' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private function failActivation(string $message): array
    {
        $this->setStateValue(self::KEY_DOMAIN, $this->domain());
        $this->setStateValue(self::KEY_STATE, 'error');
        $this->setStateValue(self::KEY_ERROR, $message);
        Log::error('POS activation error state.', [
            'domain' => $this->domain(),
            'error' => $message,
        ]);

        return [...$this->activationStatus('error', $message), '_reachable' => true];
    }

    /**
     * Serialize activation / license HTTP work so two queued jobs (or
     * a job and a waiting-screen poll) can never generate competing
     * keypairs. On lock timeout the current stored status is returned
     * and the other worker's result stands.
     *
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function withActivationLock(callable $callback): array
    {
        try {
            $lock = Cache::lock($this->cacheKey().'.activation-lock', 20);
        } catch (Throwable) {
            return $callback();
        }

        $acquired = false;
        try {
            return $lock->block(5, function () use ($callback, &$acquired): array {
                $acquired = true;

                return $callback();
            });
        } catch (LockTimeoutException) {
            $state = $this->state(true);
            $status = $this->hasUsableSecret($state)
                ? $this->graceStatus($this->cached())
                : $this->activationStatus($this->activationState($state), $state[self::KEY_ERROR] ?? null);
            $status['checking'] = true;

            return [...$status, '_reachable' => true];
        } catch (Throwable $e) {
            if ($acquired) {
                throw $e;
            }
            // The lock store itself failed (for example cache_locks
            // not migrated yet): run without the lock rather than
            // breaking the request. Activation requests are
            // idempotent for the same keypair and poll token.
            Log::warning('License activation lock unavailable; continuing without it.', [
                'error' => $e->getMessage(),
            ]);

            return $callback();
        }
    }

    // ------------------------------------------------------------------
    // Admin site calls
    // ------------------------------------------------------------------

    /**
     * POST to the admin site. Activation calls are unsigned (the poll
     * token / its hash authenticate them); the license check passes
     * the per-POS signing key and is HMAC-signed. Payloads and
     * response bodies are never logged: they can carry the poll token
     * or the sealed secret.
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: 'ok'|'unknown'|'revoked'|'unreachable', data: array<string, mixed>}
     */
    private function post(string $path, array $payload, ?string $signingKey = null): array
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($rawBody === false) {
            return ['outcome' => 'unreachable', 'data' => []];
        }

        $headers = ['X-Laverkhata-Domain' => (string) $this->domain()];
        if ($signingKey !== null) {
            $timestamp = (string) time();
            $headers['X-Laverkhata-Timestamp'] = $timestamp;
            $headers['X-Laverkhata-Signature'] = hash_hmac('sha256', $timestamp.'.'.$rawBody, $signingKey);
        }

        try {
            $response = Http::timeout(max(1, (int) config('license.timeout', 5)))
                ->acceptJson()
                ->withHeaders($headers)
                ->withBody($rawBody, 'application/json')
                ->post($this->adminUrl().$path);
        } catch (Throwable $e) {
            Log::warning('License admin site unreachable.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            return ['outcome' => 'unreachable', 'data' => []];
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $data = $this->responseData($json);
        $errorCode = strtolower(trim((string) ($data['error'] ?? $data['code'] ?? '')));

        if ($response->status() === 403 && $errorCode === 'revoked') {
            return ['outcome' => 'revoked', 'data' => $data];
        }

        // A clear contract answer counts even on a non-200 status
        // (for example a rejected activation or an expired license
        // returned as 403 with the status in the body).
        $answerStatus = strtolower(trim((string) ($data['activation_status'] ?? $data['status'] ?? '')));
        if (in_array($answerStatus, ['pending', 'waiting', 'rejected', 'approved', 'active', ...self::BLOCKED_STATUSES], true)
            && (isset($data['encrypted_secret']) || $answerStatus !== 'active' || str_ends_with($path, 'license-check'))) {
            return ['outcome' => 'ok', 'data' => $data];
        }

        if ($response->status() === 404) {
            return ['outcome' => 'unknown', 'data' => $data];
        }

        if ($response->successful()) {
            return ['outcome' => 'ok', 'data' => $data];
        }

        Log::warning('License admin site returned an unexpected response.', [
            'path' => $path,
            'status' => $response->status(),
            'error' => $errorCode !== '' ? $errorCode : null,
        ]);

        return ['outcome' => 'unreachable', 'data' => $data];
    }

    /**
     * Accept the admin answer fields at the top level, under "data",
     * or under "data.license" / "license", so the exact envelope
     * does not matter as long as the field names match the contract.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function responseData(array $json): array
    {
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $license = is_array($data['license'] ?? null)
            ? $data['license']
            : (is_array($json['license'] ?? null) ? $json['license'] : []);

        $merged = array_merge($license, $json, $data);
        unset($merged['data'], $merged['license']);

        return $merged;
    }

    // ------------------------------------------------------------------
    // Stored activation state (platform_configs)
    // ------------------------------------------------------------------

    /**
     * @return array<string, ?string>
     */
    private function state(bool $fresh = false): array
    {
        if (! $fresh && $this->stateCache !== null) {
            return $this->stateCache;
        }

        $this->stateLoadFailed = false;

        try {
            $values = PlatformConfig::query()
                ->whereIn('key', self::STATE_KEYS)
                ->pluck('value', 'key')
                ->all();
        } catch (Throwable $e) {
            $this->stateLoadFailed = true;
            Log::error('Could not read license activation state.', ['error' => $e->getMessage()]);
            $values = [];
        }

        $state = [];
        foreach (self::STATE_KEYS as $key) {
            $value = $values[$key] ?? null;
            $state[$key] = is_string($value) && $value !== '' ? $value : null;
        }

        // State belongs to one domain. A different configured domain
        // is a different client: its activation starts from scratch
        // (the old values are overwritten by the next request).
        $storedDomain = $state[self::KEY_DOMAIN];
        if ($storedDomain !== null && $storedDomain !== $this->domain()) {
            $state = array_fill_keys(self::STATE_KEYS, null);
        }

        return $this->stateCache = $state;
    }

    private function setStateValue(string $key, ?string $value): void
    {
        try {
            PlatformConfig::set($key, $value);
        } catch (Throwable $e) {
            $this->stateLoadFailed = true;
            Log::error('Could not store license activation state.', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }

        if ($this->stateCache !== null) {
            $this->stateCache[$key] = $value !== null && $value !== '' ? $value : null;
            if ($key === self::KEY_DOMAIN) {
                // The memo may still hold the previous domain values.
                $this->stateCache = null;
            }
        }
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function clearStateValues(array $keys): void
    {
        foreach ($keys as $key) {
            $this->setStateValue($key, null);
        }
    }

    private function decryptStateValue(?string $encrypted): ?string
    {
        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, ?string>  $state
     */
    private function hasUsableSecret(array $state): bool
    {
        return $this->decryptStateValue($state[self::KEY_SECRET] ?? null) !== null;
    }

    /**
     * signing_key = sha256 hex of the per-POS secret.
     *
     * @param  array<string, ?string>  $state
     */
    private function signingKey(array $state): string
    {
        $secret = (string) $this->decryptStateValue($state[self::KEY_SECRET] ?? null);
        $signingKey = hash('sha256', $secret);
        if ($secret !== '') {
            sodium_memzero($secret);
        }

        return $signingKey;
    }

    /**
     * @param  array<string, ?string>  $state
     */
    private function activationState(array $state): string
    {
        $stored = strtolower(trim((string) ($state[self::KEY_STATE] ?? '')));
        if (in_array($stored, ['waiting', 'rejected', 'error'], true)) {
            return $stored;
        }

        if (! $this->sodiumAvailable()) {
            return 'error';
        }

        return 'waiting';
    }

    private function sodiumAvailable(): bool
    {
        return extension_loaded('sodium')
            && function_exists('sodium_crypto_box_keypair')
            && function_exists('sodium_crypto_box_seal_open');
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
        unset($data['encrypted_secret']);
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
            // Approved once (a secret is stored) but no cached answer
            // and the admin site is unreachable: do not lock the
            // client out because of a network problem; retry later.
            return $this->present([], null, statusOverride: 'unknown', grace: true);
        }

        $data = $cached['data'];

        if ($this->isBlockedData($data)) {
            // The admin already said expired/disabled; that stays.
            return $this->present($data, $cached['checked_at']);
        }

        if (! $this->needsRemoteCheck($cached)) {
            // Unexpired local license record: final until expire
            // date, however old the last TMS contact is.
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
        if ($status === 'approved') {
            $status = 'active';
        }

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
            'activation_state' => 'approved',
            'activation_required' => false,
            'message' => null,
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
     * Blocked status before approval: waiting, rejected, or error.
     *
     * @return array<string, mixed>
     */
    private function activationStatus(string $activationState, ?string $message = null): array
    {
        if ($activationState === 'error' && ($message === null || $message === '')) {
            $message = $this->sodiumAvailable()
                ? 'Activation could not be completed on this server. Please contact Laverkhata support.'
                : self::SODIUM_MISSING_MESSAGE;
        }

        return [
            'enabled' => true,
            'active' => false,
            'blocked' => true,
            'status' => match ($activationState) {
                'rejected' => 'activation_rejected',
                'error' => 'activation_error',
                default => 'waiting_activation',
            },
            'activation_state' => $activationState,
            'activation_required' => true,
            'message' => $message,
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
     * @return array<string, mixed>
     */
    private function inactiveStatus(): array
    {
        return [
            'enabled' => false,
            'active' => true,
            'blocked' => false,
            'status' => 'inactive',
            'activation_state' => 'inactive',
            'activation_required' => false,
            'message' => null,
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

    /**
     * TMS is contacted only when the local license record cannot
     * decide: no record yet, no expire date, or expired/blocked
     * (a renewal may be waiting in TMS). An unexpired local record
     * is final until its expire date.
     *
     * @param  array{data: array<string, mixed>, checked_at: string}|null  $cached
     */
    /** Unexpired local license record exists; TMS need not be called. */
    public function localLicenseValid(): bool
    {
        return $this->isEnabled()
            && $this->hasUsableSecret($this->state())
            && ! $this->needsRemoteCheck($this->cached());
    }

    private function needsRemoteCheck(?array $cached): bool
    {
        if ($cached === null) {
            return true;
        }
        $expire = $cached['data']['expire_date'] ?? null;
        if (! is_string($expire) || trim($expire) === '') {
            return true;
        }

        return $this->isBlockedData($cached['data']);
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

    private function explicitDomain(): ?string
    {
        return $this->normalizeDomain((string) (config('license.domain') ?? ''));
    }

    private function isLocalHost(string $domain): bool
    {
        return in_array($domain, self::LOCAL_DOMAINS, true)
            || str_ends_with($domain, '.localhost');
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
