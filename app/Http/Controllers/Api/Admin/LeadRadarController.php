<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\LeadRadarRequest;
use App\Http\Resources\BaseResource;
use App\Services\Api\Admin\LeadRadarService;
use App\Services\Api\Web\PublicRadarService;
use Illuminate\Http\JsonResponse;

class LeadRadarController extends Controller
{
    /**
     * 初始化获客雷达后台控制器依赖。
     *
     * @param LeadRadarService $leadRadarService
     * @param PublicRadarService $publicRadarService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly LeadRadarService $leadRadarService,
        private readonly PublicRadarService $publicRadarService,
    ) {
    }

    /**
     * 获取指定雷达源的岛主鉴权视图数据（包含批次明细、预算调度与待核实候选池）。
     *
     * @param LeadRadarRequest $request
     * @param string $source
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function info(LeadRadarRequest $request, string $source): JsonResponse
    {
        $radarData = $this->publicRadarService->showForOwner(
            $source,
            $request->viewMode(),
            $request->dateFilter(),
            $request->batchKey(),
        );
        if ($radarData === null) {
            return response()->json([
                'message' => '雷达源不存在',
            ], 404);
        }

        return response()->json($radarData);
    }

    /**
     * 批量幂等同步获客批次、企业线索、待核实候选池与撤回隐藏批次。
     *
     * @param LeadRadarRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function add(LeadRadarRequest $request): JsonResponse
    {
        $syncSummary = $this->leadRadarService->sync($request->validated());

        return response()->json($syncSummary);
    }

    /**
     * 更新单家企业的权威外呼跟进状态。
     *
     * @param int $id
     * @param LeadRadarRequest $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function edit(int $id, LeadRadarRequest $request): BaseResource
    {
        $updatedCompany = $this->leadRadarService->updateCallStatus(
            $id,
            (string) $request->validated('call_status'),
            (int) auth('api')->id(),
        );

        return $this->resource($updatedCompany);
    }
}
