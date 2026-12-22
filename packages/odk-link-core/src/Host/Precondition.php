<?php

namespace Stats4sd\OdkLink\Core\Host;

/** One thing the host has to put right, named by a stable code. */
final readonly class Precondition
{
    public function __construct(
        public string $code,
        public string $message,
        public PreconditionLevel $level = PreconditionLevel::Error,
    ) {}

    public static function error(string $code, string $message): self
    {
        return new self($code, $message, PreconditionLevel::Error);
    }

    public static function warning(string $code, string $message): self
    {
        return new self($code, $message, PreconditionLevel::Warning);
    }

    public function isError(): bool
    {
        return $this->level === PreconditionLevel::Error;
    }
}
