<?php

namespace App\Services\Gemini;

use App\Services\Analysis\ScientificContext;
use App\Services\Analysis\ScientificFailure;
use App\Services\Analysis\ScientificPayloadSafety;
use App\Services\Analysis\ScientificProfile;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use App\Services\FileSearch\ResourceNames;
use App\Services\Operations\SupervisedTrialRuntime;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/** The scientific HTTP client. Authorization precedes credential access and every send. */
final class ScientificClient
{
    /** @param array<string,mixed> $request
     * @param  array<string,mixed>  $profile
     */
    public function post(#[\SensitiveParameter] array $request, #[\SensitiveParameter] array $profile): Response
    {
        ScientificProfile::assertCompatible($profile);
        // Signed authorization and operational Linux approval precede every live send.
        ScientificProfile::guard($profile);
        if (DB::transactionLevel() !== 0) {
            throw new ScientificFailure('http_transaction_forbidden');
        }
        if (($request['model'] ?? null) !== $profile['model'] || ($request['store'] ?? null) !== false
            || ($request['background'] ?? null) !== false || (isset($request['previous_interaction_id']) || isset($request['continuation_token']))
            || strlen(json_encode($request, JSON_THROW_ON_ERROR)) > $profile['limits']['request_bytes']) {
            throw new ScientificFailure('invalid_scientific_request');
        }
        $tokens = $request['generation_config']['max_output_tokens'] ?? null;
        if (! is_int($tokens) || $tokens < 1 || $tokens > max($profile['max_output_tokens'])
            || $request['generation_config'] !== [...$profile['generation'], 'max_output_tokens' => $tokens]
            || ! is_string($request['input'] ?? null) || trim($request['input']) === ''
            || array_diff(array_keys($request), ['model', 'store', 'background', 'input', 'system_instruction', 'generation_config', 'response_format', 'tools']) !== []) {
            throw new ScientificFailure('invalid_scientific_request');
        }
        if (isset($request['tools'])) {
            $tools = $request['tools'];
            $store = $tools[0]['file_search_store_names'][0] ?? null;
            if (! is_string($store) || ! ResourceNames::store($store)
                || $tools !== [['type' => 'file_search', 'file_search_store_names' => [$store], 'top_k' => 5]]
                || isset($request['response_format'])) {
                throw new ScientificFailure('invalid_scientific_request');
            }
        }
        ScientificPayloadSafety::check(json_encode($request, JSON_THROW_ON_ERROR), 'request_transport',
            runId: ScientificContext::current()?->runId, stageId: ScientificContext::current()?->stageId);
        $limit = $profile['limits']['response_bytes'];

        if (($profile['authorization_ref'] ?? null) !== null) {
            $claim = ScientificContext::current();
            if ($claim === null) {
                throw new ScientificFailure('scientific_claim_required');
            }
            app(FileSearchTrial::class)->consumeScience($claim, $request);
        }
        $headers = $this->authorizationHeaders($profile);
        try {
            $response = Http::acceptJson()->withHeaders(['Accept-Encoding' => 'identity', ...$headers])
                ->connectTimeout($profile['limits']['connect_seconds'])->timeout($profile['limits']['http_seconds'])
                ->withOptions([
                    'allow_redirects' => false, 'http_errors' => false, 'verify' => true, 'decode_content' => false,
                    'expect' => false, 'version' => '1.1', '_curl_retries' => 2,
                    'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
                    'on_headers' => static function (ResponseInterface $response) use ($limit): void {
                        $length = $response->getHeaderLine('Content-Length');
                        if ($length !== '' && (! ctype_digit($length) || (float) $length > $limit)) {
                            throw new ScientificFailure('scientific_response_budget');
                        }
                        if (! in_array(strtolower($response->getHeaderLine('Content-Encoding')), ['', 'identity'], true)) {
                            throw new ScientificFailure('invalid_response_encoding');
                        }
                    },
                    'progress' => static function ($total, $downloaded) use ($limit): void {
                        if ($total > $limit || $downloaded > $limit) {
                            throw new ScientificFailure('scientific_response_budget');
                        }
                    },
                ])->post(ScientificProfile::ENDPOINT, $request);
        } finally {
            if (($profile['authorization_ref'] ?? null) !== null) {
                app(FileSearchTrial::class)->responseEnded(app(FileSearchTrial::class)->runId(), isset($response) ? $response->header('Retry-After') : null);
            }
        }
        if (strlen($response->body()) > $limit) {
            throw new ScientificFailure('scientific_response_budget');
        }
        if (! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)) {
            throw new ScientificFailure('invalid_response_encoding');
        }

        return $response;
    }

    /** Sole credential boundary; a live key requires the signed protected CLI scope.
     * @param  array<string,mixed>  $profile
     * @return array<string,string>
     */
    private function authorizationHeaders(array $profile): array
    {
        ScientificProfile::guard($profile);
        if ($profile['transport'] === 'http_fake') {
            return [];
        }
        // The deployment gate is independent of profiles, flags and key presence.
        FileSearchTrialAuthorization::assertRealEnvironment();
        $key = app(SupervisedTrialRuntime::class)->apiKey();
        // The protected reader has a native string return type; retain the exact credential format check.
        if (preg_match('/\A[\x21-\x7e]{8,256}\z/', $key) !== 1) {
            throw new ScientificFailure('scientific_credentials_unavailable');
        }

        return ['x-goog-api-key' => $key];
    }
}
