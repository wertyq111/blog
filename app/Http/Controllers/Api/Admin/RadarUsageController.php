<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\RadarUsageRequest;
use App\Services\Api\Admin\RadarUsageService;
use Illuminate\Http\JsonResponse;

class RadarUsageController extends Controller
{
    /**
     * 初始化智能获客用量查询控制器依赖。
     *
     * @param RadarUsageService $radarUsageService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarUsageService $radarUsageService,
    ) {
    }

    /**
     * 查询并按 usage_id 幂等合并 113 与本地账本的用量及费用汇总。
     *
     * @param RadarUsageRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function index(RadarUsageRequest $request): JsonResponse
    {
        return response()->json($this->radarUsageService->queryUsage($request->validated()));
    }
}
