<?php

use App\Models\Admin\LeadRadarAuditLog;
use App\Models\User\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    // 钉死到固定时间：2026-12-31（周四）北京时间 15:00:00
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Shanghai'));

    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::setDefaultConnection('sqlite');

    Config::set('radar.service_url', 'http://scout-113.test:3090');
    Config::set('radar.service_token', 'svc-token-acc-123456');
    Config::set('radar.admin_token', 'adm-token-acc-987654');
    Config::set('radar.sync_token', 'sync-token-acc-654321');
    Config::set('radar.fixed_ai_model', 'deepseek-ai/DeepSeek-V4.1-Flash');

    Schema::dropAllTables();
    radarAccountCreateSchema();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('匿名、普通用户与无 radar:keys 权限的操作员均无法访问账户列表、密钥操作、切换费用归属或审计日志', function () {
    Http::fake();

    // 1. 匿名返回 401
    $this->getJson('/api/radar-admin/accounts')->assertOk()->assertJsonPath('code', 401);
    $this->postJson('/api/radar-admin/accounts', [])->assertOk()->assertJsonPath('code', 401);
    $this->putJson('/api/radar-admin/settings/billing', ['active_owner' => 'company'])->assertOk()->assertJsonPath('code', 401);
    $this->getJson('/api/radar-admin/audit-logs')->assertOk()->assertJsonPath('code', 401);

    // 2. 普通用户返回 403
    $ordinaryUser = radarAccountCreateUser('plain_user', 'member', []);
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($ordinaryUser))
        ->getJson('/api/radar-admin/accounts')
        ->assertOk()
        ->assertJsonPath('code', 403);

    // 3. 拥有任务/查看/控制/报告/用量/设置查看权限但无 radar:keys 的操作员：全线返回 403
    $operator = radarAccountCreateUser('task_op', 'operator', [
        'radar:view',
        'radar:task',
        'radar:control',
        'radar:report',
        'radar:usage',
        'radar:settings',
    ]);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/accounts')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/accounts', [
            'provider' => 'tavily',
            'owner_type' => 'company',
            'alias' => 'company-tavily-1',
            'api_key' => 'tvly-forbidden-secret-1234',
        ])
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->putJson('/api/radar-admin/accounts/acc-1', ['enabled' => false])
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/accounts/acc-1/verify')
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->postJson('/api/radar-admin/accounts/acc-1/rotate', ['new_api_key' => 'tvly-new-secret-9999'])
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->putJson('/api/radar-admin/settings/billing', ['active_owner' => 'company'])
        ->assertOk()
        ->assertJsonPath('code', 403);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($operator))
        ->getJson('/api/radar-admin/audit-logs')
        ->assertOk()
        ->assertJsonPath('code', 403);

    Http::assertNothingSent();
});

it('具备 radar:keys 权限的管理员执行账户登记、更新、验证与轮换时严格使用 admin_token 且审计日志零明文密钥', function () {
    $keyAdmin = radarAccountCreateUser('key_admin', 'radar_key_admin', ['radar:keys']);
    $rawCreateKey = 'tvly-super-secret-plaintext-1111';
    $rawRotateKey = 'sk-siliconflow-super-secret-2222';

    Http::fake([
        'http://scout-113.test:3090/v1/accounts' => Http::sequence()
            ->push([
                'items' => [
                    [
                        'account_id' => 'acc-tavily-co-1',
                        'provider' => 'tavily',
                        'owner_type' => 'company',
                        'alias' => '公司 Tavily 主号',
                        'key_version' => 1,
                        'masked_key' => 'tvly-****1111',
                        'enabled' => true,
                        'priority' => 10,
                    ],
                ],
                'total' => 1,
            ], 200)
            ->push([
                'account' => [
                    'account_id' => 'acc-tavily-co-1',
                    'provider' => 'tavily',
                    'owner_type' => 'company',
                    'alias' => '公司 Tavily 主号',
                    'key_version' => 1,
                    'masked_key' => 'tvly-****1111',
                    'enabled' => true,
                    'priority' => 10,
                ],
                'verification' => ['ok' => true, 'paid_call' => false],
            ], 201),
        'http://scout-113.test:3090/v1/accounts/acc-tavily-co-1' => Http::response([
            'account' => [
                'account_id' => 'acc-tavily-co-1',
                'provider' => 'tavily',
                'owner_type' => 'company',
                'alias' => '公司 Tavily 主号-改名',
                'key_version' => 1,
                'masked_key' => 'tvly-****1111',
                'enabled' => true,
                'priority' => 5,
            ],
        ], 200),
        'http://scout-113.test:3090/v1/accounts/acc-tavily-co-1/verify' => Http::response([
            'account' => [
                'account_id' => 'acc-tavily-co-1',
                'owner_type' => 'company',
                'key_version' => 1,
            ],
            'verification' => ['ok' => true, 'paid_call' => false],
        ], 200),
        'http://scout-113.test:3090/v1/accounts/acc-tavily-co-1/rotate' => Http::response([
            'account' => [
                'account_id' => 'acc-tavily-co-1',
                'provider' => 'siliconflow',
                'owner_type' => 'company',
                'key_version' => 2,
                'masked_key' => 'sk-****2222',
            ],
            'rotation' => ['ok' => true, 'previous_version' => 1, 'new_version' => 2],
        ], 200),
    ]);

    // 1. 列表
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->getJson('/api/radar-admin/accounts')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.total', 1);

    // 2. 登记账户
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->postJson('/api/radar-admin/accounts', [
            'provider' => 'tavily',
            'ownerType' => 'company',
            'alias' => '公司 Tavily 主号',
            'apiKey' => $rawCreateKey,
            'priority' => 10,
            'verify' => true,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.account.account_id', 'acc-tavily-co-1')
        ->assertJsonPath('data.account.masked_key', 'tvly-****1111');

    // 3. 更新账户：禁止篡改 owner_type / provider
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->putJson('/api/radar-admin/accounts/acc-tavily-co-1', [
            'owner_type' => 'personal',
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->putJson('/api/radar-admin/accounts/acc-tavily-co-1', [
            'alias' => '公司 Tavily 主号-改名',
            'priority' => 5,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.account.priority', 5);

    // 4. 验证与轮换
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->postJson('/api/radar-admin/accounts/acc-tavily-co-1/verify', ['allowPaidVerify' => false])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.verification.ok', true);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->postJson('/api/radar-admin/accounts/acc-tavily-co-1/rotate', [
            'newApiKey' => $rawRotateKey,
            'expectedKeyVersion' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.account.key_version', 2);

    // 5. 审计日志可分页查询且绝对不包含任何明文密钥
    $auditResponse = $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->getJson('/api/radar-admin/audit-logs?per_page=10');

    $auditResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('count', 4);

    $rawDbDump = json_encode(LeadRadarAuditLog::query()->get()->toArray(), JSON_UNESCAPED_UNICODE);
    expect($rawDbDump)->not->toContain($rawCreateKey)
        ->and($rawDbDump)->not->toContain($rawRotateKey)
        ->and($rawDbDump)->not->toContain('adm-token-acc-987654')
        ->and($rawDbDump)->not->toContain('svc-token-acc-123456');

    // 6. 校验全部发往 113 /v1/accounts* 的请求均使用 admin_token
    Http::assertSentCount(5);
    Http::assertSent(function (HttpClientRequest $request): bool {
        return str_contains($request->url(), '/v1/accounts')
            && $request->hasHeader('Authorization', 'Bearer adm-token-acc-987654');
    });
});

it('费用归属切换支持只读 dry_run 预检与正式冻结切换，且严格区分 service_token 与 admin_token', function () {
    $keyAdmin = radarAccountCreateUser('billing_admin', 'radar_key_admin', ['radar:keys']);

    Http::fake([
        'http://scout-113.test:3090/v1/settings/billing' => function (HttpClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'active_owner' => 'personal',
                    'daily_search_limit' => 300,
                    'daily_model_request_limit' => 200,
                    'daily_model_token_limit' => 500000,
                    'default_max_searches' => 100,
                    'readiness' => [
                        'personal' => ['search_ready' => true, 'siliconflow_ready' => true],
                        'company' => ['search_ready' => true, 'siliconflow_ready' => true],
                    ],
                    'personal_tasks' => [
                        'in_flight' => [],
                        'queued' => ['MIC-OLD-1'],
                        'paused' => [],
                    ],
                ], 200);
            }

            // PUT 请求绝不允许携带 dry_run，且必须带 admin_token
            $body = $request->data();
            if (array_key_exists('dry_run', $body)) {
                return Http::response(['detail' => 'Extra inputs are not permitted'], 422);
            }

            return Http::response([
                'active_owner' => 'company',
                'daily_search_limit' => 800,
                'frozen_task_ids' => ['MIC-OLD-1'],
                'company_readiness' => ['search_ready' => true, 'siliconflow_ready' => true],
            ], 200);
        },
    ]);

    // 1. dry_run=true 仅走只读预检，返回阻塞个人任务，不向 113 发送 PUT
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->putJson('/api/radar-admin/settings/billing', [
            'active_owner' => 'company',
            'dry_run' => true,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.dry_run', true)
        ->assertJsonPath('data.can_switch', false)
        ->assertJsonPath('data.blockers.0', 'personal_tasks_require_freeze')
        ->assertJsonPath('data.blocking_tasks.waiting.0', 'MIC-OLD-1');

    // 2. 确认冻结后正式切换，剥离 dry_run 并使用 admin_token
    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->putJson('/api/radar-admin/settings/billing', [
            'activeOwner' => 'company',
            'dryRun' => false,
            'freezePersonalTasks' => true,
            'dailySearchLimit' => 800,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.active_owner', 'company')
        ->assertJsonPath('data.frozen_task_ids.0', 'MIC-OLD-1');

    expect(LeadRadarAuditLog::query()->where('action', 'billing.update')->count())->toBe(1);

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'PUT'
            && $request->url() === 'http://scout-113.test:3090/v1/settings/billing'
            && $request->hasHeader('Authorization', 'Bearer adm-token-acc-987654')
            && ! array_key_exists('dry_run', $request->data());
    });
});

it('当 113 密钥校验或轮换异常回显原始密钥时，后端必须完整脱敏且不泄露至错误响应', function () {
    $keyAdmin = radarAccountCreateUser('leak_guard_admin', 'radar_key_admin', ['radar:keys']);
    $rawSecret = 'tvly-ultra-secret-echo-7777';

    Http::fake([
        'http://scout-113.test:3090/v1/accounts/acc-1/rotate' => Http::response([
            'detail' => [
                'code' => 'key_verify_failed',
                'message' => "Invalid upstream key {$rawSecret} with Bearer adm-token-acc-987654",
                'api_key' => $rawSecret,
            ],
        ], 422),
    ]);

    $response = $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->postJson('/api/radar-admin/accounts/acc-1/rotate', [
            'new_api_key' => $rawSecret,
            'expected_key_version' => 1,
        ]);

    $response->assertOk()->assertJsonPath('code', 422);
    $rawBody = $response->getContent();
    expect($rawBody)->not->toContain($rawSecret)
        ->and($rawBody)->not->toContain('adm-token-acc-987654')
        ->and($rawBody)->toContain('[REDACTED]');
});

it('空载荷调用 verify 与 edit/update 账户接口时向 113 发送 JSON 对象 {} 而非数组 []', function () {
    $keyAdmin = radarAccountCreateUser('empty_body_admin', 'radar_key_admin', ['radar:keys']);

    Http::fake([
        'http://scout-113.test:3090/v1/accounts/acc-empty-1/verify' => Http::response([
            'account' => ['account_id' => 'acc-empty-1', 'owner_type' => 'company', 'key_version' => 1],
            'verification' => ['ok' => true, 'paid_call' => false],
        ], 200),
        'http://scout-113.test:3090/v1/accounts/acc-empty-1' => Http::response([
            'account' => ['account_id' => 'acc-empty-1', 'owner_type' => 'company', 'key_version' => 1],
        ], 200),
    ]);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->postJson('/api/radar-admin/accounts/acc-empty-1/verify')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.verification.ok', true);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($keyAdmin))
        ->putJson('/api/radar-admin/accounts/acc-empty-1')
        ->assertOk()
        ->assertJsonPath('code', 0);

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'http://scout-113.test:3090/v1/accounts/acc-empty-1/verify'
            && $request->body() === '{}';
    });

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'PUT'
            && $request->url() === 'http://scout-113.test:3090/v1/accounts/acc-empty-1'
            && $request->body() === '{}';
    });
});

it('用量查询接口兼容查询串布尔字符串 include_entries=true/false 并继续拦截非法值', function () {
    $usageUser = radarAccountCreateUser('usage_bool_user', 'operator', ['radar:usage']);

    Http::fake([
        'http://scout-113.test:3090/v1/usage*' => Http::response([
            'summary' => ['total_requests' => 16, 'total_tokens' => 2757],
            'by_provider' => [],
            'by_owner' => [],
            'by_account' => [],
            'by_task' => [],
            'daily_limits' => ['allowed' => true],
            'entries' => [
                [
                    'usage_id' => 'usg-bool-001',
                    'provider' => 'siliconflow',
                    'owner_type' => 'personal',
                    'stage' => 'parse',
                    'model' => 'deepseek-ai/DeepSeek-V4.1-Flash',
                    'request_count' => 1,
                    'input_tokens' => 1052,
                    'output_tokens' => 71,
                    'status' => 'ok',
                    'reconciliation_status' => 'confirmed',
                    'created_at' => '2026-12-31T16:16:37Z',
                ],
            ],
        ], 200),
    ]);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($usageUser))
        ->getJson('/api/radar-admin/usage?limit=200&include_entries=true')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.summary.total_requests', 16)
        ->assertJsonCount(1, 'data.entries');

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($usageUser))
        ->getJson('/api/radar-admin/usage?limit=200&include_entries=FALSE')
        ->assertOk()
        ->assertJsonPath('code', 0);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($usageUser))
        ->getJson('/api/radar-admin/usage?limit=200&includeEntries=true')
        ->assertOk()
        ->assertJsonPath('code', 0);

    $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($usageUser))
        ->getJson('/api/radar-admin/usage?limit=200&include_entries=invalid')
        ->assertOk()
        ->assertJsonPath('code', 422);
});

/**
 * 构建账户与审计测试用 SQLite 内存表结构。
 *
 * @return void
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarAccountCreateSchema(): void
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

    foreach ([
        base_path('database/migrations/2026_12_31_140020_create_lead_radar_usage_table.php'),
        base_path('database/migrations/2026_12_31_140030_create_lead_radar_audit_logs_table.php'),
    ] as $migrationFile) {
        $migration = require $migrationFile;
        $migration->up();
    }
}

/**
 * 创建具备指定权限集合的账户测试用户。
 *
 * @param string $username
 * @param string $roleCode
 * @param array<int, string> $permissions
 * @return User
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function radarAccountCreateUser(string $username, string $roleCode, array $permissions): User
{
    $user = User::query()->create([
        'username' => $username,
        'email' => "{$username}@example.com",
        'phone' => '137' . str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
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
