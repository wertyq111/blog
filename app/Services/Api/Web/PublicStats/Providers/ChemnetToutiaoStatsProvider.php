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
            'title' => '化工头条',
            'subtitle' => '每日总资讯量与 API 接入资讯量趋势统计',
            'category' => '资讯采集',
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
     * 查询化工头条指定跨度与状态口径的每日资讯统计。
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

        $upstreamData = $this->gatewayClient->fetchDailyCounts(
            $startDate,
            $endDate,
            $downstreamStatus,
            1,
        );

        $series = array_values(array_map(static function (array $row): array {
            $totalCount = (int) ($row['total_count'] ?? 0);
            $apiCount = (int) ($row['api_count'] ?? 0);
            $apiRatio = $totalCount > 0 ? round(($apiCount / $totalCount) * 100, 2) : 0.0;

            return [
                'date' => (string) ($row['date'] ?? ''),
                'total_count' => $totalCount,
                'api_count' => $apiCount,
                'api_ratio' => $apiRatio,
            ];
        }, $upstreamData['series']));

        $upstreamSummary = $upstreamData['summary'];
        $summaryDays = (int) ($upstreamSummary['days'] ?? count($series));
        $effectiveDays = $summaryDays > 0 ? $summaryDays : $days;
        $totalSum = (int) ($upstreamSummary['total_sum'] ?? 0);
        $apiSum = (int) ($upstreamSummary['api_sum'] ?? 0);
        $apiRatio = array_key_exists('api_ratio', $upstreamSummary)
            ? round((float) $upstreamSummary['api_ratio'], 2)
            : ($totalSum > 0 ? round(($apiSum / $totalSum) * 100, 2) : 0.0);

        $latestRow = ! empty($series) ? $series[count($series) - 1] : [
            'date' => (string) ($upstreamData['end_date'] ?? $endDate),
            'total_count' => 0,
            'api_count' => 0,
            'api_ratio' => 0.0,
        ];

        $meta = $this->meta();

        return [
            'board' => self::KEY,
            'title' => $meta['title'],
            'subtitle' => $meta['subtitle'],
            'days' => $days,
            'status' => $status,
            'start_date' => (string) ($upstreamData['start_date'] ?? $startDate),
            'end_date' => (string) ($upstreamData['end_date'] ?? $endDate),
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'summary' => [
                'days' => $effectiveDays,
                'total_sum' => $totalSum,
                'api_sum' => $apiSum,
                'api_ratio' => $apiRatio,
                'daily_avg_total' => round($totalSum / $effectiveDays, 2),
                'daily_avg_api' => round($apiSum / $effectiveDays, 2),
                'latest_day' => $latestRow,
            ],
            'series' => $series,
        ];
    }
}
