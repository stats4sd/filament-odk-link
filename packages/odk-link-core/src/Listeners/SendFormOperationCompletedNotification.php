<?php

namespace Stats4sd\OdkLink\Core\Listeners;

use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Events\FormDraftDeployed;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\NotificationRecipients;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Support\OperationNotifications;
use Throwable;

/**
 * Tells the person who asked that a draft is ready to test or that a form is published, or the
 * administrators when nobody asked or that person is gone. One notification, not kept: the operation holds
 * the detail.
 *
 * The run has already committed. Nothing thrown here (recipients, the host's notifier) changes that: it is
 * logged, redacted.
 */
class SendFormOperationCompletedNotification
{
    public function __construct(
        private NotificationRecipients $recipients,
        private OperationNotifications $notifications,
        private ConfiguredModels $models,
        private Redactor $redactor,
    ) {}

    public function handle(FormDraftDeployed | FormPublished $event): void
    {
        try {
            $requester = $event->requestedBy === null ? null : $this->models->userClass()::query()->find($event->requestedBy);
            $recipients = $this->recipients->forActor($requester);

            if ($recipients->isEmpty()) {
                return;
            }

            $this->notifications->send($this->notificationFor($event), $recipients);
        } catch (Throwable $exception) {
            Log::error('Failed to deliver an ODK Link form deployment notification.', [
                'operation_id' => $event->operationId,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);
        }
    }

    private function notificationFor(FormDraftDeployed | FormPublished $event): OperationNotification
    {
        $form = Form::query()->find($event->formId);
        $owner = $form?->owner;
        $title = (string) $form?->title;

        $body = $event instanceof FormPublished
            ? [__('odk-link::operations.notifications.form_published_body', ['title' => $title, 'version' => $event->centralVersion])]
            : $this->deployedBody($event, $title);

        $body[] = __('odk-link::operations.notifications.operation', ['id' => $event->operationId]);

        return new OperationNotification(
            title: $event instanceof FormPublished
                ? __('odk-link::operations.notifications.form_published_title')
                : __('odk-link::operations.notifications.draft_deployed_title'),
            body: implode(' ', $body),
            severity: $event instanceof FormDraftDeployed && $event->warnings > 0 ? 'warning' : 'success',
            id: $event instanceof FormPublished ? 'form_published' : 'form_draft_deployed',
            persistent: false,
            database: false,
            broadcast: true,
            operationId: $event->operationId,
            subjectLabel: $form?->title,
            ownerName: $owner instanceof FormOwner ? $owner->ownerName() : null,
        );
    }

    /** @return list<string> */
    private function deployedBody(FormDraftDeployed $event, string $title): array
    {
        $body = [
            $event->changed
                ? __('odk-link::operations.notifications.draft_deployed_body', ['title' => $title])
                : __('odk-link::operations.notifications.draft_deployed_unchanged', ['title' => $title]),
        ];

        if ($event->warnings > 0) {
            $body[] = __('odk-link::operations.notifications.draft_deployed_warnings', ['count' => $event->warnings]);
        }

        return $body;
    }
}
