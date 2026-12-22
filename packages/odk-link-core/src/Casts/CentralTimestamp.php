<?php

namespace Stats4sd\OdkLink\Core\Casts;

use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A time ODK Central sent, kept to the millisecond in a `DATETIME(3)` column.
 *
 * Central sends UTC. Eloquent's own datetime cast formats a value in whatever zone it carries and reads it
 * back in the application zone, so a UTC value saved by a host with another `app.timezone` shifts on read.
 * This cast converts to the application zone before writing, so the instant survives the round trip. A string
 * without an offset is read as UTC.
 *
 * @implements CastsAttributes<Carbon, DateTimeInterface|string>
 */
class CentralTimestamp implements CastsAttributes
{
    private const string FORMAT = 'Y-m-d H:i:s.v';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value, $this->applicationTimezone());
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value, 'UTC')
            ->setTimezone($this->applicationTimezone())
            ->format(self::FORMAT);
    }

    private function applicationTimezone(): string
    {
        return config('app.timezone') ?: 'UTC';
    }
}
