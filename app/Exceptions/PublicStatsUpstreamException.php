<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PublicStatsUpstreamException extends RuntimeException
{
    /**
     * 将下游统计接口异常渲染为明确的 JSON 响应。
     *
     * @param Request $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => 502,
            'msg' => $this->getMessage(),
        ], 502);
    }
}
