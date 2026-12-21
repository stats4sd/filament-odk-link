<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Resolves the literal `odk_owner` to the configured owner class, so `subject` loads for every subject type
 * without the host's owner model entering the morph map.
 *
 * @template TDeclaringModel of Model
 *
 * @extends MorphTo<Model, TDeclaringModel>
 */
class OperationSubjectMorphTo extends MorphTo
{
    /**
     * @param  string  $type
     * @return Model
     */
    public function createModelByType($type)
    {
        if ($type !== OperationSubject::OWNER) {
            return parent::createModelByType($type);
        }

        $ownerClass = app(ConfiguredModels::class)->formOwnerClass();
        $owner = new $ownerClass;

        if (! $owner->getConnectionName()) {
            $owner->setConnection($this->getParent()->getConnectionName());
        }

        return $owner;
    }
}
