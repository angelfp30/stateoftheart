<?php

namespace App\Enums;

enum PdfStructureStatus: string
{
    case NotChecked = 'not_checked';
    case ValidByLocalParser = 'valid_by_local_parser';
    case Invalid = 'invalid';
    case Inconclusive = 'inconclusive';
}
