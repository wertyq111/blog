<?php

use App\Models\Admin\LeadRadarAuditLog;
use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarTask;
use App\Models\Admin\LeadRadarTaskEvent;
use App\Models\Admin\LeadRadarUsage;
use App\Models\User\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    // 钉死到固定时间：2026-12-31（周四）北京时间 14:00:00
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 14, 0, 0, 'Asia/Shanghai'));

    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::setDefaultConnection('sqlite');

    Config::set('radar.service_url', 'http://scout-113.test:3090');
    Config::set('radar.service_token', 'svc-token-test-123456');
    Config::set('radar.admin_token', 'adm-token-test-987654');
    Config::set('radar.sync_token', 'sync-token-test-654321');
    Config::set('radar.timeout', 15);
    Config::set('radar.parse_timeout', 45);
    Config::set('radar.report_timeout', 60);
    Config::set('radar.fixed_ai_model', 'deepseek-ai/DeepSeek-V4.1-Flash');
    Config::set('radar.default_new_task_visibility', 'private');

    Schema::dropAllTables();
    radarTaskCreateSchema();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('匿名与无获客权限的普通登录用户访问智能获客任务、概览、解析、用量及岛主雷达接口分别返回 401 与 403', function () {
    Http::fake();

    // 1. 匿名请求一律返回 401
    $this->getJson('/api/radar-admin/overview')->assertOk()->assertJsonPath('code', 401);
    $this->getJson('/api/radar-admin/capabilities')->assertOk()->assertJsonPath('code', 401);
    $this->postJson('/api/radar-admin/parse', ['query' => '找 30 家聚乙烯工厂'])->assertOk()->assertJsonPath('code', 401);
    $this->getJson('/api/radar-admin/tasks')->assertOk()->assertJsonPath('code', 401);
    $this->postJson('/api/radar-admin/tasks', ['mode' => 'autonomous'])->assertOk()->assertJsonPath('code', 401);
    $this->getJson('/api/radar-admin/usage')->assertOk()->assertJsonPath('code', 401);

    // 2. 普通登录用户（无任何 radar:* 权限）一律返回 403
    $ordinaryUser = radarTaskCreateUserWithPermissions('normal_user', 'member', []);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar-admin/overview')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar-admin/capabilities')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->postJson('/api/radar-admin/parse', ['query' => '找 30 家聚乙烯工厂'])
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar-admin/tasks')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar-admin/usage')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar/mic-radar')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->putJson('/api/radar/companies/1', ['call_status' => 'connected'])
        ->assertOk()
        ->assertJsonPath('code', 403);

    Http::assertNothingSent();
});

it('操作员调用自然语言解析与创建任务支持固定模型记录、parse_id 关联用量、幂等重试及冲突拦截', function () {
    $operator = radarTaskCreateUserWithPermissions('radar_operator', 'operator', [
        'radar:view',
        'radar:task',
        'radar:control',
        'radar:report',
        'radar:usage',
    ]);

    Http::fake([
        'http://scout-113.test:3090/v1/parse' => Http::response([
            'parse_id' => 'PARSE-20261231-AA11',
            'owner_type' => 'company',
            'provider' => 'siliconflow',
            'model' => 'deepseek-ai/DeepSeek-V4.1-Flash',
            'draft' => [
                'source' => 'mic',
                'mode' => 'material_reverse',
                'material' => '聚乙烯',
                'region' => ['江苏', '浙江', '上海'],
                'target' => 30,
                'max_searches' => 100,
                'search_provider' => 'smart',
                'decision_mode' => 'deepseek',
            ],
            'ambiguities' => [],
            'unrecognized' => [],
            'warnings' => [],
            'provider_request_id' => 'sf-req-001',
            'latency_ms' => 620,
            'usage' => ['input_tokens' => 420, 'output_tokens' => 115],
        ], 200),
        'http://scout-113.test:3090/v1/tasks' => Http::sequence()
            ->push([
                'task_id' => 'MIC-20261231-001',
                'run_id' => 'run-mic-001',
                'source' => 'mic',
                'mode' => 'material_reverse',
                'search_provider' => 'smart',
                'decision_mode' => 'deepseek',
                'account_owner' => 'company',
                'target' => 30,
                'status' => 'queued',
                'sync_status' => 'not_ready',
                'stage' => 'queued',
                'budget_limit' => 100,
                'parse_id' => 'PARSE-20261231-AA11',
            ], 202)
            ->push([
                'task_id' => 'MIC-20261231-001',
                'run_id' => 'run-mic-001',
                'source' => 'mic',
                'mode' => 'material_reverse',
                'search_provider' => 'smart',
                'decision_mode' => 'deepseek',
                'account_owner' => 'company',
                'target' => 30,
                'status' => 'queued',
                'sync_status' => 'not_ready',
                'stage' => 'queued',
                'budget_limit' => 100,
                'parse_id' => 'PARSE-20261231-AA11',
            ], 200, ['X-Idempotent-Replay' => 'true']),
    ]);

    // 1. 解析需求：落库 parse 用量（未知费用保持 NULL）与审计日志
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/parse', [
            'query' => '帮我找 30 家江浙沪使用聚乙烯的下游工厂，最多搜索 100 次',
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.parse_id', 'PARSE-20261231-AA11')
        ->assertJsonPath('data.model', 'deepseek-ai/DeepSeek-V4.1-Flash')
        ->assertJsonPath('data.owner_type', 'company');

    $parseUsage = LeadRadarUsage::query()->where('usage_id', 'parse:PARSE-20261231-AA11')->firstOrFail();
    expect($parseUsage->task_id)->toBeNull()
        ->and($parseUsage->input_tokens)->toBe(420)
        ->and($parseUsage->output_tokens)->toBe(115)
        ->and($parseUsage->estimated_cost)->toBeNull()
        ->and($parseUsage->provider_credits_used)->toBeNull();

    // 2. 操作员禁止指定费用归属（account_owner）
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', [
            'task_id' => 'MIC-20261231-001',
            'mode' => 'material_reverse',
            'material' => '聚乙烯',
            'account_owner' => 'personal',
        ])
        ->assertOk()
        ->assertJsonPath('code', 403);

    // 3. 拒绝 serper/free + deepseek 不兼容组合以及危险执行参数
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', [
            'mode' => 'autonomous',
            'search_provider' => 'serper',
            'decision_mode' => 'deepseek',
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', [
            'mode' => 'autonomous',
            'cli_args' => '--evil',
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    foreach ([
        ['search_provider' => 'tavily'],
        ['search_provider' => 'free', 'tavily_account_id' => 'acc_tavily_company_0123456789'],
        ['search_provider' => 'auto', 'tavily_account_id' => 'invalid'],
    ] as $invalid) {
        $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
            ->postJson('/api/radar-admin/tasks', ['mode' => 'autonomous'] + $invalid)
            ->assertOk()
            ->assertJsonPath('code', 422);
    }
    expect(LeadRadarTask::query()->count())->toBe(0);

    // 4. 首次创建任务（默认 visibility=private，且自动将 parse 用量关联到 task_id）
    $createPayload = [
        'task_id' => 'MIC-20261231-001',
        'source' => 'mic-radar',
        'mode' => 'material_reverse',
        'material' => '聚乙烯',
        'region' => ['江苏', '浙江', '上海'],
        'target' => 30,
        'search_provider' => 'smart',
        'tavily_account_id' => 'acc_tavily_company_0123456789',
        'max_searches' => 100,
        'decision_mode' => 'deepseek',
        'parse_id' => 'PARSE-20261231-AA11',
    ];

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', $createPayload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.taskId', 'MIC-20261231-001')
        ->assertJsonPath('data.visibility', 'private')
        ->assertJsonPath('data.accountOwner', 'company')
        ->assertJsonPath('data.idempotentReplay', false);

    expect(LeadRadarTask::query()->count())->toBe(1)
        ->and($parseUsage->refresh()->task_id)->toBe('MIC-20261231-001');

    // 5. 同 task_id 同参数重复提交：幂等重放不重复创建
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', $createPayload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.taskId', 'MIC-20261231-001')
        ->assertJsonPath('data.idempotentReplay', true);

    expect(LeadRadarTask::query()->count())->toBe(1);

    // 6. 同 task_id 不同参数提交：返回 409 冲突
    $conflictPayload = array_merge($createPayload, ['target' => 50]);
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', $conflictPayload)
        ->assertOk()
        ->assertJsonPath('code', 409);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', array_merge($createPayload, [
            'tavily_account_id' => 'acc_tavily_company_9876543210',
        ]))
        ->assertOk()
        ->assertJsonPath('code', 409);

    // 校验发往 113 的请求均使用 service_token，而非 admin_token，且不含 visibility 字段
    Http::assertSent(function (HttpClientRequest $request): bool {
        if ($request->url() !== 'http://scout-113.test:3090/v1/tasks') {
            return false;
        }
        $body = $request->data();

        return $request->hasHeader('Authorization', 'Bearer svc-token-test-123456')
            && ($body['source'] ?? null) === 'mic'
            && ($body['tavily_account_id'] ?? null) === 'acc_tavily_company_0123456789'
            && ! array_key_exists('visibility', $body);
    });
});

it('创建任务遇到 113 超时保留本地 task_id 行，随后同编号重试不会重复建单', function () {
    $operator = radarTaskCreateUserWithPermissions('retry_op', 'operator', ['radar:view', 'radar:task']);

    $attempt = 0;
    Http::fake(function (HttpClientRequest $request) use (&$attempt) {
        if ($request->url() === 'http://scout-113.test:3090/v1/tasks') {
            $attempt++;
            if ($attempt === 1) {
                throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
            }

            return Http::response([
                'task_id' => 'MIC-20261231-TIMEOUT1',
                'run_id' => 'run-timeout-1',
                'source' => 'mic',
                'mode' => 'autonomous',
                'search_provider' => 'auto',
                'decision_mode' => 'program',
                'account_owner' => 'personal',
                'target' => 20,
                'status' => 'queued',
                'sync_status' => 'not_ready',
                'budget_limit' => 80,
            ], 200, ['X-Idempotent-Replay' => 'true']);
        }

        return Http::response([], 404);
    });

    $payload = [
        'task_id' => 'MIC-20261231-TIMEOUT1',
        'mode' => 'autonomous',
        'target' => 20,
        'max_searches' => 80,
        'decision_mode' => 'program',
    ];

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', $payload)
        ->assertOk()
        ->assertJsonPath('code', 504);

    // 本地保留同一 task_id 行以便安全重试
    expect(LeadRadarTask::query()->where('task_id', 'MIC-20261231-TIMEOUT1')->count())->toBe(1);

    // 使用同一 task_id 重试命中 113 幂等重放，不产生第二条任务
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks', $payload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.taskId', 'MIC-20261231-TIMEOUT1')
        ->assertJsonPath('data.idempotentReplay', true);

    expect(LeadRadarTask::query()->count())->toBe(1);
});

it('任务详情只展示本次运行的决策统计，不返回原始快照或其他运行的选择', function () {
    $operator = radarTaskCreateUserWithPermissions('decision_op', 'operator', ['radar:view']);
    $task = LeadRadarTask::query()->create([
        'task_id' => 'MIC-DECISIONS', 'run_id' => 'run-1', 'batch_key' => 'batch-1',
        'source' => 'mic-radar', 'mode' => 'autonomous', 'params_json' => [],
        'decision_mode' => 'deepseek', 'visibility' => 'private',
        'status' => 'partial', 'sync_status' => 'synced',
    ]);
    $summary = [
        'run_id' => 'run-1', 'output' => '/private/report',
        'agent' => ['stages' => ['plan', 'rotate'], 'decisions' => ['first' => 8, 'other' => 7]],
        'discovery' => ['loop_stop_reason' => 'two_dry_rounds'],
    ];
    $batch = LeadRadarBatch::query()->create([
        'source' => $task->source, 'task_id' => $task->task_id, 'batch_key' => $task->batch_key,
        'visibility' => 'private', 'mode' => 'sales', 'title' => '测试批次', 'origin_source' => 'mic',
        'summary_json' => $summary, 'reasons_json' => ['中国制造网 / 化学品 / 聚丙烯：历史有效 4/5'],
    ]);
    Http::fake(['http://scout-113.test:3090/v1/tasks/MIC-DECISIONS' => Http::response([
        'task_id' => $task->task_id, 'run_id' => 'run-1', 'status' => 'partial',
        'usage' => ['decision' => ['calls' => 2]],
    ])]);
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator));
    $url = '/api/radar-admin/tasks/MIC-DECISIONS';
    $this->getJson($url)->assertJsonPath('data.usageSummaryJson.decision.calls', 2)
        ->assertJsonPath('data.decisionSummary.stages', ['plan', 'rotate'])
        ->assertJsonPath('data.decisionSummary.choices', ['first' => 8])
        ->assertJsonPath('data.decisionSummary.stopReason', 'two_dry_rounds')
        ->assertJsonPath('data.decisionSummary.examples.0', '中国制造网 / 化学品 / 聚丙烯：历史有效 4/5')
        ->assertDontSee('/private/report', false);
    $batch->update(['summary_json' => array_merge($summary, ['run_id' => 'different-run'])]);
    $this->getJson($url)->assertJsonPath('code', 0)->assertJsonPath('data.decisionSummary', null);
});

it('轮询任务详情与事件严格单调投影：终态永不倒退回 running，事件按序号去重且 last_event_seq 单调递增', function () {
    $operator = radarTaskCreateUserWithPermissions('poll_op', 'operator', [
        'radar:view',
        'radar:control',
        'radar:report',
    ]);

    $task = LeadRadarTask::query()->create([
        'task_id' => 'MIC-20261231-MONO',
        'run_id' => 'run-mono',
        'source' => 'mic-radar',
        'mode' => 'autonomous',
        'params_json' => ['mode' => 'autonomous'],
        'account_owner' => 'company',
        'decision_mode' => 'program',
        'visibility' => 'private',
        'status' => 'completed',
        'sync_status' => 'synced',
        'batch_key' => 'batch-mono-1',
        'discovered_count' => 40,
        'effective_new_count' => 15,
        'budget_used' => 60,
        'budget_limit' => 100,
        'last_event_seq' => 3,
    ]);

    Http::fake([
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-MONO' => Http::response([
            'task_id' => 'MIC-20261231-MONO',
            'run_id' => 'run-mono',
            'status' => 'running',
            'sync_status' => 'pending',
            'stage' => 'discover',
            'discovered_count' => 10,
            'effective_new_count' => 2,
            'budget_used' => 12,
            'budget_limit' => 100,
            'report_available' => true,
            'report_filename' => 'leads.xlsx',
        ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-MONO/events*' => Http::sequence()
            ->push([
                'task_id' => 'MIC-20261231-MONO',
                'after' => 2,
                'last_seq' => 4,
                'events' => [
                    [
                        'seq' => 3,
                        'event_type' => 'progress',
                        'stage' => 'verify',
                        'summary' => '已核验 10 家企业',
                        'payload' => ['verified' => 10],
                        'created_at' => '2026-12-31T06:00:00Z',
                    ],
                    [
                        'seq' => 4,
                        'event_type' => 'completed',
                        'stage' => 'done',
                        'summary' => '任务执行完成',
                        'payload' => ['effective_new' => 15],
                        'created_at' => '2026-12-31T06:01:00Z',
                    ],
                ],
            ], 200)
            ->push([
                'task_id' => 'MIC-20261231-MONO',
                'after' => 0,
                'last_seq' => 3,
                'events' => [
                    [
                        'seq' => 3,
                        'event_type' => 'progress',
                        'stage' => 'verify',
                        'summary' => '重复投递的旧事件',
                        'payload' => ['verified' => 10],
                        'created_at' => '2026-12-31T06:00:00Z',
                    ],
                ],
            ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-MONO/report*' => Http::response(
            'PK-FAKE-XLSX-BINARY',
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="../../evil/leads.xlsx"',
            ]
        ),
    ]);

    // 1. 收到滞后的 running / pending 响应，终态与计数均不可倒退
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/tasks/MIC-20261231-MONO')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.syncStatus', 'synced')
        ->assertJsonPath('data.discoveredCount', 40)
        ->assertJsonPath('data.effectiveNewCount', 15)
        ->assertJsonPath('data.budgetUsed', 60)
        ->assertJsonPath('data.reportAvailable', true);

    // 2. 拉取增量事件并重放旧事件：无重复落库且 last_event_seq 维持最大值 4
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/tasks/MIC-20261231-MONO/events?after=2&limit=50')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.last_seq', 4)
        ->assertJsonCount(2, 'data.events');

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/tasks/MIC-20261231-MONO/events?after=0&limit=50')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.last_seq', 4);

    expect(LeadRadarTaskEvent::query()->where('task_id', 'MIC-20261231-MONO')->count())->toBe(2)
        ->and($task->refresh()->last_event_seq)->toBe(4);

    // 3. 报告下载拒绝任意路径参数，合法请求返回安全文件名与二进制流并记录审计日志
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/tasks/MIC-20261231-MONO/report?path=/etc/passwd')
        ->assertOk()
        ->assertJsonPath('code', 422);

    $reportResponse = $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->get('/api/radar-admin/tasks/MIC-20261231-MONO/report?kind=excel');

    $reportResponse->assertOk();
    expect($reportResponse->getContent())->toBe('PK-FAKE-XLSX-BINARY')
        ->and($reportResponse->headers->get('Content-Disposition'))->toContain('filename="leads.xlsx"')
        ->and($reportResponse->headers->get('Content-Disposition'))->not->toContain('..');

    expect(LeadRadarAuditLog::query()->where('action', 'task.report.download')->count())->toBe(1);
});

it('任务列表分页、控制操作（暂停/恢复/取消/补同步）、概览与用量查询幂等归集均工作正常', function () {
    $operator = radarTaskCreateUserWithPermissions('ctrl_op', 'operator', [
        'radar:view',
        'radar:control',
        'radar:usage',
    ]);

    LeadRadarTask::query()->create([
        'task_id' => 'MIC-20261231-CTRL',
        'run_id' => 'run-ctrl',
        'source' => 'mic-radar',
        'mode' => 'autonomous',
        'params_json' => ['mode' => 'autonomous'],
        'account_owner' => 'company',
        'decision_mode' => 'deepseek',
        'visibility' => 'private',
        'status' => 'running',
        'sync_status' => 'not_ready',
        'budget_limit' => 100,
    ]);

    Http::fake([
        'http://scout-113.test:3090/v1/health' => Http::response([
            'status' => 'ok',
            'worker_running' => true,
            'worker_concurrency' => 1,
            'fixed_ai_model' => 'deepseek-ai/DeepSeek-V4.1-Flash',
            'sync_configured' => true,
            'decision_configured' => true,
        ], 200),
        'http://scout-113.test:3090/v1/settings/billing' => Http::response([
            'active_owner' => 'company',
            'daily_search_limit' => 500,
            'today_usage' => [
                'allowed' => true,
                'reason' => null,
                'owner_type' => 'company',
                'usage_date' => '2026-12-31',
                'used' => [
                    'search_requests' => 12,
                    'model_requests' => 3,
                    'model_tokens' => 1200,
                ],
                'limits' => [
                    'daily_search_limit' => 500,
                    'daily_model_request_limit' => 200,
                    'daily_model_token_limit' => 500000,
                ],
                'remaining' => [
                    'search_requests' => 488,
                    'model_requests' => 197,
                    'model_tokens' => 498800,
                ],
            ],
        ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-CTRL/pause' => Http::response([
            'task_id' => 'MIC-20261231-CTRL',
            'status' => 'paused',
            'pause_reason' => 'user_requested',
        ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-CTRL/resume' => Http::response([
            'task_id' => 'MIC-20261231-CTRL',
            'status' => 'queued',
            'decision_mode' => 'program',
        ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-CTRL/cancel' => Http::response([
            'task_id' => 'MIC-20261231-CTRL',
            'status' => 'cancelled',
        ], 200),
        'http://scout-113.test:3090/v1/tasks/MIC-20261231-CTRL/sync' => Http::response([
            'task_id' => 'MIC-20261231-CTRL',
            'sync_status' => 'synced',
            'chunks_total' => 1,
            'acked_count' => 1,
        ], 200),
        'http://scout-113.test:3090/v1/usage*' => Http::response([
            'summary' => ['total_requests' => 15, 'total_cost' => null],
            'by_provider' => ['tavily' => ['total_requests' => 12]],
            'by_owner' => ['company' => ['total_requests' => 15]],
            'by_account' => [],
            'by_task' => [],
            'daily_limits' => ['allowed' => true],
            'entries' => [
                [
                    'usage_id' => 'usg-tavily-001',
                    'task_id' => 'MIC-20261231-CTRL',
                    'provider' => 'tavily',
                    'owner_type' => 'company',
                    'account_id' => 'acc-tavily-co',
                    'key_version' => 2,
                    'stage' => 'discover',
                    'request_count' => 12,
                    'provider_credits_used' => null,
                    'input_tokens' => 0,
                    'output_tokens' => 0,
                    'status' => 'ok',
                    'reconciliation_status' => 'confirmed',
                    'estimated_cost' => null,
                    'created_at' => '2026-12-31T06:00:00Z',
                ],
            ],
        ], 200),
    ]);

    // 概览（校验嵌套 today_usage.used 三项指标均准确投影）
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/overview')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.fixed_ai_model', 'deepseek-ai/DeepSeek-V4.1-Flash')
        ->assertJsonPath('data.kpis.active_tasks_count', 1)
        ->assertJsonPath('data.kpis.today_search_usage', 12)
        ->assertJsonPath('data.kpis.today_model_requests', 3)
        ->assertJsonPath('data.kpis.today_model_tokens', 1200)
        ->assertJsonPath('data.service_health.status', 'ok');

    // 任务分页列表（兼容 pageSize -> perPage）
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/tasks?pageSize=5&status=running')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('count', 1)
        ->assertJsonPath('data.0.taskId', 'MIC-20261231-CTRL');

    // 暂停 -> 空载荷恢复（必须序列化为 JSON 对象 '{}' 而非 '[]'）-> 带参数恢复 -> 取消 -> 补同步
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks/MIC-20261231-CTRL/pause')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.status', 'paused');

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks/MIC-20261231-CTRL/resume')
        ->assertOk()
        ->assertJsonPath('code', 0);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks/MIC-20261231-CTRL/resume', [
            'rebindSameOwner' => true,
            'overrideDecisionMode' => 'none',
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.decisionMode', 'program');

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks/MIC-20261231-CTRL/cancel')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.status', 'cancelled');

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/tasks/MIC-20261231-CTRL/sync')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.sync_status', 'synced');

    // 用量查询（连续查询两次验证 usage_id 幂等不重复且完整转发查询串）
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/usage?from=2026-12-01&to=2026-12-31&task_id=MIC-20261231-CTRL&provider=tavily&owner_type=company')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.local_synced_count', 1);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/usage?from=2026-12-01&to=2026-12-31&task_id=MIC-20261231-CTRL')
        ->assertOk()
        ->assertJsonPath('code', 0);

    $usageRow = LeadRadarUsage::query()->where('usage_id', 'usg-tavily-001')->firstOrFail();
    expect(LeadRadarUsage::query()->where('usage_id', 'usg-tavily-001')->count())->toBe(1)
        ->and($usageRow->provider_credits_used)->toBeNull()
        ->and($usageRow->estimated_cost)->toBeNull();

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'http://scout-113.test:3090/v1/tasks/MIC-20261231-CTRL/resume'
            && $request->body() === '{}';
    });

    Http::assertSent(function (HttpClientRequest $request): bool {
        if (! str_starts_with($request->url(), 'http://scout-113.test:3090/v1/usage?')) {
            return false;
        }

        return str_contains($request->url(), 'date_from=2026-12-01')
            && str_contains($request->url(), 'date_to=2026-12-31')
            && str_contains($request->url(), 'task_id=MIC-20261231-CTRL')
            && str_contains($request->url(), 'provider=tavily')
            && str_contains($request->url(), 'owner_type=company')
            && str_contains($request->url(), 'include_entries=true');
    });
});

/**
 * 构建任务测试用 SQLite 内存表结构（覆盖 RBAC 菜单权限表及全部获客迁移）。
 *
 * @return void
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarTaskCreateSchema(): void
{
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('username')->nullable();
        $table->string('email')->nullable()->unique();
        $table->string('phone')->nullable()->unique();
        $table->string('openid')->nullable()->unique();
        $table->string('unionid')->nullable()->unique();
        $table->string('password')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->integer('status')->default(0);
        $table->rememberToken();
        $table->unsignedInteger('created_at')->default(0);
        $table->integer('update_user')->default(0);
        $table->unsignedInteger('updated_at')->default(0);
        $table->unsignedInteger('deleted_at')->default(0);
    });

    Schema::create('roles', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->string('code')->nullable();
        $table->unsignedInteger('deleted_at')->default(0);
    });

    Schema::create('user_role', function (Blueprint $table) {
        $table->unsignedBigInteger('user_id')->default(0);
        $table->unsignedBigInteger('role_id')->default(0);
    });

    Schema::create('menus', function (Blueprint $table) {
        $table->id();
        $table->integer('pid')->default(0);
        $table->string('title', 30)->default('');
        $table->string('icon', 50)->nullable();
        $table->string('path', 150)->nullable();
        $table->string('component', 150)->nullable();
        $table->string('target', 30)->nullable();
        $table->string('permission', 150)->nullable();
        $table->boolean('type')->default(0);
        $table->boolean('status')->default(1);
        $table->unsignedTinyInteger('hide')->default(0);
        $table->string('note')->nullable();
        $table->smallInteger('sort')->default(125);
        $table->integer('create_user')->default(0);
        $table->unsignedInteger('created_at')->default(0);
        $table->integer('update_user')->default(0);
        $table->unsignedInteger('updated_at')->default(0);
        $table->unsignedInteger('deleted_at')->default(0);
    });

    Schema::create('role_menu', function (Blueprint $table) {
        $table->unsignedBigInteger('role_id')->default(0);
        $table->unsignedBigInteger('menu_id')->default(0);
    });

    $migrations = [
        base_path('database/migrations/2026_12_30_100000_create_lead_radar_batches_table.php'),
        base_path('database/migrations/2026_12_30_100010_create_lead_radar_companies_table.php'),
        base_path('database/migrations/2026_12_30_100020_create_lead_radar_pending_table.php'),
        base_path('database/migrations/2026_12_31_120000_add_first_formal_date_to_lead_radar_companies_table.php'),
        base_path('database/migrations/2026_12_31_140000_create_lead_radar_tasks_table.php'),
        base_path('database/migrations/2026_12_31_140010_create_lead_radar_task_events_table.php'),
        base_path('database/migrations/2026_12_31_140020_create_lead_radar_usage_table.php'),
        base_path('database/migrations/2026_12_31_140030_create_lead_radar_audit_logs_table.php'),
        base_path('database/migrations/2026_12_31_140040_add_task_isolation_columns_to_lead_radar_tables.php'),
    ];

    foreach ($migrations as $migrationFile) {
        $migration = require $migrationFile;
        $migration->up();
    }
}

/**
 * 创建具备指定角色编码与获客权限集合的测试用户。
 *
 * @param string $username
 * @param string $roleCode
 * @param array<int, string> $permissions
 * @return User
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarTaskCreateUserWithPermissions(string $username, string $roleCode, array $permissions): User
{
    $user = User::query()->create([
        'username' => $username,
        'email' => "{$username}@example.com",
        'phone' => '139' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
        'password' => bcrypt('password'),
        'status' => 1,
    ]);

    $roleId = DB::table('roles')->insertGetId([
        'name' => $roleCode,
        'code' => $roleCode,
        'deleted_at' => 0,
    ]);

    DB::table('user_role')->insert([
        'user_id' => $user->id,
        'role_id' => $roleId,
    ]);

    foreach ($permissions as $permission) {
        $menuId = DB::table('menus')->insertGetId([
            'pid' => 0,
            'title' => $permission,
            'permission' => $permission,
            'type' => 1,
            'status' => 1,
            'deleted_at' => 0,
        ]);

        DB::table('role_menu')->insert([
            'role_id' => $roleId,
            'menu_id' => $menuId,
        ]);
    }

    return $user;
}

it('离线复核隔离可见范围、保留原店历史、重复同步不重置外呼和重试日期', function () {
    $operator = radarTaskCreateUserWithPermissions('reviewer', 'reviewer', ['radar:view', 'radar:task', 'radar:report']);
    Http::fake([
        '*/v1/reviews' => fn (HttpClientRequest $req) => Http::response(['task_id' => $req['task_id'], 'status' => 'queued'], 202),
        '*/v1/snapshots/testa' => Http::response([
            'batch' => 'testa', 'metrics' => ['net' => 1, 'searches' => 0], 'rows' => [['shop' => 'shop1']],
        ]),
    ]);
    $this->getJson('/api/radar-admin/snapshots')->assertJsonPath('code', 401);
    $this->withHeader('Authorization', 'Bearer '.auth('api')->login($operator));
    $service = app(\App\Services\Api\Admin\LeadRadarService::class);
    $batch = fn ($key) => ['batch_key' => $key, 'title' => $key, 'origin_source' => 'mic', 'mode' => 'sales',
        'summary' => ['run_id' => $key, 'v37_goal_mode' => 'broad_market', 'v37_strict_counting' => true]];
    $source = ['source' => 'mic-radar'];
    foreach (['testa' => 'private', 'testb' => 'public'] as $key => $visibility) {
        $service->sync($source + ['visibility' => $visibility, 'batches' => [$batch($key)], 'pending' => [[
            'batch_key' => $key, 'sub_id' => 'shop1', 'shop_en' => 'Shop', 'reason' => '原待核', 'retry_date' => '2027-01-30',
        ]]]);
    }
    // 历史找回批次：同可见范围可溯源的纳入 supplement_batches，跨可见范围的严格排除
    $service->sync($source + ['visibility' => 'private', 'batches' => [[
        'batch_key' => 'rec-priv', 'title' => 'rec-priv', 'origin_source' => 'mic', 'mode' => 'sales',
        'summary' => ['run_id' => 'rec-priv', 'v37_goal_mode' => 'broad_market', 'v37_strict_counting' => true,
            'pending_review' => ['source_runs' => ['testa']]],
    ]]]);
    $service->sync($source + ['visibility' => 'public', 'batches' => [[
        'batch_key' => 'rec-pub-leak', 'title' => 'rec-pub-leak', 'origin_source' => 'mic', 'mode' => 'sales',
        'summary' => ['run_id' => 'rec-pub-leak', 'v37_goal_mode' => 'broad_market', 'v37_strict_counting' => true,
            'pending_review' => ['source_runs' => ['testa', 'testb']]],
    ]]]);
    $this->getJson('/api/radar-admin/snapshots')->assertJsonCount(4, 'data.batches');
    $input = ['task_id' => 'REV-123456', 'mode' => 'pending_review'];
    $this->postJson('/api/radar-admin/reviews', $input + ['source_batches' => ['testa', 'testb']])->assertJsonPath('code', 422);
    $input['source_batches'] = ['testa'];
    $this->postJson('/api/radar-admin/reviews', $input + ['visibility' => 'public'])->assertJsonPath('code', 422);
    $this->postJson('/api/radar-admin/reviews', $input + ['supplement_batches' => ['rec-pub-leak']])->assertJsonPath('code', 422);
    $this->postJson('/api/radar-admin/reviews', $input)->assertJsonPath('data.visibility', 'private');
    Http::assertSent(fn (HttpClientRequest $request) => $request->data() == ($input + ['supplement_batches' => ['rec-priv']]));
    $company = ['lead_key' => 'lead', 'company_name' => 'Shop', 'match_tier' => 'B', 'sub_id' => 'shop1',
        'primary_batch_key' => 'REV-123456', 'batch_keys' => ['REV-123456'], 'hold_for_contact' => false,
        'has_attention' => false, 'sort_priority' => 1, 'phones' => [['number' => 'test']]] +
        array_fill_keys(['tier_label', 'member_level', 'member_display', 'member_filter_tag', 'commodity',
            'role_type', 'roles_label', 'recommend_product', 'chain_label', 'tel_pitch', 'wx_pitch', 'search_text'], 'test');
    $recovery = $batch('REV-123456');
    $recovery['summary']['pending_review'] = ['source_runs' => ['testa'], 'recovered' => 1];
    $sync = $source + ['task_id' => 'REV-123456', 'batches' => [$recovery], 'companies' => [$company]];
    $service->sync($sync);
    DB::table('lead_radar_companies')->update(['call_status' => 'called']);
    $service->sync($sync);
    $service->sync($source + ['visibility' => 'private', 'pending' => [[
        'batch_key' => 'testa', 'sub_id' => 'shop1', 'shop_en' => 'Shop', 'retry_date' => '2027-01-30',
    ]]]);
    // 同号重放必须保留初次选定的补证范围，不能把本次新生成的找回批次作为输入。
    $this->postJson('/api/radar-admin/reviews', $input)->assertJsonPath('data.visibility', 'private');
    $this->assertDatabaseCount('lead_radar_tasks', 1);
    $this->postJson('/api/radar-admin/reviews', ['task_id' => 'REV-'.str_repeat('a', 61)] + $input)
        ->assertJsonPath('code', 422);
    $this->assertDatabaseCount('lead_radar_companies', 1);
    $this->assertDatabaseHas('lead_radar_companies', ['call_status' => 'called']);
    $this->assertDatabaseHas('lead_radar_pending', ['batch_key' => 'testa', 'reason' => '已转正 · 原待核', 'retry_date' => null]);
    $this->assertDatabaseHas('lead_radar_pending', ['batch_key' => 'testb', 'reason' => '原待核']);
    $this->getJson('/api/radar-admin/snapshots/testa')->assertJsonPath('data.rows.0.promoted', true)
        ->assertJsonMissingPath('data.metrics.searches')->assertJsonMissingPath('data.unit_cost');

    $legacy = $batch('regular');
    $legacy['summary']['v37_strict_counting'] = false;
    $service->sync($source + ['visibility' => 'private', 'batches' => [$legacy]]);
    $this->postJson('/api/radar-admin/reviews', ['source_batches' => ['regular']] + $input)->assertJsonPath('code', 409);
    $this->postJson('/api/radar-admin/reviews', ['task_id' => 'REV-654321', 'source_batches' => ['regular', 'testa']] + $input)
        ->assertJsonPath('data.visibility', 'private');
    $pending = [];
    $customers = [];
    foreach (['normal', 'hold', 'peer'] as $shop) {
        $pending[] = ['batch_key' => 'testa', 'sub_id' => $shop, 'shop_en' => $shop, 'retry_date' => '2027-01-30'];
        $customers[] = ['sub_id' => $shop, 'lead_key' => $shop, 'batch_keys' => ['regular'], 'primary_batch_key' => 'regular',
            'hold_for_contact' => $shop === 'hold', 'match_tier' => $shop === 'peer' ? 'C' : 'B'] + $company;
    }
    $service->sync($source + ['visibility' => 'private', 'pending' => $pending]);
    $service->sync($source + ['visibility' => 'private', 'companies' => $customers]);
    $this->assertDatabaseHas('lead_radar_pending', ['sub_id' => 'normal', 'retry_date' => null]);
    foreach (['hold', 'peer'] as $shop) {
        $this->assertDatabaseHas('lead_radar_pending', ['sub_id' => $shop, 'retry_date' => '2027-01-30']);
    }
});
