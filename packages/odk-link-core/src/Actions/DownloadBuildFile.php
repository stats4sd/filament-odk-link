<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads the workbook of a build, or one of the files it carries: the exact file that was, or will be,
 * sent to ODK Central. `DownloadFile` authorises it (`forms.deploy` with view access on the build's form)
 * and streams it; no URL to the file exists.
 */
class DownloadBuildFile
{
    public function __construct(
        private AccessGate $gate,
        private DownloadFile $download,
        private BuildFiles $files,
    ) {}

    /**
     * @param  ?string  $attachment  The name of one of the build's files; null for its workbook.
     *
     * @throws ModelNotFoundException when the file is not stored yet, or the build has no file of that name
     * @throws AccessDenied
     */
    public function handle(Actor $by, FormBuild $build, ?string $attachment = null): StreamedResponse
    {
        // Asked here as well, before anything is looked up, so a refused actor cannot learn which files a build has.
        $this->gate->authorize($by, Ability::FormsDeploy, Access::View, $build->form ?? throw (new ModelNotFoundException)->setModel(Media::class));

        $media = $this->files->find($build, $attachment) ?? throw (new ModelNotFoundException)->setModel(Media::class);

        return $this->download->handle($by, $media);
    }
}
