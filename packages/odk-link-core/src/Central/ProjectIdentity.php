<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;

/** How a project of this installation is named on ODK Central and recognised there again. */
class ProjectIdentity
{
    public const int NameLength = 255;

    private const string PlatformName = 'template checks';

    /** `{prefix} - {owner name}`, or `{prefix} - template checks` for the platform's own project. */
    public function name((Model & FormOwner) | null $owner): string
    {
        $name = $owner === null ? self::PlatformName : $owner->ownerName();

        return mb_substr("{$this->prefix()} - {$name}", 0, self::NameLength);
    }

    /**
     * The mark that says a project on ODK Central is this installation's project of that owner. It is keyed
     * by the application key, so another installation on the same ODK Central account, a staging copy for
     * one, does not take this one's project for the same owner id.
     */
    public function marker(int $ownerKey): string
    {
        return 'odk-link:' . substr(hash_hmac('sha256', "project|{$ownerKey}", (string) config('app.key')), 0, 20);
    }

    /** The description sent with a new project. The marker is its last line. */
    public function description(int $ownerKey): string
    {
        return "Created and managed by {$this->prefix()}. Keep the last line: it is how the platform finds this project.\n{$this->marker($ownerKey)}";
    }

    public function isMarked(RemoteProject $project, int $ownerKey): bool
    {
        return $project->description !== null && str_contains($project->description, $this->marker($ownerKey));
    }

    private function prefix(): string
    {
        $prefix = config('odk-link.odk.project_prefix');

        return is_string($prefix) && trim($prefix) !== '' ? trim($prefix) : (string) config('app.name');
    }
}
