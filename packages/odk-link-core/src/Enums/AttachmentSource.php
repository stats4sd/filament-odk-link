<?php

namespace Stats4sd\OdkLink\Core\Enums;

enum AttachmentSource: string
{
    case File = 'file';
    case ChoiceList = 'choice_list';
    case EntityList = 'entity_list';
}
