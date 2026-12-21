<?php

namespace Stats4sd\OdkLink\Core\Authorization;

enum Ability: string
{
    case TemplatesManage = 'templates.manage';
    case TemplatesPublish = 'templates.publish';
    case ChoiceListsManage = 'choiceLists.manage';
    case OwnerChoicesManage = 'ownerChoices.manage';
    case FormsDeploy = 'forms.deploy';
    case FormsPublish = 'forms.publish';
    case TextsManage = 'texts.manage';
    case EntityListsManage = 'entityLists.manage';
    case SubmissionsView = 'submissions.view';
}
