<?php

namespace App\Services\Api\Admin;

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LeadRadarService
{
    /**
     * 在事务内幂等同步批次、跨批去重企业、待核实候选池与撤回隐藏标记（严禁覆盖既有外呼状态）。
     *
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function sync(array $payload): array
    {
        $source = (string) $payload['source'];
        $batchInputs = $payload['batches'] ?? [];
        $companyInputs = $payload['companies'] ?? [];
        $pendingInputs = $payload['pending'] ?? [];
        $withdrawBatchKeys = $payload['withdraw_batches'] ?? [];

        return DB::transaction(function () use (
            $source,
            $batchInputs,
            $companyInputs,
            $pendingInputs,
            $withdrawBatchKeys,
        ): array {
            $batchesUpserted = $this->upsertBatches($source, $batchInputs);
            $batchesWithdrawn = $this->withdrawBatches($source, $withdrawBatchKeys);
            [$companiesCreated, $companiesUpdated] = $this->upsertCompanies($source, $companyInputs);
            $pendingUpserted = $this->upsertPending($source, $pendingInputs);

            return [
                'source' => $source,
                'batches_upserted' => $batchesUpserted,
                'batches_withdrawn' => $batchesWithdrawn,
                'companies_created' => $companiesCreated,
                'companies_updated' => $companiesUpdated,
                'companies_upserted' => $companiesCreated + $companiesUpdated,
                'pending_upserted' => $pendingUpserted,
            ];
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
     * 幂等写入或更新获客批次元数据。
     *
     * @param string $source
     * @param array<int, array> $batchInputs
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function upsertBatches(string $source, array $batchInputs): int
    {
        $upsertedCount = 0;

        foreach ($batchInputs as $batchInput) {
            $batchKey = (string) $batchInput['batch_key'];
            $attributes = [
                'title' => (string) $batchInput['title'],
                'origin_source' => (string) $batchInput['origin_source'],
                'mode' => (string) $batchInput['mode'],
                'budget_used' => $batchInput['budget_used'] ?? null,
                'budget_limit' => $batchInput['budget_limit'] ?? null,
                'reasons_json' => $batchInput['reasons'] ?? null,
                'summary_json' => $batchInput['summary'] ?? null,
                'is_withdrawn' => (bool) ($batchInput['is_withdrawn'] ?? false),
                'batch_created_at' => isset($batchInput['batch_created_at'])
                    ? Carbon::parse((string) $batchInput['batch_created_at'])->setTimezone(config('app.timezone'))
                    : null,
            ];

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
     * 幂等写入或更新企业线索（已存在企业保留首次批次与外呼跟进状态，仅合并批次集合并刷新线索字段）。
     *
     * @param string $source
     * @param array<int, array> $companyInputs
     * @return array{0: int, 1: int}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function upsertCompanies(string $source, array $companyInputs): array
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

                // 仅更新线索字段与关联批次集合，严禁覆盖既有 call_status / status_updated_by / status_updated_at；
                // first_formal_date 仅在首次进入有效正式获客（sales）批次时按北京时间一次性冻结，后续重同步或跨日重复永不覆盖。
                $updateAttributes = array_merge($evidenceAttributes, [
                    'batch_keys_json' => $mergedBatchKeys,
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
     * 幂等写入或更新单批待核实候选池记录。
     *
     * @param string $source
     * @param array<int, array> $pendingInputs
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function upsertPending(string $source, array $pendingInputs): int
    {
        $upsertedCount = 0;

        foreach ($pendingInputs as $pendingInput) {
            LeadRadarPending::query()->updateOrCreate(
                [
                    'source' => $source,
                    'batch_key' => (string) $pendingInput['batch_key'],
                    'sub_id' => (string) $pendingInput['sub_id'],
                ],
                [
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
}
