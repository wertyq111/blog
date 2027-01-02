<?php

namespace App\Services\Api\Admin;

use App\Exceptions\RadarServiceException;
use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use App\Models\Admin\LeadRadarTask;
use App\Models\Admin\LeadRadarTaskEvent;
use App\Models\Admin\LeadRadarUsage;
use App\Models\User\User;
use App\Services\RadarClient;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RadarTaskService
{
    /** @var array<int, string> */
    private const REMOTE_CREATE_FIELDS = [
        'source',
        'mode',
        'source_batches',
        'supplement_batches',
        'material',
        'product',
        'category27',
        'query',
        'item',
        'url',
        'region',
        'target',
        'search_provider',
        'tavily_account_id',
        'max_searches',
        'decision_mode',
        'account_owner',
        'role',
        'goal_mode',
        'exclude_list',
        'run_id',
        'parse_id',
        'offer',
        'original_only',
        'chain',
        'downstream',
        'v37_explore',
        'low_credit',
        'match_mode',
        'interval',
        'scan_limit',
    ];

    /**
     * 初始化智能获客任务编排服务依赖。
     *
     * @param RadarClient $radarClient
     * @param RadarAuditService $auditService
     * @param RadarAuthorizationService $authorizationService
     * @param RadarUsageService $usageService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarClient $radarClient,
        private readonly RadarAuditService $auditService,
        private readonly RadarAuthorizationService $authorizationService,
        private readonly RadarUsageService $usageService,
    ) {
    }

    /**
     * 列出可定位到原始快照的正式批次，已转正的保留历史但不计入待查。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function snapshots(): array
    {
        $counts = LeadRadarPending::query()->where('source', 'mic-radar')->unresolved()
            ->selectRaw('batch_key, COUNT(*) AS total')->groupBy('batch_key')->pluck('total', 'batch_key');
        $batches = [];
        foreach (LeadRadarBatch::query()->where('source', 'mic-radar')->where('mode', LeadRadarBatch::MODE_SALES)
            ->where('is_withdrawn', false)->orderByDesc('id')->get() as $batch) {
            $meta = $batch->summary_json ?? [];
            if (($meta['run_id'] ?? null) !== $batch->batch_key) {
                continue;
            }
            $batches[] = [
                'key' => $batch->batch_key,
                'visibility' => $batch->visibility,
                'pending' => (int) ($counts[$batch->batch_key] ?? 0),
                'reviewable' => is_bool($meta['v37_strict_counting'] ?? null) && ($meta['v37_goal_mode'] ?? '') === 'broad_market'
                    && empty($meta['pending_review']),
            ];
        }

        return ['batches' => $batches];
    }

    /**
     * 查询单批证据。仅在用量明细完整、同币种且有正式新增时计算估算单价。
     *
     * @param string $batchKey
     * @param User $actor
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function snapshot(string $batchKey, User $actor): array
    {
        $batch = LeadRadarBatch::query()->where('source', 'mic-radar')->where('batch_key', $batchKey)
            ->where('mode', LeadRadarBatch::MODE_SALES)->where('is_withdrawn', false)->first();
        if (! $batch || ($batch->summary_json['run_id'] ?? null) !== $batchKey) {
            throw new RadarServiceException('没有可用的正式快照', 404);
        }
        $data = $this->radarClient->snapshot($batchKey);
        $resolved = LeadRadarPending::query()->where('source', $batch->source)->where('batch_key', $batchKey)
            ->where('reason', 'like', '已转正%')->pluck('sub_id')->flip();
        foreach ($data['rows'] as $index => $row) {
            $data['rows'][$index]['promoted'] = $resolved->has($row['shop']);
        }
        if (! $this->authorizationService->hasPermission($actor, RadarAuthorizationService::PERM_USAGE)) {
            unset($data['metrics']['searches']);

            return $data;
        }

        $data['unit_cost'] = null;
        $net = (int) ($data['metrics']['net'] ?? 0);
        $searches = $data['metrics']['searches'] ?? null;
        if ($batch->task_id && $net > 0 && is_int($searches)) {
            $usage = LeadRadarUsage::query()->where('task_id', $batch->task_id)->get();
            if ($usage->isNotEmpty() && $usage->pluck('cost_currency')->unique()->count() === 1
                && $usage->every(fn ($row) => $row->estimated_cost !== null && $row->cost_currency)
                && $usage->where('provider', 'tavily')->sum('request_count') >= $searches) {
                $data['unit_cost'] = round($usage->sum('estimated_cost') / $net, 6).' '.$usage->first()->cost_currency;
            }
        }

        return $data;
    }

    /**
     * 使用原批次可见性及既有任务审计、幂等和同步机制，禁止混合不同公开范围。
     *
     * @param array $validated
     * @param User $actor
     * @param Request $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function review(array $validated, User $actor, Request $request): array
    {
        $keys = array_values($validated['source_batches']);
        sort($keys, SORT_STRING);
        $selected = collect($this->snapshots()['batches'])->whereInStrict('key', $keys);
        $preview = $validated['mode'] === 'snapshot_replay';
        if ($selected->count() !== count($keys) || $selected->pluck('visibility')->unique()->count() !== 1
            || ($preview ? count($keys) !== 1 : $selected->contains('reviewable', false))) {
            throw new RadarServiceException('请选同一公开范围的有效批次，回放仅限单批，复核仅限原广谱批次', 422);
        }

        $visibility = (string) $selected->first()['visibility'];
        $payload = [
            'mode' => $validated['mode'], 'task_id' => $validated['task_id'], 'source_batches' => $keys,
            'visibility' => $visibility, 'source' => 'mic', 'target' => 1,
            'search_provider' => 'free', 'max_searches' => 0, 'decision_mode' => 'program',
        ];
        if (! $preview) {
            $allowed = $this->resolveReviewSupplementBatches($keys, $visibility);
            $existing = LeadRadarTask::query()->where('task_id', $validated['task_id'])->first();
            // 一旦建单，重试只用首次确定的补证集，排除后来新增的找回批次。
            $frozen = $existing?->params_json['supplement_batches'] ?? $allowed;
            if (array_diff($frozen, $allowed)) {
                throw new RadarServiceException('源批次或补证的可见范围已改变，请重新核对', 409);
            }
            $payload['supplement_batches'] = $frozen;
        }

        return $this->createTask($payload, $actor, $request);
    }

    /**
     * 筛选同一可见范围内且可追溯到所选原批次的历史找回批次，供 113 限定读取补证。
     *
     * @param array<int, string> $sourceKeys
     * @param string $visibility
     * @return array<int, string>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    private function resolveReviewSupplementBatches(array $sourceKeys, string $visibility): array
    {
        $sourceSet = array_flip($sourceKeys);
        $allowed = [];
        foreach (LeadRadarBatch::query()->where('source', 'mic-radar')->where('mode', LeadRadarBatch::MODE_SALES)
            ->where('is_withdrawn', false)->where('visibility', $visibility)->get() as $batch) {
            $meta = $batch->summary_json ?? [];
            $runs = $meta['pending_review']['source_runs'] ?? null;
            if (! is_array($runs) || ($meta['run_id'] ?? null) !== $batch->batch_key) {
                continue;
            }
            foreach ($runs as $runKey) {
                if (is_string($runKey) && isset($sourceSet[$runKey])) {
                    $allowed[] = $batch->batch_key;
                    break;
                }
            }
        }
        sort($allowed, SORT_STRING);

        return array_values(array_unique($allowed));
    }

    /**
     * 汇总智能获客中心概览指标、活跃任务数与 113 服务运行健康状态。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function overview(): array
    {
        $todayBeijing = Carbon::now('Asia/Shanghai')->toDateString();
        $todayStart = Carbon::now('Asia/Shanghai')->startOfDay()->setTimezone(config('app.timezone'));

        $activeBatchKeys = LeadRadarBatch::query()
            ->where('is_withdrawn', false)
            ->pluck('batch_key')
            ->all();
        $activeSalesBatchKeys = LeadRadarBatch::query()
            ->where('is_withdrawn', false)
            ->where('mode', LeadRadarBatch::MODE_SALES)
            ->pluck('batch_key')
            ->all();

        $activeBatchSet = array_fill_keys($activeBatchKeys, true);
        $activeSalesSet = array_fill_keys($activeSalesBatchKeys, true);

        $todayEffectiveNew = 0;
        $contactableCount = 0;
        $totalCompanies = 0;

        foreach (LeadRadarCompany::query()->get() as $company) {
            $batchKeys = is_array($company->batch_keys_json) ? $company->batch_keys_json : [];
            $hasActiveBatch = false;
            $hasActiveSalesBatch = false;
            foreach ($batchKeys as $key) {
                $keyStr = (string) $key;
                if (isset($activeBatchSet[$keyStr])) {
                    $hasActiveBatch = true;
                }
                if (isset($activeSalesSet[$keyStr])) {
                    $hasActiveSalesBatch = true;
                }
            }
            if (! $hasActiveBatch) {
                continue;
            }

            $totalCompanies++;
            if (! $company->hold_for_contact) {
                $contactableCount++;
            }
            if ($hasActiveSalesBatch && $company->first_formal_date?->format('Y-m-d') === $todayBeijing) {
                $todayEffectiveNew++;
            }
        }

        $pendingCount = $activeSalesBatchKeys === []
            ? 0
            : LeadRadarPending::query()->unresolved()->whereIn('batch_key', $activeSalesBatchKeys)->count();

        $activeTasksCount = LeadRadarTask::query()
            ->whereIn('status', LeadRadarTask::ACTIVE_STATUSES)
            ->count();
        $totalTasksCount = LeadRadarTask::query()->count();

        $todaySearchUsage = (int) LeadRadarUsage::query()
            ->whereIn('provider', ['tavily', 'serper', 'deepseek'])
            ->where('recorded_at', '>=', $todayStart)
            ->sum('request_count');
        $todayModelRequests = (int) LeadRadarUsage::query()
            ->where('provider', 'siliconflow')
            ->where('recorded_at', '>=', $todayStart)
            ->sum('request_count');
        $todayModelTokens = (int) LeadRadarUsage::query()
            ->where('provider', 'siliconflow')
            ->where('recorded_at', '>=', $todayStart)
            ->selectRaw('COALESCE(SUM(input_tokens + output_tokens), 0) as total_tokens')
            ->value('total_tokens');

        try {
            $serviceHealth = $this->radarClient->health();
        } catch (RadarServiceException $exception) {
            $serviceHealth = [
                'status' => 'unreachable',
                'worker_running' => false,
                'fixed_ai_model' => (string) config('radar.fixed_ai_model'),
                'error' => $exception->getMessage(),
            ];
        }

        $billing = null;
        try {
            $billing = $this->radarClient->getBillingSettings();
            $billingUsed = is_array($billing['today_usage']['used'] ?? null)
                ? $billing['today_usage']['used']
                : null;
            if ($billingUsed !== null) {
                $todaySearchUsage = max($todaySearchUsage, (int) ($billingUsed['search_requests'] ?? 0));
                $todayModelRequests = max($todayModelRequests, (int) ($billingUsed['model_requests'] ?? 0));
                $todayModelTokens = max($todayModelTokens, (int) ($billingUsed['model_tokens'] ?? 0));
            }
        } catch (RadarServiceException) {
            $billing = null;
        }

        return [
            'date' => $todayBeijing,
            'kpis' => [
                'today_effective_new' => $todayEffectiveNew,
                'total_companies' => $totalCompanies,
                'contactable_count' => $contactableCount,
                'pending_count' => $pendingCount,
                'active_tasks_count' => $activeTasksCount,
                'total_tasks_count' => $totalTasksCount,
                'today_search_usage' => $todaySearchUsage,
                'today_model_requests' => $todayModelRequests,
                'today_model_tokens' => $todayModelTokens,
            ],
            'billing' => $billing,
            'service_health' => $serviceHealth,
            'fixed_ai_model' => (string) config('radar.fixed_ai_model', 'deepseek-ai/DeepSeek-V4.1-Flash'),
        ];
    }

    /**
     * 获取 113 执行器能力声明与固定推理模型标识。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function capabilities(): array
    {
        $capabilities = $this->radarClient->capabilities();
        $capabilities['fixed_ai_model'] = (string) ($capabilities['fixed_ai_model'] ?? config('radar.fixed_ai_model'));

        return $capabilities;
    }

    /**
     * 代理自然语言获客需求解析至 113，落地 parse 阶段用量账本并写入审计日志。
     *
     * @param string $query
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function parseRequirement(string $query, User $actor, ?Request $request = null): array
    {
        $parsed = $this->radarClient->parse($query);
        $this->usageService->recordParseUsage($parsed);

        $this->auditService->record(
            $actor,
            'task.parse',
            'parse',
            isset($parsed['parse_id']) ? (string) $parsed['parse_id'] : null,
            isset($parsed['owner_type']) ? (string) $parsed['owner_type'] : null,
            null,
            [
                'parse_id' => $parsed['parse_id'] ?? null,
                'provider' => $parsed['provider'] ?? null,
                'model' => $parsed['model'] ?? null,
                'usage' => $parsed['usage'] ?? null,
            ],
            $request,
        );

        return $parsed;
    }

    /**
     * 幂等创建智能获客任务：生成稳定 task_id、先落地本地任务行再提交 113，安全处理超时重放与参数冲突。
     *
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return array{task: LeadRadarTask, idempotent_replay: bool, remote_status: int}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function createTask(array $validated, User $actor, ?Request $request = null): array
    {
        if (isset($validated['account_owner']) && $validated['account_owner'] !== ''
            && ! $this->authorizationService->hasPermission($actor, RadarAuthorizationService::PERM_KEYS)
        ) {
            throw new RadarServiceException(
                '普通操作员不能指定费用归属，由服务端当前计费配置统一决定',
                403,
                ['code' => 'account_owner_forbidden'],
                'account_owner_forbidden',
            );
        }

        $decisionMode = strtolower((string) ($validated['decision_mode'] ?? 'program'));
        if ($decisionMode === 'none') {
            $decisionMode = 'program';
        }
        $searchProvider = strtolower((string) ($validated['search_provider'] ?? 'auto'));

        if ($decisionMode === 'deepseek' && in_array($searchProvider, ['serper', 'free'], true)) {
            throw new RadarServiceException(
                'serper 或 free 检索模式不支持 DeepSeek 分阶段决策，请改用 smart/auto/tavily 或选择纯程序模式',
                422,
                ['code' => 'incompatible_decision_provider'],
                'incompatible_decision_provider',
            );
        }

        $taskId = isset($validated['task_id']) && trim((string) $validated['task_id']) !== ''
            ? trim((string) $validated['task_id'])
            : $this->generateTaskId();

        $remotePayload = $this->buildRemoteTaskPayload($taskId, $validated, $decisionMode, $searchProvider);
        $canonicalParams = $this->canonicalizeParams($remotePayload);
        $visibility = (string) ($validated['visibility'] ?? config('radar.default_new_task_visibility', LeadRadarTask::VISIBILITY_PRIVATE));

        $existingTask = LeadRadarTask::query()->where('task_id', $taskId)->first();
        $createdLocally = false;

        if ($existingTask !== null) {
            if (isset($remotePayload['source_batches']) && $existingTask->visibility !== $visibility) {
                throw new RadarServiceException('复核任务可见范围已改变', 409);
            }
            $existingCanonical = $this->canonicalizeParams(
                is_array($existingTask->params_json) ? $existingTask->params_json : []
            );
            if ($existingCanonical !== $canonicalParams) {
                throw new RadarServiceException(
                    "任务编号 {$taskId} 已存在且业务参数不一致",
                    409,
                    ['code' => 'task_conflict', 'task_id' => $taskId],
                    'task_conflict',
                );
            }
            $taskModel = $existingTask;
        } else {
            $taskModel = LeadRadarTask::query()->create([
                'task_id' => $taskId,
                'source' => $this->toLocalSource((string) ($validated['source'] ?? 'mic-radar')),
                'mode' => (string) $remotePayload['mode'],
                'params_json' => $canonicalParams,
                'account_owner' => $remotePayload['account_owner'] ?? null,
                'decision_mode' => $decisionMode,
                'visibility' => $visibility,
                'parse_id' => $remotePayload['parse_id'] ?? null,
                'created_by' => $actor->id,
                'status' => LeadRadarTask::STATUS_QUEUED,
                'sync_status' => LeadRadarTask::SYNC_NOT_READY,
                'target_count' => (int) ($remotePayload['target'] ?? 20),
                'budget_limit' => (int) ($remotePayload['max_searches'] ?? 0),
                'last_event_seq' => 0,
            ]);
            $createdLocally = true;
        }

        try {
            $remoteResult = $this->radarClient->createTask($remotePayload);
        } catch (RadarServiceException $exception) {
            if ($createdLocally && $exception->statusCode >= 400 && $exception->statusCode < 500) {
                $taskModel->delete();
            } else {
                // 上游超时或网络中断时保留本地 task_id 行，允许使用同一 task_id 安全重试而不重复建单
                $taskModel->error_message = $exception->getMessage();
                $taskModel->save();
            }

            throw $exception;
        }

        $projectedTask = $this->projectRemoteTask($taskModel, $remoteResult['task']);

        if (! empty($projectedTask->parse_id)) {
            $this->usageService->linkParseToTask((string) $projectedTask->parse_id, $projectedTask->task_id);
        }

        $this->auditService->record(
            $actor,
            'task.create',
            'task',
            $projectedTask->task_id,
            $projectedTask->account_owner,
            null,
            [
                'task_id' => $projectedTask->task_id,
                'mode' => $projectedTask->mode,
                'decision_mode' => $projectedTask->decision_mode,
                'visibility' => $projectedTask->visibility,
                'status' => $projectedTask->status,
                'idempotent_replay' => $remoteResult['idempotent_replay'],
            ],
            $request,
        );

        return [
            'task' => $projectedTask,
            'idempotent_replay' => $remoteResult['idempotent_replay'],
            'remote_status' => $remoteResult['status'],
        ];
    }

    /**
     * 轮询 113 最新权威任务状态并投影至本地副本，附上本次运行已同步的决策摘要。
     *
     * @param string $taskId
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/02
     */
    public function pollTask(string $taskId): LeadRadarTask
    {
        $remoteTask = $this->radarClient->getTask($taskId);
        $taskModel = $this->findOrCreateLocalProjection($taskId, $remoteTask);

        $task = $this->projectRemoteTask($taskModel, $remoteTask);
        $task->setAttribute('decision_summary', $this->decisionSummary($task));

        return $task;
    }

    /**
     * 只提取本任务的选品示例、阶段、选择次数及停止原因，不向详情页传递整份批次快照。
     *
     * @param LeadRadarTask $task
     * @return array<string, mixed>|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/02
     */
    private function decisionSummary(LeadRadarTask $task): ?array
    {
        if ($task->sync_status !== LeadRadarTask::SYNC_SYNCED || ! $task->batch_key || ! $task->run_id) {
            return null;
        }

        $batch = LeadRadarBatch::query()
            ->where('source', $task->source)
            ->where('task_id', $task->task_id)
            ->where('batch_key', $task->batch_key)
            ->where('visibility', $task->visibility)
            ->where('is_withdrawn', false)
            ->first(['summary_json', 'reasons_json']);
        $summary = $batch?->summary_json;
        if (($summary['run_id'] ?? null) !== $task->run_id) {
            return null;
        }

        $agent = $summary['agent'] ?? [];
        $examples = array_filter($batch->reasons_json ?? [], 'is_string');
        $stages = array_filter($agent['stages'] ?? [], 'is_string');
        $choices = [];
        foreach (['first', 'local', 'hold', 'cn360', 'pay', 'serper_en'] as $action) {
            $count = $agent['decisions'][$action] ?? null;
            if (is_int($count) && $count > 0) {
                $choices[$action] = $count;
            }
        }

        return [
            'examples' => array_slice(array_values($examples), 0, 3),
            'stages' => array_values(array_intersect($stages, ['plan', 'rotate', 'refill', 'review1', 'review2'])),
            'choices' => $choices,
            'stop_reason' => $summary['discovery']['loop_stop_reason'] ?? $summary['discovery']['stop_reason'] ?? null,
        ];
    }

    /**
     * 增量拉取 113 任务事件并按 (task_id, seq) 幂等落库，严格单调推进 last_event_seq。
     *
     * @param string $taskId
     * @param int $after
     * @param int $limit
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function pollEvents(string $taskId, int $after = 0, int $limit = 100): array
    {
        $remote = $this->radarClient->getTaskEvents($taskId, $after, $limit);
        $remoteEvents = is_array($remote['events'] ?? null) ? $remote['events'] : [];

        $maxSeq = $after;
        foreach ($remoteEvents as $event) {
            if (! is_array($event) || ! isset($event['seq'])) {
                continue;
            }

            $seq = (int) $event['seq'];
            if ($seq > $maxSeq) {
                $maxSeq = $seq;
            }

            $eventCreatedAt = isset($event['created_at']) && is_string($event['created_at'])
                ? Carbon::parse($event['created_at'])->setTimezone(config('app.timezone'))
                : Carbon::now();

            LeadRadarTaskEvent::query()->firstOrCreate(
                [
                    'task_id' => $taskId,
                    'seq' => $seq,
                ],
                [
                    'event_type' => (string) ($event['event_type'] ?? 'info'),
                    'stage' => isset($event['stage']) ? (string) $event['stage'] : null,
                    'summary' => (string) ($event['summary'] ?? ''),
                    'payload_json' => $this->auditService->redactPayload(
                        is_array($event['payload'] ?? null) ? $event['payload'] : []
                    ),
                    'event_created_at' => $eventCreatedAt,
                ],
            );
        }

        $taskModel = LeadRadarTask::query()->where('task_id', $taskId)->first();
        if ($taskModel !== null && $maxSeq > (int) $taskModel->last_event_seq) {
            $taskModel->last_event_seq = $maxSeq;
            $taskModel->save();
        }

        $persistedLastSeq = $taskModel !== null ? (int) $taskModel->last_event_seq : $maxSeq;

        return [
            'task_id' => $taskId,
            'after' => $after,
            'last_seq' => max($after, $maxSeq, (int) ($remote['last_seq'] ?? 0), $persistedLastSeq),
            'events' => $remoteEvents,
        ];
    }

    /**
     * 暂停指定任务并单调更新本地副本及审计日志。
     *
     * @param string $taskId
     * @param User $actor
     * @param Request|null $request
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function pauseTask(string $taskId, User $actor, ?Request $request = null): LeadRadarTask
    {
        $beforeStatus = LeadRadarTask::query()->where('task_id', $taskId)->value('status');
        $remoteTask = $this->radarClient->pauseTask($taskId);
        $taskModel = $this->projectRemoteTask($this->findOrCreateLocalProjection($taskId, $remoteTask), $remoteTask);

        $this->auditService->record(
            $actor,
            'task.pause',
            'task',
            $taskId,
            $taskModel->account_owner,
            ['status' => $beforeStatus],
            ['status' => $taskModel->status, 'pause_reason' => $taskModel->pause_reason],
            $request,
        );

        return $taskModel;
    }

    /**
     * 恢复指定已暂停任务（支持同归属重绑密钥或显式降级为纯程序继续）并写入审计日志。
     *
     * @param string $taskId
     * @param array $validated
     * @param User $actor
     * @param Request|null $request
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function resumeTask(string $taskId, array $validated, User $actor, ?Request $request = null): LeadRadarTask
    {
        $beforeStatus = LeadRadarTask::query()->where('task_id', $taskId)->value('status');
        $payload = [];
        if (array_key_exists('rebind_same_owner', $validated)) {
            $payload['rebind_same_owner'] = (bool) $validated['rebind_same_owner'];
        }
        if (isset($validated['override_decision_mode']) && $validated['override_decision_mode'] !== '') {
            $payload['override_decision_mode'] = (string) $validated['override_decision_mode'];
        }

        $remoteTask = $this->radarClient->resumeTask($taskId, $payload);
        $taskModel = $this->projectRemoteTask($this->findOrCreateLocalProjection($taskId, $remoteTask), $remoteTask);

        $this->auditService->record(
            $actor,
            'task.resume',
            'task',
            $taskId,
            $taskModel->account_owner,
            ['status' => $beforeStatus],
            array_merge($payload, [
                'status' => $taskModel->status,
                'decision_mode' => $taskModel->decision_mode,
            ]),
            $request,
        );

        return $taskModel;
    }

    /**
     * 取消指定任务并写入审计日志。
     *
     * @param string $taskId
     * @param User $actor
     * @param Request|null $request
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function cancelTask(string $taskId, User $actor, ?Request $request = null): LeadRadarTask
    {
        $beforeStatus = LeadRadarTask::query()->where('task_id', $taskId)->value('status');
        $remoteTask = $this->radarClient->cancelTask($taskId);
        $taskModel = $this->projectRemoteTask($this->findOrCreateLocalProjection($taskId, $remoteTask), $remoteTask);

        $this->auditService->record(
            $actor,
            'task.cancel',
            'task',
            $taskId,
            $taskModel->account_owner,
            ['status' => $beforeStatus],
            ['status' => $taskModel->status],
            $request,
        );

        return $taskModel;
    }

    /**
     * 触发 113 对指定已完成/部分完成任务补同步未确认分片并记录审计日志。
     *
     * @param string $taskId
     * @param User $actor
     * @param Request|null $request
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function syncTask(string $taskId, User $actor, ?Request $request = null): array
    {
        $syncResult = $this->radarClient->syncTask($taskId);

        $taskModel = LeadRadarTask::query()->where('task_id', $taskId)->first();
        if ($taskModel !== null) {
            $remoteSyncStatus = (string) ($syncResult['sync_status'] ?? '');
            if ($remoteSyncStatus === LeadRadarTask::SYNC_SYNCED && $this->areLocalChunksComplete($taskModel)) {
                $taskModel->sync_status = LeadRadarTask::SYNC_SYNCED;
                if ($taskModel->synced_at === null) {
                    $taskModel->synced_at = Carbon::now();
                }
                if ($taskModel->batch_key === null) {
                    $resolvedBatchKey = LeadRadarBatch::query()
                        ->where('task_id', $taskId)
                        ->orderByDesc('id')
                        ->value('batch_key');
                    if (is_string($resolvedBatchKey) && $resolvedBatchKey !== '') {
                        $taskModel->batch_key = $resolvedBatchKey;
                    }
                }
            } elseif ($remoteSyncStatus !== '' && $taskModel->sync_status !== LeadRadarTask::SYNC_SYNCED) {
                $taskModel->sync_status = $remoteSyncStatus;
            }
            $taskModel->save();
        }

        $this->auditService->record(
            $actor,
            'task.sync',
            'task',
            $taskId,
            $taskModel?->account_owner,
            null,
            $syncResult,
            $request,
        );

        return $syncResult;
    }

    /**
     * 代理下载指定任务的授权报告文件并记录审计日志。
     *
     * @param string $taskId
     * @param string $kind
     * @param User $actor
     * @param Request|null $request
     * @return array{body: string, content_type: string, filename: string}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function downloadReport(string $taskId, string $kind, User $actor, ?Request $request = null): array
    {
        $report = $this->radarClient->downloadReport($taskId, $kind);
        $ownerType = LeadRadarTask::query()->where('task_id', $taskId)->value('account_owner');

        $this->auditService->record(
            $actor,
            'task.report.download',
            'task',
            $taskId,
            is_string($ownerType) ? $ownerType : null,
            null,
            [
                'kind' => $kind,
                'filename' => $report['filename'],
                'content_type' => $report['content_type'],
            ],
            $request,
        );

        return $report;
    }

    /**
     * 将 113 返回的任务权威快照单调投影到本地 lead_radar_tasks 行（防止乱序/重放回退终态或进度计数）。
     *
     * @param LeadRadarTask $taskModel
     * @param array $remote
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function projectRemoteTask(LeadRadarTask $taskModel, array $remote): LeadRadarTask
    {
        $wasTerminal = $taskModel->isTerminal();
        $incomingStatus = (string) ($remote['status'] ?? $taskModel->status);
        $incomingIsTerminal = in_array($incomingStatus, LeadRadarTask::TERMINAL_STATUSES, true);

        if (in_array($incomingStatus, LeadRadarTask::VALID_STATUSES, true)) {
            // 终态永不回退为非终态（如 completed 不得被旧响应倒退回 running）
            if (! $wasTerminal || $incomingIsTerminal) {
                $taskModel->status = $incomingStatus;
            }
        }

        $incomingSyncStatus = (string) ($remote['sync_status'] ?? $taskModel->sync_status);
        if ($incomingSyncStatus !== '' && $taskModel->sync_status !== LeadRadarTask::SYNC_SYNCED) {
            if ($incomingSyncStatus !== LeadRadarTask::SYNC_SYNCED || $this->areLocalChunksComplete($taskModel)) {
                $taskModel->sync_status = $incomingSyncStatus;
            }
        }

        if (! empty($remote['run_id'])) {
            $taskModel->run_id = (string) $remote['run_id'];
        }
        if (! empty($remote['batch_key']) && $taskModel->sync_status === LeadRadarTask::SYNC_SYNCED
            && $taskModel->mode !== 'snapshot_replay'
            && ($taskModel->mode !== 'pending_review' || ! empty($remote['effective_new_count']))) {
            $taskModel->batch_key = (string) $remote['batch_key'];
        }
        if (! empty($remote['account_owner'])) {
            $taskModel->account_owner = (string) $remote['account_owner'];
        }
        if (! empty($remote['decision_mode'])) {
            $taskModel->decision_mode = (string) $remote['decision_mode'];
        }
        if (! $wasTerminal || $incomingIsTerminal) {
            if (array_key_exists('stage', $remote)) {
                $taskModel->current_stage = $remote['stage'] !== null ? (string) $remote['stage'] : null;
            }
            if (array_key_exists('pending_count', $remote) && $remote['pending_count'] !== null) {
                $taskModel->pending_count = max(0, (int) $remote['pending_count']);
            }
            if (array_key_exists('pause_reason', $remote)) {
                $taskModel->pause_reason = $remote['pause_reason'] !== null ? (string) $remote['pause_reason'] : null;
            }
            if (array_key_exists('error_message', $remote)) {
                $taskModel->error_message = $remote['error_message'] !== null
                    ? $this->auditService->sanitizeText((string) $remote['error_message'])
                    : null;
            }
        }

        if (array_key_exists('shortfall_reason', $remote) && $remote['shortfall_reason'] !== null) {
            $taskModel->shortfall_reason = (string) $remote['shortfall_reason'];
        }

        $taskModel->discovered_count = max((int) $taskModel->discovered_count, (int) ($remote['discovered_count'] ?? 0));
        $taskModel->history_duplicate_count = max((int) $taskModel->history_duplicate_count, (int) ($remote['history_duplicate_count'] ?? 0));
        $taskModel->verified_count = max((int) $taskModel->verified_count, (int) ($remote['verified_count'] ?? 0));
        $taskModel->effective_new_count = max((int) $taskModel->effective_new_count, (int) ($remote['effective_new_count'] ?? 0));
        $taskModel->budget_used = max((int) $taskModel->budget_used, (int) ($remote['budget_used'] ?? 0));

        if (isset($remote['target']) && (int) $remote['target'] > 0) {
            $taskModel->target_count = (int) $remote['target'];
        }
        if (isset($remote['budget_limit']) && (int) $remote['budget_limit'] > 0) {
            $taskModel->budget_limit = (int) $remote['budget_limit'];
        }
        if (isset($remote['last_event_seq'])) {
            $taskModel->last_event_seq = max((int) $taskModel->last_event_seq, (int) $remote['last_event_seq']);
        }
        if (is_array($remote['usage'] ?? null)) {
            $taskModel->usage_summary_json = $this->auditService->redactPayload($remote['usage']);
        }
        if (is_array($remote['account_binding'] ?? null)) {
            $taskModel->account_binding_json = $this->auditService->redactPayload($remote['account_binding']);
        }
        if (array_key_exists('owner_frozen', $remote)) {
            $taskModel->owner_frozen = (bool) $remote['owner_frozen'];
        }
        if (array_key_exists('report_available', $remote)) {
            $taskModel->report_available = (bool) $remote['report_available'];
        }
        if (array_key_exists('report_filename', $remote) && $remote['report_filename'] !== null) {
            $taskModel->report_filename = basename((string) $remote['report_filename']);
        }
        if (! empty($remote['started_at'])) {
            $taskModel->started_at = Carbon::parse((string) $remote['started_at'])->setTimezone(config('app.timezone'));
        }
        if (! empty($remote['finished_at'])) {
            $taskModel->finished_at = Carbon::parse((string) $remote['finished_at'])->setTimezone(config('app.timezone'));
        }
        if (! empty($remote['synced_at']) && $taskModel->sync_status === LeadRadarTask::SYNC_SYNCED) {
            $taskModel->synced_at = Carbon::parse((string) $remote['synced_at'])->setTimezone(config('app.timezone'));
        }

        $taskModel->save();

        return $taskModel->refresh();
    }

    /**
     * 检查本地分片同步记录是否已全部确认（未开启分片追踪时默认返回 true）。
     *
     * @param LeadRadarTask $taskModel
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function areLocalChunksComplete(LeadRadarTask $taskModel): bool
    {
        $total = $taskModel->sync_chunks_total;
        if ($total === null || $total <= 0) {
            return true;
        }

        $acked = is_array($taskModel->sync_chunks_acked_json) ? $taskModel->sync_chunks_acked_json : [];
        $uniqueAcked = array_values(array_unique(array_map('intval', $acked)));
        sort($uniqueAcked);

        return $uniqueAcked === range(0, $total - 1);
    }

    /**
     * 查找或按 113 远端任务数据补建本地任务展示副本（默认私有隔离）。
     *
     * @param string $taskId
     * @param array $remote
     * @return LeadRadarTask
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function findOrCreateLocalProjection(string $taskId, array $remote): LeadRadarTask
    {
        $existing = LeadRadarTask::query()->where('task_id', $taskId)->first();
        if ($existing !== null) {
            return $existing;
        }

        return LeadRadarTask::query()->create([
            'task_id' => $taskId,
            'run_id' => isset($remote['run_id']) ? (string) $remote['run_id'] : null,
            'source' => $this->toLocalSource((string) ($remote['source'] ?? 'mic')),
            'mode' => (string) ($remote['mode'] ?? 'autonomous'),
            'params_json' => is_array($remote['spec'] ?? null) ? $remote['spec'] : [],
            'account_owner' => isset($remote['account_owner']) ? (string) $remote['account_owner'] : null,
            'decision_mode' => (string) ($remote['decision_mode'] ?? 'program'),
            'visibility' => (string) config('radar.default_new_task_visibility', LeadRadarTask::VISIBILITY_PRIVATE),
            'parse_id' => isset($remote['parse_id']) ? (string) $remote['parse_id'] : null,
            'status' => (string) ($remote['status'] ?? LeadRadarTask::STATUS_QUEUED),
            'sync_status' => (string) ($remote['sync_status'] ?? LeadRadarTask::SYNC_NOT_READY),
            'target_count' => (int) ($remote['target'] ?? 0),
            'budget_limit' => (int) ($remote['budget_limit'] ?? 0),
            'last_event_seq' => 0,
        ]);
    }

    /**
     * 组装仅含 113 白名单字段的任务提交载荷（过滤 Blog 侧专属字段如 visibility）。
     *
     * @param string $taskId
     * @param array $validated
     * @param string $decisionMode
     * @param string $searchProvider
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildRemoteTaskPayload(
        string $taskId,
        array $validated,
        string $decisionMode,
        string $searchProvider,
    ): array {
        $payload = [
            'task_id' => $taskId,
            'source' => $this->toRemoteSource((string) ($validated['source'] ?? 'mic')),
            'mode' => (string) $validated['mode'],
            'decision_mode' => $decisionMode,
            'search_provider' => $searchProvider,
        ];

        foreach (self::REMOTE_CREATE_FIELDS as $field) {
            if (in_array($field, ['source', 'mode', 'decision_mode', 'search_provider'], true)) {
                continue;
            }
            if (! array_key_exists($field, $validated) || $validated[$field] === null) {
                continue;
            }
            if ($field === 'account_owner' && trim((string) $validated[$field]) === '') {
                continue;
            }
            $payload[$field] = $validated[$field];
        }

        return $payload;
    }

    /**
     * 生成全局唯一的智能获客任务编号。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function generateTaskId(): string
    {
        $datePrefix = Carbon::now('Asia/Shanghai')->format('Ymd');

        return sprintf('MIC-%s-%s', $datePrefix, strtoupper(Str::random(8)));
    }

    /**
     * 规范化参数快照以便进行幂等冲突比对。
     *
     * @param array $params
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function canonicalizeParams(array $params): array
    {
        unset($params['task_id'], $params['parse_id']);
        ksort($params);

        foreach ($params as $key => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                ksort($value);
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /**
     * 将 Blog 雷达源标识转换为 113 任务源标识。
     *
     * @param string $source
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function toRemoteSource(string $source): string
    {
        return $source === 'mic-radar' ? 'mic' : $source;
    }

    /**
     * 将 113 任务源标识映射为 Blog 本地雷达源标识。
     *
     * @param string $source
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function toLocalSource(string $source): string
    {
        return $source === 'mic' ? 'mic-radar' : $source;
    }
}
