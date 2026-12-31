<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Admin\RadarTaskRequest;
use App\Http\Resources\BaseResource;
use App\Models\Admin\LeadRadarTask;
use App\Models\User\User;
use App\Services\Api\Admin\RadarTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class RadarTaskController extends Controller
{
    /**
     * 初始化智能获客任务控制器依赖。
     *
     * @param RadarTaskService $radarTaskService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarTaskService $radarTaskService,
    ) {
    }

    /**
     * 获取智能获客中心概览指标、活跃任务与 113 服务健康状态。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function overview(): JsonResponse
    {
        return response()->json($this->radarTaskService->overview());
    }

    /**
     * 获取 113 支持的获客模式、渠道与约束能力声明。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function capabilities(): JsonResponse
    {
        return response()->json($this->radarTaskService->capabilities());
    }

    /**
     * 列出可供管理员复查的正式批次。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function snapshots(): JsonResponse
    {
        return response()->json($this->radarTaskService->snapshots());
    }

    /**
     * 读取该批次按企业区分的核实证据和统计。
     *
     * @param string $batchKey
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function snapshot(string $batchKey): JsonResponse
    {
        return response()->json($this->radarTaskService->snapshot($batchKey, auth('api')->user()));
    }

    /**
     * 以源批次权限提交离线回放或复核转正任务。
     *
     * @param RadarTaskRequest $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function review(RadarTaskRequest $request): BaseResource
    {
        $result = $this->radarTaskService->review($request->validated(), auth('api')->user(), $request);

        return $this->resource($result['task']);
    }

    /**
     * 解析自然语言获客需求为可编辑草稿（不直接创建执行任务）。
     *
     * @param RadarTaskRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function parse(RadarTaskRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarTaskService->parseRequirement(
            (string) $request->validated('query'),
            $actor,
            $request,
        );

        return response()->json($result);
    }

    /**
     * 分页查询本地智能获客任务列表。
     *
     * @param RadarTaskRequest $request
     * @return AnonymousResourceCollection
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function index(RadarTaskRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = LeadRadarTask::query()->orderByDesc('id');

        foreach (['status', 'source', 'mode', 'account_owner', 'decision_mode', 'visibility'] as $exactField) {
            if (! empty($filters[$exactField])) {
                $query->where($exactField, (string) $filters[$exactField]);
            }
        }

        if (! empty($filters['keyword'])) {
            $keyword = '%' . trim((string) $filters['keyword']) . '%';
            $query->where(static function ($builder) use ($keyword): void {
                $builder->where('task_id', 'like', $keyword)
                    ->orWhere('batch_key', 'like', $keyword)
                    ->orWhere('run_id', 'like', $keyword);
            });
        }

        $tasks = $query->paginate($request->perPage());

        return $this->resource($tasks, ['collection' => true]);
    }

    /**
     * 幂等创建智能获客任务并提交至 113 执行服务。
     *
     * @param RadarTaskRequest $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function add(RadarTaskRequest $request): BaseResource
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $result = $this->radarTaskService->createTask($request->validated(), $actor, $request);

        $taskModel = $result['task'];
        $taskModel->setAttribute('idempotent_replay', $result['idempotent_replay']);
        $taskModel->setAttribute('remote_status', $result['remote_status']);

        return $this->resource($taskModel);
    }

    /**
     * 轮询 113 最新任务状态并单调更新后返回任务详情。
     *
     * @param string $taskId
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function info(string $taskId): BaseResource
    {
        $taskModel = $this->radarTaskService->pollTask($taskId);

        return $this->resource($taskModel);
    }

    /**
     * 增量拉取指定任务的事件日志流。
     *
     * @param string $taskId
     * @param RadarTaskRequest $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function events(string $taskId, RadarTaskRequest $request): JsonResponse
    {
        $eventBatch = $this->radarTaskService->pollEvents(
            $taskId,
            $request->afterSeq(),
            $request->eventsLimit(),
        );

        return response()->json($eventBatch);
    }

    /**
     * 暂停指定运行中或排队中的获客任务。
     *
     * @param string $taskId
     * @param Request $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function pause(string $taskId, Request $request): BaseResource
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $taskModel = $this->radarTaskService->pauseTask($taskId, $actor, $request);

        return $this->resource($taskModel);
    }

    /**
     * 恢复指定已暂停的获客任务。
     *
     * @param string $taskId
     * @param RadarTaskRequest $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function resume(string $taskId, RadarTaskRequest $request): BaseResource
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $taskModel = $this->radarTaskService->resumeTask($taskId, $request->validated(), $actor, $request);

        return $this->resource($taskModel);
    }

    /**
     * 取消指定未结束的获客任务。
     *
     * @param string $taskId
     * @param Request $request
     * @return BaseResource
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function cancel(string $taskId, Request $request): BaseResource
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $taskModel = $this->radarTaskService->cancelTask($taskId, $actor, $request);

        return $this->resource($taskModel);
    }

    /**
     * 触发 113 对已完成/部分完成任务补同步未确认分片。
     *
     * @param string $taskId
     * @param Request $request
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function sync(string $taskId, Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $syncResult = $this->radarTaskService->syncTask($taskId, $actor, $request);

        return response()->json($syncResult);
    }

    /**
     * 代理下载指定任务的授权报告文件。
     *
     * @param string $taskId
     * @param RadarTaskRequest $request
     * @return Response
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function report(string $taskId, RadarTaskRequest $request): Response
    {
        /** @var User $actor */
        $actor = auth('api')->user();
        $report = $this->radarTaskService->downloadReport($taskId, $request->reportKind(), $actor, $request);
        $safeFilename = $report['filename'];

        return response($report['body'], 200, [
            'Content-Type' => $report['content_type'],
            'Content-Disposition' => sprintf(
                'attachment; filename="%s"; filename*=UTF-8\'\'%s',
                $safeFilename,
                rawurlencode($safeFilename)
            ),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
