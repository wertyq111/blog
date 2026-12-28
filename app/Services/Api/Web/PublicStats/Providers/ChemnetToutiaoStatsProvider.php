<?php

namespace App\Services\Api\Web\PublicStats\Providers;

use App\Exceptions\PublicStatsUpstreamException;
use App\Services\Api\Web\PublicStats\ChemnetToutiaoGatewayClient;
use App\Services\Api\Web\PublicStats\StatsBoardProviderInterface;
use Carbon\Carbon;

class ChemnetToutiaoStatsProvider implements StatsBoardProviderInterface
{
    public const KEY = 'chemnet-toutiao';

    /**
     * 初始化化工头条统计板块提供者。
     *
     * @param ChemnetToutiaoGatewayClient $gatewayClient
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function __construct(
        private readonly ChemnetToutiaoGatewayClient $gatewayClient,
    ) {
    }

    /**
     * 返回统计板块唯一标识键。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * 返回化工头条统计板块元数据。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function meta(): array
    {
        return [
            'key' => self::KEY,
            'group_key' => self::KEY,
            'group_title' => '化工头条',
            'title' => '每日资讯量统计',
            'subtitle' => '化工头条每日资讯量统计（中文人工 / 中文 API / 中文生意社 / 英文）',
            'default_days' => 30,
            'supported_days' => [7, 30, 90],
            'default_status' => 'all',
            'supported_statuses' => [
                ['value' => 'all', 'label' => '全部入库'],
                ['value' => 'active', 'label' => '仅已激活'],
            ],
        ];
    }

    /**
     * 查询化工头条指定跨度与状态口径的 v3 四曲线每日资讯统计（中文人工 / 中文 API / 中文生意社 / 英文）。
     *
     * @param int $days
     * @param string $status
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function query(int $days, string $status): array
    {
        $now = Carbon::now('Asia/Shanghai');
        $endDate = $now->format('Y-m-d');
        $startDate = $now->copy()->subDays($days - 1)->format('Y-m-d');
        $downstreamStatus = $status === 'active' ? 1 : null;

        $cnUpstream = $this->gatewayClient->fetchDailyCounts(
            $startDate,
            $endDate,
            $downstreamStatus,
            1,
        );
        $this->assertCnFourCurveContract($cnUpstream);

        $enUpstream = $this->gatewayClient->fetchDailyCounts(
            $startDate,
            $endDate,
            $downstreamStatus,
            2,
        );

        $enCountByDate = [];
        foreach ($enUpstream['series'] as $enRow) {
            if (! is_array($enRow)) {
                continue;
            }
            $rowDate = (string) ($enRow['date'] ?? '');
            if ($rowDate !== '') {
                $enCountByDate[$rowDate] = (int) ($enRow['total_count'] ?? 0);
            }
        }

        $series = array_values(array_map(static function (array $cnRow) use ($enCountByDate): array {
            $rowDate = (string) ($cnRow['date'] ?? '');

            return [
                'date' => $rowDate,
                'cn_manual_count' => (int) $cnRow['manual_count'],
                'cn_api_count' => (int) $cnRow['api_count'],
                'cn_sunsirs_count' => (int) $cnRow['sunsirs_count'],
                'en_count' => $enCountByDate[$rowDate] ?? 0,
            ];
        }, $cnUpstream['series']));

        $cnSummary = $cnUpstream['summary'];
        $enSummary = $enUpstream['summary'];
        $summaryDays = (int) ($cnSummary['days'] ?? count($series));
        $effectiveDays = $summaryDays > 0 ? $summaryDays : $days;

        $cnManualSum = (int) $cnSummary['manual_sum'];
        $cnApiSum = (int) $cnSummary['api_sum'];
        $cnSunsirsSum = (int) $cnSummary['sunsirs_sum'];
        $enSum = array_key_exists('total_sum', $enSummary)
            ? (int) $enSummary['total_sum']
            : array_sum(array_column($series, 'en_count'));

        $fourCurveTotal = $cnManualSum + $cnApiSum + $cnSunsirsSum + $enSum;

        $latestRow = ! empty($series) ? $series[count($series) - 1] : [
            'date' => (string) ($cnUpstream['end_date'] ?? $endDate),
            'cn_manual_count' => 0,
            'cn_api_count' => 0,
            'cn_sunsirs_count' => 0,
            'en_count' => 0,
        ];

        $meta = $this->meta();

        return [
            'board' => self::KEY,
            'group_key' => $meta['group_key'],
            'group_title' => $meta['group_title'],
            'title' => $meta['title'],
            'subtitle' => $meta['subtitle'],
            'days' => $days,
            'status' => $status,
            'start_date' => (string) ($cnUpstream['start_date'] ?? $startDate),
            'end_date' => (string) ($cnUpstream['end_date'] ?? $endDate),
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'summary' => [
                'days' => $effectiveDays,
                'total_sum' => $fourCurveTotal,
                'cn_manual_sum' => $cnManualSum,
                'cn_api_sum' => $cnApiSum,
                'cn_sunsirs_sum' => $cnSunsirsSum,
                'en_sum' => $enSum,
                'cn_manual_ratio' => $this->calculateRatio($cnManualSum, $fourCurveTotal),
                'cn_api_ratio' => $this->calculateRatio($cnApiSum, $fourCurveTotal),
                'cn_sunsirs_ratio' => $this->calculateRatio($cnSunsirsSum, $fourCurveTotal),
                'en_ratio' => $this->calculateRatio($enSum, $fourCurveTotal),
                'daily_avg_cn_manual' => round($cnManualSum / $effectiveDays, 2),
                'daily_avg_cn_api' => round($cnApiSum / $effectiveDays, 2),
                'daily_avg_cn_sunsirs' => round($cnSunsirsSum / $effectiveDays, 2),
                'daily_avg_en' => round($enSum / $effectiveDays, 2),
                'latest_day' => $latestRow,
            ],
            'series' => $series,
        ];
    }

    /**
     * 严格校验中文下游响应是否包含四曲线必需字段，缺失时直接抛 502 异常避免静默填 0 缓存。
     *
     * @param array $cnUpstream
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    private function assertCnFourCurveContract(array $cnUpstream): void
    {
        $summary = $cnUpstream['summary'] ?? null;
        $series = $cnUpstream['series'] ?? null;

        if (
            ! is_array($summary)
            || ! is_array($series)
            || ! array_key_exists('manual_sum', $summary)
            || ! array_key_exists('api_sum', $summary)
            || ! array_key_exists('sunsirs_sum', $summary)
        ) {
            throw new PublicStatsUpstreamException('化工头条统计接口缺少四曲线明细字段，请确认下游已升级');
        }

        foreach ($series as $row) {
            if (
                ! is_array($row)
                || ! array_key_exists('manual_count', $row)
                || ! array_key_exists('api_count', $row)
                || ! array_key_exists('sunsirs_count', $row)
            ) {
                throw new PublicStatsUpstreamException('化工头条统计接口缺少四曲线明细字段，请确认下游已升级');
            }
        }
    }

    /**
     * 计算单项占四曲线总和的百分比并保留两位小数，分母为 0 时返回 0.0。
     *
     * @param int $part
     * @param int $total
     * @return float
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    private function calculateRatio(int $part, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return round(($part / $total) * 100, 2);
    }
}
