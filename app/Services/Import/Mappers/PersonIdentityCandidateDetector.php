<?php

declare(strict_types=1);

namespace App\Services\Import\Mappers;

use Illuminate\Support\Facades\DB;

/**
 * Detects potential cross-table (rawis vs alems) identity matches by normalized name (+ optional death year)
 * and records them ONLY as pending rows in person_identity_candidates (never auto-merges, §4.1.1 & §4.3).
 */
class PersonIdentityCandidateDetector
{
    public function detectRawiAlemCandidates(int $sourceId): int
    {
        $conn = DB::connection('pgsql_direct');

        $matches = $conn->select(<<<'SQL'
            SELECT
                LEAST(im_r.target_id, im_a.target_id) AS person_a_id,
                GREATEST(im_r.target_id, im_a.target_id) AS person_b_id,
                pn_r.normalized_name,
                p_r.death_date_summary AS rawi_death,
                p_a.death_date_summary AS alem_death
            FROM import_mappings im_r
            JOIN person_names pn_r
              ON pn_r.person_id = im_r.target_id AND pn_r.name_type = 'primary'
            JOIN persons p_r ON p_r.id = im_r.target_id
            JOIN person_names pn_a
              ON pn_a.normalized_name = pn_r.normalized_name AND pn_a.name_type = 'primary'
            JOIN import_mappings im_a
              ON im_a.target_id = pn_a.person_id
             AND im_a.source_id = im_r.source_id
             AND im_a.source_table = 'alems'
             AND im_a.target_type = 'person'
            JOIN persons p_a ON p_a.id = im_a.target_id
            WHERE im_r.source_id = ?
              AND im_r.source_table = 'rawis'
              AND im_r.target_type = 'person'
              AND im_r.target_id <> im_a.target_id
        SQL, [$sourceId]);

        $created = 0;
        foreach ($matches as $m) {
            $sameDeath = $m->rawi_death !== null && $m->alem_death !== null && $m->rawi_death === $m->alem_death;
            $confidence = $sameDeath ? '0.8500' : '0.5000';

            $evidence = [
                'match_type' => 'rawis_alems_normalized_name',
                'normalized_name' => (string) $m->normalized_name,
                'death_year_match' => $sameDeath,
            ];

            $inserted = $conn->table('person_identity_candidates')->insertOrIgnore([
                'person_a_id' => (int) $m->person_a_id,
                'person_b_id' => (int) $m->person_b_id,
                'confidence' => $confidence,
                'evidence' => json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'decision' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted > 0) {
                $created++;
            }
        }

        return $created;
    }
}
