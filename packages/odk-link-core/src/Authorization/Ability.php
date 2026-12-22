<?php

namespace Stats4sd\OdkLink\Core\Authorization;

enum Ability: string
{
    case TemplatesManage = 'templates.manage';
    case TemplatesDelete = 'templates.delete';
    case TemplatesPublish = 'templates.publish';
    case ChoiceListsManage = 'choiceLists.manage';
    case OwnerChoicesManage = 'ownerChoices.manage';
    case FormsManage = 'forms.manage';
    case FormsDelete = 'forms.delete';
    case FormsDeploy = 'forms.deploy';
    case FormsPublish = 'forms.publish';
    case AppUsersManage = 'appUsers.manage';
    case OwnersArchive = 'owners.archive';
    case TextsManage = 'texts.manage';
    case EntityListsManage = 'entityLists.manage';
    case SubmissionsView = 'submissions.view';
}
