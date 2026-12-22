<?php

namespace Stats4sd\OdkLink\Core\Host;

enum PreconditionLevel: string
{
    case Error = 'error';
    case Warning = 'warning';
}
