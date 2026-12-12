<?php

declare(strict_types=1);

namespace App\Services\Import;

final class StepResult
{
    public int $inserted = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $missingOptional = 0;

    public int $unresolvedIdentity = 0;

    public int $invalidRequired = 0;

    public int $rightsBlocked = 0;

    /** @var list<array{raw_record_id: ?int, category: string, code: string, details: array<string, mixed>}> */
    public array $quarantineIssues = [];

    /**
     * @param  array<string, mixed>  $details
     */
    public function addQuarantine(?int $rawRecordId, string $category, string $code, array $details = []): void
    {
        if ($category === QuarantineService::CATEGORY_RIGHTS_BLOCKED) {
            $this->rightsBlocked++;
        } else {
            $this->invalidRequired++;
        }

        $this->quarantineIssues[] = [
            'raw_record_id' => $rawRecordId,
            'category' => $category,
            'code' => $code,
            'details' => $details,
        ];
    }

    public function quarantinedCount(): int
    {
        return count($this->quarantineIssues);
    }
}
