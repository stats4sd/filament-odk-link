<?php

namespace Stats4sd\OdkLink\Core\Authorization;

enum Access: string
{
    case View = 'view';
    case Change = 'change';
}
