<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AuditService
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'cookie',
        'totp_secret',
        'totp_secret_encrypted',
        'recovery_codes',
        'recovery_codes_hash',
    ];

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $actorType,
        ?int $actorUserId,
        string $action,
        string $targetType,
        ?int $targetId = null,
        ?string $reason = null,
        array $metadata = [],
        ?Request $request = null,
    ): AuditEvent {
        $resolvedRequest = $request ?? ($this->hasBoundRequest() ? request() : null);

        $ip = $resolvedRequest?->ip();
        $sourceIpHash = is_string($ip) && $ip !== ''
            ? hash_hmac('sha256', $ip, (string) config('app.key'))
            : null;

        $requestIdHeader = $resolvedRequest?->header('X-Request-Id');
        $requestId = is_string($requestIdHeader) && $requestIdHeader !== ''
            ? substr($requestIdHeader, 0, 64)
            : null;

        return AuditEvent::query()->create([
            'event_uuid' => (string) Str::uuid(),
            'actor_type' => $actorType,
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'source_ip_hash' => $sourceIpHash,
            'request_id' => $requestId,
            'reason' => $reason,
            'metadata_json' => $this->redact($metadata),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redact(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            $sanitized[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $sanitized;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    private function hasBoundRequest(): bool
    {
        return app()->bound('request') && ! app()->runningInConsole();
    }
}
