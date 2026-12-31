<?php

namespace App\Services\Api\Web;

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PublicRadarService
{
    public const VIEW_MODE_DAY = 'day';
    public const VIEW_MODE_ALL = 'all';

    /**
     * 获取已启用雷达源列表及其公开汇总统计信息（不暴露内部批次与运营指标）。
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

            $excludedBatchKeys = $this->extractPublicExcludedBatchKeys($batchModels);
            $activeBatches = $batchModels->filter(
                static fn (LeadRadarBatch $batch): bool => ! $batch->is_withdrawn && ! $batch->isPrivate()
            )->values();
            $publicBatchKeys = $this->extractPublicBatchKeys(
                $batchModels->filter(
                    static fn (LeadRadarBatch $batch): bool => $batch->isPublicBatch()
                )->values()
            );

            $visibleCompanies = $this->filterVisibleCompanies(
                LeadRadarCompany::query()
                    ->where('source', $sourceKey)
                    ->where(static function ($query): void {
                        $query->whereNull('visibility')
                            ->orWhere('visibility', '!=', LeadRadarCompany::VISIBILITY_PRIVATE);
                    })
                    ->get(),
                $excludedBatchKeys,
                false,
            );

            $dailySummary = $this->buildDailySummaries($visibleCompanies, $publicBatchKeys);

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
                'total_phones' => $totalPhones,
                'total_emails' => $totalEmails,
                'latest_formal_date' => $dailySummary['latest_date'],
                'latest_synced_at' => $this->resolveLatestSyncedAt($activeBatches, $visibleCompanies),
            ];
        }

        return [
            'default_source' => $defaultSource,
            'sources' => $sourceList,
        ];
    }

    /**
     * 获取指定雷达源的面向公众只读数据（支持按日新增与全部企业，严格剥离内部运营字段）。
     *
     * @param string $source
     * @param string $mode
     * @param string|null $date
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function show(string $source, string $mode = self::VIEW_MODE_DAY, ?string $date = null): ?array
    {
        return $this->buildViewPayload($source, $mode, $date, null, false);
    }

    /**
     * 获取指定雷达源的岛主鉴权视图数据（保留批次明细、检索预算、调度依据与待核实候选池）。
     *
     * @param string $source
     * @param string $mode
     * @param string|null $date
     * @param string|null $batchKey
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function showForOwner(
        string $source,
        string $mode = self::VIEW_MODE_DAY,
        ?string $date = null,
        ?string $batchKey = null,
    ): ?array {
        return $this->buildViewPayload($source, $mode, $date, $batchKey, true);
    }

    /**
     * 统一组装公开/岛主双视角雷达响应，确保统计、去重与日期口径完全一致。
     *
     * @param string $source
     * @param string $mode
     * @param string|null $date
     * @param string|null $batchKey
     * @param bool $includeOwnerFields
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildViewPayload(
        string $source,
        string $mode,
        ?string $date,
        ?string $batchKey,
        bool $includeOwnerFields,
    ): ?array {
        $sourceMeta = config("lead-radar.sources.{$source}");
        if (! is_array($sourceMeta)) {
            return null;
        }

        $normalizedMode = $mode === self::VIEW_MODE_ALL ? self::VIEW_MODE_ALL : self::VIEW_MODE_DAY;

        $allBatchModels = LeadRadarBatch::query()
            ->where('source', $source)
            ->orderByDesc('batch_created_at')
            ->orderByDesc('id')
            ->get();

        $excludedBatchKeys = $includeOwnerFields
            ? $this->extractWithdrawnBatchKeys($allBatchModels)
            : $this->extractPublicExcludedBatchKeys($allBatchModels);
        $activeBatchModels = $allBatchModels->filter(
            static fn (LeadRadarBatch $batch): bool => ! $batch->is_withdrawn
                && ($includeOwnerFields || ! $batch->isPrivate())
        )->values();
        $salesBatchModels = $allBatchModels->filter(
            static fn (LeadRadarBatch $batch): bool => $includeOwnerFields
                ? $batch->isOwnerSalesBatch()
                : $batch->isPublicBatch()
        )->values();
        $publicBatchKeys = $this->extractPublicBatchKeys($salesBatchModels);

        $companyQuery = LeadRadarCompany::query()
            ->where('source', $source)
            ->orderByDesc('sort_priority')
            ->orderBy('id');
        if (! $includeOwnerFields) {
            $companyQuery->where(static function ($query): void {
                $query->whereNull('visibility')
                    ->orWhere('visibility', '!=', LeadRadarCompany::VISIBILITY_PRIVATE);
            });
        }

        $allCompanyModels = $companyQuery->get();

        $visibleCompanies = $this->filterVisibleCompanies(
            $allCompanyModels,
            $excludedBatchKeys,
            $includeOwnerFields,
        );
        $dailySummary = $this->buildDailySummaries($visibleCompanies, $publicBatchKeys);
        $latestFormalDate = $dailySummary['latest_date'];

        $normalizedBatchKey = $includeOwnerFields && $batchKey !== null && $batchKey !== '' && $batchKey !== 'ALL'
            ? $batchKey
            : 'ALL';
        $isSingleBatchFilter = $includeOwnerFields && $normalizedBatchKey !== 'ALL';

        $activeDate = null;
        if ($isSingleBatchFilter) {
            $filteredCompanies = isset($publicBatchKeys[$normalizedBatchKey])
                ? $visibleCompanies->filter(
                    static fn (LeadRadarCompany $company): bool => in_array(
                        $normalizedBatchKey,
                        $company->batch_keys_json ?? [],
                        true
                    )
                )->values()
                : collect();
        } elseif ($normalizedMode === self::VIEW_MODE_ALL) {
            $filteredCompanies = $visibleCompanies;
        } else {
            $activeDate = $date !== null && $date !== '' ? $date : $latestFormalDate;
            $filteredCompanies = $activeDate === null
                ? collect()
                : $visibleCompanies->filter(
                    fn (LeadRadarCompany $company): bool => $this->isFormalDailyCompanyOnDate(
                        $company,
                        $activeDate,
                        $publicBatchKeys,
                    )
                )->values();
        }

        $formattedCompanies = $filteredCompanies->map(
            fn (LeadRadarCompany $companyModel): array => $this->formatCompany(
                $companyModel,
                $publicBatchKeys,
                $includeOwnerFields,
            )
        )->values()->all();

        $meta = [
            'source' => (string) $sourceMeta['key'],
            'title' => (string) $sourceMeta['title'],
            'subtitle' => (string) $sourceMeta['subtitle'],
            'badge' => (string) $sourceMeta['badge'],
            'mode' => $normalizedMode,
            'active_date' => $activeDate,
            'latest_formal_date' => $latestFormalDate,
            'available_dates' => $dailySummary['dates'],
            'date_summaries' => $dailySummary['summaries'],
            'total_all_companies' => $visibleCompanies->count(),
            'latest_synced_at' => $this->resolveLatestSyncedAt($activeBatchModels, $visibleCompanies),
            'generated_at' => Carbon::now('Asia/Shanghai')->format('Y-m-d H:i:s'),
        ];

        if (! $includeOwnerFields) {
            return [
                'meta' => $meta,
                'kpis' => $this->buildKpis($filteredCompanies, null),
                'commodities' => $this->buildCommodities($filteredCompanies),
                'companies' => $formattedCompanies,
            ];
        }

        $companyCountByBatch = $this->countCompaniesByBatch($visibleCompanies, $publicBatchKeys);
        $pendingCountByBatch = LeadRadarPending::query()->unresolved()
            ->where('source', $source)
            ->selectRaw('batch_key, COUNT(*) as aggregate')
            ->groupBy('batch_key')
            ->pluck('aggregate', 'batch_key')
            ->map(static fn ($count): int => (int) $count)
            ->all();

        $formattedBatches = [];
        $publicBatchByKey = [];
        foreach ($salesBatchModels as $batchModel) {
            $batchItem = $this->formatBatch(
                $batchModel,
                $companyCountByBatch[$batchModel->batch_key] ?? 0,
                $pendingCountByBatch[$batchModel->batch_key] ?? 0,
            );
            $formattedBatches[] = $batchItem;
            $publicBatchByKey[$batchModel->batch_key] = $batchItem;
        }

        $activeBatch = $isSingleBatchFilter ? ($publicBatchByKey[$normalizedBatchKey] ?? null) : null;
        $formattedPending = $this->resolveOwnerPendingItems(
            $source,
            $isSingleBatchFilter,
            $normalizedBatchKey,
            $normalizedMode,
            $activeDate,
            $salesBatchModels,
            $publicBatchKeys,
            $filteredCompanies,
        );

        $meta['batch'] = $normalizedBatchKey;
        $meta['active_batch'] = $activeBatch;
        $meta['total_batches'] = count($formattedBatches);

        return [
            'meta' => $meta,
            'kpis' => $this->buildKpis($filteredCompanies, count($formattedPending)),
            'commodities' => $this->buildCommodities($filteredCompanies),
            'batches' => $formattedBatches,
            'companies' => $formattedCompanies,
            'pending' => $formattedPending,
        ];
    }

    /**
     * 解析岛主视角下的待核实候选池列表（单批筛选返回该批，按日新增返回当日正式批次，全量返回空）。
     *
     * @param string $source
     * @param bool $isSingleBatchFilter
     * @param string $batchKey
     * @param string $mode
     * @param string|null $activeDate
     * @param Collection<int, LeadRadarBatch> $publicBatchModels
     * @param array<string, true> $publicBatchKeys
     * @param Collection<int, LeadRadarCompany> $filteredCompanies
     * @return array<int, array>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveOwnerPendingItems(
        string $source,
        bool $isSingleBatchFilter,
        string $batchKey,
        string $mode,
        ?string $activeDate,
        Collection $publicBatchModels,
        array $publicBatchKeys,
        Collection $filteredCompanies,
    ): array {
        if ($isSingleBatchFilter) {
            if (! isset($publicBatchKeys[$batchKey])) {
                return [];
            }
            $targetBatchKeys = [$batchKey];
        } elseif ($mode === self::VIEW_MODE_DAY && $activeDate !== null) {
            $batchKeySet = [];
            foreach ($filteredCompanies as $companyModel) {
                foreach ($this->resolvePublicCompanyBatchKeys($companyModel, $publicBatchKeys) as $key) {
                    $batchKeySet[$key] = true;
                }
            }
            foreach ($publicBatchModels as $batchModel) {
                if ($this->resolveBatchBeijingDate($batchModel) === $activeDate) {
                    $batchKeySet[$batchModel->batch_key] = true;
                }
            }
            $targetBatchKeys = array_keys($batchKeySet);
        } else {
            return [];
        }

        if ($targetBatchKeys === []) {
            return [];
        }

        return LeadRadarPending::query()->unresolved()
            ->where('source', $source)
            ->whereIn('batch_key', $targetBatchKeys)
            ->orderBy('id')
            ->get()
            ->map(fn (LeadRadarPending $pendingModel): array => $this->formatPending($pendingModel))
            ->values()
            ->all();
    }

    /**
     * 按首次正式入库日期（北京时间）统计所有有新增记录的日期清单与家数汇总（倒序）。
     *
     * @param Collection<int, LeadRadarCompany> $visibleCompanies
     * @param array<string, true> $publicBatchKeys
     * @return array{latest_date: ?string, dates: array<int, string>, summaries: array<int, array{date: string, count: int}>}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildDailySummaries(Collection $visibleCompanies, array $publicBatchKeys): array
    {
        $countsByDate = [];

        foreach ($visibleCompanies as $companyModel) {
            $formalDate = $this->resolveCompanyFormalDate($companyModel, $publicBatchKeys);
            if ($formalDate === null) {
                continue;
            }

            $countsByDate[$formalDate] = ($countsByDate[$formalDate] ?? 0) + 1;
        }

        krsort($countsByDate);
        $dates = array_keys($countsByDate);
        $summaries = [];
        foreach ($countsByDate as $date => $count) {
            $summaries[] = [
                'date' => $date,
                'count' => $count,
            ];
        }

        return [
            'latest_date' => $dates[0] ?? null,
            'dates' => $dates,
            'summaries' => $summaries,
        ];
    }

    /**
     * 判断企业是否属于指定北京日期的首次正式入库新增。
     *
     * @param LeadRadarCompany $companyModel
     * @param string $date
     * @param array<string, true> $publicBatchKeys
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function isFormalDailyCompanyOnDate(
        LeadRadarCompany $companyModel,
        string $date,
        array $publicBatchKeys,
    ): bool {
        return $this->resolveCompanyFormalDate($companyModel, $publicBatchKeys) === $date;
    }

    /**
     * 解析企业有效的首次正式入库北京日期（必须同时具备有效未撤回 sales 批次与已冻结日期）。
     *
     * @param LeadRadarCompany $companyModel
     * @param array<string, true> $publicBatchKeys
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveCompanyFormalDate(LeadRadarCompany $companyModel, array $publicBatchKeys): ?string
    {
        if ($companyModel->first_formal_date === null) {
            return null;
        }

        if (count($this->resolvePublicCompanyBatchKeys($companyModel, $publicBatchKeys)) === 0) {
            return null;
        }

        return $companyModel->first_formal_date->format('Y-m-d');
    }

    /**
     * 解析批次的北京自然日（优先按服务端入库创建时间，缺省回退 batch_created_at）。
     *
     * @param LeadRadarBatch $batchModel
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveBatchBeijingDate(LeadRadarBatch $batchModel): ?string
    {
        $timestamp = $batchModel->created_at ?? $batchModel->batch_created_at;

        return $timestamp?->copy()->setTimezone('Asia/Shanghai')->format('Y-m-d');
    }

    /**
     * 清理文本中的内部版本前缀（如 v37:），仅作用于输出展示，不改写原始入库字段。
     *
     * @param string $text
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function stripInternalVersionPrefix(string $text): string
    {
        $sanitized = preg_replace('/v\d+:\s*/i', '', $text);

        return is_string($sanitized) ? $sanitized : $text;
    }

    /**
     * 清理内部版本前缀（如 v37:），用于对外展示品种名称且不改写数据库原始值。
     *
     * @param string $rawCommodity
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function cleanCommodityDisplay(string $rawCommodity): string
    {
        $trimmed = trim($rawCommodity);
        $cleaned = preg_replace('/^v\d+:\s*/i', '', $trimmed);

        return is_string($cleaned) && $cleaned !== '' ? $cleaned : $trimmed;
    }

    /**
     * 将同源品种归并到公开统计与筛选分组键（铝型材归并至铝）。
     *
     * @param string $rawCommodity
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function normalizeCommodityGroup(string $rawCommodity): string
    {
        $cleaned = $this->cleanCommodityDisplay($rawCommodity);
        if ($cleaned === '铝型材') {
            return '铝';
        }

        return $cleaned;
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
     * 提取面向公开视图必须排除的批次键集合（包含已撤回与私有隔离批次）。
     *
     * @param Collection<int, LeadRadarBatch> $batchModels
     * @return array<string, true>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function extractPublicExcludedBatchKeys(Collection $batchModels): array
    {
        $excluded = [];
        foreach ($batchModels as $batchModel) {
            if ($batchModel->is_withdrawn || $batchModel->isPrivate()) {
                $excluded[$batchModel->batch_key] = true;
            }
        }

        return $excluded;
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
     * 过滤掉全部关联批次均已排除的企业，公开视角同时严格排除私有企业。
     *
     * @param Collection<int, LeadRadarCompany> $companyModels
     * @param array<string, true> $excludedBatchKeys
     * @param bool $includePrivate
     * @return Collection<int, LeadRadarCompany>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function filterVisibleCompanies(
        Collection $companyModels,
        array $excludedBatchKeys,
        bool $includePrivate = false,
    ): Collection {
        return $companyModels->filter(function (LeadRadarCompany $companyModel) use ($excludedBatchKeys, $includePrivate): bool {
            if (! $includePrivate && $companyModel->isPrivate()) {
                return false;
            }

            $activeKeys = $this->resolveActiveCompanyBatchKeys($companyModel, $excludedBatchKeys);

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
     * 聚合计算当前筛选范围内的 KPI 指标（公开视角不返回待核候选数量）。
     *
     * @param Collection<int, LeadRadarCompany> $companies
     * @param int|null $pendingCount
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildKpis(Collection $companies, ?int $pendingCount): array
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

        $kpis = [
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
        ];

        if ($pendingCount !== null) {
            $kpis['pending_count'] = $pendingCount;
        }

        return $kpis;
    }

    /**
     * 聚合计算当前筛选范围内的大宗品种分布（清洗 v37: 前缀并将铝型材归并至铝，按企业数降序）。
     *
     * @param Collection<int, LeadRadarCompany> $companies
     * @return array<int, array{commodity: string, label: string, sector: ?string, count: int}>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildCommodities(Collection $companies): array
    {
        $buckets = [];
        foreach ($companies as $companyModel) {
            $rawCommodity = (string) $companyModel->commodity;
            $cleaned = $this->cleanCommodityDisplay($rawCommodity);
            $groupKey = $this->normalizeCommodityGroup($rawCommodity);

            if (! isset($buckets[$groupKey])) {
                $buckets[$groupKey] = [
                    'commodity' => $groupKey,
                    'label' => $groupKey,
                    'sector' => $companyModel->sector,
                    'count' => 0,
                    'has_aluminum_profile' => false,
                ];
            }

            $buckets[$groupKey]['count']++;
            if ($cleaned === '铝型材') {
                $buckets[$groupKey]['has_aluminum_profile'] = true;
            }
            if ($companyModel->sector !== null && $companyModel->sector !== '') {
                if (
                    $buckets[$groupKey]['sector'] === null
                    || $buckets[$groupKey]['sector'] === ''
                    || ($buckets[$groupKey]['sector'] === '全类目扩展' && $companyModel->sector !== '全类目扩展')
                ) {
                    $buckets[$groupKey]['sector'] = $companyModel->sector;
                }
            }
        }

        $items = [];
        foreach ($buckets as $bucket) {
            $label = $bucket['commodity'] === '铝' && $bucket['has_aluminum_profile']
                ? '铝（含铝型材）'
                : $bucket['commodity'];

            $items[] = [
                'commodity' => $bucket['commodity'],
                'label' => $label,
                'sector' => $bucket['sector'],
                'count' => $bucket['count'],
            ];
        }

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
     * 格式化单条岛主批次元数据输出结构。
     *
     * @param LeadRadarBatch $batchModel
     * @param int $companyCount
     * @param int $pendingCount
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function formatBatch(LeadRadarBatch $batchModel, int $companyCount, int $pendingCount): array
    {
        return [
            'id' => (int) $batchModel->id,
            'source' => (string) $batchModel->source,
            'batch_key' => (string) $batchModel->batch_key,
            'task_id' => $batchModel->task_id,
            'visibility' => (string) ($batchModel->visibility ?? LeadRadarBatch::VISIBILITY_PUBLIC),
            'title' => (string) $batchModel->title,
            'origin_source' => (string) $batchModel->origin_source,
            'mode' => (string) $batchModel->mode,
            'formal_date' => $this->resolveBatchBeijingDate($batchModel),
            'target_count' => (int) $batchModel->target_count,
            'delivered_count' => (int) $batchModel->delivered_count,
            'contactable_count' => (int) $batchModel->contactable_count,
            'hold_count' => (int) $batchModel->hold_count,
            'shortfall_count' => (int) $batchModel->shortfall_count,
            'shortfall_reason' => $batchModel->shortfall_reason,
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
     * 格式化单家企业卡片输出结构（公开视角剥离内部批次编号、复核方式与操作人元数据）。
     *
     * @param LeadRadarCompany $companyModel
     * @param array<string, true> $publicBatchKeys
     * @param bool $includeOwnerFields
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function formatCompany(
        LeadRadarCompany $companyModel,
        array $publicBatchKeys,
        bool $includeOwnerFields,
    ): array {
        $rawCommodity = (string) $companyModel->commodity;
        $cleanedCommodity = $this->cleanCommodityDisplay($rawCommodity);
        $commodityGroup = $this->normalizeCommodityGroup($rawCommodity);
        $sanitizedSearchText = $this->stripInternalVersionPrefix((string) $companyModel->search_text);
        if ($commodityGroup !== $cleanedCommodity && ! str_contains($sanitizedSearchText, $commodityGroup)) {
            $sanitizedSearchText = trim($sanitizedSearchText . ' ' . $commodityGroup);
        }
        $sanitizedTelPitch = $this->stripInternalVersionPrefix((string) $companyModel->tel_pitch);
        $sanitizedWxPitch = $this->stripInternalVersionPrefix((string) $companyModel->wx_pitch);

        $payload = [
            'id' => (int) $companyModel->id,
            'source' => (string) $companyModel->source,
            'lead_key' => (string) $companyModel->lead_key,
            'first_formal_date' => $this->resolveCompanyFormalDate($companyModel, $publicBatchKeys),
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
            'commodity' => $cleanedCommodity,
            'commodity_group' => $commodityGroup,
            'role_type' => (string) $companyModel->role_type,
            'roles_label' => (string) $companyModel->roles_label,
            'recommend_product' => (string) $companyModel->recommend_product,
            'chain_label' => (string) $companyModel->chain_label,
            'hold_for_contact' => (bool) $companyModel->hold_for_contact,
            'has_attention' => (bool) $companyModel->has_attention,
            'matched_product' => $companyModel->matched_product,
            'follow_advice' => $companyModel->follow_advice,
            'group_siblings' => $companyModel->group_siblings_json ?? [],
            'material_relations' => $companyModel->material_relations_json ?? [],
            'phones' => $companyModel->phones_json ?? [],
            'emails' => $companyModel->emails_json ?? [],
            'tel_pitch' => $sanitizedTelPitch,
            'wx_pitch' => $sanitizedWxPitch,
            'evidence_links' => $companyModel->evidence_links_json ?? [],
            'search_text' => $sanitizedSearchText,
            'sort_priority' => (int) $companyModel->sort_priority,
            'call_status' => (string) $companyModel->call_status,
        ];

        if (! $includeOwnerFields) {
            return $payload;
        }

        $publicCompanyBatchKeys = $this->resolvePublicCompanyBatchKeys($companyModel, $publicBatchKeys);
        $primaryBatchKey = (string) $companyModel->primary_batch_key;
        $publicPrimaryBatchKey = isset($publicBatchKeys[$primaryBatchKey])
            ? $primaryBatchKey
            : ($publicCompanyBatchKeys[0] ?? null);

        return array_merge($payload, [
            'primary_batch_key' => $publicPrimaryBatchKey,
            'batch_keys' => $publicCompanyBatchKeys,
            'review_method' => $companyModel->review_method,
            'status_updated_by' => $companyModel->status_updated_by,
            'status_updated_at' => $companyModel->status_updated_at?->format('Y-m-d H:i:s'),
            'created_at' => $companyModel->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $companyModel->updated_at?->format('Y-m-d H:i:s'),
        ]);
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
