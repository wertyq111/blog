<?php

use App\Exceptions\PublicStatsUpstreamException;
use App\Services\Api\Web\PublicStats\ChemnetToutiaoGatewayClient;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

/**
 * 构造化工头条下游模拟响应数据。
 *
 * @param string $startDate
 * @param string $endDate
 * @param int|null $status
 * @param array<int, array{date: string, total_count: int, api_count: int}> $series
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/28
 */
function publicStatsBuildUpstreamResponse(
    string $startDate,
    string $endDate,
    ?int $status,
    array $series,
): array {
    $totalSum = array_sum(array_column($series, 'total_count'));
    $apiSum = array_sum(array_column($series, 'api_count'));
    $apiRatio = $totalSum > 0 ? round(($apiSum / $totalSum) * 100, 2) : 0.0;

    return [
        'code' => 0,
        'msg' => '查询成功',
        'data' => [
            'lang' => 1,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => $status,
            'summary' => [
                'days' => count($series),
                'total_sum' => $totalSum,
                'api_sum' => $apiSum,
                'api_ratio' => $apiRatio,
            ],
            'series' => $series,
        ],
    ];
}

/**
 * 构造指定天数的连续日期统计序列。
 *
 * @param string $startDate
 * @param int $days
 * @param int $baseTotal
 * @param int $baseApi
 * @return array<int, array{date: string, total_count: int, api_count: int}>
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/28
 */
function publicStatsBuildSeries(
    string $startDate,
    int $days,
    int $baseTotal = 120,
    int $baseApi = 30,
): array {
    $cursor = Carbon::createFromFormat('Y-m-d', $startDate, 'Asia/Shanghai');
    $rows = [];

    for ($i = 0; $i < $days; $i++) {
        $rows[] = [
            'date' => $cursor->copy()->addDays($i)->format('Y-m-d'),
            'total_count' => $baseTotal + ($i * 2),
            'api_count' => $baseApi + $i,
        ];
    }

    return $rows;
}

beforeEach(function () {
    // 钉死到固定日期：2026-12-28（周一）北京时间 14:00:00
    Carbon::setTestNow(Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Shanghai'));

    Config::set('cache.default', 'array');
    Config::set('public-stats.cache_ttl', 300);
    Config::set('public-stats.chemnet_toutiao.notify_url', 'http://chemnet-stats.test/toutiao/notify.php');
    Config::set('public-stats.chemnet_toutiao.market_key', 'test-market-key-888');
    Config::set('public-stats.chemnet_toutiao.timeout', 15);

    Cache::flush();
    Http::preventStrayRequests();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('ED 字节级加解密与 MD5 大写签名往返校验完全一致', function () {
    $client = new ChemnetToutiaoGatewayClient();
    $marketKey = 'test-market-key-888';
    $payload = [
        'function' => 'daily_counts',
        'lang' => 1,
        'start_date' => '2026-11-29',
        'end_date' => '2026-12-28',
        'status' => null,
        'note' => '化工头条·字节级加密自检',
    ];
    $plaintext = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $cipherA = $client->encrypt($plaintext, $marketKey);
    $cipherB = $client->encrypt($plaintext, $marketKey);
    $sign = $client->sign($plaintext, $marketKey);

    expect($client->decrypt($cipherA, $marketKey))->toBe($plaintext);
    expect($client->decrypt($cipherB, $marketKey))->toBe($plaintext);
    expect($sign)->toBe(strtoupper(md5($plaintext . $marketKey)));
    expect($client->verifySign($plaintext, $sign, $marketKey))->toBeTrue();
    expect($client->verifySign($plaintext, $sign, 'wrong-key'))->toBeFalse();
    expect($client->decrypt($cipherA, 'wrong-key'))->not->toBe($plaintext);
});

it('未登录可获取公开数据统计板块列表与元数据', function () {
    $response = $this->getJson('/api/public/stats/boards');

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.default_board', 'chemnet-toutiao')
        ->assertJsonCount(1, 'data.boards')
        ->assertJsonPath('data.boards.0.key', 'chemnet-toutiao')
        ->assertJsonPath('data.boards.0.title', '化工头条')
        ->assertJsonPath('data.boards.0.default_days', 30)
        ->assertJsonPath('data.boards.0.default_status', 'all')
        ->assertJsonPath('data.boards.0.supported_days', [7, 30, 90]);
});

it('默认查询使用近30天与全部入库口径并严格按契约加密签名请求下游', function () {
    $series = publicStatsBuildSeries('2026-11-29', 30, 100, 25);
    $series[29]['total_count'] += 1;
    $capturedBodies = [];

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($series, &$capturedBodies) {
            $capturedBodies[] = $request->data();

            return Http::response(
                publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $series),
                200
            );
        },
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao');

    $totalSum = array_sum(array_column($series, 'total_count'));
    $apiSum = array_sum(array_column($series, 'api_count'));
    $apiRatio = round(($apiSum / $totalSum) * 100, 2);
    $latest = $series[29];

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.board', 'chemnet-toutiao')
        ->assertJsonPath('data.title', '化工头条')
        ->assertJsonPath('data.days', 30)
        ->assertJsonPath('data.status', 'all')
        ->assertJsonPath('data.start_date', '2026-11-29')
        ->assertJsonPath('data.end_date', '2026-12-28')
        ->assertJsonPath('data.updated_at', '2026-12-28 14:00:00')
        ->assertJsonPath('data.summary.days', 30)
        ->assertJsonPath('data.summary.total_sum', $totalSum)
        ->assertJsonPath('data.summary.api_sum', $apiSum)
        ->assertJsonPath('data.summary.api_ratio', $apiRatio)
        ->assertJsonPath('data.summary.daily_avg_total', round($totalSum / 30, 2))
        ->assertJsonPath('data.summary.daily_avg_api', round($apiSum / 30, 2))
        ->assertJsonPath('data.summary.latest_day.date', $latest['date'])
        ->assertJsonPath('data.summary.latest_day.total_count', $latest['total_count'])
        ->assertJsonPath('data.summary.latest_day.api_count', $latest['api_count'])
        ->assertJsonCount(30, 'data.series');

    expect($capturedBodies)->toHaveCount(1);
    $sent = $capturedBodies[0];
    expect($sent['api'])->toBe('news_stats');
    expect($sent['status'])->toBe('success');

    $client = new ChemnetToutiaoGatewayClient();
    $decryptedJson = $client->decrypt($sent['data'], 'test-market-key-888');
    expect($client->verifySign($decryptedJson, $sent['sign'], 'test-market-key-888'))->toBeTrue();

    $decryptedPayload = json_decode($decryptedJson, true);
    expect($decryptedPayload)->toBe([
        'function' => 'daily_counts',
        'lang' => 1,
        'start_date' => '2026-11-29',
        'end_date' => '2026-12-28',
        'status' => null,
    ]);
});

it('支持近7天、近90天与仅已激活口径且发往下游载荷精确匹配', function (int $days, string $expectedStart) {
    $series = publicStatsBuildSeries($expectedStart, $days, 80, 20);
    $capturedBodies = [];

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($expectedStart, $series, &$capturedBodies) {
            $capturedBodies[] = $request->data();

            return Http::response(
                publicStatsBuildUpstreamResponse($expectedStart, '2026-12-28', 1, $series),
                200
            );
        },
    ]);

    $response = $this->getJson("/api/public/stats/chemnet-toutiao?days={$days}&status=active");

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.days', $days)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.start_date', $expectedStart)
        ->assertJsonPath('data.end_date', '2026-12-28')
        ->assertJsonCount($days, 'data.series');

    expect($capturedBodies)->toHaveCount(1);
    $client = new ChemnetToutiaoGatewayClient();
    $decryptedJson = $client->decrypt($capturedBodies[0]['data'], 'test-market-key-888');
    expect($client->verifySign($decryptedJson, $capturedBodies[0]['sign'], 'test-market-key-888'))->toBeTrue();

    $decryptedPayload = json_decode($decryptedJson, true);
    expect($decryptedPayload['start_date'])->toBe($expectedStart);
    expect($decryptedPayload['end_date'])->toBe('2026-12-28');
    expect($decryptedPayload['status'])->toBe(1);
    expect($decryptedPayload['lang'])->toBe(1);
    expect($decryptedPayload['function'])->toBe('daily_counts');
})->with([
    '近 7 天 active' => [7, '2026-12-22'],
    '近 90 天 active' => [90, '2026-09-30'],
]);

it('相同参数二次请求命中缓存仅发一次下游 HTTP 且不同参数隔离缓存键', function () {
    $series30 = publicStatsBuildSeries('2026-11-29', 30);
    $series7 = publicStatsBuildSeries('2026-12-22', 7);

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => Http::sequence()
            ->push(publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $series30), 200)
            ->push(publicStatsBuildUpstreamResponse('2026-12-22', '2026-12-28', 1, $series7), 200),
    ]);

    $first = $this->getJson('/api/public/stats/chemnet-toutiao?days=30&status=all');
    $second = $this->getJson('/api/public/stats/chemnet-toutiao?days=30&status=all');

    $first->assertOk();
    $second->assertOk();
    expect($second->json('data'))->toEqual($first->json('data'));
    Http::assertSentCount(1);

    // 切换参数应命中新缓存键并再次触发下游请求
    $third = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=active');
    $third->assertOk()->assertJsonPath('data.days', 7);
    Http::assertSentCount(2);
});

it('未知统计板块返回 HTTP 404 且不请求下游接口', function () {
    Http::fake();

    $response = $this->getJson('/api/public/stats/unknown-board');

    $response
        ->assertStatus(404)
        ->assertExactJson([
            'code' => 404,
            'msg' => '统计板块不存在',
        ]);

    Http::assertNothingSent();
});

it('非法 days 与 status 参数返回 HTTP 422 校验错误', function (string $query, string $errorField) {
    Http::fake();

    $response = $this->getJson("/api/public/stats/chemnet-toutiao?{$query}");

    $response
        ->assertStatus(422)
        ->assertJsonValidationErrors([$errorField]);

    Http::assertNothingSent();
})->with([
    '不支持的天数 15' => ['days=15', 'days'],
    '非整数天数' => ['days=abc', 'days'],
    '不支持的状态口径' => ['status=deleted', 'status'],
]);

it('下游 HTTP 非 200 时直接抛异常透出错误且不缓存假数据', function () {
    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => Http::response('Bad Gateway', 500),
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=all');

    $response
        ->assertStatus(502)
        ->assertJsonPath('code', 502);
    expect((string) $response->json('msg'))->toContain('HTTP 500');
    expect(Cache::has('public_stats:chemnet-toutiao:days:7:status:all:date:2026-12-28'))->toBeFalse();
});

it('下游返回业务错误码非 0 时直接抛明确异常且不吞错返假 0', function () {
    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => Http::response([
            'code' => 4001,
            'msg' => '签名验证失败',
        ], 200),
    ]);

    $client = new ChemnetToutiaoGatewayClient();
    expect(fn () => $client->fetchDailyCounts('2026-12-22', '2026-12-28', null, 1))
        ->toThrow(PublicStatsUpstreamException::class, '签名验证失败');

    $response = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=all');

    $response
        ->assertStatus(502)
        ->assertJsonPath('code', 502);
    expect((string) $response->json('msg'))->toContain('签名验证失败');
    expect(Cache::has('public_stats:chemnet-toutiao:days:7:status:all:date:2026-12-28'))->toBeFalse();
});
