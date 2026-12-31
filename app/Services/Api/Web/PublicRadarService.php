<?php

namespace App\Services\Api\Web;

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PublicRadarService
{
    /**
     * 获取已启用雷达源列表及其汇总统计信息。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function sources(): array
    {
        $configuredSources = config('lead-radar.sources', []);
        $defaultSource = (string) config('lead-radar.default_source', 'mic-radar');

        $sourceList = [];
        foreach ($configuredSources as $sourceKey => $sourceMeta) {
            $batchModels = LeadRadarBatch::query()
                ->where('source', $sourceKey)
                ->get();

            $withdrawnKeys = $this->extractWithdrawnBatchKeys($batchModels);
            $activeBatches = $batchModels->filter(
                static fn (LeadRadarBatch $batch): bool => ! $batch->is_withdrawn
            )->values();
            $publicBatches = $batchModels->filter(
                static fn (LeadRadarBatch $batch): bool => $batch->isPublicBatch()
            )->values();

            $visibleCompanies = $this->filterVisibleCompanies(
                LeadRadarCompany::query()->where('source', $sourceKey)->get(),
                $withdrawnKeys,
            );

            $totalPhones = 0;
            $totalEmails = 0;
            foreach ($visibleCompanies as $companyModel) {
                $totalPhones += count($companyModel->phones_json ?? []);
                $totalEmails += count($companyModel->emails_json ?? []);
            }

            $sourceList[] = [
                'key' => (string) $sourceMeta['key'],
                'title' => (string) $sourceMeta['title'],
                'subtitle' => (string) $sourceMeta['subtitle'],
                'badge' => (string) $sourceMeta['badge'],
                'total_companies' => $visibleCompanies->count(),
                'total_batches' => $publicBatches->count(),
                'total_phones' => $totalPhones,
                'total_emails' => $totalEmails,
                'latest_synced_at' => $this->resolveLatestSyncedAt($activeBatches, $visibleCompanies),
            ];
        }

        return [
            'default_source' => $defaultSource,
            'sources' => $sourceList,
        ];
    }

    /**
     * 获取指定雷达源（可选按正式获客单批筛选）的公开只读作战池数据。
     *
     * @param string $source
     * @param string $batchKey
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function show(string $source, string $batchKey): ?array
    {
        $sourceMeta = config("lead-radar.sources.{$source}");
        if (! is_array($sourceMeta)) {
            return null;
        }

        $allBatchModels = LeadRadarBatch::query()
            ->where('source', $source)
            ->orderByDesc('batch_created_at')
            ->orderByDesc('id')
            ->get();

        $withdrawnKeys = $this->extractWithdrawnBatchKeys($allBatchModels);
        $activeBatchModels = $allBatchModels->filter(
            static fn (LeadRadarBatch $batch): bool => ! $batch->is_withdrawn
        )->values();
        $publicBatchModels = $allBatchModels->filter(
            static fn (LeadRadarBatch $batch): bool => $batch->isPublicBatch()
        )->values();
        $publicBatchKeys = $this->extractPublicBatchKeys($publicBatchModels);

        $allCompanyModels = LeadRadarCompany::query()
            ->where('source', $source)
            ->orderByDesc('sort_priority')
            ->orderBy('id')
            ->get();

        $visibleCompanies = $this->filterVisibleCompanies($allCompanyModels, $withdrawnKeys);

        $companyCountByBatch = $this->countCompaniesByBatch($visibleCompanies, $publicBatchKeys);
        $pendingCountByBatch = LeadRadarPending::query()
            ->where('source', $source)
            ->selectRaw('batch_key, COUNT(*) as aggregate')
            ->groupBy('batch_key')
            ->pluck('aggregate', 'batch_key')
            ->map(static fn ($count): int => (int) $count)
            ->all();

        $formattedBatches = [];
        $publicBatchByKey = [];
        foreach ($publicBatchModels as $batchModel) {
            $batchItem = $this->formatBatch(
                $batchModel,
                $companyCountByBatch[$batchModel->batch_key] ?? 0,
                $pendingCountByBatch[$batchModel->batch_key] ?? 0,
            );
            $formattedBatches[] = $batchItem;
            $publicBatchByKey[$batchModel->batch_key] = $batchItem;
        }

        $isAllBatches = $batchKey === 'ALL';
        $activeBatch = $isAllBatches ? null : ($publicBatchByKey[$batchKey] ?? null);

        if ($isAllBatches) {
            $filteredCompanies = $visibleCompanies;
            $formattedPending = [];
        } elseif (! isset($publicBatchKeys[$batchKey])) {
            $filteredCompanies = collect();
            $formattedPending = [];
        } else {
            $filteredCompanies = $visibleCompanies->filter(
                static fn (LeadRadarCompany $company): bool => in_array($batchKey, $company->batch_keys_json ?? [], true)
            )->values();

            $pendingModels = LeadRadarPending::query()
                ->where('source', $source)
                ->where('batch_key', $batchKey)
                ->orderBy('id')
                ->get();

            $formattedPending = $pendingModels->map(
                fn (LeadRadarPending $pendingModel): array => $this->formatPending($pendingModel)
            )->values()->all();
        }

        $formattedCompanies = $filteredCompanies->map(
            fn (LeadRadarCompany $companyModel): array => $this->formatCompany($companyModel, $publicBatchKeys)
        )->values()->all();

        return [
            'meta' => [
                'source' => (string) $sourceMeta['key'],
                'title' => (string) $sourceMeta['title'],
                'subtitle' => (string) $sourceMeta['subtitle'],
                'badge' => (string) $sourceMeta['badge'],
                'batch' => $batchKey,
                'active_batch' => $activeBatch,
                'total_batches' => count($formattedBatches),
                'latest_synced_at' => $this->resolveLatestSyncedAt($activeBatchModels, $visibleCompanies),
                'generated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ],
            'kpis' => $this->buildKpis($filteredCompanies, count($formattedPending)),
            'commodities' => $this->buildCommodities($filteredCompanies),
            'batches' => $formattedBatches,
            'companies' => $formattedCompanies,
            'pending' => $formattedPending,
        ];
    }

    /**
     * 提取已撤回隐藏的批次键集合。
     *
     * @param Collection<int, LeadRadarBatch> $batchModels
     * @return array<string, true>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function extractWithdrawnBatchKeys(Collection $batchModels): array
    {
        $withdrawn = [];
        foreach ($batchModels as $batchModel) {
            if ($batchModel->is_withdrawn) {
                $withdrawn[$batchModel->batch_key] = true;
            }
        }

        return $withdrawn;
    }

    /**
     * 提取公开可展示的正式获客批次键集合。
     *
     * @param Collection<int, LeadRadarBatch> $publicBatchModels
     * @return array<string, true>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function extractPublicBatchKeys(Collection $publicBatchModels): array
    {
        $publicKeys = [];
        foreach ($publicBatchModels as $batchModel) {
            $publicKeys[$batchModel->batch_key] = true;
        }

        return $publicKeys;
    }

    /**
     * 过滤掉全部关联批次均已撤回的企业，仅保留至少归属一个有效批次的可见企业。
     *
     * @param Collection<int, LeadRadarCompany> $companyModels
     * @param array<string, true> $withdrawnKeys
     * @return Collection<int, LeadRadarCompany>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function filterVisibleCompanies(Collection $companyModels, array $withdrawnKeys): Collection
    {
        return $companyModels->filter(function (LeadRadarCompany $companyModel) use ($withdrawnKeys): bool {
            $activeKeys = $this->resolveActiveCompanyBatchKeys($companyModel, $withdrawnKeys);

            return count($activeKeys) > 0;
        })->values();
    }

    /**
     * 计算单家企业在剔除撤回批次后的有效批次列表。
     *
     * @param LeadRadarCompany $companyModel
     * @param array<string, true> $withdrawnKeys
     * @return array<int, string>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function resolveActiveCompanyBatchKeys(LeadRadarCompany $companyModel, array $withdrawnKeys): array
    {
        $batchKeys = $companyModel->batch_keys_json ?? [];
        $activeKeys = [];

        foreach ($batchKeys as $key) {
            $normalizedKey = (string) $key;
            if ($normalizedKey !== '' && ! isset($withdrawnKeys[$normalizedKey])) {
                $activeKeys[] = $normalizedKey;
            }
        }

        return array_values(array_unique($activeKeys));
    }

    /**
     * 提取单家企业可对外展示的正式获客批次列表。
     *
     * @param LeadRadarCompany $companyModel
     * @param array<string, true> $publicBatchKeys
     * @return array<int, string>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolvePublicCompanyBatchKeys(LeadRadarCompany $companyModel, array $publicBatchKeys): array
    {
        $batchKeys = $companyModel->batch_keys_json ?? [];
        $visibleKeys = [];

        foreach ($batchKeys as $key) {
            $normalizedKey = (string) $key;
            if ($normalizedKey !== '' && isset($publicBatchKeys[$normalizedKey])) {
                $visibleKeys[] = $normalizedKey;
            }
        }

        return array_values(array_unique($visibleKeys));
    }

    /**
     * 按公开正式获客批次统计关联企业数。
     *
     * @param Collection<int, LeadRadarCompany> $visibleCompanies
     * @param array<string, true> $publicBatchKeys
     * @return array<string, int>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function countCompaniesByBatch(Collection $visibleCompanies, array $publicBatchKeys): array
    {
        $counts = [];
        foreach ($visibleCompanies as $companyModel) {
            foreach ($this->resolvePublicCompanyBatchKeys($companyModel, $publicBatchKeys) as $batchKey) {
                $counts[$batchKey] = ($counts[$batchKey] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * 聚合计算当前筛选范围内的 KPI 指标。
     *
     * @param Collection<int, LeadRadarCompany> $companies
     * @param int $pendingCount
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function buildKpis(Collection $companies, int $pendingCount): array
    {
        $tierACount = 0;
        $tierBCount = 0;
        $tierCCount = 0;
        $legacyCount = 0;
        $contactableCount = 0;
        $holdCount = 0;
        $attentionCount = 0;
        $totalPhones = 0;
        $totalEmails = 0;
        $vipCount = 0;
        $pendingVipCount = 0;
        $diamondCount = 0;
        $goldCount = 0;

        foreach ($companies as $companyModel) {
            match ($companyModel->match_tier) {
                'A' => $tierACount++,
                'B' => $tierBCount++,
                'C' => $tierCCount++,
                'legacy' => $legacyCount++,
                default => null,
            };

            if ($companyModel->hold_for_contact) {
                $holdCount++;
            } else {
                $contactableCount++;
            }

            if ($companyModel->has_attention) {
                $attentionCount++;
            }

            $totalPhones += count($companyModel->phones_json ?? []);
            $totalEmails += count($companyModel->emails_json ?? []);

            if ($companyModel->member_filter_tag === 'vip') {
                $vipCount++;
            } elseif ($companyModel->member_filter_tag === 'pending_vip') {
                $pendingVipCount++;
            }

            if ($companyModel->member_level === '钻石') {
                $diamondCount++;
            } elseif ($companyModel->member_level === '金牌') {
                $goldCount++;
            }
        }

        return [
            'total_companies' => $companies->count(),
            'tier_a_count' => $tierACount,
            'tier_b_count' => $tierBCount,
            'tier_c_count' => $tierCCount,
            'legacy_count' => $legacyCount,
            'contactable_count' => $contactableCount,
            'hold_count' => $holdCount,
            'attention_count' => $attentionCount,
            'total_phones' => $totalPhones,
            'total_emails' => $totalEmails,
            'vip_count' => $vipCount,
            'pending_vip_count' => $pendingVipCount,
            'diamond_count' => $diamondCount,
            'gold_count' => $goldCount,
            'pending_count' => $pendingCount,
        ];
    }

    /**
     * 聚合计算当前筛选范围内的大宗品种分布（按企业数降序）。
     *
     * @param Collection<int, LeadRadarCompany> $companies
     * @return array<int, array{commodity: string, sector: ?string, count: int}>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function buildCommodities(Collection $companies): array
    {
        $buckets = [];
        foreach ($companies as $companyModel) {
            $commodity = (string) $companyModel->commodity;
            if (! isset($buckets[$commodity])) {
                $buckets[$commodity] = [
                    'commodity' => $commodity,
                    'sector' => $companyModel->sector,
                    'count' => 0,
                ];
            }

            $buckets[$commodity]['count']++;
            if ($buckets[$commodity]['sector'] === null && $companyModel->sector !== null) {
                $buckets[$commodity]['sector'] = $companyModel->sector;
            }
        }

        $items = array_values($buckets);
        usort($items, static function (array $left, array $right): int {
            if ($left['count'] !== $right['count']) {
                return $right['count'] <=> $left['count'];
            }

            return strcmp($left['commodity'], $right['commodity']);
        });

        return $items;
    }

    /**
     * 解析有效批次与可见企业中的最新同步时间。
     *
     * @param Collection<int, LeadRadarBatch> $activeBatches
     * @param Collection<int, LeadRadarCompany> $visibleCompanies
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function resolveLatestSyncedAt(Collection $activeBatches, Collection $visibleCompanies): ?string
    {
        $latestTimestamp = null;

        foreach ($activeBatches as $batchModel) {
            if ($batchModel->updated_at !== null && ($latestTimestamp === null || $batchModel->updated_at->greaterThan($latestTimestamp))) {
                $latestTimestamp = $batchModel->updated_at;
            }
        }

        foreach ($visibleCompanies as $companyModel) {
            if ($companyModel->updated_at !== null && ($latestTimestamp === null || $companyModel->updated_at->greaterThan($latestTimestamp))) {
                $latestTimestamp = $companyModel->updated_at;
            }
        }

        return $latestTimestamp?->format('Y-m-d H:i:s');
    }

    /**
     * 格式化单条公开批次元数据输出结构。
     *
     * @param LeadRadarBatch $batchModel
     * @param int $companyCount
     * @param int $pendingCount
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function formatBatch(LeadRadarBatch $batchModel, int $companyCount, int $pendingCount): array
    {
        return [
            'id' => (int) $batchModel->id,
            'source' => (string) $batchModel->source,
            'batch_key' => (string) $batchModel->batch_key,
            'title' => (string) $batchModel->title,
            'origin_source' => (string) $batchModel->origin_source,
            'mode' => (string) $batchModel->mode,
            'target_count' => (int) $batchModel->target_count,
            'delivered_count' => (int) $batchModel->delivered_count,
            'contactable_count' => (int) $batchModel->contactable_count,
            'hold_count' => (int) $batchModel->hold_count,
            'shortfall_count' => (int) $batchModel->shortfall_count,
            'budget_used' => $batchModel->budget_used,
            'budget_limit' => $batchModel->budget_limit,
            'reasons' => $batchModel->reasons_json ?? [],
            'summary' => $batchModel->summary_json,
            'company_count' => $companyCount,
            'pending_count' => $pendingCount,
            'batch_created_at' => $batchModel->batch_created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $batchModel->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 格式化单家公开企业卡片输出结构（仅暴露公开正式获客批次标签）。
     *
     * @param LeadRadarCompany $companyModel
     * @param array<string, true> $publicBatchKeys
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function formatCompany(LeadRadarCompany $companyModel, array $publicBatchKeys): array
    {
        $publicCompanyBatchKeys = $this->resolvePublicCompanyBatchKeys($companyModel, $publicBatchKeys);
        $primaryBatchKey = (string) $companyModel->primary_batch_key;
        $publicPrimaryBatchKey = isset($publicBatchKeys[$primaryBatchKey])
            ? $primaryBatchKey
            : ($publicCompanyBatchKeys[0] ?? null);

        return [
            'id' => (int) $companyModel->id,
            'source' => (string) $companyModel->source,
            'lead_key' => (string) $companyModel->lead_key,
            'primary_batch_key' => $publicPrimaryBatchKey,
            'batch_keys' => $publicCompanyBatchKeys,
            'sub_id' => $companyModel->sub_id,
            'company_name' => (string) $companyModel->company_name,
            'cn_name' => $companyModel->cn_name,
            'en_name' => $companyModel->en_name,
            'origin_shop_en' => $companyModel->origin_shop_en,
            'address' => $companyModel->address,
            'match_tier' => (string) $companyModel->match_tier,
            'tier_label' => (string) $companyModel->tier_label,
            'member_level' => (string) $companyModel->member_level,
            'member_display' => (string) $companyModel->member_display,
            'member_filter_tag' => (string) $companyModel->member_filter_tag,
            'sector' => $companyModel->sector,
            'commodity' => (string) $companyModel->commodity,
            'role_type' => (string) $companyModel->role_type,
            'roles_label' => (string) $companyModel->roles_label,
            'recommend_product' => (string) $companyModel->recommend_product,
            'chain_label' => (string) $companyModel->chain_label,
            'hold_for_contact' => (bool) $companyModel->hold_for_contact,
            'has_attention' => (bool) $companyModel->has_attention,
            'review_method' => $companyModel->review_method,
            'matched_product' => $companyModel->matched_product,
            'follow_advice' => $companyModel->follow_advice,
            'group_siblings' => $companyModel->group_siblings_json ?? [],
            'material_relations' => $companyModel->material_relations_json ?? [],
            'phones' => $companyModel->phones_json ?? [],
            'emails' => $companyModel->emails_json ?? [],
            'tel_pitch' => (string) $companyModel->tel_pitch,
            'wx_pitch' => (string) $companyModel->wx_pitch,
            'evidence_links' => $companyModel->evidence_links_json ?? [],
            'search_text' => (string) $companyModel->search_text,
            'sort_priority' => (int) $companyModel->sort_priority,
            'call_status' => (string) $companyModel->call_status,
            'status_updated_by' => $companyModel->status_updated_by,
            'status_updated_at' => $companyModel->status_updated_at?->format('Y-m-d H:i:s'),
            'created_at' => $companyModel->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $companyModel->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 格式化单条待核实候选池记录输出结构。
     *
     * @param LeadRadarPending $pendingModel
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function formatPending(LeadRadarPending $pendingModel): array
    {
        return [
            'id' => (int) $pendingModel->id,
            'source' => (string) $pendingModel->source,
            'batch_key' => (string) $pendingModel->batch_key,
            'sub_id' => (string) $pendingModel->sub_id,
            'shop_en' => (string) $pendingModel->shop_en,
            'shop_url' => $pendingModel->shop_url,
            'commodity' => $pendingModel->commodity,
            'member_level' => $pendingModel->member_level,
            'reason' => $pendingModel->reason,
            'checked_date' => $pendingModel->checked_date,
            'retry_date' => $pendingModel->retry_date,
            'checked_urls' => $pendingModel->checked_urls_json ?? [],
        ];
    }
}
