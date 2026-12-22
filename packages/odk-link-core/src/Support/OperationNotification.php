<?php

namespace Stats4sd\OdkLink\Core\Support;

use Illuminate\Support\HtmlString;

final readonly class OperationNotification
{
    public function __construct(
        public string $title,
        public string | HtmlString | null $body = null,
        public string $severity = 'info',
        public ?string $id = null,
        public bool $persistent = false,
        public bool $database = false,
        public bool $broadcast = true,
        public ?string $actionUrl = null,
        /** The run the notification is about. The host's notifier turns it into a link. */
        public ?int $operationId = null,
        /** The name of the template, form, entity list or owner the run worked on. */
        public ?string $subjectLabel = null,
        public ?string $ownerName = null,
    ) {}
}
