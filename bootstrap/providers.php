<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\ImportServiceProvider;
use App\Providers\ProjectionServiceProvider;
use App\Providers\SearchServiceProvider;

return [
    AppServiceProvider::class,
    ProjectionServiceProvider::class,
    ImportServiceProvider::class,
    SearchServiceProvider::class,
];
