<?php

declare(strict_types=1);

return [
    'allowed_hosts' => [
        'huggingface.co',
        'github.com',
        'raw.githubusercontent.com',
    ],

    'default_chunk_size' => (int) env('IMPORT_CHUNK_SIZE', 1000),
    'max_sample_rows' => (int) env('IMPORT_INSPECT_SAMPLE_ROWS', 20),

    'hadith_kg' => [
        'source_key' => 'hadith-kg',
        'source_name' => 'Hadith Knowledge Graph (emadjumaah/hadith-kg)',
        'provider' => 'emadjumaah',
        'url' => 'https://huggingface.co/datasets/emadjumaah/hadith-kg',
        'license_code' => 'CC-BY-4.0',
        'license_name' => 'Creative Commons Attribution 4.0 International',
        'license_url' => 'https://creativecommons.org/licenses/by/4.0/',
        'default_path' => storage_path('app/imports/hadith-kg/hadith-kg.db'),
        'default_data_report' => storage_path('app/imports/hadith-kg/DATA_REPORT.md'),
        'default_manifest_output' => base_path('docs/imports/manifest.json'),
        'provenance_notes' => [
            'dataset_license' => 'CC BY 4.0 (requires attribution, change notice, and license link; verify upstream rights before public release)',
            'code_license' => 'MIT (github.com/emadjumaah/hadith)',
            'bson_origin_ambiguity' => 'Original upstream BSON dump is not redistributed; provenance uncertainty is recorded per Specification §2.',
        ],
    ],
];
