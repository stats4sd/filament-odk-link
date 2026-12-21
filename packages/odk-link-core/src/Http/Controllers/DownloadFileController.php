<?php

namespace Stats4sd\OdkLink\Core\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Actions\DownloadFile;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadFileController
{
    /**
     * A guest is refused here as well as by the route middleware, so a host that changes
     * `odk-link.routes.middleware` cannot open the route by accident.
     */
    public function __invoke(Request $request, string $uuid, DownloadFile $downloadFile, ConfiguredModels $models): StreamedResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $userClass = $models->userClass();

        if (! $user instanceof $userClass) {
            throw AccessDenied::unknownActor();
        }

        $mediaClass = config('media-library.media_model', Media::class);

        return $downloadFile->handle(Actor::user($user), $mediaClass::query()->where('uuid', $uuid)->firstOrFail());
    }
}
