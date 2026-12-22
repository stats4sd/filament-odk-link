<?php

namespace Stats4sd\OdkLink\Core\Central;

use Closure;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Throwable;

/**
 * What the client and the session share: the one rule for repeating a request, and how a call that failed
 * becomes the typed exception and one log line. It sends nothing itself: the caller hands it the request.
 */
final class CentralExchange
{
    /** Milliseconds to wait before the second and the third attempt. */
    private const array Backoff = [250, 1000];

    private const array RepeatableStatuses = [408, 502, 503, 504];

    private const int LongestRetryAfter = 5;

    /**
     * Sends once, or up to `$attempts` times when the request may be repeated: after a connection failure, a
     * timeout, 408, 502, 503 or 504, and after a 429 that asks for five seconds or less.
     *
     * @param  Closure(): Response  $send
     * @return array{0: ?Response, 1: ?Throwable, 2: int} The last answer, or what stopped it arriving, and the attempts made.
     */
    public static function send(Closure $send, bool $repeatable, int $attempts): array
    {
        $attempts = $repeatable ? max(1, $attempts) : 1;
        $attempt = 0;

        while (true) {
            $attempt++;
            $response = null;
            $failure = null;

            try {
                $response = $send();
            } catch (ConnectionException | TransferException $exception) {
                $failure = $exception;
            }

            $wait = self::waitBeforeRepeating($response);

            if ($attempt >= $attempts || $wait === null) {
                return [$response, $failure, $attempt];
            }

            Sleep::for(max($wait, self::Backoff[$attempt - 1] ?? 1000))->milliseconds();
        }
    }

    /**
     * The typed exception for a call that did not succeed, logged once.
     *
     * @param  Redactor  $redactor  Already knows the secrets in scope: the session token, the password.
     */
    public static function failed(Redactor $redactor, string $method, string $path, ?Response $response, ?Throwable $transport, int $attempts): CentralRequestFailed
    {
        $status = $response?->status();
        $problem = $response === null ? [] : self::problem($response);
        $failure = $status === null ? CentralFailure::Unreachable : CentralFailure::fromStatus($status);

        $failed = new CentralRequestFailed(
            failure: $failure,
            method: $method,
            path: $redactor->redact($path),
            status: $status,
            centralCode: $problem['code'] ?? null,
            centralMessage: isset($problem['message']) ? $redactor->redact($problem['message']) : null,
            outcomeUnknown: $method !== 'GET' && ($status === null || $status === 408 || $status >= 500),
            centralDetails: $problem['details'] ?? null,
        );

        self::log($redactor, $failed, $attempts, $transport);

        return $failed;
    }

    /** A 2xx whose body the platform cannot read. Whatever was asked for has happened. */
    public static function unreadable(Redactor $redactor, string $method, string $path, Response $response, int $attempts): CentralRequestFailed
    {
        $failed = new CentralRequestFailed(CentralFailure::UnexpectedResponse, $method, $redactor->redact($path), $response->status());

        self::log($redactor, $failed, $attempts, null);

        return $failed;
    }

    /** Milliseconds ODK Central asks for before the same request is sent again, or null when it may not be. */
    private static function waitBeforeRepeating(?Response $response): ?int
    {
        if ($response === null || in_array($response->status(), self::RepeatableStatuses, true)) {
            return 0;
        }

        if ($response->status() !== 429) {
            return null;
        }

        $retryAfter = $response->header('Retry-After');

        if (! ctype_digit($retryAfter) || (int) $retryAfter > self::LongestRetryAfter) {
            return null;
        }

        return (int) $retryAfter * 1000;
    }

    /**
     * ODK Central's JSON problem. The code is kept as Central wrote it: decoded as a number, `400.10` would
     * read as `400.1`. A body that is not JSON (the page of a proxy) gives nothing.
     *
     * @return array{code?: string, message?: string, details?: array<mixed>}
     */
    private static function problem(Response $response): array
    {
        $body = json_decode($response->body(), true);

        if (! is_array($body)) {
            return [];
        }

        $problem = [];

        if (preg_match('/"code"\s*:\s*"?(\d+(?:\.\d+)?)"?/', $response->body(), $found) === 1 && isset($body['code'])) {
            $problem['code'] = $found[1];
        }

        if (is_string($body['message'] ?? null)) {
            $problem['message'] = $body['message'];
        }

        if (is_array($body['details'] ?? null)) {
            $problem['details'] = $body['details'];
        }

        return $problem;
    }

    private static function log(Redactor $redactor, CentralRequestFailed $failed, int $attempts, ?Throwable $transport): void
    {
        Log::warning('ODK Central request failed', [
            'method' => $failed->method,
            'path' => $failed->path,
            'status' => $failed->status,
            'central_code' => $failed->centralCode,
            'failure' => $failed->failure->value,
            'attempts' => $attempts,
            'outcome_unknown' => $failed->outcomeUnknown,
            'reason' => $transport === null ? null : self::reason($redactor, $transport),
        ]);
    }

    /** What the transport said, without the address it appends: that carries the query string. */
    private static function reason(Redactor $redactor, Throwable $transport): string
    {
        $message = (string) preg_replace('/\s+for\s+https?:\/\/\S+$/i', '', $transport->getMessage());
        $message = (string) preg_replace('#https?://[^\s)]+#i', '[address]', $message);

        return $redactor->redact($message);
    }
}
