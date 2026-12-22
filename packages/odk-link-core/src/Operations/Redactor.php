<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Removes secrets and server details from text before it is stored on an operation or written to a log.
 *
 * Applied to an error's `detail`, to the message ODK Central returned and to every log context the package
 * writes. It is a safety net, not a licence to show the result to anyone: `detail` is still shown only to a
 * user who passes the gate for the operation.
 */
class Redactor
{
    public const int Limit = 2000;

    private const string Redacted = '[redacted]';

    /** @param  list<string>  $secrets  Further secrets in scope, such as the app-user tokens a job is working with. */
    public function __construct(private array $secrets = []) {}

    /** A redactor that also replaces the given secrets (app-user tokens, a session token). */
    public function withSecrets(string ...$secrets): self
    {
        return new self([...$this->secrets, ...array_values($secrets)]);
    }

    public function redact(string $text): string
    {
        $text = $this->replace($text, [
            (string) config('odk-link.odk.password'),
            (string) config('odk-link.odk.username'),
            ...$this->secrets,
        ], self::Redacted, minimumLength: 1);

        // Laravel appends the SQL, with its bindings inlined, to a query exception's message.
        $text = (string) preg_replace('/\(Connection: [^,()]+, SQL: .*\)/s', '(SQL removed)', $text);
        $text = (string) preg_replace('/\bBearer\s+[^\s"\',;]+/i', 'Bearer ' . self::Redacted, $text);
        $text = (string) preg_replace('#/key/[^/\s?"\']+#', '/key/' . self::Redacted, $text);
        // A draft token, in the address a device tests a draft at: /v1/test/<token>/…
        $text = (string) preg_replace('#/v1/test/[^/\s?"\']+#', '/v1/test/' . self::Redacted, $text);
        $text = (string) preg_replace('/([?&]st=)[^&\s"\']+/', '$1' . self::Redacted, $text);

        $text = $this->replace($text, [base_path()], '[app]', minimumLength: 2);
        $text = $this->replace($text, $this->databaseDetails(), '[database]', minimumLength: 3);

        return mb_substr($text, 0, self::Limit);
    }

    /** The redacted message of an exception. A query exception is reduced to its SQLSTATE and driver code. */
    public function exception(Throwable $exception): string
    {
        if ($exception instanceof QueryException) {
            $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
            $driverCode = $exception->errorInfo[1] ?? 'unknown';

            return "SQLSTATE[{$sqlState}] driver code {$driverCode}";
        }

        return $this->redact($exception->getMessage());
    }

    /**
     * Longest first, so a value that contains another is replaced whole.
     *
     * @param  list<string>  $values
     */
    private function replace(string $text, array $values, string $replacement, int $minimumLength): string
    {
        $values = array_values(array_unique(array_filter($values, fn (string $value): bool => mb_strlen($value) >= $minimumLength)));

        usort($values, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return str_replace($values, $replacement, $text);
    }

    /**
     * Host, name, user and password of the default connection, which is the one the package tables live on.
     *
     * @return list<string>
     */
    private function databaseDetails(): array
    {
        $connection = (array) config('database.connections.' . config('database.default'), []);
        $details = [];

        foreach (['host', 'database', 'username', 'password'] as $key) {
            if (is_string($connection[$key] ?? null)) {
                $details[] = $connection[$key];
            }
        }

        return $details;
    }
}
