<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Search\HighlightSanitizer;
use App\Services\Search\SearchPath;
use App\Services\Search\SearchQuery;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SearchPathTest extends TestCase
{
    public function test_parses_and_canonicalizes_24_key_grammar_with_unicode_and_order_independent_cache_key(): void
    {
        $path = new SearchPath;

        // Out-of-order filters in Turkish localized segments
        $q1 = $path->parse('tr', 'namaz/sayfa/2/derece/sahih,hasen/tur/hadith/limit/30');
        $q2 = $path->parse('tr', 'namaz/tur/hadith/derece/hasen,sahih/limit/30/sayfa/2');

        $this->assertSame('namaz', $q1->term);
        $this->assertSame(['hadith'], $q1->filters['type']);
        $this->assertSame(['hasen', 'sahih'], $q1->filters['grade']);
        $this->assertSame(2, $q1->page);
        $this->assertSame(30, $q1->perPage);

        // Order-independent canonical cache key
        $this->assertSame($q1->cacheKey(1), $q2->cacheKey(1));
        $this->assertNotSame($q1->cacheKey(1), $q1->cacheKey(2));

        // Canonical URL emits keys in exact 24-key canonical order
        $built = $path->build($q1);
        $this->assertSame('/tr/ara/namaz/tur/hadith/derece/hasen,sahih/sayfa/2/limit/30', $built);
        $this->assertSame($built, $path->build($q2));
    }

    public function test_base64url_roundtrip_for_slash_and_tilde_terms_and_arabic_unicode(): void
    {
        $path = new SearchPath;

        $slashTerm = '1/2 kitab';
        $encodedSlash = $path->encodeTerm($slashTerm);
        $this->assertStringStartsWith('~', $encodedSlash);
        $this->assertSame($slashTerm, $path->decodeTerm($encodedSlash));

        $qSlash = $path->parse('en', $encodedSlash.'/type/hadith');
        $this->assertSame($slashTerm, $qSlash->term);
        $this->assertSame('/en/search/'.$encodedSlash.'/type/hadith', $path->build($qSlash));

        $tildeTerm = '~test';
        $encodedTilde = $path->encodeTerm($tildeTerm);
        $this->assertStringStartsWith('~', $encodedTilde);
        $this->assertSame($tildeTerm, $path->decodeTerm($encodedTilde));

        // Arabic Unicode round-trip
        $arQuery = new SearchQuery(locale: 'ar', term: 'الصلاة', filters: ['grade' => ['sahih']]);
        $arUrl = $path->build($arQuery);
        $tail = substr($arUrl, strlen('/ar/search/'));
        $parsedAr = $path->parse('ar', $tail);
        $this->assertSame('الصلاة', $parsedAr->term);
        $this->assertSame(['sahih'], $parsedAr->filters['grade']);
    }

    public function test_rejects_traversal_double_encoding_excessive_limit_and_unknown_keys(): void
    {
        $path = new SearchPath;

        $invalidTails = [
            'namaz/../etc',
            'namaz/%252F/tur/hadith',
            'namaz/limit/51',
            'namaz/bilinmeyen/deger',
            'namaz/derece',
            str_repeat('a', SearchPath::MAX_URL_BYTES + 1),
        ];

        foreach ($invalidTails as $tail) {
            try {
                $path->parse('tr', $tail);
                $this->fail("Expected InvalidArgumentException for tail: {$tail}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_highlight_sanitizer_preserves_mark_and_escapes_xss(): void
    {
        $sanitizer = new HighlightSanitizer;
        $raw = '<script>alert(1)</script> Bu <mark>namaz</mark> <b>kalın</b> ve <mark>oruç</mark>';
        $safe = $sanitizer->sanitize($raw);

        $this->assertStringNotContainsString('<script>', $safe);
        $this->assertStringNotContainsString('<b>', $safe);
        $this->assertStringContainsString('&lt;script&gt;', $safe);
        $this->assertStringContainsString('<mark>namaz</mark>', $safe);
        $this->assertStringContainsString('<mark>oruç</mark>', $safe);
    }
}
