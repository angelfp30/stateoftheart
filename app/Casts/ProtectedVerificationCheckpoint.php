<?php

namespace App\Casts;

use App\Services\FileSearch\VerificationCheckpoint;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use LogicException;
use Throwable;

/** @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null> */
final class ProtectedVerificationCheckpoint implements CastsAttributes
{
    public function get(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        try {
            if (! is_string($value) || strlen($value) > 32768) {
                throw new LogicException;
            }
            $plain = Crypt::decryptString($value);
            if (strlen($plain) > VerificationCheckpoint::MAX_BYTES) {
                throw new LogicException;
            }

            return VerificationCheckpoint::validate(json_decode($plain, true, 32, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new LogicException('Invalid protected File Search checkpoint.');
        }
    }

    public function set(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return Crypt::encryptString(json_encode(VerificationCheckpoint::validate($value), JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Defer rejection to read/save: throwing here would expose the original
            // value in Laravel's unannotated setAttribute / forceFill stack frames.
            // This sentinel can never pass get(), which saving always invokes.
            return 'invalid-protected-checkpoint';
        }
    }
}
