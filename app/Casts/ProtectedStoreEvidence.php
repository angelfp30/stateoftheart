<?php

namespace App\Casts;

use App\Services\FileSearch\ResourceNames;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use LogicException;
use Throwable;

/** @implements CastsAttributes<string|null, string|null> */
final class ProtectedStoreEvidence implements CastsAttributes
{
    public function get(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            if (! is_string($value) || strlen($value) > 2048) {
                throw new LogicException;
            }
            $name = Crypt::decryptString($value);
            if (! ResourceNames::store($name)) {
                throw new LogicException;
            }

            return $name;
        } catch (Throwable) {
            throw new LogicException('Invalid protected File Search response evidence.');
        }
    }

    public function set(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            if (! ResourceNames::store($value)) {
                throw new LogicException;
            }

            return Crypt::encryptString($value);
        } catch (Throwable) {
            // Saving validates this sentinel outside Laravel's plaintext setter stack.
            return 'invalid-protected-store-evidence';
        }
    }
}
