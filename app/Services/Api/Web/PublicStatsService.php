<?php

namespace App\Services\Api\Web;

use App\Services\Api\Web\PublicStats\StatsBoardProviderInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class PublicStatsService
{
    /** @var array<string, StatsBoardProviderInterface> */
    private array $providers = [];

    /**
     * 初始化公开数据统计服务并注册已配置的统计板块。
     *
     * @param array<int, StatsBoardProviderInterface> $providers
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    /**
     * 注册单个统计板块提供者。
     *
     * @param StatsBoardProviderInterface $provider
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function register(StatsBoardProviderInterface $provider): void
    {
        $this->providers[$provider->key()] = $provider;
    }

    /**
     * 获取全部已注册统计板块目录及默认板块标识。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function boards(): array
    {
        $boardList = [];
        foreach ($this->providers as $provider) {
            $boardList[] = $provider->meta();
        }

        return [
            'default_board' => $boardList[0]['key'] ?? '',
            'boards' => $boardList,
        ];
    }

    /**
     * 查询指定板块统计数据并按板块、跨度、口径与北京时间日期缓存结果。
     *
     * @param string $board
     * @param int $days
     * @param string $status
     * @return array|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function query(string $board, int $days, string $status): ?array
    {
        $provider = $this->providers[$board] ?? null;
        if ($provider === null) {
            return null;
        }

        $endDate = Carbon::now('Asia/Shanghai')->format('Y-m-d');
        $cacheKey = "public_stats:v2:{$board}:days:{$days}:status:{$status}:date:{$endDate}";
        $ttl = max(0, (int) config('public-stats.cache_ttl', 300));

        if ($ttl === 0) {
            return $provider->query($days, $status);
        }

        return Cache::remember($cacheKey, $ttl, static function () use ($provider, $days, $status): array {
            return $provider->query($days, $status);
        });
    }
}
