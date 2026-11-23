<?php

namespace App\Services\FileSearch;

use App\Models\FileSearchProviderControl;
use App\Models\RunFileSearch;

final class FileSearchClaim
{
    public function __construct(
        public readonly int $runId,
        public readonly int $intentId,
        #[\SensitiveParameter] private readonly string $token,
    ) {}

    public function owns(#[\SensitiveParameter] RunFileSearch $preparation, #[\SensitiveParameter] FileSearchProviderControl $control): bool
    {
        return $preparation->run_id === $this->runId
            && $control->getAttribute('busy_run_id') === $this->runId
            && $control->getAttribute('busy_intent_id') === $this->intentId
            && is_string($preparation->getAttribute('lease_token'))
            && is_string($control->getAttribute('busy_token'))
            && hash_equals($this->token, $preparation->getAttribute('lease_token'))
            && hash_equals($this->token, $control->getAttribute('busy_token'));
    }

    /** @return array<string, never> */
    public function __serialize(): array
    {
        throw new FileSearchCoordinationException('local_handle_not_serializable');
    }

    /** @return array<string, int> */
    public function __debugInfo(): array
    {
        return ['runId' => $this->runId, 'intentId' => $this->intentId];
    }
}
