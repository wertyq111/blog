<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Web\PublicRadarRequest;
use App\Services\Api\Web\PublicRadarService;
use Illuminate\Http\JsonResponse;

class PublicRadarController extends Controller
{
    /**
     * 初始化公开获客雷达控制器依赖。
     *
     * @param PublicRadarService $publicRadarService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function __construct(
        private readonly PublicRadarService $publicRadarService,
    ) {
    }

    /**
     * 获取已启用的公开获客雷达源列表。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function sources(): JsonResponse
    {
        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $this->publicRadarService->sources(),
        ]);
    }

    /**
     * 获取指定公开雷达源的按日新增或全部企业脱敏数据。
     *
     * @param PublicRadarRequest $request
     * @param string $source
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function show(PublicRadarRequest $request, string $source): JsonResponse
    {
        $radarData = $this->publicRadarService->show(
            $source,
            $request->viewMode(),
            $request->dateFilter(),
        );
        if ($radarData === null) {
            return $this->notFoundResponse();
        }

        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $radarData,
        ]);
    }

    /**
     * 构造统一的雷达源不存在 404 响应。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    private function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'code' => 404,
            'msg' => '雷达源不存在',
        ], 404);
    }
}
