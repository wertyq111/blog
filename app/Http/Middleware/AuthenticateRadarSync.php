<?php

namespace App\Http\Middleware;

use App\Models\User\User;
use App\Services\Api\Admin\RadarAuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Throwable;

class AuthenticateRadarSync
{
    /**
     * 初始化获客结果同步专用鉴权中间件。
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
     * 允许专用同步令牌（RADAR_SYNC_TOKEN）或具备获客同步权限的后台 JWT 身份访问 POST /api/radar/sync。
     *
     * @param Request $request
     * @param Closure $next
     * @return mixed
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $bearerToken = trim((string) ($request->bearerToken() ?? ''));
        if ($bearerToken === '') {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $configuredSyncToken = trim((string) config('radar.sync_token', ''));
        if ($configuredSyncToken !== '' && hash_equals($configuredSyncToken, $bearerToken)) {
            $request->attributes->set('radar_sync_principal', 'sync_token');

            return $next($request);
        }

        try {
            $user = auth('api')->user();
        } catch (Throwable) {
            $user = null;
        }

        if (! $user instanceof User) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! $this->authorizationService->canSyncViaJwt($user)) {
            return response()->json([
                'message' => '无权执行获客数据同步',
            ], 403);
        }

        $request->attributes->set('radar_sync_principal', 'jwt_user');

        return $next($request);
    }
}
