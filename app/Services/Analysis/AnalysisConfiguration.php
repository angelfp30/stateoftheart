<?php

namespace App\Services\Analysis;

use Illuminate\Support\Facades\Validator;

final class AnalysisConfiguration
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'schema_version' => 1,
            'provider' => 'gemini',
            'capability_status' => 'candidate',
            'model_id' => null,
            'processing_enabled' => false,
            'store_strategy' => 'per_run',
        ];
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function validate(array $configuration): array
    {
        Validator::make(['configuration' => $configuration], [
            'configuration' => ['required', 'array:schema_version,provider,capability_status,model_id,processing_enabled,store_strategy'],
            'configuration.schema_version' => ['required', 'integer', 'in:1'],
            'configuration.provider' => ['required', 'in:gemini'],
            'configuration.capability_status' => ['required', 'in:candidate'],
            'configuration.model_id' => ['present', 'nullable', 'string', 'max:127', 'regex:/\A(?:models\/)?[a-z][a-z0-9.-]*\z/'],
            'configuration.processing_enabled' => ['present', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== false) {
                    $fail('El procesamiento no está habilitado en F2.2.');
                }
            }],
            'configuration.store_strategy' => ['required', 'in:per_run'],
        ])->validate();

        // Fixed order and native types make the fingerprint independent of JSON key order.
        return array_replace(self::defaults(), $configuration, ['schema_version' => 1]);
    }
}
