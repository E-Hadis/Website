<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\SearchIndexState;
use Illuminate\Support\Facades\DB;

final class TypesenseSchemaManager
{
    public function __construct(
        private readonly TypesenseClient $client,
    ) {}

    public function aliasName(string $family, string $locale): string
    {
        return $family.'_'.strtolower(trim($locale));
    }

    public function collectionName(string $family, string $locale, int $generation): string
    {
        return $this->aliasName($family, $locale).'_v'.$generation;
    }

    /**
     * Build Typesense 30.2 collection schema with locale-aware tokenization and role/edition/grade facet fields (§7.1).
     *
     * @return array<string, mixed>
     */
    public function schemaFor(string $family, string $locale, int $generation): array
    {
        $tsLocale = match (strtolower($locale)) {
            'ar' => 'ar',
            'tr' => 'tr',
            default => '',
        };

        $textField = static function (string $name, bool $optional = false) use ($tsLocale): array {
            $field = ['name' => $name, 'type' => 'string', 'optional' => $optional];
            if ($tsLocale !== '') {
                $field['locale'] = $tsLocale;
            }

            return $field;
        };

        return [
            'name' => $this->collectionName($family, $locale, $generation),
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'entity_type', 'type' => 'string', 'facet' => true],
                ['name' => 'entity_id', 'type' => 'int64'],
                ['name' => 'public_id', 'type' => 'string'],
                ['name' => 'locale', 'type' => 'string', 'facet' => true],
                $textField('title'),
                $textField('body'),
                $textField('normalized_body', true),
                ['name' => 'exact_number', 'type' => 'string', 'optional' => true, 'facet' => true],
                ['name' => 'grade_codes', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'classification_codes', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'work_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'author_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'narrator_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'companion_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'topic_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'surah_number', 'type' => 'int32', 'facet' => true, 'optional' => true],
                ['name' => 'verse_number', 'type' => 'int32', 'optional' => true],
                ['name' => 'edition_ids', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'content_locales', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'has_isnad', 'type' => 'bool', 'facet' => true, 'optional' => true],
                ['name' => 'popularity_score', 'type' => 'int32'],
                ['name' => 'updated_at_ts', 'type' => 'int64'],
            ],
            'default_sorting_field' => 'popularity_score',
            'token_separators' => ['-', ':', '/', '.'],
        ];
    }

    public function ensureActiveGeneration(string $family, string $locale): SearchIndexState
    {
        $conn = DB::connection('pgsql_direct');
        $existing = SearchIndexState::on('pgsql_direct')
            ->where('index_family', $family)
            ->where('locale_code', $locale)
            ->where('status', 'active')
            ->first();

        if ($existing instanceof SearchIndexState) {
            if ($this->client->getCollection($existing->collection_name) === null) {
                $this->client->createCollection($this->schemaFor($family, $locale, $existing->generation));
                $this->client->upsertAlias($existing->alias_name, $existing->collection_name);
            }

            return $existing;
        }

        $generation = 1;
        $alias = $this->aliasName($family, $locale);
        $collection = $this->collectionName($family, $locale, $generation);

        $this->client->createCollection($this->schemaFor($family, $locale, $generation));
        $this->client->upsertAlias($alias, $collection);

        $id = (int) $conn->table('search_index_state')->insertGetId([
            'index_family' => $family,
            'locale_code' => $locale,
            'generation' => $generation,
            'collection_name' => $collection,
            'alias_name' => $alias,
            'outbox_watermark' => (int) ($conn->table('outbox_events')->max('id') ?? 0),
            'status' => 'active',
            'doc_count' => 0,
            'activated_at' => now(),
        ]);

        /** @var SearchIndexState $state */
        $state = SearchIndexState::on('pgsql_direct')->findOrFail($id);

        return $state;
    }
}
