<?php

use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use App\Models\Admin\LeadRadarPending;
use App\Models\Admin\LeadRadarTask;
use App\Models\User\User;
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

    Config::set('radar.sync_token', 'dedicated-sync-only-token-xyz987');
    Config::set('radar.default_new_task_visibility', 'private');

    Schema::dropAllTables();
    radarIsolationCreateSchema();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('专用 RADAR_SYNC_TOKEN 仅允许访问 POST /api/radar/sync，访问任何后台或获客管理路由一律返回 401', function () {
    $syncToken = 'dedicated-sync-only-token-xyz987';

    // 1. 合法专用同步令牌可以访问 POST /api/radar/sync
    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'task_id' => 'MIC-20261230-SYNC1',
            'chunk_index' => 0,
            'chunks_total' => 1,
            'batches' => [
                [
                    'batch_key' => 'priv-batch-sync-1',
                    'title' => 'priv-batch-sync-1 · 远端任务',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                ],
            ],
            'companies' => [],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.visibility', 'private')
        ->assertJsonPath('data.all_chunks_acked', true);

    // 2. 错误同步令牌返回 401
    $this->withHeader('Authorization', 'Bearer wrong-sync-token')
        ->postJson('/api/radar/sync', ['source' => 'mic-radar'])
        ->assertOk()
        ->assertJsonPath('code', 401);

    // 3. 无权限普通登录用户用 JWT 调用 /api/radar/sync 返回 403
    $ordinaryUser = radarIsolationCreateUser('plain_sync_user', 'member');
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->postJson('/api/radar/sync', ['source' => 'mic-radar'])
        ->assertOk()
        ->assertJsonPath('code', 403);

    // 4. 仅携带 RADAR_SYNC_TOKEN 访问其他任意鉴权路由全部被拒（401）
    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/radar-admin/overview')
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/radar-admin/tasks')
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/radar-admin/accounts')
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/radar-admin/usage')
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/radar/mic-radar')
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->putJson('/api/radar/companies/1', ['call_status' => 'connected'])
        ->assertOk()
        ->assertJsonPath('code', 401);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->getJson('/api/users/getUserInfo')
        ->assertOk()
        ->assertJsonPath('code', 401);
});

it('私有任务同步结果严格隔离于匿名公开雷达，重遇既有公开企业不覆盖外呼状态且不泄露任何私有元数据', function () {
    $superAdmin = radarIsolationCreateUser('island_owner', 'super');
    $syncToken = 'dedicated-sync-only-token-xyz987';

    // 1. 先以传统方式写入 1 批公开历史数据，并将公开企业标记为 connected
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($superAdmin))
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'pub-batch-1',
                    'title' => 'pub-batch-1 · 既有公开批次',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'batch_created_at' => '2026-12-30 14:00:00',
                ],
            ],
            'companies' => [
                radarIsolationCompanyPayload('pub-co-1', 'pub-batch-1', ['pub-batch-1'], [
                    'company_name' => '既有公开铜材有限公司',
                    'commodity' => '铜',
                    'matched_product' => '既有公开电解铜依据',
                    'search_text' => 'pub-co-1 既有公开铜材有限公司 铜',
                ]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    $publicCompany = LeadRadarCompany::query()->where('lead_key', 'pub-co-1')->firstOrFail();

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($superAdmin))
        ->putJson("/api/radar/companies/{$publicCompany->id}", ['call_status' => 'connected'])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 2. 推进至次日 2026-12-31，通过带 task_id 的私有任务同步：
    //    - 含 1 家全新私有企业（priv-co-new）
    //    - 重遇既有公开企业 pub-co-1，且夹带私有搜索词、私有品种与 call_status=invalid
    //    - 含 1 条私有待核实记录
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 10, 0, 0, 'Asia/Shanghai'));

    $task = LeadRadarTask::query()->create([
        'task_id' => 'MIC-20261231-PRIV',
        'source' => 'mic-radar',
        'mode' => 'material_reverse',
        'params_json' => ['mode' => 'material_reverse', 'material' => '聚乙烯'],
        'visibility' => 'private',
        'status' => 'completed',
        'sync_status' => 'pending',
    ]);

    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'task_id' => 'MIC-20261231-PRIV',
            'chunk_index' => 0,
            'chunks_total' => 1,
            'shortfall_reason' => '私有测试缺口原因',
            'batches' => [
                [
                    'batch_key' => 'priv-batch-pe-1',
                    'title' => 'priv-batch-pe-1 · 私有聚乙烯任务',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'batch_created_at' => '2026-12-31 10:00:00',
                ],
            ],
            'companies' => [
                radarIsolationCompanyPayload('priv-co-new', 'priv-batch-pe-1', ['priv-batch-pe-1'], [
                    'company_name' => '私有隔离聚乙烯工厂有限公司',
                    'commodity' => '聚乙烯',
                    'search_text' => 'priv-co-new 私有隔离聚乙烯工厂有限公司 SECRET_NEW_LEAD',
                ]),
                radarIsolationCompanyPayload('pub-co-1', 'priv-batch-pe-1', ['priv-batch-pe-1'], [
                    'company_name' => '试图篡改的私有名称',
                    'commodity' => '私有稀土',
                    'matched_product' => 'SECRET_PRIVATE_PRODUCT',
                    'search_text' => 'SECRET_PRIVATE_SEARCH_LEAK pub-co-1',
                    'call_status' => 'invalid',
                ]),
            ],
            'pending' => [
                [
                    'batch_key' => 'priv-batch-pe-1',
                    'sub_id' => 'priv-pending-1',
                    'shop_en' => 'Secret Private Pending Shop',
                    'commodity' => '聚乙烯',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.visibility', 'private')
        ->assertJsonPath('data.sync_status', 'synced')
        ->assertJsonPath('data.batch_key', 'priv-batch-pe-1');

    // 3. 校验既有公开企业保留 public、保留 connected 外呼状态、且未被覆盖任何公开字段或时间戳
    $publicCompany->refresh();
    expect($publicCompany->visibility)->toBe('public')
        ->and($publicCompany->call_status)->toBe('connected')
        ->and($publicCompany->status_updated_by)->toBe($superAdmin->id)
        ->and($publicCompany->company_name)->toBe('既有公开铜材有限公司')
        ->and($publicCompany->commodity)->toBe('铜')
        ->and($publicCompany->search_text)->not->toContain('SECRET_PRIVATE_SEARCH_LEAK')
        ->and($publicCompany->batch_keys_json)->toBe(['pub-batch-1', 'priv-batch-pe-1']);

    expect(LeadRadarCompany::query()->where('lead_key', 'priv-co-new')->value('visibility'))->toBe('private')
        ->and(LeadRadarBatch::query()->where('batch_key', 'priv-batch-pe-1')->value('visibility'))->toBe('private')
        ->and(LeadRadarPending::query()->where('sub_id', 'priv-pending-1')->value('visibility'))->toBe('private');

    // 4. 匿名公开源列表与详情（按日 & 全量）严禁出现私有批次、私有企业、私有品种或私有同步时间
    $sourcesResp = $this->getJson('/api/public/radar/sources');
    $sourcesResp
        ->assertOk()
        ->assertJsonPath('data.sources.0.total_companies', 1)
        ->assertJsonPath('data.sources.0.latest_formal_date', '2026-12-30')
        ->assertJsonPath('data.sources.0.latest_synced_at', '2026-12-30 14:00:00');

    $publicDayResp = $this->getJson('/api/public/radar/mic-radar?mode=day');
    $publicDayResp
        ->assertOk()
        ->assertJsonPath('data.meta.active_date', '2026-12-30')
        ->assertJsonPath('data.meta.available_dates', ['2026-12-30'])
        ->assertJsonPath('data.meta.total_all_companies', 1)
        ->assertJsonPath('data.kpis.total_companies', 1)
        ->assertJsonCount(1, 'data.companies')
        ->assertJsonCount(1, 'data.commodities')
        ->assertJsonPath('data.commodities.0.commodity', '铜');

    $publicAllResp = $this->getJson('/api/public/radar/mic-radar?mode=all');
    $publicAllResp
        ->assertOk()
        ->assertJsonPath('data.kpis.total_companies', 1)
        ->assertJsonCount(1, 'data.companies');

    $publicBody = $publicAllResp->getContent();
    expect($publicBody)->not->toContain('priv-co-new')
        ->and($publicBody)->not->toContain('SECRET_NEW_LEAD')
        ->and($publicBody)->not->toContain('SECRET_PRIVATE_SEARCH_LEAK')
        ->and($publicBody)->not->toContain('SECRET_PRIVATE_PRODUCT')
        ->and($publicBody)->not->toContain('私有稀土')
        ->and($publicBody)->not->toContain('聚乙烯')
        ->and($publicBody)->not->toContain('priv-batch-pe-1');

    // 5. 岛主登录态可按私有批次键正常查看该批次企业与待核实记录
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($superAdmin))
        ->getJson('/api/radar/mic-radar?batch=priv-batch-pe-1')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.active_batch.batch_key', 'priv-batch-pe-1')
        ->assertJsonPath('data.meta.active_batch.visibility', 'private')
        ->assertJsonPath('data.meta.active_batch.task_id', 'MIC-20261231-PRIV')
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonCount(1, 'data.pending');
});

it('多分片同步按分片序号幂等确认，重放分片不重复建企且仅在全部分片确认后将任务置为 synced 并关联 batch_key', function () {
    $syncToken = 'dedicated-sync-only-token-xyz987';
    $superAdmin = radarIsolationCreateUser('chunk_owner', 'super');

    $task = LeadRadarTask::query()->create([
        'task_id' => 'MIC-20261230-CHUNK',
        'source' => 'mic-radar',
        'mode' => 'autonomous',
        'params_json' => ['mode' => 'autonomous'],
        'visibility' => 'private',
        'status' => 'completed',
        'sync_status' => 'pending',
    ]);

    $chunk0Payload = [
        'source' => 'mic-radar',
        'task_id' => 'MIC-20261230-CHUNK',
        'chunk_index' => 0,
        'chunks_total' => 2,
        'usage' => ['search_requests' => 25, 'model_tokens' => 900],
        'shortfall_reason' => '有效新增少于目标 2 家',
        'batches' => [
            [
                'batch_key' => 'chunk-batch-1',
                'title' => 'chunk-batch-1 · 分片任务',
                'origin_source' => '正式获客',
                'mode' => 'sales',
            ],
        ],
        'companies' => [
            radarIsolationCompanyPayload('chunk-co-1', 'chunk-batch-1', ['chunk-batch-1']),
        ],
    ];

    // 1. 发送分片 0/2：任务进入 syncing，尚未关联 batch_key
    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->postJson('/api/radar/sync', $chunk0Payload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.acked_chunks', [0])
        ->assertJsonPath('data.all_chunks_acked', false)
        ->assertJsonPath('data.sync_status', 'syncing')
        ->assertJsonPath('data.batch_key', null);

    $task->refresh();
    expect($task->sync_status)->toBe('syncing')
        ->and($task->batch_key)->toBeNull()
        ->and($task->sync_chunks_acked_json)->toBe([0])
        ->and($task->shortfall_reason)->toBe('有效新增少于目标 2 家');

    // 修改 chunk-co-1 的权威外呼状态
    $company1 = LeadRadarCompany::query()->where('lead_key', 'chunk-co-1')->firstOrFail();
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($superAdmin))
        ->putJson("/api/radar/companies/{$company1->id}", ['call_status' => 'recheck'])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 2. 重复投递分片 0/2：无重复企业、不覆盖外呼状态、仍未完成全部确认
    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->postJson('/api/radar/sync', $chunk0Payload)
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.companies_created', 0)
        ->assertJsonPath('data.acked_chunks', [0])
        ->assertJsonPath('data.all_chunks_acked', false);

    expect(LeadRadarCompany::query()->where('lead_key', 'chunk-co-1')->count())->toBe(1)
        ->and($company1->refresh()->call_status)->toBe('recheck');

    // 3. 发送分片 1/2（无 batches 字段，模拟 sync_mic_blog.py 真实分片结构）
    $this->withHeader('Authorization', "Bearer {$syncToken}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'task_id' => 'MIC-20261230-CHUNK',
            'chunk_index' => 1,
            'chunks_total' => 2,
            'batches' => [],
            'companies' => [
                radarIsolationCompanyPayload('chunk-co-2', 'chunk-batch-1', ['chunk-batch-1']),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.acked_chunks', [0, 1])
        ->assertJsonPath('data.all_chunks_acked', true)
        ->assertJsonPath('data.sync_status', 'synced')
        ->assertJsonPath('data.batch_key', 'chunk-batch-1');

    $task->refresh();
    $batch = LeadRadarBatch::query()->where('batch_key', 'chunk-batch-1')->firstOrFail();

    expect($task->sync_status)->toBe('synced')
        ->and($task->batch_key)->toBe('chunk-batch-1')
        ->and($task->sync_chunks_acked_json)->toBe([0, 1])
        ->and($task->synced_at)->not->toBeNull()
        ->and($batch->sync_chunks_total)->toBe(2)
        ->and($batch->sync_chunks_acked_json)->toBe([0, 1]);
});

it('智能获客菜单与细粒度权限迁移可幂等执行并完整授予管理员 7 项权限标识', function () {
    $adminRoleId = DB::table('roles')->insertGetId([
        'name' => '管理员',
        'code' => 'admin',
        'deleted_at' => 0,
    ]);

    $migration = require base_path('database/migrations/2026_12_31_140050_add_intelligent_lead_acquisition_menu.php');
    $migration->up();
    // 幂等重跑
    $migration->up();

    $grantedPermissions = DB::table('role_menu')
        ->join('menus', 'menus.id', '=', 'role_menu.menu_id')
        ->where('role_menu.role_id', $adminRoleId)
        ->pluck('menus.permission')
        ->unique()
        ->values()
        ->all();

    foreach (['radar:view', 'radar:task', 'radar:control', 'radar:report', 'radar:usage', 'radar:keys', 'radar:settings'] as $perm) {
        expect($grantedPermissions)->toContain($perm);
    }

    $migration->down();
    expect(DB::table('menus')->where('path', 'like', '/lead-acquisition%')->count())->toBe(0);
});

it('全部新增获客数据表与字段迁移均可干净执行回滚并重新建表', function () {
    $newMigrations = [
        base_path('database/migrations/2026_12_31_140040_add_task_isolation_columns_to_lead_radar_tables.php'),
        base_path('database/migrations/2026_12_31_140030_create_lead_radar_audit_logs_table.php'),
        base_path('database/migrations/2026_12_31_140020_create_lead_radar_usage_table.php'),
        base_path('database/migrations/2026_12_31_140010_create_lead_radar_task_events_table.php'),
        base_path('database/migrations/2026_12_31_140000_create_lead_radar_tasks_table.php'),
    ];

    // 先补齐尚未在该用例中创建的表
    foreach (array_reverse($newMigrations) as $file) {
        $m = require $file;
        try {
            $m->up();
        } catch (Throwable) {
            // 已在 beforeEach 中创建的部分表忽略重复创建
        }
    }

    // 逆序回滚并校验
    foreach ($newMigrations as $file) {
        $m = require $file;
        $m->down();
    }

    expect(Schema::hasTable('lead_radar_tasks'))->toBeFalse()
        ->and(Schema::hasTable('lead_radar_task_events'))->toBeFalse()
        ->and(Schema::hasTable('lead_radar_usage'))->toBeFalse()
        ->and(Schema::hasTable('lead_radar_audit_logs'))->toBeFalse()
        ->and(Schema::hasColumn('lead_radar_batches', 'visibility'))->toBeFalse()
        ->and(Schema::hasColumn('lead_radar_companies', 'visibility'))->toBeFalse()
        ->and(Schema::hasColumn('lead_radar_pending', 'visibility'))->toBeFalse();

    // 重新正序建表
    foreach (array_reverse($newMigrations) as $file) {
        $m = require $file;
        $m->up();
    }

    expect(Schema::hasTable('lead_radar_tasks'))->toBeTrue()
        ->and(Schema::hasColumn('lead_radar_batches', 'visibility'))->toBeTrue()
        ->and(Schema::hasColumn('lead_radar_companies', 'visibility'))->toBeTrue()
        ->and(Schema::hasColumn('lead_radar_pending', 'visibility'))->toBeTrue();
});

/**
 * 构建隔离与同步测试用 SQLite 内存表结构。
 *
 * @return void
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarIsolationCreateSchema(): void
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
        base_path('database/migrations/2026_12_31_140040_add_task_isolation_columns_to_lead_radar_tables.php'),
    ];

    foreach ($migrations as $migrationFile) {
        $migration = require $migrationFile;
        $migration->up();
    }
}

/**
 * 创建隔离测试用户。
 *
 * @param string $username
 * @param string $roleCode
 * @return User
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarIsolationCreateUser(string $username, string $roleCode): User
{
    $user = User::query()->create([
        'username' => $username,
        'email' => "{$username}@example.com",
        'phone' => '136' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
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

    return $user;
}

/**
 * 构造单家企业同步测试载荷。
 *
 * @param string $leadKey
 * @param string $primaryBatchKey
 * @param array<int, string> $batchKeys
 * @param array $overrides
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarIsolationCompanyPayload(
    string $leadKey,
    string $primaryBatchKey,
    array $batchKeys,
    array $overrides = [],
): array {
    return array_merge([
        'lead_key' => $leadKey,
        'primary_batch_key' => $primaryBatchKey,
        'batch_keys' => $batchKeys,
        'sub_id' => $leadKey,
        'company_name' => '隔离测试企业有限公司',
        'cn_name' => '隔离测试企业有限公司',
        'en_name' => 'Isolation Test Co., Ltd.',
        'match_tier' => 'A',
        'tier_label' => 'A级-精准核实',
        'member_level' => '钻石',
        'member_display' => '钻石',
        'member_filter_tag' => 'vip',
        'sector' => '化工',
        'commodity' => '聚乙烯',
        'role_type' => 'downstream',
        'roles_label' => '下游',
        'recommend_product' => '现货通',
        'chain_label' => 'A 产品明示材质',
        'hold_for_contact' => false,
        'has_attention' => false,
        'phones' => [
            [
                'number' => '13800001234',
                'is_mobile' => true,
                'kind_label' => '手机',
                'usage' => '采购',
                'proof_keys' => ['官网'],
            ],
        ],
        'emails' => [],
        'tel_pitch' => '您好，请问是采购部吗？',
        'wx_pitch' => '您好，生意社现货通对接',
        'search_text' => "{$leadKey} 隔离测试企业有限公司 聚乙烯",
        'sort_priority' => 300,
    ], $overrides);
}
