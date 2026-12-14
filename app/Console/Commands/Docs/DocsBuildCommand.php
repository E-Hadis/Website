<?php

declare(strict_types=1);

namespace App\Console\Commands\Docs;

use App\Services\Documentation\DocsManifestBuilder;
use App\Services\Documentation\DocumentationService;
use Illuminate\Console\Command;
use Throwable;

final class DocsBuildCommand extends Command
{
    protected $signature = 'ehadis:docs:build {--index : Also reindex published docs into Typesense docs_search_{locale}}';

    protected $description = 'Build allowlisted Markdown documentation manifest (0 runtime parse, XSS-safe) and optionally index into Typesense';

    public function handle(DocsManifestBuilder $builder, DocumentationService $docs): int
    {
        try {
            $manifest = $builder->build();
            DocumentationService::flushMemoryCache();
        } catch (Throwable $e) {
            $this->error('Docs build failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $pageCounts = [];
        foreach ($manifest['pages'] as $locale => $pages) {
            $pageCounts[$locale] = count($pages);
        }

        $indexed = [];
        if ((bool) $this->option('index')) {
            foreach ($manifest['locales'] as $locale) {
                $indexed[$locale] = $docs->indexLocaleToTypesense($locale);
            }
        }

        $this->line(json_encode([
            'build_hash' => $manifest['build_hash'],
            'pages' => $pageCounts,
            'indexed' => $indexed,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
