<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\ContributorService;
use App\Services\ReadModel\Builders\DictionaryProjectionBuilder;
use App\Services\ReadModel\Builders\EditionCatalogProjectionBuilder;
use App\Services\ReadModel\Builders\EntityUrlsProjectionBuilder;
use App\Services\ReadModel\Builders\HadithProjectionBuilder;
use App\Services\ReadModel\Builders\IsnadGraphBuilder;
use App\Services\ReadModel\Builders\NarrationDetailBuilder;
use App\Services\ReadModel\Builders\PersonProjectionBuilder;
use App\Services\ReadModel\Builders\QuranAudioManifestProjectionBuilder;
use App\Services\ReadModel\Builders\QuranMealProjectionBuilder;
use App\Services\ReadModel\Builders\QuranMetadataProjectionBuilder;
use App\Services\ReadModel\Builders\QuranSurahProjectionBuilder;
use App\Services\ReadModel\Builders\QuranTransliterationBuilder;
use App\Services\ReadModel\Builders\ScriptureRelationProjectionBuilder;
use App\Services\ReadModel\Builders\SharedTopicCandidateBuilder;
use App\Services\ReadModel\Builders\SlugResolverProjectionBuilder;
use App\Services\ReadModel\Builders\TopicProjectionBuilder;
use App\Services\ReadModel\Builders\WorkProjectionBuilder;
use App\Services\ReadModel\ProjectionRegistry;
use App\Services\Slug\RouteDictionary;
use App\Services\Slug\SlugTargetStatusResolver;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Deferred provider: never loaded on public HTTP read requests; resolved ONLY when
 * ProjectionWorker or ehadis:reconcile requests ProjectionRegistry.
 */
class ProjectionServiceProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton(ProjectionRegistry::class, function ($app): ProjectionRegistry {
            $statusResolver = $app->make(SlugTargetStatusResolver::class);
            $contributors = $app->make(ContributorService::class);

            return new ProjectionRegistry([
                new DictionaryProjectionBuilder,
                new PersonProjectionBuilder,
                new WorkProjectionBuilder($contributors),
                new HadithProjectionBuilder,
                new NarrationDetailBuilder,
                new IsnadGraphBuilder,
                new QuranSurahProjectionBuilder,
                new QuranMetadataProjectionBuilder,
                new QuranAudioManifestProjectionBuilder,
                new QuranMealProjectionBuilder,
                new QuranTransliterationBuilder,
                new ScriptureRelationProjectionBuilder,
                new SharedTopicCandidateBuilder,
                new TopicProjectionBuilder,
                new EditionCatalogProjectionBuilder($contributors),
                new SlugResolverProjectionBuilder($statusResolver),
                new EntityUrlsProjectionBuilder($statusResolver, $app->make(RouteDictionary::class)),
            ]);
        });
    }

    /**
     * @return list<class-string>
     */
    public function provides(): array
    {
        return [
            ProjectionRegistry::class,
        ];
    }
}
