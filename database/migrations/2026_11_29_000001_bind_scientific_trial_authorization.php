<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE run_scientific_processing DROP CONSTRAINT rsp_valid');
        DB::statement(<<<'SQL'
ALTER TABLE run_scientific_processing ADD CONSTRAINT rsp_valid CHECK (COALESCE(
    fingerprint ~ '^[0-9a-f]{64}$' AND jsonb_typeof(snapshot::jsonb) = 'object'
    AND (
        (snapshot::jsonb->'version' = '1'::jsonb AND snapshot::jsonb->'simulation_only' = 'true'::jsonb)
        OR (
            snapshot::jsonb->'version' = '2'::jsonb
            AND snapshot::jsonb->'implementation_version' = '2'::jsonb
            AND snapshot::jsonb->>'adapter' = 'interactions-v1' AND snapshot::jsonb->>'api_version' = 'v1'
            AND ((snapshot::jsonb->>'transport' = 'http_fake' AND snapshot::jsonb->'simulation_only' = 'true'::jsonb
                    AND snapshot::jsonb->>'provenance' = 'provider_contract_http_fake')
                OR (snapshot::jsonb->>'transport' = 'live' AND snapshot::jsonb->'simulation_only' = 'false'::jsonb
                    AND snapshot::jsonb->>'provenance' = 'gemini_live'))
            AND snapshot::jsonb->>'model' IN ('gemini-3.5-flash-lite','gemini-4-hydrogen')
            AND snapshot::jsonb->'accepted_response_models' = jsonb_build_array(snapshot::jsonb->>'model')
            AND (snapshot::jsonb->'authorization_ref' = 'null'::jsonb OR (jsonb_typeof(snapshot::jsonb->'authorization_ref') = 'string' AND snapshot::jsonb->>'authorization_ref' ~ '^[0-9a-f]{64}$'))
            AND jsonb_typeof(snapshot::jsonb->'documents') = 'number'
            AND (snapshot::jsonb->>'documents')::numeric BETWEEN 5 AND 50
            AND (snapshot::jsonb->>'documents')::numeric = trunc((snapshot::jsonb->>'documents')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'generation') = 'object'
            AND ((snapshot::jsonb->'generation') - 'thinking_level' - 'thinking_summaries') = '{}'::jsonb
            AND snapshot::jsonb->'generation'->>'thinking_level' IN ('minimal','low','medium','high','xhigh')
            AND (snapshot::jsonb->>'model' <> 'gemini-3.5-flash-lite' OR snapshot::jsonb->'generation'->>'thinking_level' <> 'xhigh')
            AND (snapshot::jsonb->>'model' <> 'gemini-4-hydrogen' OR snapshot::jsonb->'generation'->>'thinking_level' <> 'minimal')
            AND snapshot::jsonb->'generation'->>'thinking_summaries' IN ('none','auto')
            AND jsonb_typeof(snapshot::jsonb->'prompts') = 'object'
            AND jsonb_exists_all(snapshot::jsonb->'prompts', ARRAY['F2.4','P1','P2','P3','P4','P5','P6'])
            AND ((snapshot::jsonb->'prompts') - ARRAY['F2.4','P1','P2','P3','P4','P5','P6']) = '{}'::jsonb
            AND jsonb_typeof(snapshot::jsonb->'limits') = 'object'
            AND snapshot::jsonb->'limits'->'request_bytes' = '2097152'::jsonb
            AND snapshot::jsonb->'limits'->'response_bytes' = '2097152'::jsonb
            AND snapshot::jsonb->'limits'->'input_bytes' = '16777216'::jsonb
            AND snapshot::jsonb->'limits'->'persisted_bytes' = '67108864'::jsonb
            AND snapshot::jsonb->'limits'->'requests' = to_jsonb(2 * (snapshot::jsonb->>'documents')::integer + 5)
            AND snapshot::jsonb->'limits'->'output_tokens' = to_jsonb(10240 * (snapshot::jsonb->>'documents')::integer + 73728)
            AND (snapshot::jsonb->'limits'->>'connect_seconds')::numeric > 0
            AND (snapshot::jsonb->'limits'->>'connect_seconds')::numeric < (snapshot::jsonb->'limits'->>'http_seconds')::numeric
            AND (snapshot::jsonb->'limits'->>'http_seconds')::numeric < (snapshot::jsonb->'limits'->>'job_seconds')::numeric
            AND (snapshot::jsonb->'limits'->>'job_seconds')::numeric < (snapshot::jsonb->'limits'->>'lease_seconds')::numeric
            AND (snapshot::jsonb->'limits'->>'lease_seconds')::numeric < (snapshot::jsonb->'limits'->>'retry_after_seconds')::numeric
            AND (snapshot::jsonb->'limits'->>'retry_after_seconds')::numeric < (snapshot::jsonb->'limits'->>'deadline_seconds')::numeric
            AND (snapshot::jsonb->'limits'->>'deadline_seconds')::numeric <= 10800
            AND jsonb_typeof(snapshot::jsonb->'limits'->'connect_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'connect_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'connect_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'limits'->'http_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'http_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'http_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'limits'->'job_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'job_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'job_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'limits'->'lease_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'lease_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'lease_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'limits'->'retry_after_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'retry_after_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'retry_after_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'limits'->'deadline_seconds') = 'number' AND (snapshot::jsonb->'limits'->>'deadline_seconds')::numeric = trunc((snapshot::jsonb->'limits'->>'deadline_seconds')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'F2.4') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'F2.4')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'F2.4')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P1') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P1')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P1')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P2') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P2')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P2')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P3') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P3')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P3')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P4') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P4')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P4')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P5') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P5')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P5')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens'->'P6') = 'number' AND (snapshot::jsonb->'max_output_tokens'->>'P6')::numeric = trunc((snapshot::jsonb->'max_output_tokens'->>'P6')::numeric)
            AND jsonb_typeof(snapshot::jsonb->'max_output_tokens') = 'object'
            AND ((snapshot::jsonb->'max_output_tokens') - ARRAY['F2.4','P1','P2','P3','P4','P5','P6']) = '{}'::jsonb
            AND (snapshot::jsonb->'max_output_tokens'->>'F2.4')::numeric BETWEEN 1 AND 2048
            AND (snapshot::jsonb->'max_output_tokens'->>'P1')::numeric BETWEEN 1 AND 8192
            AND (snapshot::jsonb->'max_output_tokens'->>'P2')::numeric BETWEEN 1 AND 8192
            AND (snapshot::jsonb->'max_output_tokens'->>'P3')::numeric BETWEEN 1 AND 16384
            AND (snapshot::jsonb->'max_output_tokens'->>'P4')::numeric BETWEEN 1 AND 16384
            AND (snapshot::jsonb->'max_output_tokens'->>'P5')::numeric BETWEEN 1 AND 16384
            AND (snapshot::jsonb->'max_output_tokens'->>'P6')::numeric BETWEEN 1 AND 16384
        )
    )
    AND generation > 0 AND status IN ('waiting','active','interrupted','awaiting_p5_p6','completed','failed','cancelled','revoked')
    AND ((lease_token IS NULL) = (lease_expires_at IS NULL))
    AND requests_reserved >= 0 AND output_tokens_reserved >= 0 AND input_bytes >= 0 AND persisted_bytes >= 0
    AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$')
, false))
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve signed scientific admissions and their authorization identity.');
    }
};
