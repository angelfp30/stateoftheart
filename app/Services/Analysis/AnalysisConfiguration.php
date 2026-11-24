<?php

namespace App\Services\Analysis;

use App\Services\FileSearch\FileSearchSimulation;
use Illuminate\Support\Facades\Validator;

final class AnalysisConfiguration
{
    /** New testing-only inputs; never rewrite a historical configuration snapshot.
     * @return array<string, mixed>
     */
    public static function documentSimulation(): array
    {
        FileSearchSimulation::assertDocumentsEnabled();
        $configuration = self::defaults(2);
        $configuration['indexing_enabled'] = true;
        $configuration['indexing_profile']['limits']['connect_timeout_seconds'] = 5;
        $configuration['indexing_profile']['limits']['request_timeout_seconds'] = 15;

        return self::validate($configuration);
    }

    /** @return array<string, mixed> */
    public static function defaults(int $version = 1): array
    {
        $configuration = [
            'schema_version' => $version,
            'provider' => 'gemini',
            'capability_status' => 'candidate',
            'model_id' => null,
            'processing_enabled' => false,
            'store_strategy' => 'per_run',
        ];

        if ($version === 2) {
            $configuration['indexing_enabled'] = false;
            $configuration['indexing_profile'] = config('file_search.profile');
        }

        return $configuration;
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function validate(array $configuration): array
    {
        $version = $configuration['schema_version'] ?? null;
        $v2 = $version === 2;
        $keys = 'schema_version,provider,capability_status,model_id,processing_enabled,store_strategy';
        if ($v2) {
            $keys .= ',indexing_enabled,indexing_profile';
        }
        Validator::make(['configuration' => $configuration], [
            'configuration' => ['required', 'array:'.$keys],
            'configuration.schema_version' => ['required', 'integer', $v2 ? 'in:2' : 'in:1'],
            'configuration.provider' => ['required', 'in:gemini'],
            'configuration.capability_status' => ['required', 'in:candidate'],
            'configuration.model_id' => ['present', 'nullable', 'string', 'max:127', 'regex:/\A(?:models\/)?[a-z][a-z0-9.-]*\z/'],
            'configuration.processing_enabled' => ['present', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== false) {
                    $fail('El procesamiento científico no está habilitado.');
                }
            }],
            'configuration.store_strategy' => ['required', 'in:per_run'],
        ])->validate();

        if ($v2) {
            Validator::make($configuration, [
                'indexing_enabled' => ['present', function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_bool($value)) {
                        $fail('La habilitación de indexación debe ser booleana.');
                    }
                }],
                'indexing_profile' => ['required', 'array:version,api_version,embedding_model,chunking,limits'],
                'indexing_profile.version' => ['required', 'integer', 'in:1'],
                'indexing_profile.api_version' => ['required', 'in:v1beta'],
                'indexing_profile.embedding_model' => ['required', 'in:models/gemini-embedding-2'],
                'indexing_profile.chunking' => ['required', 'in:provider_default'],
                'indexing_profile.limits' => ['required', 'array:connect_timeout_seconds,request_timeout_seconds,max_response_bytes'],
                'indexing_profile.limits.connect_timeout_seconds' => ['required', 'integer', 'min:1', 'max:10'],
                'indexing_profile.limits.request_timeout_seconds' => ['required', 'integer', 'min:1', 'max:45', 'gte:indexing_profile.limits.connect_timeout_seconds'],
                'indexing_profile.limits.max_response_bytes' => ['required', 'integer', 'min:1024', 'max:2097152'],
            ])->validate();
            $profile = $configuration['indexing_profile'];
            $limits = $profile['limits'];
            $configuration['indexing_profile'] = [
                'version' => 1, 'api_version' => $profile['api_version'],
                'embedding_model' => $profile['embedding_model'], 'chunking' => $profile['chunking'],
                'limits' => [
                    'connect_timeout_seconds' => (int) $limits['connect_timeout_seconds'],
                    'request_timeout_seconds' => (int) $limits['request_timeout_seconds'],
                    'max_response_bytes' => (int) $limits['max_response_bytes'],
                ],
            ];
        }

        // Fixed order and native types make the fingerprint independent of JSON key order.
        return array_replace(self::defaults($v2 ? 2 : 1), $configuration, ['schema_version' => $v2 ? 2 : 1]);
    }
}
