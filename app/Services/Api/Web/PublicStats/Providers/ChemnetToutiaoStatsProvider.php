<?php

namespace App\Services\Api\Web\PublicStats\Providers;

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
            'subtitle' => '化工头条每日资讯量统计（中文总量 / 中文 API 量 / 英文总量）',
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
     * 查询化工头条指定跨度与状态口径的中英文每日资讯统计（中文总量 / 中文 API 量 / 英文总量）。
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
        $enUpstream = $this->gatewayClient->fetchDailyCounts(
            $startDate,
            $endDate,
            $downstreamStatus,
            2,
        );

        $enCountByDate = [];
        foreach ($enUpstream['series'] as $enRow) {
            $rowDate = (string) ($enRow['date'] ?? '');
            if ($rowDate !== '') {
                $enCountByDate[$rowDate] = (int) ($enRow['total_count'] ?? 0);
            }
        }

        $series = array_values(array_map(static function (array $cnRow) use ($enCountByDate): array {
            $rowDate = (string) ($cnRow['date'] ?? '');
            $cnTotalCount = (int) ($cnRow['total_count'] ?? 0);
            $cnApiCount = (int) ($cnRow['api_count'] ?? 0);
            $enTotalCount = $enCountByDate[$rowDate] ?? 0;
            $cnApiRatio = $cnTotalCount > 0 ? round(($cnApiCount / $cnTotalCount) * 100, 2) : 0.0;

            return [
                'date' => $rowDate,
                'cn_total_count' => $cnTotalCount,
                'cn_api_count' => $cnApiCount,
                'en_total_count' => $enTotalCount,
                'cn_api_ratio' => $cnApiRatio,
            ];
        }, $cnUpstream['series']));

        $cnSummary = $cnUpstream['summary'];
        $enSummary = $enUpstream['summary'];
        $summaryDays = (int) ($cnSummary['days'] ?? count($series));
        $effectiveDays = $summaryDays > 0 ? $summaryDays : $days;
        $cnTotalSum = (int) ($cnSummary['total_sum'] ?? 0);
        $cnApiSum = (int) ($cnSummary['api_sum'] ?? 0);
        $enTotalSum = (int) ($enSummary['total_sum'] ?? array_sum(array_column($series, 'en_total_count')));
        $cnApiRatio = array_key_exists('api_ratio', $cnSummary)
            ? round((float) $cnSummary['api_ratio'], 2)
            : ($cnTotalSum > 0 ? round(($cnApiSum / $cnTotalSum) * 100, 2) : 0.0);

        $latestRow = ! empty($series) ? $series[count($series) - 1] : [
            'date' => (string) ($cnUpstream['end_date'] ?? $endDate),
            'cn_total_count' => 0,
            'cn_api_count' => 0,
            'en_total_count' => 0,
            'cn_api_ratio' => 0.0,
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
                'cn_total_sum' => $cnTotalSum,
                'cn_api_sum' => $cnApiSum,
                'en_total_sum' => $enTotalSum,
                'cn_api_ratio' => $cnApiRatio,
                'daily_avg_cn_total' => round($cnTotalSum / $effectiveDays, 2),
                'daily_avg_cn_api' => round($cnApiSum / $effectiveDays, 2),
                'daily_avg_en_total' => round($enTotalSum / $effectiveDays, 2),
                'latest_day' => $latestRow,
            ],
            'series' => $series,
        ];
    }
}
