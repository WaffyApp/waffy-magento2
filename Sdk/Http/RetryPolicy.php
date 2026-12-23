<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Http;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * When a failed request is sent again, and how long to wait first.
 *
 * Every Waffy call goes through it (see WaffyHttp), so the one-call checkout,
 * the step-by-step calls and the plugins all retry the same way. It decides
 * from the error and from whether the call is safe to repeat:
 *
 *   never reached Waffy (no connection, DNS)  → retry, any call
 *   503, 429 (rejected before processing)     → retry, any call; honours Retry-After
 *   timeout, 500, 502, 504 (outcome unknown)  → retry only a repeatable call
 *   400 "… status ADDING_PARTY …"             → retry only a repeatable call (see below)
 *   anything else (4xx, bad credentials)      → no retry
 *
 * "Repeatable" means sending it twice does no harm: tokens, link customer,
 * verify OTP, add parties, payment URL, ticket. Create contract, create
 * milestone and send OTP are not, so an unknown outcome is never repeated
 * for them.
 *
 * ADDING_PARTY: Add parties answers 200 while Waffy is still moving the
 * contract to a payable state in the background (measured on dev: ~175 ms).
 * A payment URL or payment ticket asked for in that window is refused with
 * a 400 naming that status ("un-payable status ADDING_PARTY", or the ticket's
 * payment_not_allowed "(status ADDING_PARTY …"), and the same request a moment
 * later succeeds.
 *
 * 401/403 is not handled here: it means the token expired, which the token
 * cache answers by fetching a fresh one (TokenCache::retryOnUnauthorized()).
 */
class RetryPolicy
{
    /** cURL errors where the request never left this machine. */
    private const NOT_SENT_CURL_ERRORS = [
        6,  // CURLE_COULDNT_RESOLVE_HOST
        7,  // CURLE_COULDNT_CONNECT
        35, // CURLE_SSL_CONNECT_ERROR
    ];

    private const CURLE_OPERATION_TIMEDOUT = 28;

    /** @var callable(float): void */
    private $sleep;

    /**
     * @param int                        $maxRetries      Extra attempts after the first one.
     * @param list<float>                $backoffSeconds  Wait before retry 1, 2, …; the last value repeats.
     * @param float                      $maxRetryAfter   Longest Retry-After honoured, in seconds.
     * @param (callable(float): void)|null $sleep         How to wait; replaceable in tests.
     */
    public function __construct(
        public readonly int $maxRetries = 2,
        public readonly array $backoffSeconds = [0.3, 1.0],
        public readonly float $maxRetryAfter = 5.0,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /** A policy that never retries: every call fails on its first error. */
    public static function none(): self
    {
        return new self(maxRetries: 0);
    }

    /**
     * Seconds to wait before sending again, or null to give up.
     *
     * @param int  $retry      1 for the first retry, 2 for the second, …
     * @param bool $repeatable Whether sending the same request twice is harmless.
     */
    public function delayBefore(int $retry, GuzzleException $error, bool $repeatable): ?float
    {
        if ($retry > $this->maxRetries) {
            return null;
        }

        $backoff = $this->backoffSeconds[min($retry, count($this->backoffSeconds)) - 1] ?? 1.0;

        if ($error instanceof BadResponseException) {
            $status = $error->getResponse()->getStatusCode();

            if ($status === 503 || $status === 429) {
                return $this->retryAfter($error) ?? $backoff;
            }
            if ($repeatable && in_array($status, [500, 502, 504], true)) {
                return $backoff;
            }
            if ($repeatable && $status === 400 && self::contractStillSettling($error)) {
                return $backoff;
            }

            return null;
        }

        if ($error instanceof ConnectException && self::neverSent($error)) {
            return $backoff;
        }

        // Timeouts and other transport errors: Waffy may have handled it.
        if ($repeatable && ($error instanceof ConnectException || $error instanceof RequestException)) {
            return $backoff;
        }

        return null;
    }

    public function wait(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    /** True when the request certainly did not reach Waffy. */
    public static function neverSent(ConnectException $error): bool
    {
        $context = $error->getHandlerContext();
        $errno   = (int) ($context['errno'] ?? 0);

        if (in_array($errno, self::NOT_SENT_CURL_ERRORS, true)) {
            return true;
        }

        // A timeout before the connection was made (connect timeout).
        return $errno === self::CURLE_OPERATION_TIMEDOUT
            && isset($context['connect_time'])
            && (float) $context['connect_time'] === 0.0;
    }

    /** Waffy refused because the contract is still being set up (Add parties not yet applied). */
    public static function contractStillSettling(BadResponseException $error): bool
    {
        return preg_match('/status ADDING_PARTY/i', (string) $error->getResponse()->getBody()) === 1;
    }

    private function retryAfter(BadResponseException $error): ?float
    {
        $header = $error->getResponse()->getHeaderLine('Retry-After');
        if ($header === '' || !is_numeric($header)) {
            return null;
        }

        return min(max((float) $header, 0.0), $this->maxRetryAfter);
    }
}
