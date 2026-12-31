<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\RadarAccountRequest;
use App\Models\Admin\LeadRadarAuditLog;
use App\Models\User\User;
use App\Services\Api\Admin\RadarAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class RadarAccountController extends Controller
{
    /**
     * 初始化账户密钥与计费设置控制器依赖。
     *
     * @param RadarAccountService $radarAccountService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarAccountService $radarAccountService,
    ) {
    }

    /**
     * 查询 113 脱敏服务商账户列表（仅限具备 radar:keys 权限）。
     *
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function index(RadarAccountRequest $request): JsonResponse
    {
        return response()->json($this->radarAccountService->listAccounts($request->validated()));
    }

    /**
     * 登记新服务商账户凭证至 113（严禁回显或落库明文密钥）。
     *
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function add(RadarAccountRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarAccountService->registerAccount($request->validated(), $actor, $request);

        return response()->json($result, 201);
    }

    /**
     * 更新 113 账户元数据（别名、优先级、启停或吊销）。
     *
     * @param string $accountId
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function edit(string $accountId, RadarAccountRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarAccountService->updateAccount($accountId, $request->validated(), $actor, $request);

        return response()->json($result);
    }

    /**
     * 校验 113 指定账户密钥有效性。
     *
     * @param string $accountId
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function verify(string $accountId, RadarAccountRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarAccountService->verifyAccount($accountId, $request->validated(), $actor, $request);

        return response()->json($result);
    }

    /**
     * 原子轮换 113 指定账户密钥。
     *
     * @param string $accountId
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rotate(string $accountId, RadarAccountRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarAccountService->rotateAccount($accountId, $request->validated(), $actor, $request);

        return response()->json($result);
    }

    /**
     * 获取当前费用归属、就绪度与每日限额设置。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function billingInfo(): JsonResponse
    {
        return response()->json($this->radarAccountService->getBillingSettings());
    }

    /**
     * 预检或更新当前费用归属与每日限额设置（仅限 radar:keys 权限）。
     *
     * @param RadarAccountRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function billingEdit(RadarAccountRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarAccountService->updateBillingSettings($request->validated(), $actor, $request);

        return response()->json($result);
    }

    /**
     * 分页查询智能获客操作审计日志（仅限 radar:keys 权限）。
     *
     * @param RadarAccountRequest $request
     * @return AnonymousResourceCollection
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function auditLogs(RadarAccountRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = LeadRadarAuditLog::query()->orderByDesc('id');

        foreach (['action', 'target_type', 'target_id', 'owner_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }

        $logs = $query->paginate($request->perPage());

        return $this->resource($logs, ['collection' => true]);
    }
}
