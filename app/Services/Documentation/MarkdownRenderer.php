<?php

declare(strict_types=1);

namespace App\Services\Documentation;

use Illuminate\Support\Str;

final class MarkdownRenderer
{
    /**
     * Parse YAML-style front matter and render safe CommonMark HTML + heading TOC.
     *
     * @return array{
     *     front_matter: array<string, string>,
     *     html: string,
     *     plain_text: string,
     *     toc: list<array{level: int, text: string, anchor: string}>
     * }
     */
    public function render(string $markdown): array
    {
        $frontMatter = [];
        $body = $markdown;

        if (preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n(.*)\z/s', $markdown, $matches) === 1) {
            foreach (preg_split('/\r?\n/', $matches[1]) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                if (str_contains($trimmed, ':')) {
                    [$key, $val] = explode(':', $trimmed, 2);
                    $frontMatter[trim($key)] = trim($val, " \t\"'");
                }
            }
            $body = $matches[2];
        }

        // Strict CommonMark render: strips raw HTML (<script>, <iframe>, etc.) and blocks javascript:/data: URLs.
        $html = Str::markdown($body, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        // Defense-in-depth strip for any stray event handlers.
        $html = preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;

        // Extract headings and inject stable anchor IDs for TOC navigation.
        $toc = [];
        $usedAnchors = [];
        $html = preg_replace_callback(
            '/<h([1-4])>(.*?)<\/h\1>/is',
            static function (array $m) use (&$toc, &$usedAnchors): string {
                $level = (int) $m[1];
                $inner = $m[2];
                $plain = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $baseAnchor = Str::slug($plain) ?: 'section-'.(count($toc) + 1);
                $anchor = $baseAnchor;
                $suffix = 2;
                while (isset($usedAnchors[$anchor])) {
                    $anchor = $baseAnchor.'-'.$suffix;
                    $suffix++;
                }
                $usedAnchors[$anchor] = true;

                $toc[] = [
                    'level' => $level,
                    'text' => $plain,
                    'anchor' => $anchor,
                ];

                return "<h{$level} id=\"{$anchor}\">{$inner}</h{$level}>";
            },
            $html
        ) ?? $html;

        $plainText = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

        return [
            'front_matter' => $frontMatter,
            'html' => $html,
            'plain_text' => $plainText,
            'toc' => $toc,
        ];
    }
}
