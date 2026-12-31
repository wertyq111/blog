<?php

namespace App\Http\Middleware;

use App\Models\User\User;
use App\Services\Api\Admin\RadarAuthorizationService;
use Closure;
use Illuminate\Http\Request;

class RadarPermission
{
    /**
     * 初始化获客细粒度权限校验中间件。
     *
     * @param RadarAuthorizationService $authorizationService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarAuthorizationService $authorizationService,
    ) {
    }

    /**
     * 校验当前登录用户是否满足接口所需的任意一项获客权限标识。
     *
     * @param Request $request
     * @param Closure $next
     * @param string ...$permissions
     * @return mixed
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function handle(Request $request, Closure $next, string ...$permissions): mixed
    {
        $user = auth('api')->user();
        if (! $user instanceof User) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! $this->authorizationService->hasAnyPermission($user, $permissions)) {
            return response()->json([
                'message' => '无权访问该智能获客接口',
            ], 403);
        }

        return $next($request);
    }
}
