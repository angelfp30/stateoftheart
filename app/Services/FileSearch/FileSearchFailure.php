<?php

namespace App\Services\FileSearch;

enum FileSearchFailure: string
{
    case Disabled = 'disabled';
    case Validation = 'validation';
    case Authentication = 'authentication';
    case Quota = 'quota';
    case Http = 'http';
    case Transport = 'transport';
    case ResponseLimit = 'response_limit';
    case MalformedResponse = 'malformed_response';
}
