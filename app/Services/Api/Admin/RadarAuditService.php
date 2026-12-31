<?php

namespace App\Services\Api\Admin;

use App\Models\Admin\LeadRadarAuditLog;
use App\Models\User\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RadarAuditService
{
    /** @var array<int, string> */
    private const SAFE_KEY_NAMES = [
        'key_version',
        'expected_key_version',
        'key_hint',
        'masked_key',
        'key_mask',
        'key_fingerprint',
        'batch_key',
        'primary_batch_key',
        'batch_keys',
        'lead_key',
        'proof_keys',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'daily_model_token_limit',
        'remaining_model_tokens',
    ];

    /**
     * 写入脱敏后的智能获客审计日志（严格剔除任何明文密钥与服务令牌）。
     *
     * @param User|null $actor
     * @param string $action
     * @param string $targetType
     * @param string|null $targetId
     * @param string|null $ownerType
     * @param array|null $before
     * @param array|null $after
     * @param Request|null $request
     * @param array<int, string> $extraSecrets
     * @return LeadRadarAuditLog
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function record(
        ?User $actor,
        string $action,
        string $targetType,
        ?string $targetId = null,
        ?string $ownerType = null,
        ?array $before = null,
        ?array $after = null,
        ?Request $request = null,
        array $extraSecrets = [],
    ): LeadRadarAuditLog {
        $resolvedRequest = $request ?? request();
        $userAgent = $resolvedRequest?->userAgent();

        return LeadRadarAuditLog::query()->create([
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->username,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'owner_type' => $ownerType,
            'before_json' => $this->redactPayload($before, $extraSecrets),
            'after_json' => $this->redactPayload($after, $extraSecrets),
            'ip_address' => $resolvedRequest?->ip(),
            'user_agent' => is_string($userAgent) ? mb_substr($userAgent, 0, 500) : null,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * 递归脱敏数组快照，严禁明文 API Key、服务令牌或认证头落库。
     *
     * @param array|null $payload
     * @param array<int, string> $extraSecrets
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function redactPayload(?array $payload, array $extraSecrets = []): ?array
    {
        if ($payload === null) {
            return null;
        }

        $sanitized = [];
        foreach ($payload as $key => $value) {
            $keyStr = is_string($key) ? strtolower($key) : '';
            if ($keyStr !== '' && $this->isSensitiveKey($keyStr)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redactPayload($value, $extraSecrets);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeText($value, $extraSecrets);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * 清洗字符串中的已知配置令牌及常见密钥模式。
     *
     * @param string $text
     * @param array<int, string> $extraSecrets
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function sanitizeText(string $text, array $extraSecrets = []): string
    {
        $secrets = array_merge([
            (string) config('radar.service_token', ''),
            (string) config('radar.admin_token', ''),
            (string) config('radar.sync_token', ''),
        ], $extraSecrets);

        $result = $text;
        foreach ($secrets as $secret) {
            $cleanSecret = trim($secret);
            if ($cleanSecret !== '' && strlen($cleanSecret) >= 4) {
                $result = str_replace($cleanSecret, '[REDACTED]', $result);
            }
        }

        $patterns = [
            '/\b(sk|tvly|serper)-[A-Za-z0-9._-]{6,}\b/i',
            '/(Bearer\s+)[A-Za-z0-9._~+\/-]{8,}=*/i',
        ];
        foreach ($patterns as $pattern) {
            $replaced = preg_replace($pattern, '[REDACTED]', $result);
            if (is_string($replaced)) {
                $result = $replaced;
            }
        }

        return $result;
    }

    /**
     * 判断键名是否属于敏感凭证键。
     *
     * @param string $lowerKey
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function isSensitiveKey(string $lowerKey): bool
    {
        if (in_array($lowerKey, self::SAFE_KEY_NAMES, true)) {
            return false;
        }

        return str_contains($lowerKey, 'api_key')
            || str_contains($lowerKey, 'apikey')
            || str_contains($lowerKey, 'secret')
            || str_contains($lowerKey, 'password')
            || str_contains($lowerKey, 'authorization')
            || str_contains($lowerKey, 'private_key')
            || str_contains($lowerKey, 'grant_token')
            || str_ends_with($lowerKey, '_token')
            || $lowerKey === 'token';
    }
}
