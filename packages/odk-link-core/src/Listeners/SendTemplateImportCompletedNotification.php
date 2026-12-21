<?php

namespace Stats4sd\OdkLink\Core\Listeners;

use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\NotificationRecipients;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Support\OperationNotifications;
use Throwable;

/**
 * Tells the person who uploaded a workbook that its import finished, or the administrators when nobody did.
 * One notification, not kept: the operation holds the detail.
 *
 * The import has already committed. Nothing thrown here (recipients, the host's notifier) changes that: it
 * is logged, redacted.
 */
class SendTemplateImportCompletedNotification
{
    public function __construct(
        private NotificationRecipients $recipients,
        private OperationNotifications $notifications,
        private ConfiguredModels $models,
        private Redactor $redactor,
    ) {}

    public function handle(TemplateImportCompleted $event): void
    {
        try {
            $requester = $event->requestedBy === null ? null : $this->models->userClass()::query()->find($event->requestedBy);
            $recipients = $this->recipients->forActor($requester);

            if ($recipients->isEmpty()) {
                return;
            }

            $this->notifications->send($this->notificationFor($event), $recipients);
        } catch (Throwable $exception) {
            Log::error('Failed to deliver an ODK Link template import notification.', [
                'operation_id' => $event->operationId,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);
        }
    }

    private function notificationFor(TemplateImportCompleted $event): OperationNotification
    {
        $template = Template::query()->find($event->templateId);
        $owner = $template?->owner;
        $title = (string) $template?->title;

        $body = [
            $event->changed
                ? __('odk-link::operations.notifications.import_completed_body', ['title' => $title, 'revision' => $event->revisionNumber])
                : __('odk-link::operations.notifications.import_completed_unchanged', ['title' => $title, 'revision' => $event->revisionNumber]),
        ];

        if ($event->warnings > 0) {
            $body[] = __('odk-link::operations.notifications.import_completed_warnings', ['count' => $event->warnings]);
        }

        if ($event->changed && ! $event->centralChecked) {
            $body[] = __('odk-link::operations.notifications.import_completed_unchecked');
        }

        $body[] = __('odk-link::operations.notifications.operation', ['id' => $event->operationId]);

        return new OperationNotification(
            title: __('odk-link::operations.notifications.import_completed_title'),
            body: implode(' ', $body),
            severity: $event->warnings > 0 ? 'warning' : 'success',
            id: 'template_import_completed',
            persistent: false,
            database: false,
            broadcast: true,
            operationId: $event->operationId,
            subjectLabel: $template?->title,
            ownerName: $owner instanceof FormOwner ? $owner->ownerName() : null,
        );
    }
}
