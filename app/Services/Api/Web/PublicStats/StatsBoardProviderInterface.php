<?php

namespace App\Services\Api\Web\PublicStats;

interface StatsBoardProviderInterface
{
    /**
     * 返回统计板块唯一标识键。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function key(): string;

    /**
     * 返回统计板块元数据（用于公开板块目录展示与前端动态切换）。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function meta(): array;

    /**
     * 按天数跨度与状态口径查询统计板块数据。
     *
     * @param int $days
     * @param string $status
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function query(int $days, string $status): array;
}
