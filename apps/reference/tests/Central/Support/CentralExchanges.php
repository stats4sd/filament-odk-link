<?php

namespace Tests\Central\Support;

use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Every request a test sent to ODK Central and what came back, as `METHOD /route`, with each token in an
 * address replaced. A test counts requests with it ("one new sign-in", "no second project").
 *
 * Given a directory (`ODK_E2E_RECORD_DIR` in the suite) it also writes each answer there, for the fixtures of the core
 * package (`packages/odk-link-core/tests/fixtures/central`). What it writes is already cleaned: no request
 * body or header, and in an answer no token, session, e-mail address, password, account name or host name
 * of the server. Point it at a directory outside the repository and replace what is left that identifies
 * the installation (ids, names) by hand before a file becomes a fixture.
 */
class CentralExchanges
{
    private const array SecretKeys = ['token', 'csrf', 'draftToken', 'enketoId', 'enketoOnceId', 'email'];

    /** @var list<string> */
    private array $lines = [];

    private int $written = 0;

    private bool $versionNoted = false;

    public function __construct(private CentralSandbox $central, private ?string $recordTo = null) {}

    public static function listen(CentralSandbox $central, ?string $recordTo = null): self
    {
        $exchanges = new self($central, $recordTo);

        Event::listen(ResponseReceived::class, function (ResponseReceived $event) use ($exchanges): void {
            $exchanges->note($event);
        });

        return $exchanges;
    }

    /**
     * @param  string  $pattern  `METHOD /route` with `*` wildcards, for example `GET /projects/*`
     * @return list<string>
     */
    public function matching(string $pattern = '*'): array
    {
        return array_values(array_filter($this->lines, fn (string $line): bool => Str::is($pattern, $line)));
    }

    /** @return list<string> The requests the closure sent. */
    public function during(callable $work): array
    {
        $before = count($this->lines);

        $work();

        return array_slice($this->lines, $before);
    }

    private function note(ResponseReceived $event): void
    {
        $url = $event->request->url();

        if (parse_url($url, PHP_URL_HOST) !== $this->central->host()) {
            return;
        }

        if (! str_contains((string) parse_url($url, PHP_URL_PATH), '/v1/')) {
            return;
        }

        $route = $this->route((string) parse_url($url, PHP_URL_PATH));
        $line = strtoupper($event->request->method())." {$route}";
        $this->lines[] = $line;

        $directory = $this->recordTo;

        if ($directory === null || $directory === '' || ! is_dir($directory)) {
            return;
        }

        if (! $this->versionNoted) {
            // Set first: reading the version is itself a request that arrives here.
            $this->versionNoted = true;
            file_put_contents(rtrim($directory, '/').'/version.txt', $this->central->version());
        }

        $query = preg_replace('/(st|token)=[^&]*/', '$1=<token>', (string) parse_url($url, PHP_URL_QUERY));
        $decoded = json_decode($event->response->body(), true);

        file_put_contents(
            sprintf('%s/%s-%04d-%s.json', rtrim($directory, '/'), getmypid(), ++$this->written, Str::slug(Str::limit($line, 80, ''))),
            json_encode([
                'test' => test()->name(),
                'request' => $line.($query === '' ? '' : "?{$query}"),
                'status' => $event->response->status(),
                'contentType' => $event->response->header('Content-Type'),
                'body' => is_array($decoded) ? $this->cleaned($decoded) : $this->cleanedText(Str::limit($event->response->body(), 4000)),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    /** The path after `/v1`, with the token of an app user's address, of a draft's and of a session replaced. */
    private function route(string $path): string
    {
        $route = Str::after(rawurldecode($path), '/v1');

        return (string) preg_replace(['#^/key/[^/]+#', '#^/test/[^/]+#', '#^/sessions/[^/]+#'], ['/key/<token>', '/test/<token>', '/sessions/<token>'], $route);
    }

    private function cleaned(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $cleaned = [];

            foreach ($value as $name => $item) {
                $cleaned[$name] = $this->cleaned($item, is_string($name) ? $name : null);
            }

            return $cleaned;
        }

        if (! is_string($value)) {
            return $value;
        }

        return in_array($key, self::SecretKeys, true) ? "<{$key}>" : $this->cleanedText($value);
    }

    private function cleanedText(string $text): string
    {
        // An address inside an answer (the download links of a form list) carries the app user's or the draft's token, encoded.
        $text = (string) preg_replace(['#/key/[^/\\s"<]+#', '#/test/[^/\\s"<]+#', '#/sessions/[^/\\s"<]+#', '/\\b(st|token)=[^&\\s"<]+/'], ['/key/<token>', '/test/<token>', '/sessions/<token>', '$1=<token>'], $text);
        $text = str_replace($this->central->secrets(), '<secret>', $text);
        $text = str_replace($this->central->host(), 'central.example', $text);
        $text = (string) preg_replace('/[A-Za-z0-9!$]{64}/', str_repeat('0', 64), $text);

        return (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', 'someone@example.org', $text);
    }
}
