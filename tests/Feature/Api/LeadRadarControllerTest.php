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

it('匿名访问公开雷达源列表在空库与同步后均返回 200 及公开统计且不暴露内部批次数', function () {
    $emptyResponse = $this->getJson('/api/public/radar/sources');

    $emptyResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.default_source', 'mic-radar')
        ->assertJsonCount(1, 'data.sources')
        ->assertJsonPath('data.sources.0.key', 'mic-radar')
        ->assertJsonPath('data.sources.0.total_companies', 0)
        ->assertJsonPath('data.sources.0.total_phones', 0)
        ->assertJsonPath('data.sources.0.total_emails', 0)
        ->assertJsonPath('data.sources.0.latest_formal_date', null)
        ->assertJsonPath('data.sources.0.latest_synced_at', null)
        ->assertJsonMissingPath('data.sources.0.total_batches');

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
        ->assertJsonPath('data.sources.0.total_phones', 4)
        ->assertJsonPath('data.sources.0.total_emails', 2)
        ->assertJsonPath('data.sources.0.latest_formal_date', '2026-12-30')
        ->assertJsonPath('data.sources.0.latest_synced_at', '2026-12-30 14:00:00')
        ->assertJsonMissingPath('data.sources.0.total_batches');
});

it('匿名访问未知雷达源返回真实 HTTP 404', function () {
    $this->getJson('/api/public/radar/unknown-radar')
        ->assertStatus(404)
        ->assertJsonPath('code', 404)
        ->assertJsonPath('msg', '雷达源不存在');
});

it('匿名公开接口严格剥离内部运营字段并正确区分按日新增、空态日期与全部企业', function () {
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

    // 默认按日新增：自动定位最近有新增的日期（2026-12-30），只包含 2 家 sales 企业，不含旧库企业
    $dayResponse = $this->getJson('/api/public/radar/mic-radar?batch=p257-live-1');

    $dayResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.source', 'mic-radar')
        ->assertJsonPath('data.meta.mode', 'day')
        ->assertJsonPath('data.meta.active_date', '2026-12-30')
        ->assertJsonPath('data.meta.latest_formal_date', '2026-12-30')
        ->assertJsonPath('data.meta.available_dates', ['2026-12-30'])
        ->assertJsonPath('data.meta.total_all_companies', 3)
        ->assertJsonPath('data.kpis.total_companies', 2)
        ->assertJsonPath('data.kpis.tier_a_count', 1)
        ->assertJsonPath('data.kpis.tier_b_count', 1)
        ->assertJsonPath('data.kpis.legacy_count', 0)
        ->assertJsonPath('data.kpis.total_phones', 3)
        ->assertJsonPath('data.kpis.total_emails', 1)
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonPath('data.companies.0.lead_key', 'cn-alpha')
        ->assertJsonPath('data.companies.0.first_formal_date', '2026-12-30')
        ->assertJsonPath('data.companies.1.lead_key', 'cnjtem')
        ->assertJsonPath('data.commodities.0.commodity', '铜')
        ->assertJsonPath('data.commodities.0.label', '铜')
        ->assertJsonPath('data.commodities.0.count', 2)
        // 严格脱敏断言：不含批次列表、预算调度、待核候选、运行编号与后台操作人信息
        ->assertJsonMissingPath('data.batches')
        ->assertJsonMissingPath('data.pending')
        ->assertJsonMissingPath('data.meta.batch')
        ->assertJsonMissingPath('data.meta.active_batch')
        ->assertJsonMissingPath('data.meta.total_batches')
        ->assertJsonMissingPath('data.kpis.pending_count')
        ->assertJsonMissingPath('data.companies.0.primary_batch_key')
        ->assertJsonMissingPath('data.companies.0.batch_keys')
        ->assertJsonMissingPath('data.companies.0.review_method')
        ->assertJsonMissingPath('data.companies.0.status_updated_by')
        ->assertJsonMissingPath('data.companies.0.status_updated_at');

    // 指定无新增日期：返回空态企业列表，但保留最新新增日与全部企业总数
    $emptyDayResponse = $this->getJson('/api/public/radar/mic-radar?mode=day&date=2026-12-25');

    $emptyDayResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.mode', 'day')
        ->assertJsonPath('data.meta.active_date', '2026-12-25')
        ->assertJsonPath('data.meta.latest_formal_date', '2026-12-30')
        ->assertJsonPath('data.meta.total_all_companies', 3)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies')
        ->assertJsonCount(0, 'data.commodities');

    // 全部企业模式：跨日期去重且不继承 date 参数限制（即使传入无数据日期也返回全部 3 家）
    $allResponse = $this->getJson('/api/public/radar/mic-radar?mode=all&date=2026-12-25');

    $allResponse
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.mode', 'all')
        ->assertJsonPath('data.meta.active_date', null)
        ->assertJsonPath('data.meta.total_all_companies', 3)
        ->assertJsonPath('data.kpis.total_companies', 3)
        ->assertJsonPath('data.kpis.legacy_count', 1)
        ->assertJsonPath('data.kpis.total_phones', 4)
        ->assertJsonPath('data.kpis.total_emails', 2)
        ->assertJsonCount(3, 'data.companies')
        ->assertJsonPath('data.companies.2.lead_key', 'legacy-haomei')
        ->assertJsonPath('data.companies.2.first_formal_date', null)
        ->assertJsonMissingPath('data.batches')
        ->assertJsonMissingPath('data.pending');
});

it('按北京时间首次正式入库日期统计：同日多轮合并去重、跨日重复与状态更新不重计、历史导入不入按日新增且品种归并准确', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    // 1. 2026-12-30 导入历史/盲测/旧库批次：全部不进入按日新增
    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'auto20',
                    'title' => 'auto20 · 盲测归档',
                    'origin_source' => '盲测归档',
                    'mode' => 'history',
                    'batch_created_at' => '2026-12-30 01:08:53',
                ],
                [
                    'batch_key' => 'recheck-44-20261230',
                    'title' => 'recheck-44-20261230 · 历史快照复核',
                    'origin_source' => '历史快照复核',
                    'mode' => 'offline',
                    'batch_created_at' => '2026-12-30 03:17:17',
                ],
                [
                    'batch_key' => 'legacy-1',
                    'title' => 'legacy-1 · 旧库',
                    'origin_source' => '旧库',
                    'mode' => 'legacy',
                    'batch_created_at' => '2026-12-24 10:42:19',
                ],
            ],
            'companies' => [
                array_merge(leadRadarBuildCompanyPayload('hist-1', 'auto20', ['auto20']), ['sort_priority' => 300]),
                array_merge(leadRadarBuildCompanyPayload('hist-2', 'recheck-44-20261230', ['recheck-44-20261230']), ['sort_priority' => 250]),
                array_merge(leadRadarBuildCompanyPayload('hist-3', 'legacy-1', ['legacy-1']), ['match_tier' => 'legacy', 'sort_priority' => 100]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 历史导入完成后：按日新增为空，全部企业为 3 家
    $this->getJson('/api/public/radar/mic-radar?mode=day')
        ->assertOk()
        ->assertJsonPath('data.meta.active_date', null)
        ->assertJsonPath('data.meta.latest_formal_date', null)
        ->assertJsonPath('data.meta.total_all_companies', 3)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies');

    $this->getJson('/api/public/radar/mic-radar?mode=all')
        ->assertOk()
        ->assertJsonPath('data.kpis.total_companies', 3)
        ->assertJsonCount(3, 'data.companies');

    // 2. 推进至北京时间 2026-12-31 00:05:00（对应 UTC 12-30 16:05:00，验证北京零点跨日口径）
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 0, 5, 0, 'Asia/Shanghai'));
    $token2 = auth('api')->login($admin);

    // 同日第一轮正式运行：含 v37:玻璃、玻璃、铝、v37:铝型材
    $this->withHeader('Authorization', "Bearer {$token2}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'v37-sales-20261231-1020',
                    'title' => 'v37-sales-20261231-1020 · 正式获客',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'batch_created_at' => '2026-12-30 16:04:00',
                ],
            ],
            'companies' => [
                array_merge(leadRadarBuildCompanyPayload('day1-glass-1', 'v37-sales-20261231-1020', ['v37-sales-20261231-1020']), [
                    'commodity' => '玻璃',
                    'sector' => '建材',
                    'match_tier' => 'A',
                    'sort_priority' => 450,
                ]),
                array_merge(leadRadarBuildCompanyPayload('day1-glass-2', 'v37-sales-20261231-1020', ['v37-sales-20261231-1020']), [
                    'commodity' => 'v37:玻璃',
                    'sector' => '建材',
                    'match_tier' => 'B',
                    'sort_priority' => 440,
                ]),
                array_merge(leadRadarBuildCompanyPayload('day1-alu-1', 'v37-sales-20261231-1020', ['v37-sales-20261231-1020']), [
                    'commodity' => '铝',
                    'sector' => '有色',
                    'match_tier' => 'A',
                    'sort_priority' => 430,
                ]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 同日第二轮补搜：1 家新铝型材 + 1 家与第一轮重合企业（同日去重合并，保留双批次追溯）
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 10, 36, 47, 'Asia/Shanghai'));
    $token3 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token3}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'v37-plus-20261231-01',
                    'title' => 'v37-plus-20261231-01 · 正式获客',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'batch_created_at' => '2026-12-31 02:36:43',
                ],
            ],
            'companies' => [
                array_merge(leadRadarBuildCompanyPayload('day1-glass-1', 'v37-plus-20261231-01', ['v37-plus-20261231-01']), [
                    'commodity' => '玻璃',
                    'sector' => '建材',
                    'match_tier' => 'A',
                    'sort_priority' => 450,
                ]),
                array_merge(leadRadarBuildCompanyPayload('day1-alu-2', 'v37-plus-20261231-01', ['v37-plus-20261231-01']), [
                    'commodity' => 'v37:铝型材',
                    'sector' => '全类目扩展',
                    'wx_pitch' => '您好，生意社行情服务，想对接贵司v37:铝销售合作，烦请通过',
                    'match_tier' => 'B',
                    'sort_priority' => 420,
                ]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 校验 2026-12-31 当日合并展示 4 家，品种清洗并归并：玻璃 2、铝（含铝型材） 2
    $dec31Response = $this->getJson('/api/public/radar/mic-radar?mode=day');

    $dec31Response
        ->assertOk()
        ->assertJsonPath('data.meta.active_date', '2026-12-31')
        ->assertJsonPath('data.meta.latest_formal_date', '2026-12-31')
        ->assertJsonPath('data.meta.total_all_companies', 7)
        ->assertJsonPath('data.kpis.total_companies', 4)
        ->assertJsonCount(4, 'data.companies')
        ->assertJsonPath('data.companies.1.commodity', '玻璃')
        ->assertJsonPath('data.companies.1.commodity_group', '玻璃')
        ->assertJsonPath('data.companies.3.commodity', '铝型材')
        ->assertJsonPath('data.companies.3.commodity_group', '铝')
        ->assertJsonPath('data.companies.3.wx_pitch', '您好，生意社行情服务，想对接贵司铝销售合作，烦请通过');

    $commoditiesByKey = collect($dec31Response->json('data.commodities'))->keyBy('commodity');
    expect($commoditiesByKey['玻璃']['label'])->toBe('玻璃')
        ->and($commoditiesByKey['玻璃']['count'])->toBe(2)
        ->and($commoditiesByKey['铝']['label'])->toBe('铝（含铝型材）')
        ->and($commoditiesByKey['铝']['sector'])->toBe('有色')
        ->and($commoditiesByKey['铝']['count'])->toBe(2);

    // 校验数据库原始 commodity 与多批次追溯关系均未被物理覆盖或合并
    $rawAluProfile = LeadRadarCompany::query()->where('lead_key', 'day1-alu-2')->firstOrFail();
    $dupCompany = LeadRadarCompany::query()->where('lead_key', 'day1-glass-1')->firstOrFail();
    expect($rawAluProfile->commodity)->toBe('v37:铝型材')
        ->and($dupCompany->batch_keys_json)->toBe(['v37-sales-20261231-1020', 'v37-plus-20261231-01']);

    // 3. 推进至 2027-01-01：修改外呼状态 + 跨日重同步旧企业 + 同步 1 家全新企业
    Carbon::setTestNow(Carbon::create(2027, 1, 1, 9, 30, 0, 'Asia/Shanghai'));
    $token4 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token4}")
        ->putJson("/api/radar/companies/{$dupCompany->id}", ['call_status' => 'connected'])
        ->assertOk()
        ->assertJsonPath('code', 0);

    $token5 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token5}")
        ->postJson('/api/radar/sync', [
            'source' => 'mic-radar',
            'batches' => [
                [
                    'batch_key' => 'v37-sales-20270101-0930',
                    'title' => 'v37-sales-20270101-0930 · 正式获客',
                    'origin_source' => '正式获客',
                    'mode' => 'sales',
                    'batch_created_at' => '2027-01-01 09:30:00',
                ],
            ],
            'companies' => [
                array_merge(leadRadarBuildCompanyPayload('day1-glass-1', 'v37-sales-20270101-0930', ['v37-sales-20270101-0930']), [
                    'commodity' => '玻璃',
                    'sort_priority' => 450,
                ]),
                array_merge(leadRadarBuildCompanyPayload('day2-copper-1', 'v37-sales-20270101-0930', ['v37-sales-20270101-0930']), [
                    'commodity' => '铜',
                    'sort_priority' => 410,
                ]),
            ],
        ])
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 2027-01-01 仅新增 1 家（跨日重复企业不再记为 01-01 新增），2026-12-31 仍为 4 家
    $this->getJson('/api/public/radar/mic-radar?mode=day')
        ->assertOk()
        ->assertJsonPath('data.meta.active_date', '2027-01-01')
        ->assertJsonPath('data.meta.available_dates', ['2027-01-01', '2026-12-31'])
        ->assertJsonPath('data.meta.total_all_companies', 8)
        ->assertJsonPath('data.kpis.total_companies', 1)
        ->assertJsonPath('data.companies.0.lead_key', 'day2-copper-1');

    $this->getJson('/api/public/radar/mic-radar?mode=day&date=2026-12-31')
        ->assertOk()
        ->assertJsonPath('data.kpis.total_companies', 4)
        ->assertJsonCount(4, 'data.companies');

    $dupCompany->refresh();
    expect($dupCompany->first_formal_date?->format('Y-m-d'))->toBe('2026-12-31')
        ->and($dupCompany->call_status)->toBe('connected')
        ->and($dupCompany->batch_keys_json)->toBe([
            'v37-sales-20261231-1020',
            'v37-plus-20261231-01',
            'v37-sales-20270101-0930',
        ]);
});

it('未登录调用岛主详情、同步与状态更新接口均返回 401 且不修改数据', function () {
    app(LeadRadarService::class)->sync(leadRadarSampleSyncPayload());

    $company = LeadRadarCompany::query()->where('lead_key', 'cnjtem')->firstOrFail();

    // 未携带 Token 调用 GET /api/radar/mic-radar
    $this->getJson('/api/radar/mic-radar')
        ->assertOk()
        ->assertJsonPath('code', 401);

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

it('登录后岛主接口完整保留批次摘要、预算调度、待核实候选池并支持权威外呼状态更新与幂等保留', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', leadRadarSampleSyncPayload())
        ->assertOk()
        ->assertJsonPath('code', 0);

    $company = LeadRadarCompany::query()->where('lead_key', 'cnjtem')->firstOrFail();

    // 岛主访问单批视图：可见 budget_used / budget_limit / reasons / summary / pending / batch_keys
    $tokenOwner = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$tokenOwner}")
        ->getJson('/api/radar/mic-radar?batch=p257-live-1')
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.meta.batch', 'p257-live-1')
        ->assertJsonPath('data.meta.active_batch.batch_key', 'p257-live-1')
        ->assertJsonPath('data.meta.active_batch.budget_used', 42)
        ->assertJsonPath('data.meta.active_batch.budget_limit', 100)
        ->assertJsonPath('data.meta.active_batch.reasons.0', '有色铜重点补量')
        ->assertJsonPath('data.meta.active_batch.summary.A', 1)
        ->assertJsonPath('data.kpis.pending_count', 1)
        ->assertJsonCount(1, 'data.batches')
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonCount(1, 'data.pending')
        ->assertJsonPath('data.companies.0.primary_batch_key', 'p257-live-1')
        ->assertJsonPath('data.companies.0.batch_keys', ['p257-live-1'])
        ->assertJsonPath('data.pending.0.sub_id', 'pending-shop-1');

    // 岛主访问未知源返回 404 业务码
    $token404 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token404}")
        ->getJson('/api/radar/unknown-radar')
        ->assertOk()
        ->assertJsonPath('code', 404);

    // 推进到 14:15:00 更新权威外呼状态（验证小驼峰 callStatus 也兼容）
    Carbon::setTestNow(Carbon::create(2026, 12, 30, 14, 15, 0, 'Asia/Shanghai'));
    $token2 = auth('api')->login($admin);

    $this->withHeader('Authorization', "Bearer {$token2}")
        ->putJson("/api/radar/companies/{$company->id}", [
            'callStatus' => 'connected',
        ])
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

    $this->withHeader('Authorization', "Bearer {$token3}")
        ->postJson('/api/radar/sync', [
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
        ])
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.companies_created', 0)
        ->assertJsonPath('data.companies_updated', 1);

    $company->refresh();
    expect($company->primary_batch_key)->toBe('p257-live-1')
        ->and($company->first_formal_date?->format('Y-m-d'))->toBe('2026-12-30')
        ->and($company->batch_keys_json)->toBe(['p257-live-1', 'p260-live-2'])
        ->and($company->matched_product)->toBe('更新后的铜杆与铜排依据')
        ->and($company->call_status)->toBe('connected')
        ->and($company->status_updated_by)->toBe($admin->id);

    // 公开只读接口同步可见权威状态但不暴露操作人 ID
    $this->getJson('/api/public/radar/mic-radar?mode=day')
        ->assertOk()
        ->assertJsonPath('data.companies.1.lead_key', 'cnjtem')
        ->assertJsonPath('data.companies.1.call_status', 'connected')
        ->assertJsonMissingPath('data.companies.1.status_updated_by');
});

it('同步接口 withdraw_batches 撤回唯一正式批次后不再计入按日新增，同时保留仍归属历史批次企业的全量可见性', function () {
    $admin = leadRadarCreateAdmin();
    $token1 = auth('api')->login($admin);

    $payload = leadRadarSampleSyncPayload();
    // 让 cnjtem 同时出现在 p257-live-1（sales）和 legacy-1（legacy）两个批次中
    $payload['companies'][1]['batch_keys'] = ['p257-live-1', 'legacy-1'];

    $this->withHeader('Authorization', "Bearer {$token1}")
        ->postJson('/api/radar/sync', $payload)
        ->assertOk()
        ->assertJsonPath('code', 0);

    // 撤回 p257-live-1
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

    // 按日新增清空（已无有效 sales 批次），全部企业保留 2 家（cnjtem + legacy-haomei）
    $this->getJson('/api/public/radar/mic-radar?mode=day')
        ->assertOk()
        ->assertJsonPath('data.meta.active_date', null)
        ->assertJsonPath('data.meta.total_all_companies', 2)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies');

    $this->getJson('/api/public/radar/mic-radar?mode=all')
        ->assertOk()
        ->assertJsonPath('data.kpis.total_companies', 2)
        ->assertJsonCount(2, 'data.companies')
        ->assertJsonPath('data.companies.0.lead_key', 'cnjtem')
        ->assertJsonPath('data.companies.0.first_formal_date', null)
        ->assertJsonPath('data.companies.1.lead_key', 'legacy-haomei');

    // 岛主显式请求已撤回批次也不暴露明细
    $token3 = auth('api')->login($admin);
    $this->withHeader('Authorization', "Bearer {$token3}")
        ->getJson('/api/radar/mic-radar?batch=p257-live-1')
        ->assertOk()
        ->assertJsonPath('data.meta.active_batch', null)
        ->assertJsonPath('data.kpis.total_companies', 0)
        ->assertJsonCount(0, 'data.companies')
        ->assertJsonCount(0, 'data.pending');
});

it('新增字段迁移仅为存量有效 sales 企业回填首次正式入库日期并保持历史导入为 NULL', function () {
    // 模拟迁移前表结构并写入 1 家历史导入 + 1 家存量正式获客企业
    $migration = require base_path('database/migrations/2026_12_31_120000_add_first_formal_date_to_lead_radar_companies_table.php');
    $migration->down();

    DB::table('lead_radar_batches')->insert([
        [
            'source' => 'mic-radar',
            'batch_key' => 'legacy-old',
            'title' => 'legacy-old · 旧库',
            'origin_source' => '旧库',
            'mode' => 'legacy',
            'is_withdrawn' => 0,
            'batch_created_at' => '2026-12-24 10:00:00',
            'created_at' => '2026-12-30 14:27:53',
            'updated_at' => '2026-12-30 14:27:53',
        ],
        [
            'source' => 'mic-radar',
            'batch_key' => 'v37-sales-20261231-1020',
            'title' => 'v37-sales-20261231-1020 · 正式获客',
            'origin_source' => '正式获客',
            'mode' => 'sales',
            'is_withdrawn' => 0,
            'batch_created_at' => '2026-12-31 02:33:54',
            'created_at' => '2026-12-31 10:34:32',
            'updated_at' => '2026-12-31 10:34:32',
        ],
    ]);

    $baseCompanyRow = [
        'source' => 'mic-radar',
        'company_name' => '测试企业',
        'match_tier' => 'A',
        'tier_label' => 'A级',
        'member_level' => '钻石',
        'member_display' => '钻石',
        'member_filter_tag' => 'vip',
        'commodity' => '玻璃',
        'role_type' => 'downstream',
        'roles_label' => '下游',
        'recommend_product' => '现货通',
        'chain_label' => 'A级',
        'hold_for_contact' => 0,
        'has_attention' => 0,
        'phones_json' => '[]',
        'tel_pitch' => '话术',
        'wx_pitch' => '微信话术',
        'search_text' => '测试',
        'sort_priority' => 100,
        'call_status' => 'new',
    ];

    DB::table('lead_radar_companies')->insert([
        array_merge($baseCompanyRow, [
            'lead_key' => 'pre-legacy',
            'primary_batch_key' => 'legacy-old',
            'batch_keys_json' => '["legacy-old"]',
            'created_at' => '2026-12-30 14:27:53',
            'updated_at' => '2026-12-30 14:27:53',
        ]),
        array_merge($baseCompanyRow, [
            'lead_key' => 'pre-sales',
            'primary_batch_key' => 'v37-sales-20261231-1020',
            'batch_keys_json' => '["v37-sales-20261231-1020"]',
            'created_at' => '2026-12-31 10:34:32',
            'updated_at' => '2026-12-31 10:34:32',
        ]),
    ]);

    $migration->up();

    expect(DB::table('lead_radar_companies')->where('lead_key', 'pre-legacy')->value('first_formal_date'))
        ->toBeNull()
        ->and(DB::table('lead_radar_companies')->where('lead_key', 'pre-sales')->value('first_formal_date'))
        ->toBe('2026-12-31');
});

it('公开接口、同步接口与状态更新接口对非法参数返回 422', function () {
    // 公开接口非法 mode / date
    $this->getJson('/api/public/radar/mic-radar?mode=invalid')
        ->assertStatus(422);

    $this->getJson('/api/public/radar/mic-radar?mode=day&date=2026/12/31')
        ->assertStatus(422);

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
 * @date 2026/12/31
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
