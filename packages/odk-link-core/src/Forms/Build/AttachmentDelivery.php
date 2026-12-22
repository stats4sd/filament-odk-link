<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

/** How a build's attachment reaches the draft on ODK Central. */
enum AttachmentDelivery: string
{
    /** The bytes are sent to the draft. */
    case Upload = 'upload';

    /** The draft's attachment is linked to an entity list on ODK Central. */
    case CentralList = 'central_list';
}
