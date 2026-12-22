<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Forms\FormValidation;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;

/**
 * A form could not be built. The reason is the failure code of the run, and the message is its sentence:
 * safe to show. Thrown inside the snapshot transaction, so nothing the snapshot wrote is kept.
 */
class BuildRefused extends RuntimeException
{
    /** Validation found a blocking problem; `validation()` holds every problem. */
    public const string FORM_INVALID = 'form_invalid';

    /** A file was replaced between the snapshot and the moment it was stored with the build. */
    public const string BUILD_INPUTS_CHANGED = 'build_inputs_changed';

    /** @param  array<string, scalar|null>  $params  For the sentence. */
    public function __construct(
        private readonly string $reason,
        public readonly array $params = [],
        private readonly ?FormValidation $validation = null,
    ) {
        parent::__construct(OperationFailure::messageFor($reason, $params));
    }

    public static function invalid(FormValidation $validation): self
    {
        return new self(self::FORM_INVALID, ['count' => count($validation->blocking())], $validation);
    }

    public static function inputsChanged(string $attachmentName): self
    {
        return new self(self::BUILD_INPUTS_CHANGED, ['name' => $attachmentName]);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /** Everything validation found, for `form_invalid`. */
    public function validation(): ?FormValidation
    {
        return $this->validation;
    }
}
