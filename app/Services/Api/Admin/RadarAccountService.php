<?php

namespace App\Services\Api\Admin;

use App\Models\User\User;
use App\Services\RadarClient;
use Illuminate\Http\Request;

class RadarAccountService
{
    /**
     * 初始化账户密钥与费用归属管理服务依赖。
     *
     * @param RadarClient $radarClient
     * @param RadarAuditService $auditService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarClient $radarClient,
        private readonly RadarAuditService $auditService,
    ) {
    }

    /**
     * 获取 113 脱敏账户列表。
     *
     * @param array $filters
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function listAccounts(array $filters = []): array
    {
        return $this->radarClient->listAccounts($filters);
    }

    /**
     * 登记新服务商账户凭证至 113 并记录脱敏审计日志（严禁落盘明文 api_key）。
     *
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function registerAccount(array $validated, User $actor, ?Request $request = null): array
    {
        $rawApiKey = (string) $validated['api_key'];
        $payload = [
            'provider' => (string) $validated['provider'],
            'owner_type' => (string) $validated['owner_type'],
            'alias' => (string) $validated['alias'],
            'api_key' => $rawApiKey,
        ];

        foreach (['priority', 'enabled', 'verify', 'allow_paid_verify'] as $optionalField) {
            if (array_key_exists($optionalField, $validated) && $validated[$optionalField] !== null) {
                $payload[$optionalField] = $validated[$optionalField];
            }
        }

        $result = $this->radarClient->registerAccount($payload);
        $account = is_array($result['account'] ?? null) ? $result['account'] : [];

        $this->auditService->record(
            $actor,
            'account.create',
            'account',
            isset($account['account_id']) ? (string) $account['account_id'] : null,
            (string) ($account['owner_type'] ?? $validated['owner_type']),
            null,
            [
                'account' => $account,
                'verification' => $result['verification'] ?? null,
            ],
            $request,
            [$rawApiKey],
        );

        return $result;
    }

    /**
     * 更新 113 账户元数据（别名、优先级、启停或吊销，禁止修改归属与服务商）并写入审计日志。
     *
     * @param string $accountId
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function updateAccount(string $accountId, array $validated, User $actor, ?Request $request = null): array
    {
        $payload = [];
        foreach (['alias', 'priority', 'enabled', 'revoke'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $payload[$field] = $validated[$field];
            }
        }

        $result = $this->radarClient->updateAccount($accountId, $payload);
        $account = is_array($result['account'] ?? null) ? $result['account'] : [];

        $this->auditService->record(
            $actor,
            'account.update',
            'account',
            $accountId,
            isset($account['owner_type']) ? (string) $account['owner_type'] : null,
            $payload,
            ['account' => $account],
            $request,
        );

        return $result;
    }

    /**
     * 触发 113 校验指定账户密钥有效性并写入审计日志。
     *
     * @param string $accountId
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function verifyAccount(string $accountId, array $validated, User $actor, ?Request $request = null): array
    {
        $payload = [];
        if (array_key_exists('allow_paid_verify', $validated) && $validated['allow_paid_verify'] !== null) {
            $payload['allow_paid_verify'] = (bool) $validated['allow_paid_verify'];
        }

        $result = $this->radarClient->verifyAccount($accountId, $payload);
        $account = is_array($result['account'] ?? null) ? $result['account'] : [];

        $this->auditService->record(
            $actor,
            'account.verify',
            'account',
            $accountId,
            isset($account['owner_type']) ? (string) $account['owner_type'] : null,
            null,
            [
                'account' => $account,
                'verification' => $result['verification'] ?? null,
            ],
            $request,
        );

        return $result;
    }

    /**
     * 原子轮换 113 指定账户密钥并记录前后版本审计日志（严禁落盘明文 new_api_key）。
     *
     * @param string $accountId
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rotateAccount(string $accountId, array $validated, User $actor, ?Request $request = null): array
    {
        $rawNewKey = (string) $validated['new_api_key'];
        $payload = [
            'new_api_key' => $rawNewKey,
        ];
        if (array_key_exists('expected_key_version', $validated) && $validated['expected_key_version'] !== null) {
            $payload['expected_key_version'] = (int) $validated['expected_key_version'];
        }
        if (array_key_exists('allow_paid_verify', $validated) && $validated['allow_paid_verify'] !== null) {
            $payload['allow_paid_verify'] = (bool) $validated['allow_paid_verify'];
        }

        $result = $this->radarClient->rotateAccount($accountId, $payload);
        $account = is_array($result['account'] ?? null) ? $result['account'] : [];

        $this->auditService->record(
            $actor,
            'account.rotate',
            'account',
            $accountId,
            isset($account['owner_type']) ? (string) $account['owner_type'] : null,
            ['expected_key_version' => $validated['expected_key_version'] ?? null],
            [
                'account' => $account,
                'rotation' => $result['rotation'] ?? null,
            ],
            $request,
            [$rawNewKey],
        );

        return $result;
    }

    /**
     * 查询当前费用归属、账户就绪状态、在途个人任务与每日限额设置。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function getBillingSettings(): array
    {
        $settings = $this->radarClient->getBillingSettings();
        $settings['fixed_ai_model'] = (string) config('radar.fixed_ai_model', 'deepseek-ai/DeepSeek-V4.1-Flash');

        return $settings;
    }

    /**
     * 预检（dry_run）或执行费用归属切换与每日限额更新，并记录审计日志。
     *
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function updateBillingSettings(array $validated, User $actor, ?Request $request = null): array
    {
        $isDryRun = (bool) ($validated['dry_run'] ?? false);
        if ($isDryRun) {
            return $this->preflightBillingSwitch($validated);
        }

        $payload = [];
        foreach ([
            'active_owner',
            'freeze_personal_tasks',
            'daily_search_limit',
            'daily_model_request_limit',
            'daily_model_token_limit',
            'default_max_searches',
        ] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $payload[$field] = $validated[$field];
            }
        }

        $result = $this->radarClient->updateBillingSettings($payload);

        $this->auditService->record(
            $actor,
            'billing.update',
            'billing_settings',
            'default',
            isset($result['active_owner']) ? (string) $result['active_owner'] : null,
            $payload,
            $result,
            $request,
        );

        return $result;
    }

    /**
     * 以只读方式预检费用归属切换条件（不向 113 发起写操作）。
     *
     * @param array $validated
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function preflightBillingSwitch(array $validated): array
    {
        $current = $this->radarClient->getBillingSettings();
        $targetOwner = (string) ($validated['active_owner'] ?? ($current['active_owner'] ?? 'personal'));
        $companyReadiness = is_array($current['readiness']['company'] ?? null)
            ? $current['readiness']['company']
            : ['search_ready' => false, 'siliconflow_ready' => false];
        $personalTasks = is_array($current['personal_tasks'] ?? null) ? $current['personal_tasks'] : [];
        $inFlight = is_array($personalTasks['in_flight'] ?? null) ? $personalTasks['in_flight'] : [];
        $waiting = array_merge(
            is_array($personalTasks['queued'] ?? null) ? $personalTasks['queued'] : [],
            is_array($personalTasks['paused'] ?? null) ? $personalTasks['paused'] : [],
        );

        $blockers = [];
        if ($targetOwner === 'company' && ($current['active_owner'] ?? 'personal') !== 'company') {
            if (empty($companyReadiness['search_ready'])) {
                $blockers[] = 'company_accounts_not_ready';
            }
            if ($inFlight !== []) {
                $blockers[] = 'personal_tasks_in_flight';
            }
            if ($waiting !== [] && empty($validated['freeze_personal_tasks'])) {
                $blockers[] = 'personal_tasks_require_freeze';
            }
        }

        return [
            'dry_run' => true,
            'target_owner' => $targetOwner,
            'can_switch' => $blockers === [],
            'blockers' => $blockers,
            'blocking_tasks' => [
                'in_flight' => $inFlight,
                'waiting' => $waiting,
            ],
            'company_readiness' => $companyReadiness,
            'current_settings' => $current,
        ];
    }
}
