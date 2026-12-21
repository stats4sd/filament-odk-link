<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Throwable;

/**
 * Media rows are polymorphic, so no foreign key removes them with their owning row. A delete action removes
 * them here: the rows inside its transaction, the files only after that transaction commits. A rollback
 * therefore leaves rows and files as they were, and a file that cannot be removed afterwards is logged and
 * never undoes the delete.
 */
final class StoredMedia
{
    /** @return Builder<Media> */
    public static function query(): Builder
    {
        /** @var class-string<Media> $mediaClass */
        $mediaClass = config('media-library.media_model', Media::class);

        return $mediaClass::query();
    }

    /**
     * @param  Builder<Media>  $query
     * @param  Connection  $transaction  The connection of the delete action's transaction.
     */
    public static function remove(Builder $query, Connection $transaction): int
    {
        $media = $query->get();

        if ($media->isEmpty()) {
            return 0;
        }

        // A mass delete: the media library's own model hook would remove the files before the commit.
        self::query()->whereKey($media->modelKeys())->delete();

        $transaction->afterCommit(function () use ($media): void {
            foreach ($media as $file) {
                try {
                    app(Filesystem::class)->removeAllFiles($file);
                } catch (Throwable $exception) {
                    Log::warning('ODK Link deleted a file record but could not remove the file from the disk.', [
                        'media_id' => $file->getKey(),
                        'exception_class' => $exception::class,
                        'detail' => app(Redactor::class)->exception($exception),
                    ]);
                }
            }
        });

        return $media->count();
    }
}
