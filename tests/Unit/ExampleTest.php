<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Fixtures\FixtureFactory;

class ExampleTest extends TestCase
{
    public function test_fixture_factory_provides_multilingual_sample(): void
    {
        $verse = FixtureFactory::sampleMultilingualVerse();

        $this->assertArrayHasKey('ar', $verse);
        $this->assertArrayHasKey('tr', $verse);
        $this->assertArrayHasKey('la', $verse);
        $this->assertNotEmpty($verse['ar']);
    }
}
