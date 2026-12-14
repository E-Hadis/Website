<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\AuditService;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\EnrichmentPolicy;
use App\Services\Import\ImportPipeline;
use App\Services\Import\Mappers\AlemMapper;
use App\Services\Import\Mappers\BookMapper;
use App\Services\Import\Mappers\GradingMapper;
use App\Services\Import\Mappers\HadithKgAyasMapper;
use App\Services\Import\Mappers\HadithKgIsnadMapper;
use App\Services\Import\Mappers\HadithNarrationMapper;
use App\Services\Import\Mappers\MeaningGroupMapper;
use App\Services\Import\Mappers\NarratorEvaluationMapper;
use App\Services\Import\Mappers\RawiMapper;
use App\Services\Import\Mappers\TopicMapper;
use App\Services\Import\QuarantineService;
use App\Services\Import\StagingCopier;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Deferred provider: never loaded on HTTP requests; resolved ONLY by CLI import commands.
 */
class ImportServiceProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton(ImportPipeline::class, function ($app): ImportPipeline {
            $pipeline = new ImportPipeline(
                $app->make(StagingCopier::class),
                $app->make(QuarantineService::class),
                $app->make(EnrichmentPolicy::class),
                $app->make(ArabicOffsetValidator::class),
                $app->make(AuditService::class),
            );

            $pipeline->registerMapper(new BookMapper);
            $pipeline->registerMapper(new RawiMapper);
            $pipeline->registerMapper(new AlemMapper);
            $pipeline->registerMapper(new HadithNarrationMapper);
            $pipeline->registerMapper(new HadithKgIsnadMapper);
            $pipeline->registerMapper(new MeaningGroupMapper);
            $pipeline->registerMapper(new GradingMapper);
            $pipeline->registerMapper(new NarratorEvaluationMapper);
            $pipeline->registerMapper(new TopicMapper);
            $pipeline->registerMapper(new HadithKgAyasMapper);

            return $pipeline;
        });
    }

    /**
     * @return list<class-string>
     */
    public function provides(): array
    {
        return [
            ImportPipeline::class,
        ];
    }
}
