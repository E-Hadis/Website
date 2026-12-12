<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\ImportRun;
use App\Models\SourceVersion;

final readonly class StepContext
{
    public function __construct(
        public ImportRun $run,
        public SourceVersion $sourceVersion,
        public int $sourceId,
        public string $stepCode,
        public int $chunkNo,
        public EnrichmentPolicy $enrichment,
        public ArabicOffsetValidator $offsetValidator,
        public string $offsetConvention = ArabicOffsetValidator::UNIT_CODEPOINTS,
    ) {}
}
