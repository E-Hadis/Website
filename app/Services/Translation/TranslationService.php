<?php

declare(strict_types=1);

namespace App\Services\Translation;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class TranslationService
{
    /**
     * Publish an imported/licensed translation revision idempotently through the single canonical write path (§5.1).
     * Identical content_hash re-imports emit zero new revisions and zero spurious outbox events.
     *
     * @param  array{
     *     hadith_text_id?: ?int,
     *     verse_text_id?: ?int,
     *     edition_id: int,
     *     locale_id: int,
     *     text: string,
     *     source_text_hash: string,
     *     source_locale?: string,
     *     origin?: string,
     *     license_id: int,
     *     translator_person_id?: ?int,
     *     citation_id?: ?int
     * }  $data
     * @return array{target_id: int, revision_id: int, publication_version: int, changed: bool}
     */
    public function publishImported(array $data): array
    {
        $hadithTextId = $data['hadith_text_id'] ?? null;
        $verseTextId = $data['verse_text_id'] ?? null;

        if (($hadithTextId === null && $verseTextId === null) || ($hadithTextId !== null && $verseTextId !== null)) {
            throw new InvalidArgumentException('Exactly one of hadith_text_id or verse_text_id must be provided.');
        }

        $text = trim($data['text']);
        if ($text === '') {
            throw new InvalidArgumentException('Translation text cannot be empty.');
        }

        $contentHash = hash('sha256', $text);
        $conn = DB::connection('pgsql_direct');

        return $conn->transaction(function () use ($conn, $hadithTextId, $verseTextId, $data, $text, $contentHash): array {
            $targetQuery = $conn->table('translation_targets')
                ->where('edition_id', $data['edition_id']);

            if ($verseTextId !== null) {
                $targetQuery->where('verse_text_id', $verseTextId);
            } else {
                $targetQuery->where('hadith_text_id', $hadithTextId);
            }

            $targetId = (int) ($targetQuery->value('id') ?? 0);
            if ($targetId === 0) {
                $targetId = (int) $conn->table('translation_targets')->insertGetId([
                    'hadith_text_id' => $hadithTextId,
                    'verse_text_id' => $verseTextId,
                    'locale_id' => $data['locale_id'],
                    'edition_id' => $data['edition_id'],
                ]);
            }

            $pub = $conn->table('translation_publications as tp')
                ->join('translation_revisions as tr', 'tr.id', '=', 'tp.current_revision_id')
                ->where('tp.target_id', $targetId)
                ->first(['tp.id', 'tp.current_revision_id', 'tp.publication_version', 'tr.content_hash']);

            if ($pub !== null && hash_equals((string) $pub->content_hash, $contentHash)) {
                return [
                    'target_id' => $targetId,
                    'revision_id' => (int) $pub->current_revision_id,
                    'publication_version' => (int) $pub->publication_version,
                    'changed' => false,
                ];
            }

            $revisionId = (int) $conn->table('translation_revisions')->insertGetId([
                'target_id' => $targetId,
                'parent_revision_id' => $pub !== null ? (int) $pub->current_revision_id : null,
                'text' => $text,
                'content_hash' => $contentHash,
                'source_text_hash' => $data['source_text_hash'],
                'source_locale' => $data['source_locale'] ?? 'ar',
                'origin' => $data['origin'] ?? 'import',
                'author_user_id' => null,
                'translator_person_id' => $data['translator_person_id'] ?? null,
                'license_id' => $data['license_id'],
                'citation_id' => $data['citation_id'] ?? null,
            ]);

            if ($pub === null) {
                $conn->table('translation_publications')->insert([
                    'target_id' => $targetId,
                    'current_revision_id' => $revisionId,
                    'publication_version' => 1,
                ]);
                $pubVersion = 1;
            } else {
                $pubVersion = ((int) $pub->publication_version) + 1;
                $conn->table('translation_publications')
                    ->where('id', (int) $pub->id)
                    ->update([
                        'current_revision_id' => $revisionId,
                        'publication_version' => $pubVersion,
                        'approved_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            return [
                'target_id' => $targetId,
                'revision_id' => $revisionId,
                'publication_version' => $pubVersion,
                'changed' => true,
            ];
        });
    }

    /**
     * Publish a community-approved translation revision (20+AI) through the canonical write path (TASK-0604).
     *
     * @return array{target_id: int, revision_id: int, publication_version: int}
     */
    public function publishCommunityRevision(
        int $targetId,
        string $text,
        int $authorUserId,
        string $origin = 'human',
        ?int $licenseId = null,
    ): array {
        $trimmed = trim($text);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Translation text cannot be empty.');
        }

        $conn = DB::connection('pgsql_direct');
        $pub = $conn->table('translation_publications')
            ->where('target_id', $targetId)
            ->first(['id', 'current_revision_id', 'publication_version']);

        $resolvedLicenseId = $licenseId ?? (int) ($conn->table('licenses')->orderBy('id')->value('id') ?? 0);
        $sourceTextHash = hash('sha256', "target:{$targetId}");
        if ($pub !== null) {
            $prevRev = $conn->table('translation_revisions')
                ->where('id', (int) $pub->current_revision_id)
                ->first(['source_text_hash', 'license_id']);
            if ($prevRev !== null) {
                $sourceTextHash = (string) $prevRev->source_text_hash;
                if ($licenseId === null && $prevRev->license_id !== null) {
                    $resolvedLicenseId = (int) $prevRev->license_id;
                }
            }
        }

        $revisionId = (int) $conn->table('translation_revisions')->insertGetId([
            'target_id' => $targetId,
            'parent_revision_id' => $pub !== null ? (int) $pub->current_revision_id : null,
            'text' => $trimmed,
            'content_hash' => hash('sha256', $trimmed),
            'source_text_hash' => $sourceTextHash,
            'source_locale' => 'ar',
            'origin' => $origin,
            'author_user_id' => $authorUserId,
            'translator_person_id' => null,
            'license_id' => $resolvedLicenseId,
            'citation_id' => null,
        ]);

        if ($pub === null) {
            $conn->table('translation_publications')->insert([
                'target_id' => $targetId,
                'current_revision_id' => $revisionId,
                'publication_version' => 1,
            ]);
            $pubVersion = 1;
        } else {
            $pubVersion = ((int) $pub->publication_version) + 1;
            $conn->table('translation_publications')
                ->where('id', (int) $pub->id)
                ->update([
                    'current_revision_id' => $revisionId,
                    'publication_version' => $pubVersion,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        return [
            'target_id' => $targetId,
            'revision_id' => $revisionId,
            'publication_version' => $pubVersion,
        ];
    }
}
