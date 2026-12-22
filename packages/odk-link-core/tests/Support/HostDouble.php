<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * A host model that satisfies both contracts statically, so a test can point either config key at a subclass
 * whose only fault is its table or its key.
 */
abstract class HostDouble extends Authenticatable implements FormOwner, PlatformUser
{
    use Notifiable;

    public function isActiveOwner(): bool
    {
        return true;
    }

    public function receivesTemplate(Template $template): bool
    {
        return true;
    }

    public function ownerName(): string
    {
        return 'Host double';
    }
}
