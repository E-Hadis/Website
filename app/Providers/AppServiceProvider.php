<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Policies\AdminPolicy;
use App\Policies\ContributionPolicy;
use App\Policies\EditorialPolicy;
use App\Services\ContributorService;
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
use App\Services\ReadModel\DatabaseSnapshotRecovery;
use App\Services\ReadModel\ProjectionRegistry;
use App\Services\ReadModel\SnapshotRecoveryInterface;
use App\Services\Slug\RouteDictionary;
use App\Services\Slug\SlugTargetStatusResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SnapshotRecoveryInterface::class, DatabaseSnapshotRecovery::class);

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

        $this->app->afterResolving(ImportPipeline::class, static function (ImportPipeline $pipeline): void {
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
        });
    }

    public function boot(): void
    {
        RateLimiter::for('login', static function (Request $request): Limit {
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute(10)->by($email.'|'.$request->ip());
        });

        Gate::define('contribution.submit', static fn (User $user, ?int $localeId = null): bool => (new ContributionPolicy)->submit($user, $localeId));
        Gate::define('contribution.vote', static fn (User $user, ?int $localeId = null): bool => (new ContributionPolicy)->vote($user, $localeId));
        Gate::define('editorial.reviewLanguage', static fn (User $user, ?int $localeId = null): bool => (new EditorialPolicy)->reviewLanguage($user, $localeId));
        Gate::define('editorial.reviewScholar', static fn (User $user, ?int $workId = null): bool => (new EditorialPolicy)->reviewScholar($user, $workId));
        Gate::define('editorial.moderate', static fn (User $user): bool => (new EditorialPolicy)->moderate($user));
        Gate::define('admin.manage', static fn (User $user): bool => (new AdminPolicy)->manage($user));
    }
}
