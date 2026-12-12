<?php

declare(strict_types=1);

namespace App\Services\Import;

class EnrichmentPolicy
{
    /**
     * Idempotent enrichment merge (§4.1.1):
     * - Existing verified non-null/non-empty values are NEVER overwritten with null/empty incoming values.
     * - Missing/null existing values are enriched with non-null incoming values.
     * - Returns changed=false when no effective value changed (prevents unnecessary DB UPDATE & outbox events).
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array{merged: array<string, mixed>, changed: bool}
     */
    public function mergeNonNull(array $existing, array $incoming): array
    {
        $merged = $existing;
        $changed = false;

        foreach ($incoming as $field => $newValue) {
            $hasExisting = array_key_exists($field, $existing) && ! $this->isEmptyValue($existing[$field]);
            $hasIncoming = ! $this->isEmptyValue($newValue);

            if (! $hasIncoming) {
                continue;
            }

            if (! $hasExisting) {
                $merged[$field] = $newValue;
                $changed = true;
            }
        }

        return [
            'merged' => $merged,
            'changed' => $changed,
        ];
    }

    public function isContentUnchanged(?string $existingHash, string $incomingHash): bool
    {
        if ($existingHash === null || $existingHash === '') {
            return false;
        }

        return hash_equals(strtolower($existingHash), strtolower($incomingHash));
    }

    private function isEmptyValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value) && trim($value) === '') {
            return true;
        }

        return false;
    }
}
