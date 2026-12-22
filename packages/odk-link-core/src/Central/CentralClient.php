<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Operations\Redactor;

/**
 * The one path of every request to ODK Central. Nothing else in the package sends one, except the sign-in of
 * `CentralSessions`.
 *
 * Every request has a connect and a total timeout. A `GET` is repeated a few times when ODK Central does not
 * answer; a write is sent once, and when its answer is lost the exception says the outcome is unknown and the
 * caller reconciles by reading. A 401 proves ODK Central did nothing, so any request is sent once more after
 * signing in again. Every failure is a `CentralRequestFailed` that carries no secret.
 *
 * A path is given without a query string, each segment already encoded by the endpoint that built it.
 */
class CentralClient
{
    public function __construct(
        private CentralConnection $connection,
        private CentralSessions $sessions,
        private Redactor $redactor,
    ) {}

    /**
     * @param  array<string, scalar>  $query
     * @return array<mixed>
     *
     * @throws CentralRequestFailed
     */
    public function get(string $path, array $query = []): array
    {
        return $this->decoded('GET', $path, ...$this->request('GET', $path, ['query' => $query]));
    }

    /**
     * @param  array<mixed>  $json
     * @param  array<string, scalar>  $query
     * @return array<mixed>
     *
     * @throws CentralRequestFailed
     */
    public function post(string $path, array $json = [], array $query = []): array
    {
        return $this->decoded('POST', $path, ...$this->request('POST', $path, ['query' => $query, ...($json === [] ? [] : ['json' => $json])]));
    }

    /**
     * @param  array<mixed>  $json
     * @return array<mixed>
     *
     * @throws CentralRequestFailed
     */
    public function patch(string $path, array $json): array
    {
        return $this->decoded('PATCH', $path, ...$this->request('PATCH', $path, ['json' => $json]));
    }

    /** @throws CentralRequestFailed */
    public function delete(string $path): void
    {
        $this->request('DELETE', $path, []);
    }

    /**
     * Sends the bytes of a local file as the body.
     *
     * @param  array<string, scalar>  $query
     * @param  array<string, string>  $headers
     * @return array<mixed>
     *
     * @throws CentralRequestFailed
     */
    public function upload(string $path, string $filePath, string $contentType, array $query = [], array $headers = []): array
    {
        $bytes = file_get_contents($filePath);

        if ($bytes === false) {
            throw new RuntimeException('The file to send to ODK Central cannot be read.');
        }

        $timeouts = CentralTimeouts::fromConfig();

        return $this->decoded('POST', $path, ...$this->request(
            'POST',
            $path,
            ['query' => $query, 'body' => $bytes],
            fn (PendingRequest $request) => $request->withHeaders($headers)->withBody($bytes, $contentType)->timeout($timeouts->upload),
        ));
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  (callable(PendingRequest): PendingRequest)|null  $prepare
     * @return array{0: Response, 1: int, 2: string} The successful answer, the attempts made and the token used.
     */
    private function request(string $method, string $path, array $options, ?callable $prepare = null): array
    {
        $timeouts = CentralTimeouts::fromConfig();
        $options = array_filter($options, fn (mixed $option): bool => $option !== []);
        $token = $this->sessions->token($this->connection);

        $send = function () use ($method, $path, $options, $prepare, $timeouts, &$token): Response {
            $request = Http::acceptJson()
                ->withToken($token)
                ->connectTimeout($timeouts->connect)
                ->timeout($timeouts->request);

            return ($prepare === null ? $request : $prepare($request))->send($method, $this->connection->baseUrl() . $path, $options);
        };

        [$response, $transport, $attempts] = CentralExchange::send($send, $method === 'GET', $timeouts->getAttempts);

        if ($response?->status() === 401) {
            // ODK Central answers 401 for a dropped session, and has then done nothing: sign in and ask once more.
            $token = $this->sessions->renew($this->connection, $token);
            [$response, $transport, $more] = CentralExchange::send($send, $method === 'GET', $timeouts->getAttempts);
            $attempts += $more;
        }

        if ($response === null || ! $response->successful()) {
            throw CentralExchange::failed($this->redactorFor($token), $method, $path, $response, $transport, $attempts);
        }

        return [$response, $attempts, $token];
    }

    /** @return array<mixed> */
    private function decoded(string $method, string $path, Response $response, int $attempts, string $token): array
    {
        $body = json_decode($response->body(), true);

        if (! is_array($body)) {
            throw CentralExchange::unreadable($this->redactorFor($token), $method, $path, $response, $attempts);
        }

        return $body;
    }

    private function redactorFor(string $token): Redactor
    {
        return $this->redactor->withSecrets($token, $this->connection->password, $this->connection->username);
    }
}
