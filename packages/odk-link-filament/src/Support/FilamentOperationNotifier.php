<?php

namespace Stats4sd\OdkLink\Filament\Support;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Support\OperationNotification;

class FilamentOperationNotifier implements OperationNotifier
{
    public function send(OperationNotification $notification, Collection $recipients): void
    {
        if ($recipients->isEmpty()) {
            return;
        }

        // Filament renders the title and body as sanitised HTML. A plain string may hold a user's label (a
        // template title, an owner's name), so it is escaped; markup must be passed as an HtmlString.
        $message = Notification::make($notification->id)
            ->title(e($notification->title))
            ->body($notification->body instanceof HtmlString || $notification->body === null ? $notification->body : e($notification->body))
            ->status($notification->severity);

        if ($notification->persistent) {
            $message->persistent();
        }

        if ($notification->actionUrl !== null) {
            $message->actions([Action::make('view')->url($notification->actionUrl)]);
        }

        foreach ($recipients as $recipient) {
            if ($notification->database) {
                $message->sendToDatabase($recipient, isEventDispatched: true);
            }

            if ($notification->broadcast) {
                $message->broadcast($recipient);
            }
        }
    }
}
