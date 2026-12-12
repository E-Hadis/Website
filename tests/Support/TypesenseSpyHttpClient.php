<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\Psr18Client;

final class TypesenseSpyHttpClient implements ClientInterface
{
    public function __construct(
        private readonly Psr18Client $inner = new Psr18Client,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        TypesenseSpy::recordCall(
            $request->getMethod(),
            (string) $request->getUri(),
            'typesense-sdk',
        );

        return $this->inner->sendRequest($request);
    }
}
