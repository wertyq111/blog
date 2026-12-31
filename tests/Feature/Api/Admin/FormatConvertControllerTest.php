<?php

use App\Models\User\User;
use App\Services\Api\Admin\FormatConvertService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    Config::set('cache.default', 'array');
    Config::set('cache.limiter', 'array');
    app()->forgetInstance(RateLimiter::class);
    DB::purge('sqlite');
    DB::setDefaultConnection('sqlite');

    Schema::dropAllTables();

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

    formatConvertBindDnsResolver(static fn (string $host): array => ['93.184.216.34']);
});

it('未登录请求拉取接口返回 401', function () {
    $this
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://example.test/data.json',
        ])
        ->assertOk()
        ->assertJsonPath('code', 401);
});

it('缺少 URL 或非 http(s) 协议时返回 422', function () {
    $token = formatConvertLoginAsAdmin();
    Http::fake();

    $invalidPayloads = [
        [],
        ['url' => ''],
        ['url' => 'not-a-url'],
        ['url' => 'ftp://example.test/data.json'],
        ['url' => 'file:///etc/passwd'],
        ['url' => 'javascript:alert(1)'],
        ['url' => 'gopher://127.0.0.1:6379/_INFO'],
    ];

    foreach ($invalidPayloads as $payload) {
        $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/format-convert/fetch-url', $payload)
            ->assertOk()
            ->assertJsonPath('code', 422);
    }

    Http::assertNothingSent();
});

it('拒绝直接访问环回、私网、链路本地、多播、CGNAT 及保留 IPv4 与本地主机', function () {
    $token = formatConvertLoginAsAdmin();
    Http::fake();

    $blockedUrls = [
        'http://127.0.0.1/secret',
        'http://10.0.0.1/secret',
        'http://172.16.0.1/secret',
        'http://192.168.1.1/secret',
        'http://169.254.169.254/latest/meta-data/',
        'http://100.64.0.1/internal',
        'http://224.0.0.1/multicast',
        'http://0.0.0.0/zero',
        'http://localhost/admin',
        'http://sub.localhost/admin',
        'http://127.1/shorthand',
        'http://0177.0.0.1/octal',
        'http://0x7f.0.0.1/hex',
        'http://mysql/internal',
        'http://example.test@127.0.0.1/secret',
    ];

    foreach ($blockedUrls as $url) {
        $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/format-convert/fetch-url', ['url' => $url])
            ->assertOk()
            ->assertJsonPath('code', 422);
    }

    Http::assertNothingSent();
});

it('拒绝直接访问环回、私有、链路本地、多播及 IPv4 映射 IPv6 地址', function () {
    $token = formatConvertLoginAsAdmin();
    Http::fake();

    $blockedIpv6Urls = [
        'http://[::1]/secret',
        'http://[fc00::1]/secret',
        'http://[fd12:3456::1]/secret',
        'http://[fe80::1]/secret',
        'http://[ff02::1]/secret',
        'http://[::ffff:127.0.0.1]/secret',
        'http://[0:0:0:0:0:ffff:7f00:1]/secret',
    ];

    foreach ($blockedIpv6Urls as $url) {
        $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/format-convert/fetch-url', ['url' => $url])
            ->assertOk()
            ->assertJsonPath('code', 422);
    }

    Http::assertNothingSent();
});

it('拒绝 DNS 解析包含环回、私网或 IPv4 映射 IPv6 地址的域名', function () {
    $token = formatConvertLoginAsAdmin();
    Http::fake();

    $resolvedCases = [
        ['127.0.0.1'],
        ['10.10.9.184'],
        ['169.254.169.254'],
        ['::1'],
        ['fc00::1'],
        ['fe80::1'],
        ['::ffff:127.0.0.1'],
        ['0:0:0:0:0:ffff:7f00:1'],
        ['93.184.216.34', '192.168.1.10'],
    ];

    foreach ($resolvedCases as $ips) {
        formatConvertBindDnsResolver(static fn (string $host): array => $ips);

        $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/format-convert/fetch-url', [
                'url' => 'https://ssrf-check.example.test/api',
            ])
            ->assertOk()
            ->assertJsonPath('code', 422);
    }

    Http::assertNothingSent();
});

it('支持公网重定向并返回最终 URL，同时拒绝重定向跳转到私网或非法协议', function () {
    $token = formatConvertLoginAsAdmin();

    formatConvertBindDnsResolver(static function (string $host): array {
        return match ($host) {
            'internal.example.test' => ['10.0.0.8'],
            default => ['93.184.216.34'],
        };
    });

    Http::fake(function (Request $request) {
        return match ($request->url()) {
            'https://public.example.test/start' => Http::response('', 302, [
                'Location' => '/final?ok=1',
            ]),
            'https://public.example.test/final?ok=1' => Http::response('{"ok":true}', 200, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]),
            'https://public.example.test/to-loopback' => Http::response('', 302, [
                'Location' => 'http://127.0.0.1/secret',
            ]),
            'https://public.example.test/to-private-host' => Http::response('', 302, [
                'Location' => 'http://internal.example.test/secret',
            ]),
            'https://public.example.test/to-file' => Http::response('', 302, [
                'Location' => 'file:///etc/passwd',
            ]),
            default => Http::response('unexpected', 500),
        };
    });

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://public.example.test/start',
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.content', '{"ok":true}')
        ->assertJsonPath('data.status_code', 200)
        ->assertJsonPath('data.final_url', 'https://public.example.test/final?ok=1');

    foreach ([
        'https://public.example.test/to-loopback',
        'https://public.example.test/to-private-host',
        'https://public.example.test/to-file',
    ] as $redirectUrl) {
        $this
            ->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/format-convert/fetch-url', ['url' => $redirectUrl])
            ->assertOk()
            ->assertJsonPath('code', 422);
    }

    // 2 次用于合法公网跳转 + 3 次首跳（后续私网/file 跳转均未发出）
    Http::assertSentCount(5);
});

it('重定向超过 3 次时拒绝', function () {
    $token = formatConvertLoginAsAdmin();

    Http::fake([
        'https://loop.example.test/hop-0' => Http::response('', 302, ['Location' => '/hop-1']),
        'https://loop.example.test/hop-1' => Http::response('', 302, ['Location' => '/hop-2']),
        'https://loop.example.test/hop-2' => Http::response('', 302, ['Location' => '/hop-3']),
        'https://loop.example.test/hop-3' => Http::response('', 302, ['Location' => '/hop-4']),
        'https://loop.example.test/hop-4' => Http::response('{"done":true}', 200),
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://loop.example.test/hop-0',
        ])
        ->assertOk()
        ->assertJsonPath('code', 502);

    Http::assertSentCount(4);
});

it('原样无损透传 text/html 响应头包裹的 JSON 原始内容', function () {
    $token = formatConvertLoginAsAdmin();
    $targetUrl = 'https://www.100ppi.com/extra/ppi2plas/list_news.php?f=list_cate&cate=sp&maxid=6673535';
    $rawJson = '{"status":1,"items":[{"id":"6673535","title":"生意社塑料快讯<div>&amp;</div>","note":"含控制符\\u001e原样保留"}]}';

    Http::fake(function (Request $request) use ($targetUrl, $rawJson) {
        if ($request->url() === $targetUrl) {
            return Http::response($rawJson, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Length' => (string) strlen($rawJson),
            ]);
        }

        return Http::response('not found', 404);
    });

    $response = $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => $targetUrl,
        ]);

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.content', $rawJson)
        ->assertJsonPath('data.content_type', 'text/html; charset=UTF-8')
        ->assertJsonPath('data.status_code', 200)
        ->assertJsonPath('data.byte_length', strlen($rawJson))
        ->assertJsonPath('data.final_url', $targetUrl);

    $decoded = json_decode($response->json('data.content'), true);
    expect($decoded)
        ->toBeArray()
        ->and($decoded['items'][0]['title'])
        ->toBe('生意社塑料快讯<div>&amp;</div>')
        ->and($decoded['items'][0]['note'])
        ->toBe("含控制符\x1e原样保留");
});

it('按上游 Content-Type charset 将 GBK 正文规范化为合法 UTF-8', function () {
    $token = formatConvertLoginAsAdmin();
    $utf8Json = '{"name":"生意社大宗商品行情"}';
    $gbkBytes = mb_convert_encoding($utf8Json, 'GB18030', 'UTF-8');

    Http::fake([
        'https://gbk.example.test/news' => Http::response($gbkBytes, 200, [
            'Content-Type' => 'text/plain; charset=GBK',
        ]),
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://gbk.example.test/news',
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.content', $utf8Json)
        ->assertJsonPath('data.content_type', 'text/plain; charset=GBK')
        ->assertJsonPath('data.byte_length', strlen($gbkBytes));
});

it('响应体积超过 5MB 时拒绝（含 Content-Length 预检与流式正文拦截）', function () {
    $token = formatConvertLoginAsAdmin();
    $overLimitBytes = 5 * 1024 * 1024 + 1;

    Http::fake([
        'https://large.example.test/by-header' => Http::response('short', 200, [
            'Content-Type' => 'application/json',
            'Content-Length' => (string) $overLimitBytes,
        ]),
        'https://large.example.test/by-stream' => Http::response(str_repeat('a', $overLimitBytes), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]),
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://large.example.test/by-header',
        ])
        ->assertOk()
        ->assertJsonPath('code', 413);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/format-convert/fetch-url', [
            'url' => 'https://large.example.test/by-stream',
        ])
        ->assertOk()
        ->assertJsonPath('code', 413);
});

it('格式转换菜单迁移 up 与 down 幂等且完整维护 role_menu 与 menus', function () {
    Schema::create('menus', function (Blueprint $table) {
        $table->id();
        $table->integer('pid')->default(0);
        $table->string('title', 30);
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
        $table->unsignedSmallInteger('role_id')->default(0);
        $table->unsignedSmallInteger('menu_id')->default(0);
    });

    $developId = DB::table('menus')->insertGetId([
        'pid' => 0,
        'title' => '开发管理',
        'icon' => 'el-icon-copy-document',
        'path' => '/develop',
        'component' => '',
        'target' => '_self',
        'permission' => '',
        'type' => 0,
        'status' => 1,
        'hide' => 0,
        'note' => '',
        'sort' => 40,
        'create_user' => 0,
        'created_at' => time(),
        'update_user' => 0,
        'updated_at' => time(),
        'deleted_at' => 0,
    ]);

    $superRoleId = DB::table('roles')->insertGetId([
        'name' => '超级管理员',
        'code' => 'super',
        'deleted_at' => 0,
    ]);
    $adminRoleId = DB::table('roles')->insertGetId([
        'name' => '管理员',
        'code' => 'admin',
        'deleted_at' => 0,
    ]);

    require_once database_path('migrations/2026_12_31_000000_add_develop_format_convert_menu.php');
    $migration = new AddDevelopFormatConvertMenu();

    // 连续执行两次 up 验证幂等性
    $migration->up();
    $migration->up();

    $menus = DB::table('menus')->where('path', '/develop/format-convert')->get();
    expect($menus)->toHaveCount(1);

    $menu = $menus->first();
    expect((int) $menu->pid)->toBe($developId)
        ->and($menu->title)->toBe('格式转换')
        ->and($menu->component)->toBe('/develop/format-convert')
        ->and($menu->icon)->toBe('el-icon-sort')
        ->and($menu->permission)->toBe('dev:formatConvert:view')
        ->and((int) $menu->sort)->toBe(80)
        ->and((int) $menu->type)->toBe(0)
        ->and((int) $menu->status)->toBe(1)
        ->and((int) $menu->hide)->toBe(0);

    $roleIds = DB::table('role_menu')
        ->where('menu_id', $menu->id)
        ->orderBy('role_id')
        ->pluck('role_id')
        ->map(static fn ($id): int => (int) $id)
        ->all();

    expect($roleIds)->toEqual([$superRoleId, $adminRoleId]);

    // 连续执行两次 down 验证完整清理与幂等性
    $migration->down();
    $migration->down();

    expect(DB::table('menus')->where('path', '/develop/format-convert')->exists())->toBeFalse()
        ->and(DB::table('role_menu')->where('menu_id', $menu->id)->exists())->toBeFalse()
        ->and(DB::table('menus')->where('id', $developId)->exists())->toBeTrue();
});

/**
 * 绑定测试用 DNS 解析桩到格式转换服务。
 *
 * @param Closure $resolver
 * @return void
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function formatConvertBindDnsResolver(Closure $resolver): void
{
    app()->bind(FormatConvertService::class, static function ($app) use ($resolver): FormatConvertService {
        return new FormatConvertService($app->make(Factory::class), $resolver);
    });
}

/**
 * 创建格式转换测试管理员令牌。
 *
 * @return string
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/31
 */
function formatConvertLoginAsAdmin(): string
{
    $admin = User::query()->create([
        'username' => 'format_convert_admin',
        'email' => 'format-convert-admin@example.com',
        'phone' => '13800000018',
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

    return auth('api')->login($admin);
}
