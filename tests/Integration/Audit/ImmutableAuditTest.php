<?php

declare(strict_types=1);

namespace Tests\Integration\Audit;

use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AuditService;
use App\Services\Auth\TotpService;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class ImmutableAuditTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_audit_service_redacts_secrets_and_hashes_ip_and_database_trigger_blocks_mutation(): void
    {
        $request = Request::create('/tr/yonetim/test', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_X_REQUEST_ID' => 'req-audit-001',
        ]);

        /** @var AuditService $audit */
        $audit = app(AuditService::class);
        $event = $audit->record(
            actorType: 'system',
            actorUserId: null,
            action: 'license.restricted',
            targetType: 'license',
            targetId: 77,
            reason: 'Verification test',
            metadata: [
                'safe_field' => 'visible',
                'api_key' => 'super-secret-api-key',
                'nested' => [
                    'password' => 'my-password',
                    'totp_secret' => 'ABCDEFGH',
                ],
            ],
            request: $request,
        );

        $this->assertNotNull($event->source_ip_hash);
        $this->assertSame(64, strlen($event->source_ip_hash));
        $this->assertStringNotContainsString('203.0.113.42', $event->source_ip_hash);
        $this->assertSame('req-audit-001', $event->request_id);
        $this->assertSame('visible', $event->metadata_json['safe_field']);
        $this->assertSame('[REDACTED]', $event->metadata_json['api_key']);
        $this->assertIsArray($event->metadata_json['nested']);
        $this->assertSame('[REDACTED]', $event->metadata_json['nested']['password']);
        $this->assertSame('[REDACTED]', $event->metadata_json['nested']['totp_secret']);

        // Eloquent model guards must reject update and delete.
        $updateCaught = false;
        try {
            $event->update(['action' => 'tampered']);
        } catch (LogicException) {
            $updateCaught = true;
        }
        $this->assertTrue($updateCaught);

        $deleteCaught = false;
        try {
            $event->delete();
        } catch (LogicException) {
            $deleteCaught = true;
        }
        $this->assertTrue($deleteCaught);

        // Raw SQL UPDATE and DELETE must be blocked by PostgreSQL BEFORE trigger (SQLSTATE P0001).
        $direct = DB::connection('pgsql_direct');

        $rawUpdateCaught = false;
        try {
            $direct->update('UPDATE audit_events SET action = ? WHERE id = ?', ['tampered', $event->id]);
        } catch (QueryException $e) {
            $rawUpdateCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        $this->assertTrue($rawUpdateCaught, 'PostgreSQL trigger must block raw SQL UPDATE on audit_events.');

        $rawDeleteCaught = false;
        try {
            $direct->delete('DELETE FROM audit_events WHERE id = ?', [$event->id]);
        } catch (QueryException $e) {
            $rawDeleteCaught = true;
            $this->assertSame('P0001', (string) $e->getCode());
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        $this->assertTrue($rawDeleteCaught, 'PostgreSQL trigger must block raw SQL DELETE on audit_events.');

        // actor_type='user' without actor_user_id must fail DB CHECK constraint.
        $actorCheckCaught = false;
        try {
            $direct->insert(
                'INSERT INTO audit_events (event_uuid, actor_type, actor_user_id, action, target_type) VALUES (?, ?, ?, ?, ?)',
                [(string) Str::uuid(), 'user', null, 'bad.event', 'user']
            );
        } catch (QueryException $e) {
            $actorCheckCaught = true;
            $this->assertSame('23514', (string) $e->getCode());
        }
        $this->assertTrue($actorCheckCaught);
    }

    public function test_auth_flows_write_immutable_audit_records_without_leaking_secrets(): void
    {
        (new RoleSeeder)->run();

        $admin = User::factory()->create(['password' => Hash::make('AdminPass123!')]);
        $adminRole = Role::query()->where('code', Role::ADMIN)->firstOrFail();
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => $adminRole->id]);

        $this->post('/tr/giris', [
            'email' => $admin->email,
            'password' => 'AdminPass123!',
        ])->assertStatus(200);

        $enroll = $this->post('/tr/yonetim/mfa/kur')->assertStatus(200);
        parse_str((string) parse_url((string) $enroll->json('provisioning_uri'), PHP_URL_QUERY), $params);
        $secret = (string) ($params['secret'] ?? '');

        $code = app(TotpService::class)->codeAt($secret);
        $this->post('/tr/yonetim/mfa/dogrula', ['code' => $code])->assertStatus(200);

        $actions = AuditEvent::query()
            ->where('actor_user_id', $admin->id)
            ->orderBy('id')
            ->pluck('action')
            ->all();

        $this->assertSame([
            'auth.login',
            'auth.mfa.enrolled',
            'auth.mfa.verified',
        ], $actions);

        $serializedAll = json_encode(AuditEvent::query()->get()->toArray()) ?: '';
        $this->assertStringNotContainsString($secret, $serializedAll);
        $this->assertStringNotContainsString('AdminPass123!', $serializedAll);
    }
}
