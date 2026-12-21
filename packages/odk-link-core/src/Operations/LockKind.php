<?php

namespace Stats4sd\OdkLink\Core\Operations;

enum LockKind: string
{
    case TemplateImport = 'template_import';
    case FormBuild = 'form_build';
    case FormTranslationImport = 'form_translation_import';
    case FormPull = 'form_pull';
    case EntityListSync = 'entity_list_sync';
    case OwnerArchive = 'owner_archive';
}
