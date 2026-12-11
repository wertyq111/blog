<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Web\PublicWorkDocRequest;
use App\Services\Api\Admin\StyledHtmlExportService;
use App\Services\Api\Web\PublicWorkDocService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PublicWorkDocController extends Controller
{
    /**
     * 初始化公开开发文档控制器依赖。
     *
     * @param PublicWorkDocService $publicWorkDocService
     * @param StyledHtmlExportService $styledHtmlExportService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function __construct(
        private readonly PublicWorkDocService $publicWorkDocService,
        private readonly StyledHtmlExportService $styledHtmlExportService,
    ) {
    }

    /**
     * 获取公开开发文档目录树与全量标签统计。
     *
     * @param PublicWorkDocRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function tree(PublicWorkDocRequest $request): JsonResponse
    {
        $treeData = $this->publicWorkDocService->getTree(
            $request->input('keyword'),
            $request->input('tag'),
        );

        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $treeData,
        ]);
    }

    /**
     * 获取单篇公开开发文档详情。
     *
     * @param int $id
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function info(int $id): JsonResponse
    {
        $docDetail = $this->publicWorkDocService->getPublicDocDetail($id);
        if ($docDetail === null) {
            return $this->notFoundResponse();
        }

        return response()->json([
            'code' => 0,
            'msg' => '',
            'data' => $docDetail,
        ]);
    }

    /**
     * 导出单篇公开开发文档为带样式 HTML。
     *
     * @param int $id
     * @return Response|JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function export(int $id): Response|JsonResponse
    {
        $docModel = $this->publicWorkDocService->findPublicDoc($id);
        if ($docModel === null) {
            return $this->notFoundResponse();
        }

        $html = $this->styledHtmlExportService->render((string) $docModel->title, (string) $docModel->content);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    /**
     * 构造统一的 404 防探测响应。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    private function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'code' => 404,
            'msg' => '文档不存在或未公开',
        ], 404);
    }
}
