<?php

namespace Stats4sd\OdkLink\Filament\Support;

use Filament\Actions\DeleteAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Makes a stock Filament delete action answer a refused delete with the reason, instead of a server error.
 *
 * The core's models refuse a delete that would remove content somebody depends on by throwing
 * DeletionRefused. A stock `DeleteAction` knows nothing of it, so every delete action is configured here to
 * catch the refusal and report it as the action's failure. A delete of an ODK Link row that the database
 * stops on a foreign key is reported the same way. The delete runs in a transaction, so whatever a model
 * hook removed before the refusal is put back. Nothing else about the action changes, and an action that
 * sets its own `using()` is left alone.
 */
class ReportsRefusedDeletes
{
    private const int ForeignKeyRestricts = 1451;

    public static function register(): void
    {
        DeleteAction::configureUsing(function (DeleteAction $action): void {
            $action->using(fn (Model $record): bool => self::delete($action, $record));
        });
    }

    private static function delete(DeleteAction $action, Model $record): bool
    {
        try {
            return (bool) $record->getConnection()->transaction(fn (): ?bool => $record->delete());
        } catch (DeletionRefused $refusal) {
            // Filament renders a notification title as sanitised HTML, and the message holds a user's label.
            $action->failureNotificationTitle(e($refusal->getMessage()));
        } catch (QueryException $exception) {
            if (! MorphAliases::has($record::class) || ($exception->errorInfo[1] ?? null) !== self::ForeignKeyRestricts) {
                throw $exception;
            }

            $action->failureNotificationTitle(__('odk-link::deletion.still_referenced'));
        }

        return false;
    }
}
