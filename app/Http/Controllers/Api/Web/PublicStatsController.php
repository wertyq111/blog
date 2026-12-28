<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Web\PublicStatsRequest;
use App\Services\Api\Web\PublicStatsService;
use Illuminate\Http\JsonResponse;

class PublicStatsController extends Controller
{
    /**
     * 初始化公开数据统计控制器依赖。
     *
     * @param PublicStatsService $publicStatsService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function __construct(
        private readonly PublicStatsService $publicStatsService,
    ) {
    }

    /**
     * 获取公开数据统计板块列表。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function boards(): JsonResponse
    {
        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $this->publicStatsService->boards(),
        ]);
    }

    /**
     * 获取指定公开统计板块的趋势与概览数据。
     *
     * @param PublicStatsRequest $request
     * @param string $board
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function show(PublicStatsRequest $request, string $board): JsonResponse
    {
        $statsData = $this->publicStatsService->query(
            $board,
            $request->days(),
            $request->statusFilter(),
        );
        if ($statsData === null) {
            return $this->notFoundResponse();
        }

        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $statsData,
        ]);
    }

    /**
     * 构造统一的统计板块不存在 404 响应。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    private function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'code' => 404,
            'msg' => '统计板块不存在',
        ], 404);
    }
}
