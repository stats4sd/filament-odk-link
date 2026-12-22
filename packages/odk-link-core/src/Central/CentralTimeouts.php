<?php

namespace Stats4sd\OdkLink\Core\Central;

/**
 * The limits of every request to ODK Central, from `odk-link.odk.http`. Each key is read with its default,
 * because a host's published `odk` block replaces the package's.
 */
final readonly class CentralTimeouts
{
    public const int ConnectTimeout = 5;

    public const int Timeout = 30;

    public const int UploadTimeout = 120;

    public const int GetAttempts = 3;

    public function __construct(
        public int $connect,
        public int $request,
        public int $upload,
        public int $getAttempts,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            self::positive(config('odk-link.odk.http.connect_timeout', self::ConnectTimeout), self::ConnectTimeout),
            self::positive(config('odk-link.odk.http.timeout', self::Timeout), self::Timeout),
            self::positive(config('odk-link.odk.http.upload_timeout', self::UploadTimeout), self::UploadTimeout),
            self::positive(config('odk-link.odk.http.get_attempts', self::GetAttempts), self::GetAttempts),
        );
    }

    /** A value HostConfiguration would refuse never reaches a request: the default stands in for it. */
    private static function positive(mixed $value, int $default): int
    {
        return is_int($value) && $value > 0 ? $value : $default;
    }
}
