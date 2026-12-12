<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class MeasuredResponse
{
    /**
     * @param  TestResponse<Response>  $response
     */
    public function __construct(
        public TestResponse $response,
        public QueryReport $sql,
        public RedisReport $redis,
        public TypesenseReport $typesense,
    ) {}
}
