<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\AuditService;
use App\Services\Cache\CdnPurger;
use App\Services\Slug\SlugTargetStatusResolver;
use App\Services\Slug\UrlBuilder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class WithdrawalService
{
    /** @var array<string, array{table: string, state_column: string, withdrawn_value: string, restored_value: string}> */
    private const ENTITY_MAP = [
        'hadith' => ['table' => 'hadiths', 'state_column' => 'state', 'withdrawn_value' => 'withdrawn', 'restored_value' => 'published'],
        'work' => ['table' => 'works', 'state_column' => 'publication_state', 'withdrawn_value' => 'withdrawn', 'restored_value' => 'published'],
        'person' => ['table' => 'persons', 'state_column' => 'identity_state', 'withdrawn_value' => 'withdrawn', 'restored_value' => 'verified'],
        'topic' => ['table' => 'topics', 'state_column' => 'state', 'withdrawn_value' => 'withdrawn', 'restored_value' => 'active'],
        'media_asset' => ['table' => 'media_assets', 'state_column' => 'rights_state', 'withdrawn_value' => 'withdrawn', 'restored_value' => 'verified_mirror'],
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly CdnPurger $cdnPurger,
        private readonly UrlBuilder $urlBuilder,
    ) {}

    /**
     * Atomically withdraw an entity (tombstone, never physical DELETE — §4.1, §6.4.1),
     * record an immutable audit event, touch linked slugs so outbox invalidates resolvers,
     * and trigger immediate CDN purge.
     *
     * @return array{entity_type: string, entity_id: int, state: string, purged_urls: list<string>, cdn_ok: bool}
     */
    public function withdraw(string $entityType, int $entityId, string $reason, ?int $actorUserId = null): array
    {
        $spec = self::ENTITY_MAP[$entityType] ?? null;
        if ($spec === null) {
            throw new InvalidArgumentException("Unsupported withdrawal entity type [{$entityType}].");
        }

        $conn = DB::connection('pgsql_direct');
        $urls = [];

        $conn->transaction(function () use ($conn, $spec, $entityType, $entityId, $reason, $actorUserId, &$urls): void {
            $updated = $conn->table($spec['table'])
                ->where('id', $entityId)
                ->update([$spec['state_column'] => $spec['withdrawn_value']]);

            if ($updated === 0) {
                throw new InvalidArgumentException("Entity [{$entityType}:{$entityId}] not found.");
            }

            // Collect localized URLs & touch localized_slugs so outbox triggers slug resolver tombstone.
            $fkCol = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[$entityType] ?? null;
            if ($fkCol !== null) {
                $slugRows = $conn->table('localized_slugs as ls')
                    ->join('locales as l', 'l.id', '=', 'ls.locale_id')
                    ->where('ls.'.$fkCol, $entityId)
                    ->get(['ls.id', 'ls.slug', 'l.code as locale']);

                $baseUrl = (string) config('cdn.base_url', 'https://e-hadis.net');
                foreach ($slugRows as $sr) {
                    $urls[] = $baseUrl.$this->urlBuilder->buildWithSlug((string) $sr->locale, $entityType, (string) $sr->slug);
                }

                if ($slugRows->isNotEmpty()) {
                    $conn->table('localized_slugs')
                        ->where($fkCol, $entityId)
                        ->update(['slug' => DB::raw('slug')]);
                }
            }

            $this->audit->record(
                actorType: $actorUserId !== null ? 'user' : 'cli',
                actorUserId: $actorUserId,
                action: 'content.withdrawn',
                targetType: $entityType,
                targetId: $entityId,
                metadata: ['reason' => $reason, 'purged_url_count' => count($urls)],
            );
        });

        $purgeRes = $this->cdnPurger->purge($urls, ["{$entityType}:{$entityId}"]);

        return [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'state' => $spec['withdrawn_value'],
            'purged_urls' => $urls,
            'cdn_ok' => $purgeRes['ok'],
        ];
    }

    /**
     * Restore a previously withdrawn entity back to its publishable state (authorized rollback path).
     */
    public function restore(string $entityType, int $entityId, string $reason, ?int $actorUserId = null): void
    {
        $spec = self::ENTITY_MAP[$entityType] ?? null;
        if ($spec === null) {
            throw new InvalidArgumentException("Unsupported restore entity type [{$entityType}].");
        }

        $conn = DB::connection('pgsql_direct');
        $conn->transaction(function () use ($conn, $spec, $entityType, $entityId, $reason, $actorUserId): void {
            $conn->table($spec['table'])
                ->where('id', $entityId)
                ->update([$spec['state_column'] => $spec['restored_value']]);

            $fkCol = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[$entityType] ?? null;
            if ($fkCol !== null) {
                $conn->table('localized_slugs')
                    ->where($fkCol, $entityId)
                    ->update(['slug' => DB::raw('slug')]);
            }

            $this->audit->record(
                actorType: $actorUserId !== null ? 'user' : 'cli',
                actorUserId: $actorUserId,
                action: 'content.restored',
                targetType: $entityType,
                targetId: $entityId,
                metadata: ['reason' => $reason],
            );
        });
    }
}
