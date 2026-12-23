<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Orchestrator;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use Waffy\Ecommerce\Api\AuthApi;
use Waffy\Ecommerce\Api\ClientsApi;
use Waffy\Ecommerce\Api\ContractsApi;
use Waffy\Ecommerce\Api\PartnerApi;
use Waffy\Ecommerce\Auth\TokenCache;
use Waffy\Ecommerce\Config\AuthMode;
use Waffy\Ecommerce\Contract\ProgressReporter;
use Waffy\Ecommerce\Contract\TokenStore;
use Waffy\Ecommerce\Dto\CheckoutOutcome;
use Waffy\Ecommerce\Dto\CheckoutProgress;
use Waffy\Ecommerce\Dto\CheckoutRequest;
use Waffy\Ecommerce\Dto\CheckoutResult;
use Waffy\Ecommerce\Dto\CheckoutStatus;
use Waffy\Ecommerce\Dto\PreparedContract;
use Waffy\Ecommerce\Exception\ApiException;
use Waffy\Ecommerce\Exception\AuthException;
use Waffy\Ecommerce\Exception\NotImplementedException;
use Waffy\Ecommerce\Exception\WaffyException;
use Waffy\Ecommerce\Http\RetryPolicy;
use Waffy\Ecommerce\Http\WaffyHttp;
use Waffy\Ecommerce\Progress\CheckoutStep;
use Waffy\Ecommerce\Progress\ProgressTracker;

/**
 * The SDK's entry point: wires the API classes to one HTTP client, token store
 * and progress reporter, and runs the Waffy checkout.
 *
 * Two auth modes, selected per organization — see Config\AuthMode. Steps 4–7
 * are identical in both; only the identity half differs.
 *
 * Flow (AuthMode::Legacy — the default):
 *   1a. POST {authBase}/oauth/token  — client_credentials (Basic clientId:secret) → appToken (JWT)
 *   1b. POST {authBase}/oauth/token  — password grant (admin email/pw)             → merchantToken (JWT)
 *   2.  POST {authBase}/v2/api/users/sign-up  — Bearer appToken                   → clientUserToken (opaque)
 *   3.  POST {authBase}/oauth/token  — password grant (buyer phone + clientUserToken) → customerToken (JWT)
 *   4.  POST {apiBase}/api/external/contracts            — Bearer merchantToken    → contractId
 *   5.  PATCH {apiBase}/api/external/contracts/{id}/milestones                    → milestoneId
 *   6.  PATCH {apiBase}/api/external/contracts/{id}/parties
 *   7.  GET   {apiBase}/api/external/contracts/startPayment/{milestoneId}/{clientId} → paymentUrl
 *
 * Flow (AuthMode::Keycloak), where {kc} = {idBase}/realms/waffy:
 *   1a. POST {kc}/protocol/openid-connect/token — client_credentials (Basic)   → orgToken (JWT)
 *   1b. POST {kc}/protocol/openid-connect/token — password grant, client id +
 *       secret in the body, username = admin's E.164 mobile                    → merchantToken (JWT)
 *   2.  POST {kc}/waffy-partner/customers — Bearer orgToken                    → waffyUserId + consent
 *       (optionally chaining the consent SMS; there is no step-3 buyer login)
 *   4–7. exactly as above, Bearer merchantToken
 *   8.  POST {kc}/protocol/openid-connect/token — ticket exchange, scoped to
 *       the milestone's shortId (from step 5)                                  → ticket
 *
 * Returns CheckoutResult containing paymentUrl + customerToken (+ contractId + milestoneId).
 * Redirect the buyer to CheckoutResult::paymentUrlWithBuyer(), which appends
 * `userTokenUrl` or `ticket` as the mode requires.
 *
 * Step by step, for buyer consent (Waffy ID). initiateCheckout() runs every
 * call in one go and so cannot stop for an OTP; a platform that collects one
 * drives the calls itself, in this dependency order:
 *
 *   prepareContract()         contract → milestone → parties      (admin token)
 *   partner->prepareCustomer() Link Customer                      (org token)
 *     └ consentRequired() → partner->sendOtp() → partner->verifyOtp()
 *   startPayment()            after prepareContract()
 *   paymentTicket()           after prepareContract() AND consent resolved
 *   CheckoutResult::withTicket() once startPayment() and paymentTicket() are both done
 *
 * The two branches are independent, so a platform can run them in parallel
 * (e.g. as separate browser requests) while the buyer types the code.
 *
 * Or in one call, OTP included: checkout() runs everything it can and stops
 * with OtpRequired when the buyer must type a code; call it again with the
 * code and the returned progress. See checkout().
 *
 * Failures and retries: every request already retries what is safe to retry
 * (see Http\RetryPolicy), and a 401/403 fetches a fresh token and repeats only
 * the call that failed. A step that still fails leaves a CheckoutProgress on
 * the exception ($e->checkoutProgress); passing it back to checkout() or
 * prepareContract() repeats only the failed step and the ones after it, so a
 * contract that was already created is reused.
 *
 * Where everything else lives:
 *   - $tokens    (Auth\TokenCache)   — cached tokens, warmMerchantTokens(), ensureCustomerToken()
 *   - $auth      (Api\AuthApi)       — steps 1a–3 and 8, one call each; AuthApi::detectAuthMode()
 *   - $partner   (Api\PartnerApi)    — Waffy ID buyer registration and consent (OTP, link)
 *   - $contracts (Api\ContractsApi)  — steps 4–7, one call each
 *   - $clients   (Api\ClientsApi)    — client settings: setWebhookUrl()
 */
class EcomCheckoutOrchestrator
{
    /** Total timeout for warm-up / prefetch calls (see warmHttpClient()). */
    public const WARM_TIMEOUT_SECONDS = 8.0;

    /** Connect timeout for warm-up / prefetch calls (see warmHttpClient()). */
    public const WARM_CONNECT_TIMEOUT_SECONDS = 5.0;

    public readonly AuthApi $auth;
    public readonly TokenCache $tokens;
    public readonly PartnerApi $partner;
    public readonly ContractsApi $contracts;
    public readonly ClientsApi $clients;

    private readonly ProgressTracker $progress;
    private readonly bool $isKeycloak;

    /**
     * @param string   $idBaseUrl Waffy ID (Keycloak) host — Environment::idBaseUrl().
     *                            Required when $authMode is Keycloak, unused otherwise.
     * @param AuthMode $authMode  Which identity stack this organization is on.
     *                            Defaults to Legacy, so an existing caller that does
     *                            not set it behaves exactly as before.
     * @param RetryPolicy|null $retryPolicy When to send a failed request again.
     *                            Defaults to two retries of what is safe to
     *                            repeat; RetryPolicy::none() turns retries off.
     *
     * @throws AuthException When $authMode is Keycloak and $idBaseUrl is empty.
     */
    public function __construct(
        string $authBaseUrl,
        string $apiBaseUrl,
        TokenStore $tokenStore,
        ?ClientInterface $httpClient = null,
        ?ProgressReporter $progress = null,
        string $idBaseUrl = '',
        AuthMode $authMode = AuthMode::Legacy,
        ?RetryPolicy $retryPolicy = null,
    ) {
        if ($authMode === AuthMode::Keycloak && $idBaseUrl === '') {
            throw new AuthException('EcomCheckoutOrchestrator: idBaseUrl is required when authMode is keycloak.');
        }

        $http = new WaffyHttp(
            $authBaseUrl,
            $apiBaseUrl,
            $httpClient ?? new GuzzleClient([
                'timeout'         => 30.0,
                'connect_timeout' => 10.0,
                'http_errors'     => true,
            ]),
            $idBaseUrl,
            $authMode,
            $retryPolicy ?? new RetryPolicy(),
        );

        $this->isKeycloak = $http->isKeycloak();
        $this->progress   = new ProgressTracker($progress);
        $this->auth       = new AuthApi($http);
        $this->tokens     = new TokenCache($this->auth, $tokenStore, $this->progress);
        $this->partner    = new PartnerApi($http, $this->tokens);
        $this->contracts  = new ContractsApi($http);
        $this->clients    = new ClientsApi($http, $this->tokens);
    }

    /**
     * HTTP client for the warm-up and prefetch paths.
     *
     * Checkout can afford to wait 30s for Waffy — the buyer is already committed
     * and the alternative is a failed order. A warm-up runs on a cron tick or a
     * storefront page view, where a hung request is worse than a skipped refresh
     * (the lazy fetch at checkout is still there as the backstop), so those paths
     * get a much tighter budget. The numbers live here rather than in each plugin
     * so all platforms share one policy.
     */
    public static function warmHttpClient(): ClientInterface
    {
        return new GuzzleClient([
            'timeout'         => self::WARM_TIMEOUT_SECONDS,
            'connect_timeout' => self::WARM_CONNECT_TIMEOUT_SECONDS,
            'http_errors'     => true,
        ]);
    }

    /**
     * Run the full checkout flow in one go.
     *
     * Redirect the buyer to CheckoutResult::paymentUrlWithBuyer() after this returns.
     * Store CheckoutResult::$customerToken server-side (encrypted) — it is
     * needed for any future calls made on behalf of this buyer.
     *
     * On Waffy ID this cannot pause for an OTP: when registration reports that
     * the buyer's consent is required it stops, before any contract is created,
     * and the platform has to use the step-by-step calls instead.
     *
     * If Waffy rejects a cached token (401/403), a fresh one is fetched and
     * only that call is repeated, so a contract is never created twice.
     * checkout() does the same flow and also handles the buyer's OTP.
     *
     * @throws AuthException  on credential / sign-up / customer-login failure,
     *                        or when a Waffy ID buyer's consent is required
     * @throws ApiException   on any contract API error
     */
    public function initiateCheckout(CheckoutRequest $request): CheckoutResult
    {
        return $this->runCheckout($request);
    }

    /**
     * The whole checkout in one call, the buyer's OTP included. Call it again
     * until it is Ready:
     *
     *     $outcome = $orchestrator->checkout($request, $progress);
     *     if ($outcome->needsOtp()) {           // Waffy texted the buyer a code
     *         save($outcome->progress->toArray());
     *         return ask the buyer for the code ($outcome->phoneHint);
     *     }
     *     redirect to $outcome->result->paymentUrlWithBuyer();
     *
     *     // next request, with the code:
     *     $outcome = $orchestrator->checkout($request, CheckoutProgress::fromArray($saved), otp: $code);
     *
     * Order: contract → milestone → parties → payment URL, then the buyer
     * (link, and the OTP only when Waffy says consent is required), then the
     * ticket. Steps already in $progress are skipped. The ticket is fetched
     * fresh on every Ready, as it lives about five minutes.
     *
     * Failures: each request retries what is safe to retry, and a 401/403
     * repeats only that call with a fresh token. A step that still fails
     * throws with $e->checkoutProgress set; pass it back to resume. Only a
     * failed Create contract creates a contract again. A wrong code throws
     * AuthException with the progress kept, so the buyer can type it again.
     *
     * $progress is updated in place as steps succeed.
     *
     * @param string|null $otp       The code the buyer typed, on the call after OtpRequired.
     * @param bool        $resendOtp Send a new code (e.g. the buyer pressed "resend").
     *
     * @throws AuthException On credentials, sign-up, OTP and ticket failures.
     * @throws ApiException  On contract API failures.
     */
    public function checkout(
        CheckoutRequest $request,
        ?CheckoutProgress $progress = null,
        ?string $otp = null,
        bool $resendOtp = false,
    ): CheckoutOutcome {
        $progress ??= new CheckoutProgress();

        try {
            // ── The contract (each step skipped when already done) ──────────
            $contract = $this->prepareContract($request, $progress);
            if ($progress->paymentUrl === null) {
                $progress->paymentUrl = $this->startPayment($request, $contract);
            }

            // ── The buyer ────────────────────────────────────────────────────
            if (!$progress->consentDone) {
                $waiting = $this->settleBuyer($request, $progress, $otp, $resendOtp);
                if ($waiting !== null) {
                    return $waiting;
                }
            }

            // ── Ready ────────────────────────────────────────────────────────
            if (!$this->isKeycloak) {
                return new CheckoutOutcome(
                    CheckoutStatus::Ready,
                    $progress,
                    new CheckoutResult(
                        paymentUrl: $progress->paymentUrl,
                        customerToken: (string) $progress->customerToken,
                        contractId: $contract->contractId,
                        milestoneId: $contract->milestoneId,
                    ),
                );
            }

            $ticket = $this->paymentTicket($request, $contract, $progress->paymentUrl);

            return new CheckoutOutcome(
                CheckoutStatus::Ready,
                $progress,
                CheckoutResult::withTicket($contract, $progress->paymentUrl, $ticket, $progress->consent),
            );
        } catch (WaffyException $e) {
            $e->checkoutProgress ??= $progress;
            throw $e;
        }
    }

    /**
     * Contract → milestone → parties: everything before start-payment and the
     * ticket. Independent of the buyer's registration and consent.
     *
     * Persist the result against the order; startPayment(), paymentTicket()
     * and discardContract() take it back.
     *
     * Pass a CheckoutProgress to make it resumable: it is filled in after each
     * of the three steps, and steps already in it are skipped. If Add parties
     * fails, the next call with the same progress only adds the parties; the
     * contract and milestone are reused. A 401/403 repeats only the failed
     * step with a fresh token. Without a progress, it behaves as before.
     *
     * @throws AuthException
     * @throws ApiException  With $e->checkoutProgress set to what succeeded.
     */
    public function prepareContract(CheckoutRequest $request, ?CheckoutProgress $progress = null): PreparedContract
    {
        $progress ??= new CheckoutProgress();
        if ($progress->contract !== null && $progress->partiesAdded) {
            return $progress->contract;
        }

        try {
            $merchantToken = $this->merchantToken($request, true);

            return $this->runPrepareContract($merchantToken, $request, $progress);
        } catch (WaffyException $e) {
            $e->checkoutProgress ??= $progress;
            throw $e;
        }
    }

    /**
     * Step 7 — the payment page URL. Needs only the prepared contract.
     *
     * @throws AuthException
     * @throws ApiException
     */
    public function startPayment(CheckoutRequest $request, PreparedContract $contract): string
    {
        return TokenCache::retryOnUnauthorized(function (bool $useCache) use ($request, $contract): string {
            $merchantToken = $this->merchantToken($request, $useCache);

            return $this->runStartPayment($merchantToken, $request, $contract);
        });
    }

    /**
     * Step 8 (Waffy ID) — the buyer's single-use payment ticket for this contract.
     *
     * Call it only once the buyer's consent is resolved (verified, or not
     * required): the ticket is what lets them through to the payment page. It
     * lives about five minutes, so fetch it right before the redirect.
     *
     * @param string|null $paymentUrl Only needed when the milestone response
     *                                carried no shortId; it is then read from here.
     *
     * @throws AuthException On a legacy organization, or when Waffy refuses the
     *                       ticket (e.g. `consent_rejected`, `customer_not_party`).
     * @throws ApiException  When there is no shortId to scope the ticket to.
     */
    public function paymentTicket(CheckoutRequest $request, PreparedContract $contract, ?string $paymentUrl = null): string
    {
        if (!$this->isKeycloak) {
            throw new AuthException('paymentTicket() is a Waffy ID (keycloak) method: legacy organizations use the customer token.');
        }

        $shortId = $contract->shortId ?? ($paymentUrl !== null ? ContractsApi::shortIdFrom($paymentUrl) : null);
        if ($shortId === null) {
            throw new ApiException(
                'Waffy create-milestone response carried no shortId; pass the start-payment URL to scope the ticket.',
                statusCode: 0,
            );
        }

        return $this->progress->tracked(
            CheckoutStep::CustomerToken,
            fn (): string => $this->auth->fetchPaymentTicket(
                $request->clientId,
                $request->clientSecret,
                $request->customer->phoneNumber,
                $shortId,
            ),
        );
    }

    /**
     * Remove the unpaid contract of an order that died before payment.
     * Best-effort: callers log a failure and retry later, never block on it.
     *
     * @throws NotImplementedException Until Waffy ships the endpoint (see ContractsApi::deleteContract()).
     * @throws AuthException
     * @throws ApiException
     */
    public function discardContract(
        string $clientId,
        string $clientSecret,
        string $clientAdminUsername,
        string $clientAdminPassword,
        string $contractId,
    ): void {
        TokenCache::retryOnUnauthorized(function (bool $useCache) use ($clientId, $clientSecret, $clientAdminUsername, $clientAdminPassword, $contractId): void {
            $merchantToken = $this->tokens->ensureMerchantToken($clientId, $clientSecret, $clientAdminUsername, $clientAdminPassword, $useCache);
            $this->contracts->deleteContract($merchantToken, $contractId);
        });
    }

    /**
     * @throws AuthException
     * @throws ApiException
     */
    private function runCheckout(CheckoutRequest $request): CheckoutResult
    {
        // ── Step 1: app token + merchant token (served from cache when still valid) ─
        $appToken = $this->tokens->ensureAppToken(
            $request->clientId,
            $request->clientSecret,
            true,
        );

        $merchantToken = $this->merchantToken($request, true);

        // ── Steps 2–3: the buyer ────────────────────────────────────────────
        // Legacy mints the buyer's token here and carries it to the payment page.
        // Served from cache when the buyer already has a live token — typically
        // minted when they logged into the storefront, so checkout does no auth
        // work at all. Only a cache miss pays for the two round trips.
        //
        // Keycloak only registers (and optionally asks consent of) the buyer at
        // this point: its payment ticket is scoped to a contract that does not
        // exist yet, so that half happens after the contract instead.
        $customerToken = '';
        $consent       = null;

        if ($this->isKeycloak) {
            $registration = $this->progress->tracked(
                CheckoutStep::CustomerSignUp,
                function () use (&$appToken, $request) {
                    return $this->withAppToken(
                        $request,
                        $appToken,
                        fn (string $token) => $this->partner->registerCustomer($token, $request->customer, $request->consentMethod),
                    );
                },
            );
            if ($registration->consentRequired()) {
                throw new AuthException(
                    'The buyer must consent to this organization first (OTP). initiateCheckout() cannot collect it: '
                    . 'use partner->sendOtp()/verifyOtp(), then prepareContract(), startPayment() and paymentTicket().',
                );
            }
            $consent = $registration->consent;
        } else {
            $customerToken = $this->legacyCustomerToken($request, $appToken);
        }

        // ── Steps 4–7: the contract itself ──────────────────────────────────
        // Never cacheable: every order is a new contract, so these always run.
        $contract   = $this->runPrepareContract($merchantToken, $request, new CheckoutProgress());
        $paymentUrl = $this->withMerchantToken(
            $request,
            $merchantToken,
            fn (string $token): string => $this->runStartPayment($token, $request, $contract),
        );

        if (!$this->isKeycloak) {
            return new CheckoutResult(
                paymentUrl: $paymentUrl,
                customerToken: $customerToken,
                contractId: $contract->contractId,
                milestoneId: $contract->milestoneId,
            );
        }

        // ── Step 8 (Keycloak only): the buyer's single-use payment ticket ───
        return CheckoutResult::withTicket(
            $contract,
            $paymentUrl,
            $this->paymentTicket($request, $contract, $paymentUrl),
            $consent,
        );
    }

    /**
     * Steps 4–6 on a merchant token the caller already holds, skipping what
     * $progress already has and recording each step there as it succeeds.
     * A 401/403 refreshes the token (for the remaining steps too) and repeats
     * only the step that failed.
     */
    private function runPrepareContract(string $merchantToken, CheckoutRequest $request, CheckoutProgress $progress): PreparedContract
    {
        if ($progress->contractId === null) {
            $progress->contractId = $this->progress->tracked(
                CheckoutStep::CreateContract,
                function () use (&$merchantToken, $request): string {
                    return $this->withMerchantToken(
                        $request,
                        $merchantToken,
                        fn (string $token): string => $this->contracts->createContract($token, $request->product),
                    );
                },
            );
        }

        if ($progress->contract === null) {
            $contractId         = $progress->contractId;
            $progress->contract = $this->progress->tracked(
                CheckoutStep::CreateMilestone,
                function () use (&$merchantToken, $request, $contractId): PreparedContract {
                    return $this->withMerchantToken(
                        $request,
                        $merchantToken,
                        fn (string $token): PreparedContract => $this->contracts->createMilestone($token, $contractId, $request->product, $request->milestone),
                    );
                },
            );
        }

        $contract = $progress->contract;
        if (!$progress->partiesAdded) {
            $this->progress->tracked(
                CheckoutStep::AddParties,
                // addParties() returns nothing; the closure yields a value so the
                // generic tracked() helper has something to hand back.
                function () use (&$merchantToken, $contract, $request): bool {
                    $this->withMerchantToken(
                        $request,
                        $merchantToken,
                        function (string $token) use ($contract, $request): bool {
                            $this->contracts->addParties($token, $contract->contractId, $contract->milestoneId, $request->parties);

                            return true;
                        },
                    );

                    return true;
                },
            );
            $progress->partiesAdded = true;
        }

        return $contract;
    }

    /**
     * The buyer half of checkout(): the legacy customer token, or on Waffy ID
     * the link and, when consent is required, the OTP. Returns an OtpRequired
     * outcome when it has to wait for the code, null when consent is settled.
     */
    private function settleBuyer(
        CheckoutRequest $request,
        CheckoutProgress $progress,
        ?string $otp,
        bool $resendOtp,
    ): ?CheckoutOutcome {
        if (!$this->isKeycloak) {
            $appToken                = $this->tokens->ensureAppToken($request->clientId, $request->clientSecret, true);
            $progress->customerToken = $this->legacyCustomerToken($request, $appToken);
            $progress->consentDone   = true;

            return null;
        }

        if (!$progress->customerLinked) {
            // No consentMethod here: it would make Waffy text the buyer itself,
            // on top of the OTP sent below.
            $registration              = $this->partner->prepareCustomer($request->clientId, $request->clientSecret, $request->customer);
            $progress->customerLinked  = true;
            $progress->consentRequired = $registration->consentRequired();
            $progress->consent         = $registration->consent;
        }

        if (!$progress->consentRequired) {
            $progress->consentDone = true;

            return null;
        }

        $phone = $request->customer->phoneNumber;

        if ($otp !== null && trim($otp) !== '' && !$resendOtp) {
            $this->partner->verifyOtp($request->clientId, $request->clientSecret, $phone, trim($otp), $request->customer);
            $progress->consentDone = true;

            return null;
        }

        if (!$progress->otpSent || $resendOtp) {
            $sent = $this->partner->sendOtp($request->clientId, $request->clientSecret, $phone);
            if (!$sent->sent) {
                throw new AuthException(
                    'Waffy could not send the verification code' . ($sent->reason !== null ? ': ' . $sent->reason : '.'),
                );
            }
            $progress->otpSent = true;
        }

        return new CheckoutOutcome(
            CheckoutStatus::OtpRequired,
            $progress,
            phoneHint: '•••• ' . substr($phone, -3),
        );
    }

    /**
     * Run $call with the merchant token; on a 401/403 fetch a fresh one (kept
     * in $merchantToken for later steps) and repeat $call once.
     *
     * @template T
     * @param callable(string): T $call
     * @return T
     */
    private function withMerchantToken(CheckoutRequest $request, string &$merchantToken, callable $call): mixed
    {
        try {
            return $call($merchantToken);
        } catch (ApiException|AuthException $e) {
            if (!TokenCache::isUnauthorized($e)) {
                throw $e;
            }
            $merchantToken = $this->merchantToken($request, false);

            return $call($merchantToken);
        }
    }

    /**
     * Same as withMerchantToken() for the app (Waffy ID: organization) token.
     *
     * @template T
     * @param callable(string): T $call
     * @return T
     */
    private function withAppToken(CheckoutRequest $request, string &$appToken, callable $call): mixed
    {
        try {
            return $call($appToken);
        } catch (ApiException|AuthException $e) {
            if (!TokenCache::isUnauthorized($e)) {
                throw $e;
            }
            $appToken = $this->tokens->ensureAppToken($request->clientId, $request->clientSecret, false);

            return $call($appToken);
        }
    }

    /** The legacy buyer token, re-minted with a fresh app token on a 401/403. */
    private function legacyCustomerToken(CheckoutRequest $request, string $appToken): string
    {
        try {
            return $this->tokens->ensureCustomerToken(
                $request->clientId,
                $request->clientSecret,
                $request->customer,
                appToken: $appToken,
                useCache: true,
            );
        } catch (ApiException|AuthException $e) {
            if (!TokenCache::isUnauthorized($e)) {
                throw $e;
            }

            return $this->tokens->ensureCustomerToken(
                $request->clientId,
                $request->clientSecret,
                $request->customer,
                appToken: $this->tokens->ensureAppToken($request->clientId, $request->clientSecret, false),
                useCache: false,
            );
        }
    }

    /** Step 7 on a merchant token the caller already holds. */
    private function runStartPayment(string $merchantToken, CheckoutRequest $request, PreparedContract $contract): string
    {
        return $this->progress->tracked(
            CheckoutStep::StartPayment,
            fn (): string => $this->contracts->startPayment(
                $merchantToken,
                $contract->milestoneId,
                $request->clientId,
                $request->redirectUrl,
                $request->paymentType,
            ),
        );
    }

    private function merchantToken(CheckoutRequest $request, bool $useCache): string
    {
        return $this->tokens->ensureMerchantToken(
            $request->clientId,
            $request->clientSecret,
            $request->clientAdminEmail,
            $request->clientAdminPassword,
            $useCache,
        );
    }
}
