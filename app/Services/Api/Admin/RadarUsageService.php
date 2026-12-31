<?php

namespace App\Services\Api\Admin;

use App\Models\Admin\LeadRadarUsage;
use App\Services\RadarClient;
use Carbon\Carbon;

class RadarUsageService
{
    /**
     * 初始化智能获客用量账本服务依赖。
     *
     * @param RadarClient $radarClient
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarClient $radarClient,
    ) {
    }

    /**
     * 根据 113 自然语言解析响应幂等写入本地 parse 用量记录（未知费用保持 NULL）。
     *
     * @param array $parseResponse
     * @return LeadRadarUsage|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function recordParseUsage(array $parseResponse): ?LeadRadarUsage
    {
        $parseId = trim((string) ($parseResponse['parse_id'] ?? ''));
        if ($parseId === '') {
            return null;
        }

        $usage = is_array($parseResponse['usage'] ?? null) ? $parseResponse['usage'] : [];
        $usageId = "parse:{$parseId}";

        return LeadRadarUsage::query()->updateOrCreate(
            ['usage_id' => $usageId],
            [
                'parse_id' => $parseId,
                'provider' => (string) ($parseResponse['provider'] ?? 'siliconflow'),
                'owner_type' => (string) ($parseResponse['owner_type'] ?? 'personal'),
                'account_id' => $parseResponse['account_id'] ?? null,
                'key_version' => isset($parseResponse['key_version']) ? (int) $parseResponse['key_version'] : null,
                'stage' => 'parse',
                'model' => (string) ($parseResponse['model'] ?? config('radar.fixed_ai_model')),
                'request_count' => max(1, (int) ($usage['request_count'] ?? 1)),
                'provider_credits_used' => isset($usage['provider_credits_used']) ? (float) $usage['provider_credits_used'] : null,
                'input_tokens' => max(0, (int) ($usage['input_tokens'] ?? 0)),
                'output_tokens' => max(0, (int) ($usage['output_tokens'] ?? 0)),
                'latency_ms' => isset($parseResponse['latency_ms']) ? (int) $parseResponse['latency_ms'] : null,
                'status' => 'ok',
                'reconciliation_status' => 'confirmed',
                'error_code' => null,
                'provider_request_id' => $parseResponse['provider_request_id'] ?? null,
                'estimated_cost' => isset($usage['estimated_cost']) ? (float) $usage['estimated_cost'] : null,
                'cost_currency' => $usage['cost_currency'] ?? null,
                'pricing_basis' => $usage['pricing_basis'] ?? null,
                'recorded_at' => Carbon::now(),
            ],
        );
    }

    /**
     * 将自然语言解析阶段的用量记录关联至已创建的正式任务编号。
     *
     * @param string $parseId
     * @param string $taskId
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function linkParseToTask(string $parseId, string $taskId): int
    {
        $cleanParseId = trim($parseId);
        $cleanTaskId = trim($taskId);
        if ($cleanParseId === '' || $cleanTaskId === '') {
            return 0;
        }

        return LeadRadarUsage::query()
            ->where('parse_id', $cleanParseId)
            ->whereNull('task_id')
            ->update([
                'task_id' => $cleanTaskId,
                'updated_at' => Carbon::now(),
            ]);
    }

    /**
     * 按 usage_id 幂等归集 113 返回的用量明细记录，严禁将未知费用或额度写成 0。
     *
     * @param array<int, array> $entries
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function upsertEntries(array $entries): int
    {
        $syncedCount = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $usageId = trim((string) ($entry['usage_id'] ?? ''));
            if ($usageId === '') {
                continue;
            }

            $recordedAt = null;
            $rawRecordedAt = $entry['created_at'] ?? ($entry['recorded_at'] ?? null);
            if (is_string($rawRecordedAt) && $rawRecordedAt !== '') {
                $recordedAt = Carbon::parse($rawRecordedAt)->setTimezone(config('app.timezone'));
            }

            $providerCredits = array_key_exists('provider_credits_used', $entry) && $entry['provider_credits_used'] !== null
                ? (float) $entry['provider_credits_used']
                : null;
            $estimatedCost = array_key_exists('estimated_cost', $entry) && $entry['estimated_cost'] !== null
                ? (float) $entry['estimated_cost']
                : null;

            LeadRadarUsage::query()->updateOrCreate(
                ['usage_id' => $usageId],
                [
                    'task_id' => $entry['task_id'] ?? null,
                    'parse_id' => $entry['parse_id'] ?? null,
                    'provider' => (string) ($entry['provider'] ?? 'unknown'),
                    'owner_type' => (string) ($entry['owner_type'] ?? 'personal'),
                    'account_id' => $entry['account_id'] ?? null,
                    'key_version' => isset($entry['key_version']) ? (int) $entry['key_version'] : null,
                    'stage' => (string) ($entry['stage'] ?? 'unknown'),
                    'model' => $entry['model'] ?? null,
                    'request_count' => max(0, (int) ($entry['request_count'] ?? 0)),
                    'provider_credits_used' => $providerCredits,
                    'input_tokens' => max(0, (int) ($entry['input_tokens'] ?? 0)),
                    'output_tokens' => max(0, (int) ($entry['output_tokens'] ?? 0)),
                    'latency_ms' => isset($entry['latency_ms']) ? (int) $entry['latency_ms'] : null,
                    'status' => (string) ($entry['status'] ?? 'ok'),
                    'reconciliation_status' => (string) ($entry['reconciliation_status'] ?? 'confirmed'),
                    'error_code' => $entry['error_code'] ?? null,
                    'provider_request_id' => $entry['provider_request_id'] ?? null,
                    'estimated_cost' => $estimatedCost,
                    'cost_currency' => $estimatedCost !== null ? ($entry['cost_currency'] ?? null) : null,
                    'pricing_basis' => $estimatedCost !== null ? ($entry['pricing_basis'] ?? null) : null,
                    'recorded_at' => $recordedAt ?? Carbon::now(),
                ],
            );
            $syncedCount++;
        }

        return $syncedCount;
    }

    /**
     * 拉取 113 用量汇总与明细并按 usage_id 幂等合并至本地 lead_radar_usage 账本。
     *
     * @param array $filters
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function queryUsage(array $filters): array
    {
        $remoteFilters = [
            'owner_type' => $filters['owner_type'] ?? null,
            'task_id' => $filters['task_id'] ?? null,
            'parse_id' => $filters['parse_id'] ?? null,
            'provider' => $filters['provider'] ?? null,
            'account_id' => $filters['account_id'] ?? null,
            'date_from' => $filters['date_from'] ?? ($filters['from'] ?? null),
            'date_to' => $filters['date_to'] ?? ($filters['to'] ?? null),
            'include_entries' => true,
            'limit' => (int) ($filters['limit'] ?? 100),
        ];

        $remoteReport = $this->radarClient->getUsage($remoteFilters);
        $remoteEntries = is_array($remoteReport['entries'] ?? null) ? $remoteReport['entries'] : [];
        $syncedCount = $this->upsertEntries($remoteEntries);

        $localQuery = LeadRadarUsage::query()->orderByDesc('recorded_at')->orderByDesc('id');
        if (! empty($remoteFilters['owner_type'])) {
            $localQuery->where('owner_type', (string) $remoteFilters['owner_type']);
        }
        if (! empty($remoteFilters['task_id'])) {
            $localQuery->where('task_id', (string) $remoteFilters['task_id']);
        }
        if (! empty($remoteFilters['parse_id'])) {
            $localQuery->where('parse_id', (string) $remoteFilters['parse_id']);
        }
        if (! empty($remoteFilters['provider'])) {
            $localQuery->where('provider', (string) $remoteFilters['provider']);
        }
        if (! empty($remoteFilters['account_id'])) {
            $localQuery->where('account_id', (string) $remoteFilters['account_id']);
        }
        if (! empty($remoteFilters['date_from'])) {
            $localQuery->where('recorded_at', '>=', Carbon::parse((string) $remoteFilters['date_from'])->startOfDay());
        }
        if (! empty($remoteFilters['date_to'])) {
            $localQuery->where('recorded_at', '<=', Carbon::parse((string) $remoteFilters['date_to'])->endOfDay());
        }

        $localLimit = max(1, min((int) ($remoteFilters['limit'] ?? 100), 500));
        $localEntries = $localQuery->limit($localLimit)->get()->map(
            static fn (LeadRadarUsage $usageModel): array => [
                'usage_id' => (string) $usageModel->usage_id,
                'task_id' => $usageModel->task_id,
                'parse_id' => $usageModel->parse_id,
                'provider' => (string) $usageModel->provider,
                'owner_type' => (string) $usageModel->owner_type,
                'account_id' => $usageModel->account_id,
                'key_version' => $usageModel->key_version,
                'stage' => (string) $usageModel->stage,
                'model' => $usageModel->model,
                'request_count' => (int) $usageModel->request_count,
                'provider_credits_used' => $usageModel->provider_credits_used,
                'input_tokens' => (int) $usageModel->input_tokens,
                'output_tokens' => (int) $usageModel->output_tokens,
                'latency_ms' => $usageModel->latency_ms,
                'status' => (string) $usageModel->status,
                'reconciliation_status' => (string) $usageModel->reconciliation_status,
                'error_code' => $usageModel->error_code,
                'provider_request_id' => $usageModel->provider_request_id,
                'estimated_cost' => $usageModel->estimated_cost,
                'cost_currency' => $usageModel->cost_currency,
                'pricing_basis' => $usageModel->pricing_basis,
                'recorded_at' => $usageModel->recorded_at?->format('Y-m-d H:i:s'),
            ]
        )->values()->all();

        $mergedById = [];
        foreach ($remoteEntries as $entry) {
            if (is_array($entry) && ! empty($entry['usage_id'])) {
                $mergedById[(string) $entry['usage_id']] = $entry;
            }
        }
        foreach ($localEntries as $entry) {
            if (! isset($mergedById[$entry['usage_id']])) {
                $mergedById[$entry['usage_id']] = $entry;
            }
        }

        return array_merge($remoteReport, [
            'entries' => array_values($mergedById),
            'local_synced_count' => $syncedCount,
            'local_total_count' => count($localEntries),
        ]);
    }
}
