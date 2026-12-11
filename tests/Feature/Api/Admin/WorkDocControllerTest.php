<?php

use App\Models\Admin\WorkDoc;
use App\Models\User\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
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

    Schema::create('work_doc_categories', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('parent_id')->default(0);
        $table->string('name', 120);
        $table->string('icon', 64)->nullable();
        $table->string('description', 255)->nullable();
        $table->unsignedInteger('sort')->default(0);
        $table->unsignedTinyInteger('status')->default(1);
        $table->unsignedInteger('create_user')->default(0);
        $table->unsignedInteger('created_at')->default(0);
        $table->unsignedInteger('update_user')->default(0);
        $table->unsignedInteger('updated_at')->default(0);
        $table->unsignedInteger('deleted_at')->default(0);
    });

    Schema::create('work_docs', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('category_id')->default(0);
        $table->string('title', 255);
        $table->longText('content');
        $table->string('template_type', 50)->default('custom');
        $table->text('tags')->nullable();
        $table->unsignedTinyInteger('status')->default(1);
        $table->unsignedTinyInteger('priority')->default(0);
        $table->string('source', 255)->nullable();
        $table->unsignedTinyInteger('is_pin')->default(0);
        $table->unsignedTinyInteger('is_public')->default(0);
        $table->unsignedInteger('create_user')->default(0);
        $table->unsignedInteger('created_at')->default(0);
        $table->integer('update_user')->default(0);
        $table->unsignedInteger('updated_at')->default(0);
        $table->unsignedInteger('deleted_at')->default(0);
    });
});

it('导出 work-doc 返回带样式 HTML', function () {
    $admin = workDocLoginAsSuperAdmin();
    $doc = WorkDoc::query()->create([
        'title' => '部署手册',
        'content' => "# 部署手册\n\n## 步骤\n\n- 第一步\n- 第二步",
        'create_user' => $admin->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . auth('api')->login($admin))
        ->get("/api/work-doc/{$doc->id}/export");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/html');

    $html = $response->getContent();
    expect($html)->toContain('<!DOCTYPE html>');
    expect($html)->toContain('部署手册');
    expect($html)->toContain('<h1');
    expect($html)->toContain('第一步');
});

it('新增文档未传 is_public 时默认为 0，显式传 1 时持久化为 1', function () {
    $admin = workDocLoginAsSuperAdmin();
    $token = auth('api')->login($admin);

    $defaultResponse = $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/work-doc/add', [
            'categoryId' => 0,
            'title' => '默认私密文档',
            'content' => '# 默认私密',
        ]);

    $defaultResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.isPublic', 0);

    $defaultDocId = $defaultResponse->json('data.id');
    $this->assertDatabaseHas('work_docs', [
        'id' => $defaultDocId,
        'is_public' => 0,
    ]);

    $publicResponse = $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/work-doc/add', [
            'categoryId' => 0,
            'title' => '显式公开文档',
            'content' => '# 显式公开',
            'isPublic' => 1,
        ]);

    $publicResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.isPublic', 1);

    $publicDocId = $publicResponse->json('data.id');
    $this->assertDatabaseHas('work_docs', [
        'id' => $publicDocId,
        'is_public' => 1,
    ]);
});

it('列表接口支持按 is_public 精确筛选', function () {
    $admin = workDocLoginAsSuperAdmin();
    $token = auth('api')->login($admin);

    WorkDoc::query()->create([
        'category_id' => 0,
        'title' => '公开文档',
        'content' => '# 公开',
        'is_public' => 1,
        'create_user' => $admin->id,
    ]);
    WorkDoc::query()->create([
        'category_id' => 0,
        'title' => '私密文档',
        'content' => '# 私密',
        'is_public' => 0,
        'create_user' => $admin->id,
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/work-doc/index?is_public=1')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', '公开文档')
        ->assertJsonPath('data.0.isPublic', 1);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/work-doc/index?is_public=0')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', '私密文档')
        ->assertJsonPath('data.0.isPublic', 0);
});

it('切换公开状态接口可在 0 与 1 之间切换并拒绝非法值', function () {
    $admin = workDocLoginAsSuperAdmin();
    $token = auth('api')->login($admin);
    $doc = WorkDoc::query()->create([
        'category_id' => 0,
        'title' => '状态切换文档',
        'content' => '# 内容',
        'is_public' => 0,
        'create_user' => $admin->id,
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/work-doc/public/{$doc->id}", [
            'isPublic' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.isPublic', 1);

    $this->assertDatabaseHas('work_docs', [
        'id' => $doc->id,
        'is_public' => 1,
    ]);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/work-doc/public/{$doc->id}", [
            'is_public' => 0,
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.isPublic', 0);

    $this->assertDatabaseHas('work_docs', [
        'id' => $doc->id,
        'is_public' => 0,
    ]);

    // After 中间件把校验异常包成 HTTP 200 + body code=422
    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/work-doc/public/{$doc->id}", [
            'is_public' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('code', 422);

    $this
        ->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/work-doc/public/{$doc->id}", [])
        ->assertOk()
        ->assertJsonPath('code', 422);

    $this->assertDatabaseHas('work_docs', [
        'id' => $doc->id,
        'is_public' => 0,
    ]);
});

/**
 * 创建超级管理员。
 *
 * @return User
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/6/29
 */
function workDocLoginAsSuperAdmin(): User
{
    $admin = User::query()->create([
        'username' => 'workdoc_admin',
        'email' => 'workdoc-admin@example.com',
        'phone' => '13800000001',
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
