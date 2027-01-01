<?php

namespace App\Services\Api\Admin;

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use App\Models\Admin\LeadRadarTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LeadRadarService
{
    /**
     * 在事务内幂等同步批次、跨批去重企业、待核实候选池与撤回隐藏标记（严禁覆盖既有外呼状态与已公开企业数据）。
     *
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function sync(array $payload): array
    {
        $source = (string) $payload['source'];
        $batchInputs = $payload['batches'] ?? [];
        $companyInputs = $payload['companies'] ?? [];
        $pendingInputs = $payload['pending'] ?? [];
        $withdrawBatchKeys = $payload['withdraw_batches'] ?? [];

        $taskId = isset($payload['task_id']) && trim((string) $payload['task_id']) !== ''
            ? trim((string) $payload['task_id'])
            : null;
        $chunkIndex = array_key_exists('chunk_index', $payload) && $payload['chunk_index'] !== null
            ? (int) $payload['chunk_index']
            : null;
        $chunksTotal = array_key_exists('chunks_total', $payload) && $payload['chunks_total'] !== null
            ? (int) $payload['chunks_total']
            : null;
        $usageSummary = is_array($payload['usage'] ?? null) ? $payload['usage'] : null;
        $shortfallReason = isset($payload['shortfall_reason']) && trim((string) $payload['shortfall_reason']) !== ''
            ? trim((string) $payload['shortfall_reason'])
            : null;
        $explicitVisibility = isset($payload['visibility']) && in_array($payload['visibility'], [
            LeadRadarBatch::VISIBILITY_PRIVATE,
            LeadRadarBatch::VISIBILITY_PUBLIC,
        ], true) ? (string) $payload['visibility'] : null;

        return DB::transaction(function () use (
            $source,
            $batchInputs,
            $companyInputs,
            $pendingInputs,
            $withdrawBatchKeys,
            $taskId,
            $chunkIndex,
            $chunksTotal,
            $usageSummary,
            $shortfallReason,
            $explicitVisibility,
        ): array {
            $taskModel = $taskId !== null
                ? LeadRadarTask::query()->where('task_id', $taskId)->first()
                : null;

            $effectiveVisibility = $this->resolveEffectiveVisibility($taskId, $taskModel, $explicitVisibility);

            $batchesUpserted = $this->upsertBatches(
                $source,
                $batchInputs,
                $taskId,
                $effectiveVisibility,
                $shortfallReason,
                $chunkIndex,
                $chunksTotal,
            );
            $batchesWithdrawn = $this->withdrawBatches($source, $withdrawBatchKeys);
            [$companiesCreated, $companiesUpdated] = $this->upsertCompanies(
                $source,
                $companyInputs,
                $effectiveVisibility,
            );
            $pendingUpserted = $this->upsertPending($source, $pendingInputs, $effectiveVisibility);
            $touchedShops = array_merge(array_column($companyInputs, 'sub_id'), array_column($pendingInputs, 'sub_id'));
            $this->reconcilePromotions($source, $effectiveVisibility, $touchedShops);

            $chunkTracking = $this->trackTaskChunkConfirmation(
                $taskId,
                $taskModel,
                $chunkIndex,
                $chunksTotal,
                $usageSummary,
                $shortfallReason,
            );

            $summary = [
                'source' => $source,
                'batches_upserted' => $batchesUpserted,
                'batches_withdrawn' => $batchesWithdrawn,
                'companies_created' => $companiesCreated,
                'companies_updated' => $companiesUpdated,
                'companies_upserted' => $companiesCreated + $companiesUpdated,
                'pending_upserted' => $pendingUpserted,
                'visibility' => $effectiveVisibility,
            ];

            if ($taskId !== null) {
                $summary = array_merge($summary, $chunkTracking);
            }

            return $summary;
        });
    }

    /**
     * 更新单家企业的权威外呼状态并记录操作人与更新时间。
     *
     * @param int $companyId
     * @param string $callStatus
     * @param int $operatorId
     * @return LeadRadarCompany
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function updateCallStatus(
        int $companyId,
        string $callStatus,
        int $operatorId,
    ): LeadRadarCompany {
        $companyModel = LeadRadarCompany::query()->findOrFail($companyId);
        $companyModel->call_status = $callStatus;
        $companyModel->status_updated_by = $operatorId;
        $companyModel->status_updated_at = Carbon::now();
        $companyModel->save();

        return $companyModel->refresh();
    }

    /**
     * 解析本次同步的有效可见范围（携带 task_id 的新任务默认保持 private，避免未确认前流入公开雷达）。
     *
     * @param string|null $taskId
     * @param LeadRadarTask|null $taskModel
     * @param string|null $explicitVisibility
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveEffectiveVisibility(
        ?string $taskId,
        ?LeadRadarTask $taskModel,
        ?string $explicitVisibility,
    ): string {
        if ($explicitVisibility !== null) {
            return $explicitVisibility;
        }

        if ($taskId !== null) {
            return (string) ($taskModel?->visibility ?: config('radar.default_new_task_visibility', LeadRadarBatch::VISIBILITY_PRIVATE));
        }

        return LeadRadarBatch::VISIBILITY_PUBLIC;
    }

    /**
     * 幂等写入或更新获客批次元数据（保留私有隔离标记与分片确认状态）。
     *
     * @param string $source
     * @param array<int, array> $batchInputs
     * @param string|null $taskId
     * @param string $effectiveVisibility
     * @param string|null $shortfallReason
     * @param int|null $chunkIndex
     * @param int|null $chunksTotal
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function upsertBatches(
        string $source,
        array $batchInputs,
        ?string $taskId,
        string $effectiveVisibility,
        ?string $shortfallReason,
        ?int $chunkIndex,
        ?int $chunksTotal,
    ): int {
        $upsertedCount = 0;

        foreach ($batchInputs as $batchInput) {
            $batchKey = (string) $batchInput['batch_key'];
            $existingBatch = LeadRadarBatch::query()
                ->where('source', $source)
                ->where('batch_key', $batchKey)
                ->first();

            $batchTaskId = isset($batchInput['task_id']) && trim((string) $batchInput['task_id']) !== ''
                ? trim((string) $batchInput['task_id'])
                : $taskId;
            $batchVisibility = isset($batchInput['visibility']) && in_array($batchInput['visibility'], [
                LeadRadarBatch::VISIBILITY_PRIVATE,
                LeadRadarBatch::VISIBILITY_PUBLIC,
            ], true)
                ? (string) $batchInput['visibility']
                : ($existingBatch !== null && ! $existingBatch->isPrivate() && $effectiveVisibility === LeadRadarBatch::VISIBILITY_PRIVATE
                    ? LeadRadarBatch::VISIBILITY_PUBLIC
                    : $effectiveVisibility);

            $ackedChunks = $this->mergeChunkAckList(
                is_array($existingBatch?->sync_chunks_acked_json) ? $existingBatch->sync_chunks_acked_json : [],
                $chunkIndex,
            );

            $attributes = [
                'task_id' => $batchTaskId ?? $existingBatch?->task_id,
                'title' => (string) $batchInput['title'],
                'origin_source' => (string) $batchInput['origin_source'],
                'mode' => (string) $batchInput['mode'],
                'visibility' => $batchVisibility,
                'budget_used' => $batchInput['budget_used'] ?? null,
                'budget_limit' => $batchInput['budget_limit'] ?? null,
                'reasons_json' => $batchInput['reasons'] ?? null,
                'summary_json' => $batchInput['summary'] ?? null,
                'is_withdrawn' => (bool) ($batchInput['is_withdrawn'] ?? false),
                'batch_created_at' => isset($batchInput['batch_created_at'])
                    ? Carbon::parse((string) $batchInput['batch_created_at'])->setTimezone(config('app.timezone'))
                    : null,
            ];

            $resolvedShortfallReason = $batchInput['shortfall_reason'] ?? $shortfallReason;
            if ($resolvedShortfallReason !== null) {
                $attributes['shortfall_reason'] = (string) $resolvedShortfallReason;
            }
            if ($chunksTotal !== null) {
                $attributes['sync_chunks_total'] = $chunksTotal;
            }
            if ($ackedChunks !== []) {
                $attributes['sync_chunks_acked_json'] = $ackedChunks;
            }

            foreach (['target_count', 'delivered_count', 'contactable_count', 'hold_count', 'shortfall_count'] as $counterField) {
                if (array_key_exists($counterField, $batchInput)) {
                    $attributes[$counterField] = (int) $batchInput[$counterField];
                }
            }

            LeadRadarBatch::query()->updateOrCreate(
                [
                    'source' => $source,
                    'batch_key' => $batchKey,
                ],
                $attributes,
            );
            $upsertedCount++;
        }

        return $upsertedCount;
    }

    /**
     * 将指定批次标记为已撤回隐藏。
     *
     * @param string $source
     * @param array<int, string> $withdrawBatchKeys
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function withdrawBatches(string $source, array $withdrawBatchKeys): int
    {
        $uniqueKeys = array_values(array_unique($withdrawBatchKeys));
        if (count($uniqueKeys) === 0) {
            return 0;
        }

        return LeadRadarBatch::query()
            ->where('source', $source)
            ->whereIn('batch_key', $uniqueKeys)
            ->update([
                'is_withdrawn' => true,
                'updated_at' => Carbon::now(),
            ]);
    }

    /**
     * 幂等写入或更新企业线索（已存在企业保留首次批次与外呼跟进状态；私有任务重遇既有公开企业时严禁覆盖公开字段）。
     *
     * @param string $source
     * @param array<int, array> $companyInputs
     * @param string $effectiveVisibility
     * @return array{0: int, 1: int}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function upsertCompanies(string $source, array $companyInputs, string $effectiveVisibility): array
    {
        $createdCount = 0;
        $updatedCount = 0;
        $activeSalesBatchKeys = $this->resolveActiveSalesBatchKeys($source);
        $todayBeijing = Carbon::now('Asia/Shanghai')->toDateString();

        foreach ($companyInputs as $companyInput) {
            $leadKey = (string) $companyInput['lead_key'];
            $primaryBatchKey = (string) $companyInput['primary_batch_key'];
            $incomingBatchKeys = array_values(array_unique(array_map(
                static fn ($batchKey): string => (string) $batchKey,
                $companyInput['batch_keys'],
            )));
            $hasIncomingSalesBatch = $this->containsSalesBatch(
                $primaryBatchKey,
                $incomingBatchKeys,
                $activeSalesBatchKeys,
            );

            $evidenceAttributes = [
                'sub_id' => $companyInput['sub_id'] ?? null,
                'company_name' => (string) $companyInput['company_name'],
                'cn_name' => $companyInput['cn_name'] ?? null,
                'en_name' => $companyInput['en_name'] ?? null,
                'origin_shop_en' => $companyInput['origin_shop_en'] ?? null,
                'address' => $companyInput['address'] ?? null,
                'match_tier' => (string) $companyInput['match_tier'],
                'tier_label' => (string) $companyInput['tier_label'],
                'member_level' => (string) $companyInput['member_level'],
                'member_display' => (string) $companyInput['member_display'],
                'member_filter_tag' => (string) $companyInput['member_filter_tag'],
                'sector' => $companyInput['sector'] ?? null,
                'commodity' => (string) $companyInput['commodity'],
                'role_type' => (string) $companyInput['role_type'],
                'roles_label' => (string) $companyInput['roles_label'],
                'recommend_product' => (string) $companyInput['recommend_product'],
                'chain_label' => (string) $companyInput['chain_label'],
                'hold_for_contact' => (bool) $companyInput['hold_for_contact'],
                'has_attention' => (bool) $companyInput['has_attention'],
                'review_method' => $companyInput['review_method'] ?? null,
                'matched_product' => $companyInput['matched_product'] ?? null,
                'follow_advice' => $companyInput['follow_advice'] ?? null,
                'group_siblings_json' => $companyInput['group_siblings'] ?? null,
                'material_relations_json' => $companyInput['material_relations'] ?? null,
                'phones_json' => array_values($companyInput['phones']),
                'emails_json' => $companyInput['emails'] ?? null,
                'tel_pitch' => (string) $companyInput['tel_pitch'],
                'wx_pitch' => (string) $companyInput['wx_pitch'],
                'evidence_links_json' => $companyInput['evidence_links'] ?? null,
                'search_text' => (string) $companyInput['search_text'],
                'sort_priority' => (int) $companyInput['sort_priority'],
            ];

            $existingCompany = LeadRadarCompany::query()
                ->where('source', $source)
                ->where('lead_key', $leadKey)
                ->first();

            if ($existingCompany === null) {
                LeadRadarCompany::query()->create(array_merge($evidenceAttributes, [
                    'source' => $source,
                    'lead_key' => $leadKey,
                    'primary_batch_key' => $primaryBatchKey,
                    'visibility' => $effectiveVisibility,
                    'first_formal_date' => $hasIncomingSalesBatch ? $todayBeijing : null,
                    'batch_keys_json' => $incomingBatchKeys,
                    'call_status' => LeadRadarCompany::STATUS_NEW,
                    'status_updated_by' => null,
                    'status_updated_at' => null,
                ]));
                $createdCount++;
            } else {
                $existingBatchKeys = is_array($existingCompany->batch_keys_json)
                    ? $existingCompany->batch_keys_json
                    : [];
                $mergedBatchKeys = array_values(array_unique(array_merge(
                    $existingBatchKeys,
                    $incomingBatchKeys,
                )));

                // 私有任务重遇既有公开企业时：保持原有公开可见性、外呼状态与所有公开展示/派生搜索字段完全不变，
                // 仅在 batch_keys_json 中追加关联批次以供岛主后台追溯，杜绝任何私有任务元数据泄露至公开雷达。
                if (! $existingCompany->isPrivate() && $effectiveVisibility === LeadRadarCompany::VISIBILITY_PRIVATE) {
                    $existingCompany->batch_keys_json = $mergedBatchKeys;
                    $existingCompany->timestamps = false;
                    $existingCompany->save();
                    $existingCompany->timestamps = true;
                    $updatedCount++;
                    continue;
                }

                // 仅更新线索字段与关联批次集合，严禁覆盖既有 call_status / status_updated_by / status_updated_at；
                // first_formal_date 仅在首次进入有效正式获客（sales）批次时按北京时间一次性冻结，后续重同步或跨日重复永不覆盖。
                $updateAttributes = array_merge($evidenceAttributes, [
                    'batch_keys_json' => $mergedBatchKeys,
                    'visibility' => $effectiveVisibility === LeadRadarCompany::VISIBILITY_PUBLIC
                        ? LeadRadarCompany::VISIBILITY_PUBLIC
                        : ($existingCompany->visibility ?? LeadRadarCompany::VISIBILITY_PRIVATE),
                ]);
                if ($existingCompany->first_formal_date === null && $hasIncomingSalesBatch) {
                    $updateAttributes['first_formal_date'] = $todayBeijing;
                }

                $existingCompany->fill($updateAttributes);
                $existingCompany->save();
                $updatedCount++;
            }
        }

        return [$createdCount, $updatedCount];
    }

    /**
     * 将同范围、已在有效销售批次正式入库的原店移出待查池。保留历史，不把独立同行算作原店。
     * 调用方在同步或定向补账事务内执行。
     *
     * @param string $source
     * @param string $visibility
     * @param array<int, string|null> $shops
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/02
     */
    public function reconcilePromotions(string $source, string $visibility, array $shops): int
    {
        $shops = array_values(array_unique(array_filter($shops, fn ($shop) => is_string($shop) && trim($shop) !== '')));
        if ($shops === []) {
            return 0;
        }
        $pending = LeadRadarPending::query()->where('source', $source)->where('visibility', $visibility)
            ->whereIn('sub_id', $shops)->unresolved()->lockForUpdate()->get();
        if ($pending->isEmpty()) {
            return 0;
        }
        $active = LeadRadarBatch::query()->where('source', $source)->where('visibility', $visibility)
            ->where('mode', LeadRadarBatch::MODE_SALES)->where('is_withdrawn', false)->pluck('batch_key')->flip();
        $resolved = LeadRadarCompany::query()->where('source', $source)->where('visibility', $visibility)
            ->whereIn('sub_id', $pending->pluck('sub_id'))->whereIn('match_tier', ['A', 'B'])
            ->where('hold_for_contact', false)->get()
            ->filter(fn ($company) => ! empty($company->phones_json)
                && $this->containsSalesBatch($company->primary_batch_key, $company->batch_keys_json ?? [], $active->all()))
            ->pluck('sub_id')->flip();
        $count = 0;
        foreach ($pending as $row) {
            if ($resolved->has($row->sub_id)) {
                $row->update(['retry_date' => null, 'reason' => '已转正 · '.($row->reason ?? '原店复核通过')]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * 查询指定雷达源当前所有有效（未撤回）的正式获客批次键集合。
     *
     * @param string $source
     * @return array<string, true>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveActiveSalesBatchKeys(string $source): array
    {
        $batchKeys = LeadRadarBatch::query()
            ->where('source', $source)
            ->where('mode', LeadRadarBatch::MODE_SALES)
            ->where('is_withdrawn', false)
            ->pluck('batch_key')
            ->all();

        $keySet = [];
        foreach ($batchKeys as $batchKey) {
            $normalizedKey = (string) $batchKey;
            if ($normalizedKey !== '') {
                $keySet[$normalizedKey] = true;
            }
        }

        return $keySet;
    }

    /**
     * 判断本次同步的企业批次集合中是否包含至少一个有效正式获客批次。
     *
     * @param string $primaryBatchKey
     * @param array<int, string> $incomingBatchKeys
     * @param array<string, true> $activeSalesBatchKeys
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function containsSalesBatch(
        string $primaryBatchKey,
        array $incomingBatchKeys,
        array $activeSalesBatchKeys,
    ): bool {
        if (isset($activeSalesBatchKeys[$primaryBatchKey])) {
            return true;
        }

        foreach ($incomingBatchKeys as $batchKey) {
            if (isset($activeSalesBatchKeys[$batchKey])) {
                return true;
            }
        }

        return false;
    }

    /**
     * 幂等写入或更新单批待核实候选池记录（继承批次可见范围隔离）。
     *
     * @param string $source
     * @param array<int, array> $pendingInputs
     * @param string $effectiveVisibility
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function upsertPending(string $source, array $pendingInputs, string $effectiveVisibility): int
    {
        $upsertedCount = 0;

        foreach ($pendingInputs as $pendingInput) {
            $previous = LeadRadarPending::query()->where('source', $source)
                ->where('batch_key', $pendingInput['batch_key'])->where('sub_id', $pendingInput['sub_id'])
                ->lockForUpdate()->first();
            if (str_starts_with((string) $previous?->reason, '已转正')) {
                continue;
            }
            LeadRadarPending::query()->updateOrCreate(
                [
                    'source' => $source,
                    'batch_key' => (string) $pendingInput['batch_key'],
                    'sub_id' => (string) $pendingInput['sub_id'],
                ],
                [
                    'visibility' => $effectiveVisibility,
                    'shop_en' => (string) $pendingInput['shop_en'],
                    'shop_url' => $pendingInput['shop_url'] ?? null,
                    'commodity' => $pendingInput['commodity'] ?? null,
                    'member_level' => $pendingInput['member_level'] ?? null,
                    'reason' => $pendingInput['reason'] ?? null,
                    'checked_date' => $pendingInput['checked_date'] ?? null,
                    'retry_date' => $pendingInput['retry_date'] ?? null,
                    'checked_urls_json' => $pendingInput['checked_urls'] ?? null,
                ],
            );
            $upsertedCount++;
        }

        return $upsertedCount;
    }

    /**
     * 在批次与任务维度幂等追踪已确认的分片序号，仅当 0..chunks_total-1 全部确认后才将任务标为 synced 并关联 batch_key。
     *
     * @param string|null $taskId
     * @param LeadRadarTask|null $taskModel
     * @param int|null $chunkIndex
     * @param int|null $chunksTotal
     * @param array|null $usageSummary
     * @param string|null $shortfallReason
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function trackTaskChunkConfirmation(
        ?string $taskId,
        ?LeadRadarTask $taskModel,
        ?int $chunkIndex,
        ?int $chunksTotal,
        ?array $usageSummary,
        ?string $shortfallReason,
    ): array {
        if ($taskId === null) {
            return [];
        }

        $effectiveChunkIndex = $chunkIndex ?? 0;
        $effectiveChunksTotal = $chunksTotal ?? 1;

        $linkedBatches = LeadRadarBatch::query()
            ->where('task_id', $taskId)
            ->orderByDesc('id')
            ->get();

        $mergedBatchAcked = [];
        foreach ($linkedBatches as $batchModel) {
            $batchAcked = $this->mergeChunkAckList(
                is_array($batchModel->sync_chunks_acked_json) ? $batchModel->sync_chunks_acked_json : [],
                $effectiveChunkIndex,
            );
            $batchModel->sync_chunks_total = $effectiveChunksTotal;
            $batchModel->sync_chunks_acked_json = $batchAcked;
            if ($shortfallReason !== null) {
                $batchModel->shortfall_reason = $shortfallReason;
            }
            $batchModel->save();
            $mergedBatchAcked = array_values(array_unique(array_merge($mergedBatchAcked, $batchAcked)));
        }

        $existingTaskAcked = is_array($taskModel?->sync_chunks_acked_json)
            ? $taskModel->sync_chunks_acked_json
            : [];
        $ackedChunks = $this->mergeChunkAckList(
            array_merge($existingTaskAcked, $mergedBatchAcked),
            $effectiveChunkIndex,
        );

        $allChunksAcked = $effectiveChunksTotal > 0 && $ackedChunks === range(0, $effectiveChunksTotal - 1);
        $resolvedBatchKey = $linkedBatches->first()?->batch_key;

        if ($taskModel !== null) {
            $taskModel->sync_chunks_total = $effectiveChunksTotal;
            $taskModel->sync_chunks_acked_json = $ackedChunks;

            if ($usageSummary !== null) {
                $taskModel->usage_summary_json = $usageSummary;
            }
            if ($shortfallReason !== null) {
                $taskModel->shortfall_reason = $shortfallReason;
            }

            if ($allChunksAcked) {
                $taskModel->sync_status = LeadRadarTask::SYNC_SYNCED;
                if ($resolvedBatchKey !== null && $resolvedBatchKey !== '') {
                    $taskModel->batch_key = (string) $resolvedBatchKey;
                }
                if ($taskModel->synced_at === null) {
                    $taskModel->synced_at = Carbon::now();
                }
            } elseif ($taskModel->sync_status !== LeadRadarTask::SYNC_SYNCED) {
                $taskModel->sync_status = LeadRadarTask::SYNC_SYNCING;
            }

            $taskModel->save();
        }

        return [
            'task_id' => $taskId,
            'chunk_index' => $effectiveChunkIndex,
            'chunks_total' => $effectiveChunksTotal,
            'acked_chunks' => $ackedChunks,
            'all_chunks_acked' => $allChunksAcked,
            'sync_status' => $allChunksAcked ? LeadRadarTask::SYNC_SYNCED : LeadRadarTask::SYNC_SYNCING,
            'batch_key' => $allChunksAcked ? $resolvedBatchKey : null,
        ];
    }

    /**
     * 合并并升序去重已确认同步的分片序号数组。
     *
     * @param array $existing
     * @param int|null $incomingChunkIndex
     * @return array<int, int>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function mergeChunkAckList(array $existing, ?int $incomingChunkIndex): array
    {
        $normalized = array_map('intval', $existing);
        if ($incomingChunkIndex !== null && $incomingChunkIndex >= 0) {
            $normalized[] = $incomingChunkIndex;
        }
        $unique = array_values(array_unique($normalized));
        sort($unique);

        return $unique;
    }
}
