<?php

declare(strict_types=1);

namespace App\Console\Commands\Seo;

use App\Services\Seo\SitemapBuilder;
use Illuminate\Console\Command;

final class SitemapBuildCommand extends Command
{
    protected $signature = 'ehadis:sitemap:build {--base-url= : Optional base URL override}';

    protected $description = 'Build sharded XML sitemaps for published canonical URLs (0 SQL at runtime)';

    public function handle(SitemapBuilder $builder): int
    {
        $base = $this->option('base-url');
        $res = $builder->build(is_string($base) && $base !== '' ? $base : null);

        $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
