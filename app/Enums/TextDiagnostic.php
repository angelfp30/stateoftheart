<?php

namespace App\Enums;

enum TextDiagnostic: string
{
    case NotChecked = 'not_checked';
    case Recovered = 'recovered';
    case NotRecovered = 'not_recovered';
    case Error = 'error';
}
