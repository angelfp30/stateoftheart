<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

// Keeps the existing validation transport while identifying an uncertain write.
class UnconfirmedDocumentUpload extends ValidationException {}
