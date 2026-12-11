<?php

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

it('未登录可访问公开目录树并过滤私密、停用、软删与分类链失效文档', function () {
    $rootBackend = publicWorkDocCreateCategory([
        'name' => '后端架构',
        'icon' => 'folder',
        'description' => 'Laravel 约定',
        'sort' => 2,
        'status' => 1,
    ]);
    $childApi = publicWorkDocCreateCategory([
        'parent_id' => $rootBackend,
        'name' => '接口规范',
        'sort' => 1,
        'status' => 1,
    ]);
    $rootFrontend = publicWorkDocCreateCategory([
        'name' => '前端工程',
        'sort' => 1,
        'status' => 1,
    ]);
    $disabledParent = publicWorkDocCreateCategory([
        'name' => '已停用父分类',
        'sort' => 3,
        'status' => 0,
    ]);
    $childOfDisabled = publicWorkDocCreateCategory([
        'parent_id' => $disabledParent,
        'name' => '停用父分类下子分类',
        'sort' => 1,
        'status' => 1,
    ]);
    $deletedParent = publicWorkDocCreateCategory([
        'name' => '已软删父分类',
        'sort' => 4,
        'status' => 1,
        'deleted_at' => 1765410000,
    ]);
    $childOfDeleted = publicWorkDocCreateCategory([
        'parent_id' => $deletedParent,
        'name' => '软删父分类下子分类',
        'sort' => 1,
        'status' => 1,
    ]);

    // 构造循环分类，验证防环保护不会死循环且不暴露文档
    publicWorkDocCreateCategory([
        'id' => 100,
        'parent_id' => 101,
        'name' => '循环分类A',
        'status' => 1,
    ]);
    publicWorkDocCreateCategory([
        'id' => 101,
        'parent_id' => 100,
        'name' => '循环分类B',
        'status' => 1,
    ]);

    $visibleApiDoc = publicWorkDocCreateDoc([
        'category_id' => $childApi,
        'title' => '公开接口规范',
        'is_public' => 1,
        'status' => 1,
    ]);
    $visibleFrontendDoc = publicWorkDocCreateDoc([
        'category_id' => $rootFrontend,
        'title' => 'Vue3 组件规范',
        'is_public' => 1,
        'status' => 1,
    ]);

    // 应被过滤的各类不可见文档
    publicWorkDocCreateDoc([
        'category_id' => $childApi,
        'title' => '私密文档',
        'is_public' => 0,
        'status' => 1,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => $childApi,
        'title' => '停用公开文档',
        'is_public' => 1,
        'status' => 0,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => $childApi,
        'title' => '软删公开文档',
        'is_public' => 1,
        'status' => 1,
        'deleted_at' => 1765410000,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => $childOfDisabled,
        'title' => '停用祖先下文档',
        'is_public' => 1,
        'status' => 1,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => $childOfDeleted,
        'title' => '软删祖先下文档',
        'is_public' => 1,
        'status' => 1,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => 100,
        'title' => '循环分类下文档',
        'is_public' => 1,
        'status' => 1,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => 99999,
        'title' => '不存在分类下文档',
        'is_public' => 1,
        'status' => 1,
    ]);

    $response = $this->getJson('/api/public/docs/tree');

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.total', 2)
        ->assertJsonCount(2, 'data.categories')
        ->assertJsonPath('data.categories.0.id', $rootFrontend)
        ->assertJsonPath('data.categories.0.docs.0.id', $visibleFrontendDoc)
        ->assertJsonPath('data.categories.1.id', $rootBackend)
        ->assertJsonPath('data.categories.1.children.0.id', $childApi)
        ->assertJsonPath('data.categories.1.children.0.docs.0.id', $visibleApiDoc)
        ->assertJsonCount(0, 'data.uncategorizedDocs');
});

it('自动裁剪空分类与纯私密分类分支并将未分类公开文档归入 uncategorizedDocs', function () {
    $emptyRoot = publicWorkDocCreateCategory(['name' => '空分类', 'sort' => 1]);
    publicWorkDocCreateCategory(['parent_id' => $emptyRoot, 'name' => '空子分类', 'sort' => 1]);

    $privateOnlyCategory = publicWorkDocCreateCategory(['name' => '纯私密分类', 'sort' => 2]);
    publicWorkDocCreateDoc([
        'category_id' => $privateOnlyCategory,
        'title' => '内部草案',
        'is_public' => 0,
        'status' => 1,
    ]);

    $parentWithNestedDoc = publicWorkDocCreateCategory(['name' => '父级容器', 'sort' => 3]);
    $childWithPublicDoc = publicWorkDocCreateCategory([
        'parent_id' => $parentWithNestedDoc,
        'name' => '有公开文档的子分类',
        'sort' => 1,
    ]);
    $emptySibling = publicWorkDocCreateCategory([
        'parent_id' => $parentWithNestedDoc,
        'name' => '空兄弟分类',
        'sort' => 2,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => $emptySibling,
        'title' => '已停用兄弟文档',
        'is_public' => 1,
        'status' => 0,
    ]);

    $nestedDocId = publicWorkDocCreateDoc([
        'category_id' => $childWithPublicDoc,
        'title' => '深层公开文档',
        'is_public' => 1,
        'status' => 1,
    ]);
    $uncategorizedPublicId = publicWorkDocCreateDoc([
        'category_id' => 0,
        'title' => '未分类公开文档',
        'is_public' => 1,
        'status' => 1,
    ]);
    publicWorkDocCreateDoc([
        'category_id' => 0,
        'title' => '未分类私密文档',
        'is_public' => 0,
        'status' => 1,
    ]);

    $response = $this->getJson('/api/public/docs/tree');

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.total', 2)
        ->assertJsonCount(1, 'data.categories')
        ->assertJsonPath('data.categories.0.id', $parentWithNestedDoc)
        ->assertJsonCount(0, 'data.categories.0.docs')
        ->assertJsonCount(1, 'data.categories.0.children')
        ->assertJsonPath('data.categories.0.children.0.id', $childWithPublicDoc)
        ->assertJsonPath('data.categories.0.children.0.docs.0.id', $nestedDocId)
        ->assertJsonCount(1, 'data.uncategorizedDocs')
        ->assertJsonPath('data.uncategorizedDocs.0.id', $uncategorizedPublicId);
});

it('目录树文档摘要不包含 content 且按置顶、优先级、更新时间与 ID 排序', function () {
    $catFirst = publicWorkDocCreateCategory(['name' => '同权重早建分类', 'sort' => 5]);
    $catSecond = publicWorkDocCreateCategory(['name' => '同权重晚建分类', 'sort' => 5]);

    // 验证同 sort 下按 id DESC 排序
    publicWorkDocCreateDoc([
        'category_id' => $catFirst,
        'title' => '分类一文档',
        'is_public' => 1,
        'status' => 1,
    ]);

    $docPriority10OlderId = publicWorkDocCreateDoc([
        'category_id' => $catSecond,
        'title' => '高优同时间较早ID',
        'content' => '不应出现在目录树摘要中的正文',
        'is_pin' => 0,
        'priority' => 10,
        'updated_at' => 1765416600,
        'is_public' => 1,
        'status' => 1,
    ]);
    $docPinned = publicWorkDocCreateDoc([
        'category_id' => $catSecond,
        'title' => '置顶文档',
        'content' => '置顶正文',
        'is_pin' => 1,
        'priority' => 1,
        'updated_at' => 1765416000,
        'is_public' => 1,
        'status' => 1,
    ]);
    $docPriority10NewerTime = publicWorkDocCreateDoc([
        'category_id' => $catSecond,
        'title' => '高优更新较晚',
        'content' => '更新较晚正文',
        'is_pin' => 0,
        'priority' => 10,
        'updated_at' => 1765416800,
        'is_public' => 1,
        'status' => 1,
    ]);
    $docPriority10NewerId = publicWorkDocCreateDoc([
        'category_id' => $catSecond,
        'title' => '高优同时间较大ID',
        'content' => '较大ID正文',
        'is_pin' => 0,
        'priority' => 10,
        'updated_at' => 1765416600,
        'is_public' => 1,
        'status' => 1,
    ]);
    $docLowerPriority = publicWorkDocCreateDoc([
        'category_id' => $catSecond,
        'title' => '低优先级最新时间',
        'content' => '低优正文',
        'is_pin' => 0,
        'priority' => 5,
        'updated_at' => 1765417000,
        'is_public' => 1,
        'status' => 1,
    ]);

    $response = $this->getJson('/api/public/docs/tree');
    $response->assertOk()->assertJsonPath('code', 0);

    $categories = $response->json('data.categories');
    expect(array_column($categories, 'id'))->toBe([$catSecond, $catFirst]);

    $docs = $categories[0]['docs'];
    expect(array_column($docs, 'id'))->toBe([
        $docPinned,
        $docPriority10NewerTime,
        $docPriority10NewerId,
        $docPriority10OlderId,
        $docLowerPriority,
    ]);

    foreach ($docs as $summary) {
        expect($summary)
            ->not->toHaveKey('content')
            ->not->toHaveKey('createUser')
            ->not->toHaveKey('updateUser')
            ->toHaveKeys([
                'id',
                'categoryId',
                'title',
                'templateType',
                'tags',
                'priority',
                'source',
                'isPin',
                'updateTime',
            ]);
    }
});

it('支持关键词搜索含通配符转义与标签精确过滤，且全量标签统计不受筛选影响', function () {
    $categoryId = publicWorkDocCreateCategory(['name' => '研发手册', 'sort' => 1]);

    $docSpec = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '接口规范',
        'content' => '使用 Laravel 编写控制器与服务层',
        'tags' => ['Laravel', '规范'],
        'is_public' => 1,
        'status' => 1,
    ]);
    $docSpecial = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '覆盖率 100% 指南',
        'content' => '注意 foo_bar 变量与 C:\\work\\docs 路径',
        'tags' => ['Laravel', 'Vue3'],
        'is_public' => 1,
        'status' => 1,
    ]);
    $docWildcardTrap = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '覆盖率 1000 指南',
        'content' => '包含 fooXbar 的普通文档',
        'tags' => ['Vue3'],
        'is_public' => 1,
        'status' => 1,
    ]);
    // 私密文档不应被搜到，其标签也不应计入全量 tags
    publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '覆盖率 100% 私密版',
        'content' => 'foo_bar C:\\work\\docs',
        'tags' => ['SecretTag'],
        'is_public' => 0,
        'status' => 1,
    ]);

    $expectedAllTags = [
        ['name' => 'Laravel', 'count' => 2],
        ['name' => 'Vue3', 'count' => 2],
        ['name' => '规范', 'count' => 1],
    ];

    // 中文短词命中标题
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => '规范']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpec)
        ->assertJsonPath('data.tags', $expectedAllTags);

    // 正文关键词命中
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => '控制器']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpec)
        ->assertJsonPath('data.tags', $expectedAllTags);

    // % 转义：仅命中 100%，不误命中 1000
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => '100%']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpecial)
        ->assertJsonPath('data.tags', $expectedAllTags);

    // _ 转义：仅命中 foo_bar，不误命中 fooXbar
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => 'foo_bar']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpecial);

    // \ 转义：字面匹配反斜杠路径
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => 'C:\\work\\docs']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpecial);

    // tag 精确筛选，同时保留全量 tags 统计
    $tagResponse = $this->getJson('/api/public/docs/tree?' . http_build_query(['tag' => 'Vue3']));
    $tagResponse
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.tags', $expectedAllTags);

    $matchedIds = array_column($tagResponse->json('data.categories.0.docs'), 'id');
    expect($matchedIds)->toEqualCanonicalizing([$docSpecial, $docWildcardTrap]);

    // keyword + tag 组合筛选
    $this->getJson('/api/public/docs/tree?' . http_build_query(['keyword' => '100%', 'tag' => 'Vue3']))
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.categories.0.docs.0.id', $docSpecial)
        ->assertJsonPath('data.tags', $expectedAllTags);
});

it('公开文档详情返回完整正文与分类面包屑且隐藏内部字段，不可见文档统一返回 404', function () {
    $rootId = publicWorkDocCreateCategory(['name' => '后端架构', 'sort' => 1]);
    $childId = publicWorkDocCreateCategory([
        'parent_id' => $rootId,
        'name' => '接口规范',
        'sort' => 1,
    ]);
    $disabledParentId = publicWorkDocCreateCategory(['name' => '已停用分类', 'status' => 0]);
    $childOfDisabledId = publicWorkDocCreateCategory([
        'parent_id' => $disabledParentId,
        'name' => '子分类',
        'status' => 1,
    ]);

    $publicDocId = publicWorkDocCreateDoc([
        'category_id' => $childId,
        'title' => 'Controller 风格规范',
        'content' => "# 风格规范\n\n正文内容",
        'template_type' => 'design',
        'tags' => ['Laravel', '规范'],
        'priority' => 8,
        'source' => 'blog',
        'is_pin' => 1,
        'is_public' => 1,
        'status' => 1,
        'create_user' => 9,
        'update_user' => 10,
        'created_at' => 1765416000,
        'updated_at' => 1765416600,
    ]);
    $uncategorizedDocId = publicWorkDocCreateDoc([
        'category_id' => 0,
        'title' => '未分类公开文档',
        'content' => '未分类正文',
        'is_public' => 1,
        'status' => 1,
    ]);
    $privateDocId = publicWorkDocCreateDoc([
        'category_id' => $childId,
        'title' => '私密文档',
        'is_public' => 0,
        'status' => 1,
    ]);
    $disabledDocId = publicWorkDocCreateDoc([
        'category_id' => $childId,
        'title' => '停用文档',
        'is_public' => 1,
        'status' => 0,
    ]);
    $deletedDocId = publicWorkDocCreateDoc([
        'category_id' => $childId,
        'title' => '软删文档',
        'is_public' => 1,
        'status' => 1,
        'deleted_at' => 1765416600,
    ]);
    $disabledParentDocId = publicWorkDocCreateDoc([
        'category_id' => $childOfDisabledId,
        'title' => '父分类停用文档',
        'is_public' => 1,
        'status' => 1,
    ]);

    $detailResponse = $this->getJson("/api/public/docs/{$publicDocId}");
    $detailResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.id', $publicDocId)
        ->assertJsonPath('data.categoryId', $childId)
        ->assertJsonPath('data.categoryPath', [
            ['id' => $rootId, 'name' => '后端架构'],
            ['id' => $childId, 'name' => '接口规范'],
        ])
        ->assertJsonPath('data.title', 'Controller 风格规范')
        ->assertJsonPath('data.content', "# 风格规范\n\n正文内容")
        ->assertJsonPath('data.templateType', 'design')
        ->assertJsonPath('data.tags', ['Laravel', '规范'])
        ->assertJsonPath('data.priority', 8)
        ->assertJsonPath('data.source', 'blog')
        ->assertJsonPath('data.isPin', 1);

    $detailData = $detailResponse->json('data');
    expect($detailData)
        ->toHaveKeys([
            'id',
            'categoryId',
            'categoryPath',
            'title',
            'content',
            'templateType',
            'tags',
            'priority',
            'source',
            'isPin',
            'createTime',
            'updateTime',
        ])
        ->not->toHaveKey('createUser')
        ->not->toHaveKey('updateUser')
        ->not->toHaveKey('create_user')
        ->not->toHaveKey('update_user')
        ->not->toHaveKey('deletedAt');

    expect($detailData['createTime'])->not->toBe('');
    expect($detailData['updateTime'])->not->toBe('');

    // 未分类公开文档返回空 categoryPath
    $this->getJson("/api/public/docs/{$uncategorizedDocId}")
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.categoryPath', []);

    // 所有不可见与不存在文档统一返回 HTTP 404 防探测
    foreach ([$privateDocId, $disabledDocId, $deletedDocId, $disabledParentDocId, 999999] as $blockedId) {
        $this->getJson("/api/public/docs/{$blockedId}")
            ->assertNotFound()
            ->assertJsonPath('code', 404)
            ->assertJsonPath('msg', '文档不存在或未公开');
    }
});

it('公开文档导出接口仅允许可见公开文档并拒绝私密、停用或不存在文档', function () {
    $categoryId = publicWorkDocCreateCategory(['name' => '运维手册', 'sort' => 1]);
    $disabledCategoryId = publicWorkDocCreateCategory(['name' => '停用分类', 'status' => 0]);

    $publicDocId = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '部署指南',
        'content' => "# 部署指南\n\n- 同步代码\n- 执行迁移",
        'is_public' => 1,
        'status' => 1,
    ]);
    $privateDocId = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '私密部署',
        'is_public' => 0,
        'status' => 1,
    ]);
    $disabledDocId = publicWorkDocCreateDoc([
        'category_id' => $categoryId,
        'title' => '停用部署',
        'is_public' => 1,
        'status' => 0,
    ]);
    $disabledCategoryDocId = publicWorkDocCreateDoc([
        'category_id' => $disabledCategoryId,
        'title' => '停用分类下文档',
        'is_public' => 1,
        'status' => 1,
    ]);

    $exportResponse = $this->get("/api/public/docs/{$publicDocId}/export");
    $exportResponse->assertOk();
    expect($exportResponse->headers->get('Content-Type'))->toContain('text/html');

    $html = $exportResponse->getContent();
    expect($html)
        ->toContain('<!DOCTYPE html>')
        ->toContain('部署指南')
        ->toContain('<h1')
        ->toContain('同步代码');

    foreach ([$privateDocId, $disabledDocId, $disabledCategoryDocId, 999999] as $blockedId) {
        $this->getJson("/api/public/docs/{$blockedId}/export")
            ->assertNotFound()
            ->assertJsonPath('code', 404)
            ->assertJsonPath('msg', '文档不存在或未公开');
    }
});

/**
 * 创建测试用文档分类。
 *
 * @param array $attributes
 * @return int
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/11
 */
function publicWorkDocCreateCategory(array $attributes = []): int
{
    $data = array_merge([
        'parent_id' => 0,
        'name' => '默认分类',
        'icon' => '',
        'description' => '',
        'sort' => 0,
        'status' => 1,
        'create_user' => 0,
        'created_at' => 1765416000,
        'update_user' => 0,
        'updated_at' => 1765416000,
        'deleted_at' => 0,
    ], $attributes);

    return (int) DB::table('work_doc_categories')->insertGetId($data);
}

/**
 * 创建测试用工作文档。
 *
 * @param array $attributes
 * @return int
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/11
 */
function publicWorkDocCreateDoc(array $attributes = []): int
{
    $data = array_merge([
        'category_id' => 0,
        'title' => '测试公开文档',
        'content' => '# 测试内容',
        'template_type' => 'custom',
        'tags' => [],
        'status' => 1,
        'priority' => 0,
        'source' => 'blog',
        'is_pin' => 0,
        'is_public' => 0,
        'create_user' => 0,
        'created_at' => 1765416000,
        'update_user' => 0,
        'updated_at' => 1765416000,
        'deleted_at' => 0,
    ], $attributes);

    if (is_array($data['tags'])) {
        $data['tags'] = json_encode($data['tags'], JSON_UNESCAPED_UNICODE);
    }

    return (int) DB::table('work_docs')->insertGetId($data);
}
