<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Lang;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\Operation;
use Throwable;

/** Why a run failed: a code with a translated, safe message, and the detail kept on the operation. */
final readonly class OperationFailure
{
    public const string TimedOut = 'timed_out';

    public const string DispatchFailed = 'dispatch_failed';

    public const string Unexpected = 'unexpected';

    public const string OwnerInactive = 'owner_inactive';

    public const string SubjectMissing = 'subject_missing';

    /**
     * @param  array<string, scalar|null>  $params  For the translated message.
     * @param  array{status?: int, code?: string, message?: string}|null  $central  The response of ODK Central, when it caused the failure.
     * @param  bool  $global  The cause is not specific to the subject (Central down, bad credentials).
     */
    public function __construct(
        public string $code,
        public array $params = [],
        public ?Throwable $exception = null,
        public ?array $central = null,
        public bool $global = false,
    ) {}

    /** The preconditions that mean ODK Central is not set up, by their code. */
    private const array CentralNotConfigured = ['central.url', 'central.credentials'];

    /**
     * The failure of a run whose worker threw or was killed. A worker stopped by the queue has timed out. A
     * failed request to ODK Central, a refused provisioning, a refused build and a failed deployment keep their own code, so an outage notifies
     * once whatever it interrupted.
     */
    public static function fromThrowable(Throwable $exception): self
    {
        if ($exception instanceof CentralRequestFailed) {
            return $exception->toOperationFailure();
        }

        if ($exception instanceof ProvisioningRefused) {
            return new self($exception->reason(), exception: $exception);
        }

        if ($exception instanceof BuildRefused) {
            return new self($exception->reason(), $exception->params, $exception);
        }

        if ($exception instanceof DeploymentFailed) {
            return $exception->toOperationFailure();
        }

        if ($exception instanceof MissingPrecondition && in_array($exception->preconditionCode(), self::CentralNotConfigured, true)) {
            return new self(CentralFailure::NotConfigured->value, exception: $exception, global: true);
        }

        $code = $exception instanceof TimeoutExceededException || $exception instanceof MaxAttemptsExceededException
            ? self::TimedOut
            : self::Unexpected;

        return new self($code, exception: $exception);
    }

    /** Groups failures for notification: one cause notifies once until it is resolved or the repeat window passes. */
    public function causeKey(Operation $operation): string
    {
        $key = $this->global
            ? "global:{$this->code}"
            : "{$operation->subject_type}:{$operation->subject_id}:{$operation->type->value}:{$this->code}";

        return mb_substr($key, 0, 191);
    }

    /** The short sentence a user sees. Never an exception message. */
    public function message(): string
    {
        return self::messageFor($this->code, $this->params);
    }

    /** @param  array<string, scalar|null>  $params */
    public static function messageFor(string $code, array $params = []): string
    {
        $key = "odk-link::operations.failures.{$code}";

        return Lang::has($key) ? __($key, $params) : __('odk-link::operations.failures.' . self::Unexpected);
    }

    /**
     * The entry stored in the operation's `errors`. `detail` is shown only on the operation screen, to a user
     * who passes the gate for that operation.
     *
     * @return array{code: string, params: array<string, scalar|null>, central: array<string, mixed>|null, exception_class: string|null, detail: string|null}
     */
    public function toErrorEntry(Redactor $redactor): array
    {
        $central = $this->central;

        if (isset($central['message'])) {
            $central['message'] = $redactor->redact((string) $central['message']);
        }

        return [
            'code' => $this->code,
            'params' => $this->params,
            'central' => $central,
            'exception_class' => $this->exception === null ? null : $this->exception::class,
            'detail' => $this->exception === null ? null : $redactor->exception($this->exception),
        ];
    }
}
