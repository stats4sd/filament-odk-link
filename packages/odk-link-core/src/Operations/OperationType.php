<?php

namespace Stats4sd\OdkLink\Core\Operations;

enum OperationType: string
{
    case TemplateImport = 'template_import';
    case Deploy = 'deploy';
    case Publish = 'publish';
    case TranslationImport = 'translation_import';
    case Pull = 'pull';
    case EntityListSync = 'entity_list_sync';
    case Archive = 'archive';

    /** The lock a run of this type takes on its subject. A deploy and a publish of one form share a lock; a pull has its own. */
    public function lockKind(): LockKind
    {
        return match ($this) {
            self::TemplateImport => LockKind::TemplateImport,
            self::Deploy, self::Publish => LockKind::FormBuild,
            self::TranslationImport => LockKind::FormTranslationImport,
            self::Pull => LockKind::FormPull,
            self::EntityListSync => LockKind::EntityListSync,
            self::Archive => LockKind::OwnerArchive,
        };
    }
}
