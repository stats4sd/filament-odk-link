<?php

namespace Stats4sd\OdkLink\Core\Operations;

enum OperationStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
