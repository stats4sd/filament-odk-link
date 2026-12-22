<?php

namespace Stats4sd\OdkLink\Core\Central;

use LogicException;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Project;

/**
 * Makes a build's version the live one on ODK Central, once. It looks before it sends, always names the
 * version, and after an answer that was lost or a refusal for a version ODK Central has had, it reads once
 * and takes the outcome from what is live. So an unchanged build is never published twice.
 *
 * It decides nothing about who is asking and must not be called inside a database transaction.
 */
class FormPublisher
{
    private const string VersionAlreadyPublished = '409.6';

    /**
     * @throws DeploymentFailed `version_conflict` when ODK Central has had this version and it is not what is live
     * @throws CentralRequestFailed
     */
    public function publish(FormBuild $build): void
    {
        if ($this->isLive($build)) {
            return;
        }

        [$project, $xmlFormId] = $this->target($build);

        try {
            $this->forms()->publish($project, $xmlFormId, $build->central_version);
        } catch (CentralRequestFailed $failed) {
            $conflict = $failed->centralCode === self::VersionAlreadyPublished;

            if (! $failed->outcomeUnknown && ! $conflict) {
                throw $failed;
            }

            // One read: when the build's version is what is live, the publication happened, or was this build's all along.
            if ($this->forms()->find($project, $xmlFormId)?->publishedVersion() === $build->central_version) {
                return;
            }

            throw $conflict ? DeploymentFailed::versionConflict($failed) : $failed;
        }
    }

    /**
     * True when the version ODK Central serves for the form is this build's.
     *
     * @throws CentralRequestFailed
     */
    public function isLive(FormBuild $build): bool
    {
        [$project, $xmlFormId] = $this->target($build);

        return $this->forms()->find($project, $xmlFormId)?->publishedVersion() === $build->central_version;
    }

    /** @return array{0: int, 1: string} */
    private function target(FormBuild $build): array
    {
        $form = Form::query()->findOrFail($build->form_id);
        $project = Project::query()->where('owner_key', $form->owner_id)->value('central_project_id');

        if ($project === null) {
            throw new LogicException('A form is published on ODK Central only once its owner has a project there.');
        }

        return [(int) $project, $form->central_form_id];
    }

    /** Resolved when a request is about to be made: building the client needs a configured connection. */
    private function forms(): FormsEndpoint
    {
        return app(FormsEndpoint::class);
    }
}
