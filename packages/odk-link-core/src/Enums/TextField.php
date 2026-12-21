<?php

namespace Stats4sd\OdkLink\Core\Enums;

enum TextField: string
{
    case Label = 'label';
    case Hint = 'hint';
    case GuidanceHint = 'guidance_hint';
    case ConstraintMessage = 'constraint_message';
    case RequiredMessage = 'required_message';
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case BigImage = 'big_image';
}
