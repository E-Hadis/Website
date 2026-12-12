<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

trait UsesCommittedDatabase
{
    protected function resetCommittedDatabase(): void
    {
        $tables = $this->listTruncatablePublicTables();

        if ($tables === []) {
            return;
        }

        $quoted = array_map(
            static fn (string $table): string => '"'.str_replace('"', '""', $table).'"',
            $tables,
        );

        DB::connection('pgsql_direct')->statement(
            'TRUNCATE TABLE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE'
        );
    }

    /**
     * @return array<int, string>
     */
    private function listTruncatablePublicTables(): array
    {
        $rows = DB::connection('pgsql_direct')->select(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'migrations' ORDER BY tablename"
        );

        $tables = [];
        foreach ($rows as $row) {
            if (is_object($row) && isset($row->tablename) && is_string($row->tablename)) {
                $tables[] = $row->tablename;
            }
        }

        return $tables;
    }
}
