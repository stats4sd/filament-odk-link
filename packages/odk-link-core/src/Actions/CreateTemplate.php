<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Creates an empty template: no workbook, no language, no revision. `ImportTemplate` gives it content.
 *
 * With no owner the template is shared with every owner; with one it is private to it. The title is free
 * text, need not be unique and is never an identifier: the ODK Central form id is generated.
 */
class CreateTemplate
{
    public function __construct(private AccessGate $gate) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws InvalidArgumentException for an empty title or one longer than 255 characters
     */
    public function handle(Actor $by, string $title, (Model & FormOwner) | null $owner = null): Template
    {
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, owner: $owner);

        $title = trim($title);

        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('A template title must hold between 1 and 255 characters.');
        }

        return Template::query()->create([
            'owner_id' => $owner?->getKey(),
            'title' => $title,
            'settings' => [],
            'central_form_id' => 'tpl_' . strtolower((string) Str::ulid()),
        ]);
    }
}
