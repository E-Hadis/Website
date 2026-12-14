<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Search\HighlightSanitizer;
use App\Services\Search\SearchDocumentBuilder;
use App\Services\Search\SearchPath;
use App\Services\Search\SearchReindexService;
use App\Services\Search\SearchService;
use App\Services\Search\TypesenseClient;
use App\Services\Search\TypesenseIndexer;
use App\Services\Search\TypesenseSchemaManager;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Lazy-loaded search service provider: only booted on requests or commands that actually touch search.
 * Keeps TypesenseClient and SearchService as Octane-safe singletons for persistent HTTP keep-alive.
 */
final class SearchServiceProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton(TypesenseClient::class);
        $this->app->singleton(HighlightSanitizer::class);
        $this->app->singleton(SearchPath::class);
        $this->app->singleton(TypesenseSchemaManager::class);
        $this->app->singleton(TypesenseIndexer::class);
        $this->app->singleton(SearchDocumentBuilder::class);
        $this->app->singleton(SearchService::class);
        $this->app->singleton(SearchReindexService::class);
    }

    /**
     * @return list<class-string>
     */
    public function provides(): array
    {
        return [
            TypesenseClient::class,
            HighlightSanitizer::class,
            SearchPath::class,
            TypesenseSchemaManager::class,
            TypesenseIndexer::class,
            SearchDocumentBuilder::class,
            SearchService::class,
            SearchReindexService::class,
        ];
    }
}
