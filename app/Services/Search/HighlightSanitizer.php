<?php

declare(strict_types=1);

namespace App\Services\Search;

final class HighlightSanitizer
{
    /**
     * XSS-safe highlight sanitizer: escapes ALL HTML except Typesense <mark>...</mark> tags (§7.2, TASK-0504).
     */
    public function sanitize(string $rawSnippet): string
    {
        $openPlaceholder = '__EHADIS_MARK_OPEN__';
        $closePlaceholder = '__EHADIS_MARK_CLOSE__';

        $protected = str_replace(['<mark>', '</mark>'], [$openPlaceholder, $closePlaceholder], $rawSnippet);
        $escaped = htmlspecialchars($protected, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return str_replace([$openPlaceholder, $closePlaceholder], ['<mark>', '</mark>'], $escaped);
    }
}
