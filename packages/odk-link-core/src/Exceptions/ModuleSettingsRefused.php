<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** A module's settings may not be changed as asked. The message is safe to show and names no owner. */
class ModuleSettingsRefused extends RuntimeException
{
    public const string OWNER_MODULE = 'owner_module';

    public const string REPLACEMENTS_EXIST = 'replacements_exist';

    /** @param  list<int>  $ownerIds  The owners whose replacements are in the way. For the caller, never shown. */
    public function __construct(private readonly string $reason, public readonly array $ownerIds = [])
    {
        parent::__construct(trans_choice("odk-link::import.refusals.{$reason}", count($ownerIds), ['count' => count($ownerIds)]));
    }

    /** @param  list<int>  $ownerIds */
    public static function because(string $reason, array $ownerIds = []): self
    {
        return new self($reason, $ownerIds);
    }

    /** `owner_module` or `replacements_exist`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
