<?php

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\User\User;
use App\Services\Api\Admin\LeadRadarService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    // 钉死到固定时间：2026-12-30（周三）北京时间 14:00:00
    Carbon::setTestNow(Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Shanghai'));

    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::setDefaultConnection('sqlite');

    Schema::dropAllTables();
    leadRadarCreateSchema();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('匿名访问公开雷达源列表在空库与同步后均返回 200 及准确统计', function () {
    $emptyResponse = $this->getJson('/api/public/radar/sources');

    $emptyResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.default_source', 'mic-radar')
        ->assertJsonCount(1, 'data.sources')
        ->assertJsonPath('data.sources.0.key', 'mic-radar')
        ->assertJsonPath('data.sources.0.total_companies', 0)
        ->assertJsonPath('data.sources.0.total_batches', 0)
        ->assertJsonPath('data.sources.0.total_phones', 0)
        ->assertJsonPath('data.sources.0.total_emails', 0)
        ->assertJsonPath('data.sources.0.latest_synced_at', null);

    $admin = leadRadarCreateAdmin();
    $token = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 0);

    $filledResponse = $this->getJson('/api/public/radar/sources');

    $filledResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.default_source', 'mic-radar')
        ->assertJsonPath('data.sources.0.key', 'mic-radar')
        ->assertJsonPath('data.sources.0.total_companies', 3)
        ->assertJsonPath('data.sources.0.total_batches', 1)
        ->assertJsonPath('data.sources.0.total_phones', 4)
        ->assertJsonPath('data.sources.0.total_emails', 2)
        ->assertJsonPath('data.sources.0.latest_synced_at', '2026-12-30 14:00:00');
});

it('匿名访问未知雷达源返回真实 HTTP 404', function () {
    $this->getJson('/api/public/radar/unknown-radar')
        ->assertStatus(404)
        ->assertJsonPath('code', 404)
        ->assertJsonPath('msg', '雷达源不存在');
});

it('匿名访问公开雷达总池与按单批筛选均返回准确数据、KPI 与待核实列表', function () {
    $admin = leadRadarCreateAdmin();
    $token = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.batches_upserted', 2)
        ->assertJsonPath('data.companies_created', 3)
        ->assertJsonPath('data.companies_updated', 0)
        ->assertJsonPath('data.pending_upserted', 1);

    // 默认 batch=ALL：展示跨批去重总池，按 sort_priority DESC 排序，pending 为空
    $allResponse = $this->getJson('/api/public/radar/mic-radar');

    $allResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.source', 'mic-radar')
        ->assertJsonPath('data.meta.batch', 'ALL')
        ->assertJsonPath('data.meta.active_batch', null)
        ->assertJsonPath('data.meta.total_batches', 1)
        ->assertJsonPath('data.meta.generated_at', '2026-12-30 14:00:00')
        ->assertJsonPath('data.kpis.total_companies', 3)
        ->assertJsonPath('data.kpis.tier_a_count', 1)
        ->assertJsonPath('data.kpis.tier_b_count', 1)
        ->assertJsonPath('data.kpis.tier_c_count', 0)
        ->assertJsonPath('data.kpis.legacy_count', 1)
        ->assertJsonPath('data.kpis.contactable_count', 2)
        ->assertJsonPath('data.kpis.hold_count', 1)
        ->assertJsonPath('data.kpis.attention_count', 2)
        ->assertJsonPath('data.kpis.total_phones', 4)
        ->assertJsonPath('data.kpis.total_emails', 2)
        ->assertJsonPath('data.kpis.vip_count', 1)
        ->assertJsonPath('data.kpis.pending_vip_count', 1)
        ->assertJsonPath('data.kpis.pending_count', 0)
        ->assertJsonCount(1, 'data.batches')
        ->assertJsonPath('data.batches.0.batch_key', 'p257-live-1')
        ->assertJsonCount(3, 'data.companies')
        ->assertJsonCount(0, 'data.pending')
        ->assertJsonPath('data.companies.0.lead_key', 'cn-alpha')
        ->assertJsonPath('data.companies.0.primary_batch_key', 'p257-live-1')
        ->assertJsonPath('data.companies.0.batch_keys', ['p257-live-1'])
        ->assertJsonPath('data.companies.1.lead_key', 'cnjtem')
        ->assertJsonPath('data.companies.2.lead_key', 'legacy-haomei')
        ->assertJsonPath('data.companies.2.primary_batch_key', null)
        ->assertJsonPath('data.companies.2.batch_keys', [])
        ->assertJsonPath('data.companies.1.material_relations.0.evidence_grade', 'E1')
        ->assertJsonPath('data.companies.1.emails.0.email', 'sales@jintian.example.com')
        ->assertJsonPath('data.commodities.0.commodity', '铜')
        ->assertJsonPath('data.commodities.0.count', 2)
        ->assertJsonPath('data.commodities.1.commodity', '铝')
        ->assertJsonPath('data.commodities.1.count', 1);

    // 单批筛选 ?batch=p257-live-1：返回该批 2 家企业 + 1 条 pending + 对应 active_batch 与 summary 原始键
    $batchResponse = $this->getJson('/api/public/radar/mic-radar?batch=p257-live-1');

    $batchResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.batch', 'p257-live-1')
        ->assertJsonPath('data.meta.active_batch.batch_key', 'p257-live-1')
        ->assertJsonPath('data.meta.active_batch.company_count', 2)
        ->assertJsonPath('data.meta.active_batch.pending_count', 1)
        ->assertJsonPath('data.meta.active_batch.summary.A', 1)
        ->assertJsonPath('data.meta.active_batch.summary.B', 1)
        ->assertJsonPath('data.kpis.total_companies', 2)
        ->assertJsonPath('data.kpis.total_phones', 3)
        ->assertJsonPath('data.kpis.total_emails', 1)
        ->assertJsonPath('data.kpis.pending_count', 1)
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonCount(1, 'data.pending')
        ->assertJsonPath('data.pending.0.sub_id', 'pending-shop-1');
});

it('未登录调用同步与状态更新接口均返回 401 且不修改数据', function () {
    app(LeadRadarService::class)->sync(leadRadarSampleSyncPayload());

    $company = LeadRadarCompany::query()->where('lead_key', 'cnjtem')->firstOrFail();

    // 未携带 Token 调用 POST /api/radar/sync
    $this->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 401);

    // 未携带 Token 调用 PUT /api/radar/companies/{id}（已存在与不存在 ID 均须先返回 401）
    $this->putJson("/api/radar/companies/{$company->id}", [
        'call_status' => 'connected',
    ])
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->putJson('/api/radar/companies/999999', [
        'call_status' => 'connected',
    ])
        ->assertOk()
        ->assertJsonPath('code', 401);

    $company->refresh();
    expect($company->call_status)->toBe('new')
        ->and($company->status_updated_by)->toBeNull()
        ->and($company->status_updated_at)->toBeNull();
});

it('登录后更新权威外呼状态并支持幂等重推时严格保留既有外呼状态', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 0);

    $company = LeadRadarCompany::query()->where('lead_key', 'cnjtem')->firstOrFail();

    // 推进到 14:15:00 更新权威外呼状态（验证小驼峰 callStatus 也兼容）
    Carbon::setTestNow(Carbon::create(2026, 12, 30, 14, 15, 0, 'Asia/Shanghai'));
    $token2 = auth('api')->login($admin);

    $editResponse = $this->withHeader('Authorization', "Bearer {$token2}")
        ->putJson("/api/radar/companies/{$company->id}", [
            'callStatus' => 'connected',
        ]);

    $editResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.id', $company->id)
        ->assertJsonPath('data.leadKey', 'cnjtem')
        ->assertJsonPath('data.callStatus', 'connected')
        ->assertJsonPath('data.statusUpdatedBy', $admin->id)
        ->assertJsonPath('data.statusUpdatedAt', '2026-12-30 14:15:00');

    // 推进到 15:00:00 幂等重推同一企业并新增关联批次，同时刻意夹带 call_status=invalid 验证不可覆盖
    Carbon::setTestNow(Carbon::create(2026, 12, 30, 15, 0, 0, 'Asia/Shanghai'));
    $token3 = auth('api')->login($admin);

    $reSyncPayload = [
        'source' => 'mic-radar',
        'batches' => [
            [
                'batch_key' => 'p260-live-2',
                'title' => 'p260-live-2 · 增量补推',
                'origin_source' => '正式获客',
                'mode' => 'sales',
                'target_count' => 10,
                'delivered_count' => 1,
                'contactable_count' => 1,
                'hold_count' => 0,
                'shortfall_count' => 0,
                'batch_created_at' => '2026-12-30T15:00:00+08:00',
            ],
        ],
        'companies' => [
            array_merge(leadRadarBuildCompanyPayload('cnjtem', 'p260-live-2', ['p260-live-2']), [
                'matched_product' => '更新后的铜杆与铜排依据',
                'tel_pitch' => '更新后的电销破冰话术',
                'call_status' => 'invalid',
            ]),
        ],
    ];

    $this->withHeader('Authorization', "Bearer {$token3}")
        ->postJson('/api/radar/sync', $reSyncPayload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.companies_created', 0)
        ->assertJsonPath('data.companies_updated', 1);

    $company->refresh();

    expect($company->primary_batch_key)->toBe('p257-live-1')
        ->and($company->batch_keys_json)->toBe(['p257-live-1', 'p260-live-2'])
        ->and($company->matched_product)->toBe('更新后的铜杆与铜排依据')
        ->and($company->tel_pitch)->toBe('更新后的电销破冰话术')
        ->and($company->call_status)->toBe('connected')
        ->and($company->status_updated_by)->toBe($admin->id)
        ->and($company->status_updated_at?->format('Y-m-d H:i:s'))->toBe('2026-12-30 14:15:00');

    // 公开只读接口同步可见权威状态
    $this->getJson('/api/public/radar/mic-radar?batch=p260-live-2')
        ->assertOk()
        ->assertJsonPath('data.companies.0.lead_key', 'cnjtem')
        ->assertJsonPath('data.companies.0.call_status', 'connected')
        ->assertJsonPath('data.companies.0.status_updated_by', $admin->id)
        ->assertJsonPath('data.companies.0.status_updated_at', '2026-12-30 14:15:00');
});

it('同步接口 withdraw_batches 可撤回隐藏批次且不影响仍归属活跃批次的跨批企业', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    $payload = leadRadarSampleSyncPayload();
    // 让 cnjtem 同时出现在 p257-live-1 和 legacy-1 两个批次中
    $payload['companies'][1]['batch_keys'] = ['p257-live-1', 'legacy-1'];

    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', $payload)
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 撤回 p257-live-1：cn-alpha 仅属于 p257-live-1 应被隐藏；cnjtem 同时属于 legacy-1 应保留可见
    $token2 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token2}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'withdraw_batches' => ['p257-live-1'],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.batches_withdrawn', 1);

    expect(LeadRadarBatch::query()->where('batch_key', 'p257-live-1')->value('is_withdrawn'))
        ->toBeTrue();

    // ALL 总池仍保留 2 家可见企业（cnjtem + legacy-haomei），但无正式获客批次可展示
    $allAfterWithdraw = $this->getJson('/api/public/radar/mic-radar');

    $allAfterWithdraw
        ->assertOk()
        ->assertJsonCount(0, 'data.batches')
        ->assertJsonPath('data.meta.total_batches', 0)
        ->assertJsonPath('data.kpis.total_companies', 2)
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonPath('data.companies.0.lead_key', 'cnjtem')
        ->assertJsonPath('data.companies.0.primary_batch_key', null)
        ->assertJsonPath('data.companies.0.batch_keys', [])
        ->assertJsonPath('data.companies.1.lead_key', 'legacy-haomei')
        ->assertJsonPath('data.companies.1.primary_batch_key', null)
        ->assertJsonPath('data.companies.1.batch_keys', []);

    // 显式查询已撤回批次返回空企业与空 pending
    $this->getJson('/api/public/radar/mic-radar?batch=p257-live-1')
        ->assertOk()
        ->assertJsonPath('data.meta.active_batch', null)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies')
        ->assertJsonCount(0, 'data.pending');
});

it('公开接口隐藏盲测归档、历史快照复核与旧库批次及标签，同时保留全部未撤回客户', function () {
    $admin = leadRadarCreateAdmin();
    $token = auth('api')->login($admin);

    $payload = [
        'source' => 'mic-radar',
        'batches' => [
            [
                'batch_key' => 'auto20',
                'title' => 'auto20 · 盲测归档',
                'origin_source' => '盲测归档',
                'mode' => 'history',
                'target_count' => 20,
                'delivered_count' => 1,
                'contactable_count' => 1,
                'hold_count' => 0,
                'shortfall_count' => 0,
                'batch_created_at' => '2026-12-30 01:08:53',
            ],
            [
                'batch_key' => 'recheck-44-20261230',
                'title' => 'recheck-44-20261230 · 历史快照复核',
                'origin_source' => '历史快照复核',
                'mode' => 'offline',
                'target_count' => 44,
                'delivered_count' => 1,
                'contactable_count' => 1,
                'hold_count' => 0,
                'shortfall_count' => 0,
                'batch_created_at' => '2026-12-30 03:17:17',
            ],
            [
                'batch_key' => 'legacy-1',
                'title' => 'legacy-1 · 旧库',
                'origin_source' => '旧库',
                'mode' => 'legacy',
                'target_count' => 1,
                'delivered_count' => 1,
                'contactable_count' => 1,
                'hold_count' => 0,
                'shortfall_count' => 0,
                'batch_created_at' => '2026-12-24 10:42:19',
            ],
        ],
        'companies' => [
            array_merge(leadRadarBuildCompanyPayload('blind-co', 'auto20', ['auto20']), [
                'sort_priority' => 400,
            ]),
            array_merge(leadRadarBuildCompanyPayload('offline-co', 'recheck-44-20261230', ['recheck-44-20261230']), [
                'sort_priority' => 300,
            ]),
            array_merge(leadRadarBuildCompanyPayload('legacy-co', 'legacy-1', ['legacy-1']), [
                'sort_priority' => 200,
            ]),
        ],
    ];

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/radar/sync', $payload)
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 全部都是非 sales 历史批次：总池保留全部 3 家客户、最新同步时间非空，但批次下拉列表为空且隐藏批次标签
    $this->getJson('/api/public/radar/sources')
        ->assertOk()
        ->assertJsonPath('data.sources.0.total_companies', 3)
        ->assertJsonPath('data.sources.0.total_batches', 0)
        ->assertJsonPath('data.sources.0.latest_synced_at', '2026-12-30 14:00:00');

    $this->getJson('/api/public/radar/mic-radar')
        ->assertOk()
        ->assertJsonCount(0, 'data.batches')
        ->assertJsonPath('data.meta.total_batches', 0)
        ->assertJsonPath('data.meta.latest_synced_at', '2026-12-30 14:00:00')
        ->assertJsonPath('data.kpis.total_companies', 3)
        ->assertJsonCount(3, 'data.companies')
        ->assertJsonPath('data.companies.0.lead_key', 'blind-co')
        ->assertJsonPath('data.companies.0.primary_batch_key', null)
        ->assertJsonPath('data.companies.0.batch_keys', [])
        ->assertJsonPath('data.companies.1.lead_key', 'offline-co')
        ->assertJsonPath('data.companies.1.primary_batch_key', null)
        ->assertJsonPath('data.companies.1.batch_keys', [])
        ->assertJsonPath('data.companies.2.lead_key', 'legacy-co')
        ->assertJsonPath('data.companies.2.primary_batch_key', null)
        ->assertJsonPath('data.companies.2.batch_keys', []);

    // 手动请求被隐藏的非 sales 批次，不暴露明细
    $this->getJson('/api/public/radar/mic-radar?batch=auto20')
        ->assertOk()
        ->assertJsonPath('data.meta.active_batch', null)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies')
        ->assertJsonCount(0, 'data.pending');

    // 新增正式获客批次且与既有盲测企业重合时，仅暴露正式获客批次及对应标签
    $token2 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token2}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'sales-20261231',
                    'title' => 'sales-20261231 · 正式获客',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'target_count' => 10,
                    'delivered_count' => 1,
                    'contactable_count' => 1,
                    'hold_count' => 0,
                    'shortfall_count' => 0,
                    'batch_created_at' => '2026-12-31 09:00:00',
                ],
            ],
            'companies' => [
                array_merge(leadRadarBuildCompanyPayload('blind-co', 'sales-20261231', ['sales-20261231']), [
                    'sort_priority' => 400,
                ]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    $this->getJson('/api/public/radar/mic-radar')
        ->assertOk()
        ->assertJsonCount(1, 'data.batches')
        ->assertJsonPath('data.batches.0.batch_key', 'sales-20261231')
        ->assertJsonPath('data.batches.0.company_count', 1)
        ->assertJsonPath('data.meta.total_batches', 1)
        ->assertJsonPath('data.kpis.total_companies', 3)
        ->assertJsonPath('data.companies.0.lead_key', 'blind-co')
        ->assertJsonPath('data.companies.0.primary_batch_key', 'sales-20261231')
        ->assertJsonPath('data.companies.0.batch_keys', ['sales-20261231'])
        ->assertJsonPath('data.companies.1.primary_batch_key', null)
        ->assertJsonPath('data.companies.1.batch_keys', []);
});

it('同步接口与状态更新接口对非法参数返回 422', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 0);

    $company = LeadRadarCompany::query()->where('lead_key', 'cnjtem')->firstOrFail();

    // 非法 call_status
    $token2 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token2}")
        ->putJson("/api/radar/companies/{$company->id}", [
            'call_status' => 'unsupported_status',
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    // 未知雷达源
    $token3 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token3}")
        ->postJson('/api/radar/sync', [
            'source' => 'invalid-source',
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    // 非法 match_tier
    $token4 = auth('api')->login($admin);
    $badCompany = leadRadarBuildCompanyPayload('bad-1', 'p257-live-1', ['p257-live-1']);
    $badCompany['match_tier'] = 'Z';

    $this->withHeader('Authorization', "Bearer {$token4}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'companies' => [$badCompany],
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);
});

/**
 * 构建测试用 SQLite 内存表结构（直接执行真实迁移以验证建表定义一致）。
 *
 * @return void
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/30
 */
function leadRadarCreateSchema(): void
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

    $migrations = [
        base_path('database/migrations/2026_12_30_100000_create_lead_radar_batches_table.php'),
        base_path('database/migrations/2026_12_30_100010_create_lead_radar_companies_table.php'),
        base_path('database/migrations/2026_12_30_100020_create_lead_radar_pending_table.php'),
    ];

    foreach ($migrations as $migrationFile) {
        $migration = require $migrationFile;
        $migration->up();
    }
}

/**
 * 创建测试用后台管理员账号。
 *
 * @return User
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/30
 */
function leadRadarCreateAdmin(): User
{
    $admin = User::query()->create([
        'username' => 'radar_admin',
        'email' => 'radar-admin@example.com',
        'phone' => '13800000099',
        'password' => bcrypt('password'),
        'status' => 1,
    ]);

    $roleId = DB::table('roles')->insertGetId([
        'name' => '超级管理员',
        'code' => 'super',
        'deleted_at' => 0,
    ]);

    DB::table('user_role')->insert([
        'user_id' => $admin->id,
        'role_id' => $roleId,
    ]);

    return $admin;
}

/**
 * 构造单家企业同步测试载荷。
 *
 * @param string $leadKey
 * @param string $primaryBatchKey
 * @param array<int, string> $batchKeys
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/30
 */
function leadRadarBuildCompanyPayload(string $leadKey, string $primaryBatchKey, array $batchKeys): array
{
    return [
        'lead_key' => $leadKey,
        'primary_batch_key' => $primaryBatchKey,
        'batch_keys' => $batchKeys,
        'sub_id' => $leadKey,
        'company_name' => '宁波金田新材料有限公司',
        'cn_name' => '宁波金田新材料有限公司',
        'en_name' => 'Ningbo Jintian New Material Co., Ltd',
        'origin_shop_en' => 'Ningbo Jintian Copper (Group) Co., Ltd.',
        'address' => '浙江省宁波市江北区慈城镇城西西路1号',
        'match_tier' => 'B',
        'tier_label' => 'B级-待确认主体',
        'member_level' => '钻石',
        'member_display' => '钻石（原店铺·待核）',
        'member_filter_tag' => 'pending_vip',
        'sector' => '有色',
        'commodity' => '铜',
        'role_type' => 'downstream',
        'roles_label' => '下游',
        'recommend_product' => '现货通',
        'chain_label' => 'B 产品明示材质',
        'hold_for_contact' => false,
        'has_attention' => true,
        'review_method' => '索引原页',
        'matched_product' => '高精度铜带、铜排、漆包线',
        'follow_advice' => '先确认对接主采购主体，避免与集团内企业撞单',
        'group_siblings' => ['宁波金田铜业（集团）股份有限公司'],
        'material_relations' => [
            [
                'evidence_grade' => 'E1',
                'product_cn' => '无氧铜杆',
                'material' => '电解铜',
                'supply_mode' => '自购',
            ],
        ],
        'phones' => [
            [
                'number' => '0574-87597777',
                'is_mobile' => false,
                'kind_label' => '固话',
                'usage' => '总机/销售',
                'proof_keys' => ['官网联系页'],
                'url' => 'https://jintian.example.com/contact',
                'snippet' => '联系电话：0574-87597777',
            ],
        ],
        'emails' => [
            [
                'email' => 'sales@jintian.example.com',
                'usage' => '业务邮箱',
                'attribution' => '官网公开',
                'url' => 'https://jintian.example.com/contact',
                'snippet' => '业务联系邮箱 sales@jintian.example.com',
            ],
        ],
        'tel_pitch' => '您好，请问是宁波金田新材料采购部吗？我们做电解铜现货行情与直采对接……',
        'wx_pitch' => '您好，生意社现货通，分享铜价行情与直采渠道',
        'evidence_links' => [
            [
                'label' => 'MIC 原店铺',
                'url' => 'https://cnjtem.en.made-in-china.com/',
            ],
        ],
        'search_text' => 'cnjtem 宁波金田新材料有限公司 ningbo jintian 铜 0574-87597777 sales@jintian.example.com',
        'sort_priority' => 330,
    ];
}

/**
 * 构造包含 2 批次、3 家企业（A/B/legacy）与 1 条待核实记录的完整同步载荷。
 *
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/30
 */
function leadRadarSampleSyncPayload(): array
{
    $tierACompany = array_merge(leadRadarBuildCompanyPayload('cn-alpha', 'p257-live-1', ['p257-live-1']), [
        'company_name' => '华东铜业精密制造有限公司',
        'cn_name' => '华东铜业精密制造有限公司',
        'en_name' => 'East China Copper Precision Co., Ltd.',
        'match_tier' => 'A',
        'tier_label' => 'A级-精准核实',
        'member_level' => '钻石',
        'member_display' => '钻石',
        'member_filter_tag' => 'vip',
        'has_attention' => false,
        'group_siblings' => [],
        'phones' => [
            [
                'number' => '13812345678',
                'is_mobile' => true,
                'kind_label' => '手机',
                'usage' => '业务经理',
                'proof_keys' => ['官网实名'],
                'url' => 'https://alpha.example.com',
                'snippet' => '联系人手机 13812345678',
            ],
            [
                'number' => '0512-66668888',
                'is_mobile' => false,
                'kind_label' => '固话',
                'usage' => '前台转接',
                'proof_keys' => ['企查公开'],
                'url' => 'https://alpha.example.com/about',
                'snippet' => '公司总机 0512-66668888',
            ],
        ],
        'emails' => [],
        'sort_priority' => 430,
    ]);

    $tierBCompany = leadRadarBuildCompanyPayload('cnjtem', 'p257-live-1', ['p257-live-1']);

    $legacyCompany = array_merge(leadRadarBuildCompanyPayload('legacy-haomei', 'legacy-1', ['legacy-1']), [
        'sub_id' => null,
        'company_name' => '广东豪美新材股份有限公司',
        'cn_name' => '广东豪美新材股份有限公司',
        'en_name' => 'Guangdong Haomei New Materials Co., Ltd.',
        'match_tier' => 'legacy',
        'tier_label' => '旧库归档',
        'member_level' => '未知',
        'member_display' => '未知',
        'member_filter_tag' => 'normal',
        'commodity' => '铝',
        'role_type' => 'upstream',
        'roles_label' => '生产 / 贸易',
        'recommend_product' => '报价通 + 原料通',
        'chain_label' => '旧库归档',
        'hold_for_contact' => true,
        'has_attention' => true,
        'emails' => [
            [
                'email' => 'info@haomei.example.com',
                'usage' => '公开邮箱',
                'attribution' => '旧库归档',
                'url' => 'https://haomei.example.com',
                'snippet' => 'info@haomei.example.com',
            ],
        ],
        'sort_priority' => 110,
    ]);

    return [
        'source' => 'mic-radar',
        'batches' => [
            [
                'batch_key' => 'p257-live-1',
                'title' => 'p257-live-1 · 历史回放',
                'origin_source' => '正式获客',
                'mode' => 'sales',
                'target_count' => 10,
                'delivered_count' => 2,
                'contactable_count' => 2,
                'hold_count' => 0,
                'shortfall_count' => 0,
                'budget_used' => 42,
                'budget_limit' => 100,
                'reasons' => ['有色铜重点补量'],
                'summary' => ['A' => 1, 'B' => 1],
                'batch_created_at' => '2026-12-28 09:00:00',
            ],
            [
                'batch_key' => 'legacy-1',
                'title' => 'legacy-1 · 旧库归档',
                'origin_source' => '旧库',
                'mode' => 'legacy',
                'target_count' => 1,
                'delivered_count' => 1,
                'contactable_count' => 0,
                'hold_count' => 1,
                'shortfall_count' => 0,
                'batch_created_at' => '2026-12-01 08:00:00',
            ],
        ],
        'companies' => [
            $tierACompany,
            $tierBCompany,
            $legacyCompany,
        ],
        'pending' => [
            [
                'batch_key' => 'p257-live-1',
                'sub_id' => 'pending-shop-1',
                'shop_en' => 'Pending Copper Works Ltd.',
                'shop_url' => 'https://pending-shop-1.en.made-in-china.com/',
                'commodity' => '铜',
                'member_level' => '金牌',
                'reason' => '暂未核实到中国大陆有效业务电话',
                'checked_date' => '2026-12-28',
                'retry_date' => '2027-01-12',
                'checked_urls' => ['https://pending-shop-1.en.made-in-china.com/'],
            ],
        ],
    ];
}
