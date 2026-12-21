<?php

namespace Stats4sd\OdkLink\Core\Listeners;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationSubject;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Support\NotificationRecipients;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Support\OperationNotifications;
use Throwable;

/**
 * The one place a failure becomes a notification.
 *
 * It notifies once per operation and once per cause: a failure that repeats on every poll stays quiet until
 * the same subject succeeds again or `notifications.repeat_after` passes. The body is the translated safe
 * message, never exception text. Nothing thrown here (recipients, the host's notifier) changes the outcome
 * of the operation: it is logged, redacted.
 */
class SendOperationFailureNotification
{
    public function __construct(
        private NotificationRecipients $recipients,
        private OperationNotifications $notifications,
        private Redactor $redactor,
    ) {}

    public function handle(OperationFailed $event): void
    {
        try {
            $this->notify($event);
        } catch (Throwable $exception) {
            Log::error('Failed to deliver an ODK Link operation failure notification.', [
                'operation_id' => $event->operationId,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);
        }
    }

    private function notify(OperationFailed $event): void
    {
        $operation = Operation::query()->find($event->operationId);

        if ($operation === null) {
            return;
        }

        $recipients = $this->recipientsFor($operation);

        if ($recipients->isEmpty() || ! $this->markNotified($operation)) {
            return;
        }

        $this->notifications->send($this->notificationFor($operation), $recipients);
    }

    /**
     * The requesting user if there is one, else the administrators. A template import is the administrators'
     * business whoever started it, so it goes to both.
     *
     * @return Collection<int, Model&PlatformUser>
     */
    private function recipientsFor(Operation $operation): Collection
    {
        $requester = $operation->requester;

        if ($operation->type === OperationType::TemplateImport) {
            return $this->recipients->validate($this->recipients->administrators()->concat(array_filter([$requester])));
        }

        return $this->recipients->forActor($requester);
    }

    /**
     * One update decides both rules. It claims the operation's single notification, and refuses when an
     * earlier operation with the same cause was notified inside the repeat window and the subject has not
     * succeeded since. A global cause (Central down) has no subject to succeed, so only the window applies.
     *
     * The inner query is wrapped in a derived table because MySQL does not let an update read its own table
     * in a subquery.
     */
    private function markNotified(Operation $operation): bool
    {
        $now = now();
        $since = $now->copy()->subMinutes(max(0, (int) (config('odk-link.notifications.repeat_after') ?? 1440)));
        $causeKey = $operation->cause_key;

        if ($causeKey === null) {
            return $this->update('', [], $operation, $now);
        }

        $sameCause = 'select o.id from odk_operations o where o.cause_key = ? and o.id <> ? and o.notified_at >= ?';
        $bindings = [$causeKey, $operation->id, $this->format($since)];

        if (! str_starts_with($causeKey, 'global:')) {
            $sameCause .= ' and o.id > coalesce((select max(s.id) from odk_operations s where s.subject_type = ? and s.subject_id = ? and s.type = ? and s.status = ?), 0)';
            $bindings = [...$bindings, $operation->subject_type, $operation->subject_id, $operation->type->value, OperationStatus::Succeeded->value];
        }

        return $this->update(" and not exists (select 1 from ({$sameCause}) as notified_for_cause)", $bindings, $operation, $now);
    }

    /** @param  list<int|string>  $bindings */
    private function update(string $andWhere, array $bindings, Operation $operation, Carbon $now): bool
    {
        return $operation->getConnection()->update(
            "update odk_operations set notified_at = ? where id = ? and notified_at is null{$andWhere}",
            [$this->format($now), $operation->id, ...$bindings],
        ) === 1;
    }

    private function notificationFor(Operation $operation): OperationNotification
    {
        $subject = $operation->subject;
        $owner = $operation->owner;
        $subjectLabel = OperationSubject::label($subject);
        $ownerName = $owner instanceof FormOwner ? $owner->ownerName() : null;

        $body = array_filter([
            OperationFailure::messageFor((string) $operation->failure_code, $this->messageParams($operation)),
            $subjectLabel === null ? null : __('odk-link::operations.notifications.subject', ['label' => $subjectLabel]),
            $ownerName === null || $ownerName === $subjectLabel ? null : __('odk-link::operations.notifications.owner', ['name' => $ownerName]),
            __('odk-link::operations.notifications.operation', ['id' => $operation->id]),
        ]);

        return new OperationNotification(
            title: __('odk-link::operations.notifications.failed_title', ['type' => __("odk-link::operations.types.{$operation->type->value}")]),
            body: implode(' ', $body),
            severity: 'danger',
            id: "odk-link-operation-{$operation->id}-failed",
            persistent: true,
            database: true,
            broadcast: true,
            operationId: $operation->id,
            subjectLabel: $subjectLabel,
            ownerName: $ownerName,
        );
    }

    /**
     * The message parameters of the failure that closed the run: the last entry of `errors`.
     *
     * @return array<string, scalar|null>
     */
    private function messageParams(Operation $operation): array
    {
        $errors = $operation->errors;
        $last = $errors === [] ? null : $errors[array_key_last($errors)];

        return is_array($last['params'] ?? null) ? array_filter($last['params'], fn (mixed $value): bool => is_scalar($value) || $value === null) : [];
    }

    private function format(Carbon $time): string
    {
        return $time->format('Y-m-d H:i:s');
    }
}
