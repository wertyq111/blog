<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\FormatConvertRequest;
use App\Services\Api\Admin\FormatConvertService;
use Illuminate\Http\JsonResponse;

class FormatConvertController extends Controller
{
    /**
     * 初始化格式转换控制器。
     *
     * @param FormatConvertService $formatConvertService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(private readonly FormatConvertService $formatConvertService)
    {
        parent::__construct();
    }

    /**
     * 安全拉取远程 URL 原始内容。
     *
     * @param FormatConvertRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function fetchUrl(FormatConvertRequest $request): JsonResponse
    {
        return response()->json(
            $this->formatConvertService->fetchUrl($request->validated('url'))
        );
    }
}
