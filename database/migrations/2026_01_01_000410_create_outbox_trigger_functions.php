<?php

declare(strict_types=1);

use App\Support\Outbox\OutboxTriggerInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, array{aggregate_type: string, id_column: string}> */
    private const CANONICAL_TABLES = [
        'locales' => ['aggregate_type' => 'locale', 'id_column' => 'id'],
        'licenses' => ['aggregate_type' => 'license', 'id_column' => 'id'],
        'data_sources' => ['aggregate_type' => 'data_source', 'id_column' => 'id'],
        'attribution_records' => ['aggregate_type' => 'attribution', 'id_column' => 'id'],
        'persons' => ['aggregate_type' => 'person', 'id_column' => 'id'],
        'person_names' => ['aggregate_type' => 'person', 'id_column' => 'person_id'],
        'person_roles' => ['aggregate_type' => 'person', 'id_column' => 'person_id'],
        'works' => ['aggregate_type' => 'work', 'id_column' => 'id'],
        'work_titles' => ['aggregate_type' => 'work', 'id_column' => 'work_id'],
        'work_editions' => ['aggregate_type' => 'work', 'id_column' => 'work_id'],
        'work_authors' => ['aggregate_type' => 'work', 'id_column' => 'work_id'],
        'edition_contributors' => ['aggregate_type' => 'work_edition', 'id_column' => 'edition_id'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ehadis_extract_row_refs(row_data JSONB)
RETURNS JSONB AS $$
BEGIN
    RETURN jsonb_strip_nulls(jsonb_build_object(
        'id', row_data -> 'id',
        'code', row_data -> 'code',
        'key', row_data -> 'key',
        'locale_id', row_data -> 'locale_id',
        'primary_language_id', row_data -> 'primary_language_id',
        'person_id', row_data -> 'person_id',
        'work_id', row_data -> 'work_id',
        'edition_id', row_data -> 'edition_id',
        'data_source_id', row_data -> 'data_source_id',
        'license_id', row_data -> 'license_id',
        'target_type', row_data -> 'target_type',
        'target_id', row_data -> 'target_id',
        'enabled', row_data -> 'enabled',
        'trust_status', row_data -> 'trust_status',
        'rights_state', row_data -> 'rights_state',
        'identity_state', row_data -> 'identity_state',
        'publication_state', row_data -> 'publication_state',
        'state', row_data -> 'state',
        'review_state', row_data -> 'review_state'
    ));
END;
$$ LANGUAGE plpgsql IMMUTABLE;

CREATE OR REPLACE FUNCTION ehadis_emit_outbox_batch(
    p_table_name TEXT,
    p_op TEXT,
    p_aggregate_type TEXT,
    p_agg_ids BIGINT[],
    p_old_refs JSONB,
    p_new_refs JSONB
)
RETURNS VOID AS $$
DECLARE
    inserted_ids BIGINT[];
    chunk_size CONSTANT INT := 500;
    total_len INT;
    idx INT := 1;
    slice_ids BIGINT[];
    slice_old JSONB;
    slice_new JSONB;
    ev_id BIGINT;
BEGIN
    total_len := COALESCE(array_length(p_agg_ids, 1), 0);
    IF total_len = 0 THEN
        RETURN;
    END IF;

    WHILE idx <= total_len LOOP
        slice_ids := p_agg_ids[idx : LEAST(idx + chunk_size - 1, total_len)];

        SELECT COALESCE(jsonb_agg(elem), '[]'::jsonb) INTO slice_old
        FROM (
            SELECT elem FROM jsonb_array_elements(COALESCE(p_old_refs, '[]'::jsonb)) WITH ORDINALITY AS t(elem, ord)
            WHERE ord >= idx AND ord <= LEAST(idx + chunk_size - 1, total_len)
        ) sub_old;

        SELECT COALESCE(jsonb_agg(elem), '[]'::jsonb) INTO slice_new
        FROM (
            SELECT elem FROM jsonb_array_elements(COALESCE(p_new_refs, '[]'::jsonb)) WITH ORDINALITY AS t(elem, ord)
            WHERE ord >= idx AND ord <= LEAST(idx + chunk_size - 1, total_len)
        ) sub_new;

        INSERT INTO outbox_events (
            event_type,
            aggregate_type,
            aggregate_id,
            aggregate_revision,
            payload,
            occurred_at
        )
        VALUES (
            format('canonical.%s.changed', p_table_name),
            p_aggregate_type,
            slice_ids[1],
            1,
            jsonb_build_object(
                'txid', txid_current(),
                'op', p_op,
                'table', p_table_name,
                'entity_ids', to_jsonb(slice_ids),
                'affected_old_refs', slice_old,
                'affected_new_refs', slice_new
            ),
            now()
        )
        RETURNING id INTO ev_id;

        INSERT INTO outbox_sink_states (outbox_event_id, sink_name, state, updated_at)
        VALUES
            (ev_id, 'snapshot', 'pending', now()),
            (ev_id, 'redis', 'pending', now());

        idx := idx + chunk_size;
    END LOOP;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION ehadis_capture_outbox_insert()
RETURNS TRIGGER AS $$
DECLARE
    agg_type TEXT := TG_ARGV[0];
    id_col TEXT := TG_ARGV[1];
    agg_ids BIGINT[];
    new_refs JSONB;
BEGIN
    SELECT
        array_agg(COALESCE((to_jsonb(n) ->> id_col)::bigint, (to_jsonb(n) ->> 'id')::bigint)),
        COALESCE(jsonb_agg(ehadis_extract_row_refs(to_jsonb(n))), '[]'::jsonb)
    INTO agg_ids, new_refs
    FROM new_rows n;

    PERFORM ehadis_emit_outbox_batch(TG_TABLE_NAME, 'INSERT', agg_type, agg_ids, '[]'::jsonb, new_refs);
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION ehadis_capture_outbox_update()
RETURNS TRIGGER AS $$
DECLARE
    agg_type TEXT := TG_ARGV[0];
    id_col TEXT := TG_ARGV[1];
    agg_ids BIGINT[];
    old_refs JSONB;
    new_refs JSONB;
BEGIN
    SELECT
        array_agg(COALESCE((to_jsonb(n) ->> id_col)::bigint, (to_jsonb(n) ->> 'id')::bigint)),
        COALESCE(jsonb_agg(ehadis_extract_row_refs(to_jsonb(n))), '[]'::jsonb)
    INTO agg_ids, new_refs
    FROM new_rows n;

    SELECT COALESCE(jsonb_agg(ehadis_extract_row_refs(to_jsonb(o))), '[]'::jsonb)
    INTO old_refs
    FROM old_rows o;

    PERFORM ehadis_emit_outbox_batch(TG_TABLE_NAME, 'UPDATE', agg_type, agg_ids, old_refs, new_refs);
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION ehadis_capture_outbox_delete()
RETURNS TRIGGER AS $$
DECLARE
    agg_type TEXT := TG_ARGV[0];
    id_col TEXT := TG_ARGV[1];
    agg_ids BIGINT[];
    old_refs JSONB;
BEGIN
    SELECT
        array_agg(COALESCE((to_jsonb(o) ->> id_col)::bigint, (to_jsonb(o) ->> 'id')::bigint)),
        COALESCE(jsonb_agg(ehadis_extract_row_refs(to_jsonb(o))), '[]'::jsonb)
    INTO agg_ids, old_refs
    FROM old_rows o;

    PERFORM ehadis_emit_outbox_batch(TG_TABLE_NAME, 'DELETE', agg_type, agg_ids, old_refs, '[]'::jsonb);
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;
SQL);

        foreach (self::CANONICAL_TABLES as $table => $spec) {
            OutboxTriggerInstaller::install($table, $spec['aggregate_type'], $spec['id_column']);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CANONICAL_TABLES) as $table) {
            OutboxTriggerInstaller::uninstall($table);
        }

        DB::unprepared(<<<'SQL'
DROP FUNCTION IF EXISTS ehadis_capture_outbox_delete();
DROP FUNCTION IF EXISTS ehadis_capture_outbox_update();
DROP FUNCTION IF EXISTS ehadis_capture_outbox_insert();
DROP FUNCTION IF EXISTS ehadis_emit_outbox_batch(TEXT, TEXT, TEXT, BIGINT[], JSONB, JSONB);
DROP FUNCTION IF EXISTS ehadis_extract_row_refs(JSONB);
SQL);
    }
};
