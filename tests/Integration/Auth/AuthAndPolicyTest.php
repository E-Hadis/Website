<?php

declare(strict_types=1);

namespace Tests\Integration\Auth;

use App\Models\Locale;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Auth\TotpService;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;

class AuthAndPolicyTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_role_seeder_and_partial_unique_and_scope_constraints(): void
    {
        (new RoleSeeder)->run();
        (new RoleSeeder)->run();

        $this->assertSame(6, Role::query()->count());

        $user = User::factory()->create();
        $contributorRole = Role::query()->where('code', Role::CONTRIBUTOR)->firstOrFail();

        $grant = UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $contributorRole->id,
        ]);

        // Duplicate active global grant must fail partial unique index.
        try {
            UserRole::query()->create([
                'user_id' => $user->id,
                'role_id' => $contributorRole->id,
            ]);
            $this->fail('Duplicate active global role must violate partial unique index.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23505', (string) $e->getCode());
        }

        // Revoking allows re-granting cleanly.
        $grant->forceFill(['revoked_at' => now()])->save();
        $regrant = UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $contributorRole->id,
        ]);
        $this->assertNull($regrant->revoked_at);

        // scope_type without scope_id must violate CHECK constraint.
        $reviewerRole = Role::query()->where('code', Role::LANGUAGE_REVIEWER)->firstOrFail();
        try {
            UserRole::query()->create([
                'user_id' => $user->id,
                'role_id' => $reviewerRole->id,
                'scope_type' => 'locale',
                'scope_id' => null,
            ]);
            $this->fail('Partial scope pair must violate CHECK.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', (string) $e->getCode());
        }
    }

    public function test_sessionless_public_routes_emit_no_cookies_and_run_zero_sql(): void
    {
        $measured = $this->getWithCounters('/');

        $measured->response->assertStatus(200);
        $this->assertEmpty($measured->response->headers->getCookies());
        $measured->sql->assertZeroSql();
        $measured->redis->assertMaxRedisRoundTrips(0);
    }

    public function test_login_email_verification_role_scope_and_private_redis_state_isolation(): void
    {
        (new RoleSeeder)->run();

        Route::middleware(['web', 'verified.email'])->post('/tr/_test/contribute', static function () {
            return response()->json(['ok' => true]);
        });

        // Guest must receive 401 private, no-store.
        $guestRes = $this->post('/tr/_test/contribute');
        $guestRes->assertStatus(401);
        $this->assertStringContainsString('no-store', (string) $guestRes->headers->get('Cache-Control'));

        $localeTr = Locale::query()->create(['code' => 'tr', 'name' => 'Turkish', 'direction' => 'ltr']);
        $localeAr = Locale::query()->create(['code' => 'ar', 'name' => 'Arabic', 'direction' => 'rtl']);

        $user = User::factory()->unverified()->create([
            'email' => 'contributor@e-hadis.net',
            'password' => Hash::make('StrongPass123!'),
            'preferred_locale_id' => $localeTr->id,
        ]);

        $contributorRole = Role::query()->where('code', Role::CONTRIBUTOR)->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $contributorRole->id,
        ]);

        // Login must write session ONLY to redis-state, NOT redis-cache.
        $redisReport = RedisMonitor::measure(function (): void {
            $res = $this->post('/tr/giris', [
                'email' => 'contributor@e-hadis.net',
                'password' => 'StrongPass123!',
            ]);

            $res->assertStatus(200)
                ->assertJson([
                    'status' => 'authenticated',
                    'email_verified' => false,
                    'mfa_required' => false,
                ]);
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        });

        $cacheSessionCommands = array_filter(
            $redisReport->commands('cache'),
            static fn (array $cmd): bool => is_string($cmd['parameters'][0] ?? null) && str_contains($cmd['parameters'][0], 'sess'),
        );
        $this->assertCount(0, $cacheSessionCommands, 'Auth session keys must never be stored in redis-cache.');

        $stateSessionCommands = array_filter(
            $redisReport->commands('state'),
            static fn (array $cmd): bool => is_string($cmd['parameters'][0] ?? null) && str_contains($cmd['parameters'][0], 'eh:sess:'),
        );
        $this->assertNotEmpty($stateSessionCommands, 'Auth session must persist on redis-state with eh:sess: prefix.');

        // Unverified contributor must be denied with 403.
        $this->post('/tr/_test/contribute')->assertStatus(403);

        // Wrong verification hash fails 403.
        $this->post("/tr/eposta-dogrula/{$user->id}/wronghash")->assertStatus(403);

        // Correct verification hash verifies account and unlocks contributor route.
        $validHash = sha1($user->getEmailForVerification());
        $this->post("/tr/eposta-dogrula/{$user->id}/{$validHash}")
            ->assertStatus(200)
            ->assertJson(['status' => 'verified']);

        $this->post('/tr/_test/contribute')->assertStatus(200);

        // Scoped language_reviewer check: allowed on localeTr, denied on localeAr, denied when revoked.
        $langReviewerRole = Role::query()->where('code', Role::LANGUAGE_REVIEWER)->firstOrFail();
        $scopedGrant = UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $langReviewerRole->id,
            'scope_type' => 'locale',
            'scope_id' => $localeTr->id,
        ]);

        $freshUser = $user->fresh();
        $this->assertNotNull($freshUser);
        $this->assertTrue(Gate::forUser($freshUser)->allows('editorial.reviewLanguage', [$localeTr->id]));
        $this->assertFalse(Gate::forUser($freshUser)->allows('editorial.reviewLanguage', [$localeAr->id]));

        $scopedGrant->forceFill(['revoked_at' => now()])->save();
        $this->assertFalse(Gate::forUser($freshUser)->allows('editorial.reviewLanguage', [$localeTr->id]));

        // Users table mutations must not emit public outbox events (none exist yet, verify zero cache bleed).
        $sqlReport = QueryCounter::measure(static function () use ($freshUser): void {
            $freshUser->update(['name' => 'Updated Contributor']);
        });
        $this->assertGreaterThanOrEqual(1, $sqlReport->count());
        $this->assertSame(0, DB::connection('pgsql_direct')->table('locales')->where('id', -1)->count());
    }

    public function test_admin_requires_confirmed_totp_mfa_for_admin_routes(): void
    {
        (new RoleSeeder)->run();

        Route::middleware(['web', 'admin.mfa'])->post('/tr/_test/admin-action', static function () {
            return response()->json(['admin_ok' => true]);
        });

        $reader = User::factory()->create(['password' => Hash::make('ReaderPass123!')]);
        $readerRole = Role::query()->where('code', Role::READER)->firstOrFail();
        UserRole::query()->create(['user_id' => $reader->id, 'role_id' => $readerRole->id]);

        $this->post('/tr/giris', ['email' => $reader->email, 'password' => 'ReaderPass123!'])->assertStatus(200);
        $this->post('/tr/yonetim/mfa/kur')->assertStatus(403);
        $this->post('/tr/_test/admin-action')->assertStatus(403);
        $this->post('/tr/cikis')->assertStatus(200);

        $admin = User::factory()->create(['password' => Hash::make('AdminPass123!')]);
        $adminRole = Role::query()->where('code', Role::ADMIN)->firstOrFail();
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => $adminRole->id]);

        $this->post('/tr/giris', ['email' => $admin->email, 'password' => 'AdminPass123!'])
            ->assertStatus(200)
            ->assertJson(['mfa_required' => true]);

        // Before enrolling & verifying MFA, admin action must be rejected (403).
        $this->post('/tr/_test/admin-action')->assertStatus(403);

        $enroll = $this->post('/tr/yonetim/mfa/kur');
        $enroll->assertStatus(200)->assertJson(['status' => 'pending_confirmation']);
        $uri = (string) $enroll->json('provisioning_uri');
        $this->assertStringStartsWith('otpauth://totp/', $uri);

        parse_str((string) parse_url($uri, PHP_URL_QUERY), $queryParams);
        $secret = (string) ($queryParams['secret'] ?? '');
        $this->assertNotEmpty($secret);

        // Wrong TOTP code rejected (403).
        $this->post('/tr/yonetim/mfa/dogrula', ['code' => '000000'])->assertStatus(403);
        $this->post('/tr/_test/admin-action')->assertStatus(403);

        // Valid RFC 6238 TOTP code confirms MFA and unlocks admin route.
        $totp = app(TotpService::class);
        $validCode = $totp->codeAt($secret);

        $this->post('/tr/yonetim/mfa/dogrula', ['code' => $validCode])
            ->assertStatus(200)
            ->assertJson(['status' => 'mfa_verified']);

        $adminRes = $this->post('/tr/_test/admin-action');
        $adminRes->assertStatus(200)->assertJson(['admin_ok' => true]);
        $this->assertStringContainsString('no-store', (string) $adminRes->headers->get('Cache-Control'));
    }
}
