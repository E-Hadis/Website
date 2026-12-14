<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

final class Phase8SecurityAuditTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_global_security_headers_are_applied_to_public_responses(): void
    {
        $res = $this->get('/_health/live');
        $res->assertStatus(200);
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options', 'DENY');
        $res->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $res->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('camera=()', (string) $res->headers->get('Permissions-Policy'));
    }

    public function test_audit_events_table_is_strictly_append_only(): void
    {
        $conn = DB::connection('pgsql_direct');
        $id = (int) $conn->table('audit_events')->insertGetId([
            'event_uuid' => (string) Str::uuid(),
            'actor_type' => 'system',
            'action' => 'phase8.security_audit_probe',
            'target_type' => 'system',
            'target_id' => 0,
            'metadata_json' => json_encode(['probe' => true], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);

        try {
            $conn->table('audit_events')->where('id', $id)->update(['action' => 'tampered']);
            $this->fail('Expected audit_events UPDATE to be blocked by append-only trigger.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $conn->table('audit_events')->where('id', $id)->delete();
            $this->fail('Expected audit_events DELETE to be blocked by append-only trigger.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_docs_build_and_sitemap_build_ci_gates_pass(): void
    {
        $this->artisan('ehadis:docs:build')->assertExitCode(0);
        $this->artisan('ehadis:sitemap:build')->assertExitCode(0);
    }
}
