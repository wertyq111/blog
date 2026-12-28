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
 * @param int $lang
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/28
 */
function publicStatsBuildUpstreamResponse(
    string $startDate,
    string $endDate,
    ?int $status,
    array $series,
    int $lang = 1,
): array {
    $totalSum = array_sum(array_column($series, 'total_count'));
    $apiSum = array_sum(array_column($series, 'api_count'));
    $apiRatio = $totalSum > 0 ? round(($apiSum / $totalSum) * 100, 2) : 0.0;

    return [
        'code' => 0,
        'msg' => '查询成功',
        'data' => [
            'lang' => $lang,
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

/**
 * 解密并验签发往下游的请求体，返回解密后的业务载荷。
 *
 * @param array $sentBody
 * @param string $marketKey
 * @return array
 * @author zhouxufeng <zxf@netsun.com>
 * @date 2026/12/28
 */
function publicStatsDecryptAndVerify(array $sentBody, string $marketKey = 'test-market-key-888'): array
{
    expect($sentBody['api'])->toBe('news_stats');
    expect($sentBody['status'])->toBe('success');

    $client = new ChemnetToutiaoGatewayClient();
    $decryptedJson = $client->decrypt($sentBody['data'], $marketKey);
    expect($client->verifySign($decryptedJson, $sentBody['sign'], $marketKey))->toBeTrue();

    return json_decode($decryptedJson, true);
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

it('未登录可获取公开数据统计板块列表与 v2 三线元数据', function () {
    $response = $this->getJson('/api/public/stats/boards');

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.default_board', 'chemnet-toutiao')
        ->assertJsonCount(1, 'data.boards')
        ->assertJsonPath('data.boards.0.key', 'chemnet-toutiao')
        ->assertJsonPath('data.boards.0.group_key', 'chemnet-toutiao')
        ->assertJsonPath('data.boards.0.group_title', '化工头条')
        ->assertJsonPath('data.boards.0.title', '每日资讯量统计')
        ->assertJsonPath('data.boards.0.subtitle', '化工头条每日资讯量统计（中文总量 / 中文 API 量 / 英文总量）')
        ->assertJsonPath('data.boards.0.default_days', 30)
        ->assertJsonPath('data.boards.0.default_status', 'all')
        ->assertJsonPath('data.boards.0.supported_days', [7, 30, 90]);
});

it('默认查询并发或顺序请求 lang=1 与 lang=2 并按日期精确合并输出 v2 三线数据', function () {
    $cnSeries = publicStatsBuildSeries('2026-11-29', 30, 100, 25);
    $cnSeries[29]['total_count'] += 1;
    $enSeries = publicStatsBuildSeries('2026-11-29', 30, 20, 0);
    $enSeries[29]['total_count'] += 1;

    $capturedPayloads = [];

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($cnSeries, $enSeries, &$capturedPayloads) {
            $payload = publicStatsDecryptAndVerify($request->data());
            $capturedPayloads[] = $payload;

            if ($payload['lang'] === 2) {
                return Http::response(
                    publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $enSeries, 2),
                    200
                );
            }

            return Http::response(
                publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $cnSeries, 1),
                200
            );
        },
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao');

    $cnTotalSum = array_sum(array_column($cnSeries, 'total_count'));
    $cnApiSum = array_sum(array_column($cnSeries, 'api_count'));
    $enTotalSum = array_sum(array_column($enSeries, 'total_count'));
    $cnApiRatio = round(($cnApiSum / $cnTotalSum) * 100, 2);
    $latestCn = $cnSeries[29];
    $latestEn = $enSeries[29];
    $latestRatio = round(($latestCn['api_count'] / $latestCn['total_count']) * 100, 2);

    $response
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.board', 'chemnet-toutiao')
        ->assertJsonPath('data.group_key', 'chemnet-toutiao')
        ->assertJsonPath('data.group_title', '化工头条')
        ->assertJsonPath('data.title', '每日资讯量统计')
        ->assertJsonPath('data.days', 30)
        ->assertJsonPath('data.status', 'all')
        ->assertJsonPath('data.start_date', '2026-11-29')
        ->assertJsonPath('data.end_date', '2026-12-28')
        ->assertJsonPath('data.updated_at', '2026-12-28 14:00:00')
        ->assertJsonPath('data.summary.days', 30)
        ->assertJsonPath('data.summary.cn_total_sum', $cnTotalSum)
        ->assertJsonPath('data.summary.cn_api_sum', $cnApiSum)
        ->assertJsonPath('data.summary.en_total_sum', $enTotalSum)
        ->assertJsonPath('data.summary.cn_api_ratio', $cnApiRatio)
        ->assertJsonPath('data.summary.daily_avg_cn_total', round($cnTotalSum / 30, 2))
        ->assertJsonPath('data.summary.daily_avg_cn_api', round($cnApiSum / 30, 2))
        ->assertJsonPath('data.summary.daily_avg_en_total', round($enTotalSum / 30, 2))
        ->assertJsonPath('data.summary.latest_day.date', $latestCn['date'])
        ->assertJsonPath('data.summary.latest_day.cn_total_count', $latestCn['total_count'])
        ->assertJsonPath('data.summary.latest_day.cn_api_count', $latestCn['api_count'])
        ->assertJsonPath('data.summary.latest_day.en_total_count', $latestEn['total_count'])
        ->assertJsonPath('data.summary.latest_day.cn_api_ratio', $latestRatio)
        ->assertJsonCount(30, 'data.series')
        ->assertJsonPath('data.series.0.date', '2026-11-29')
        ->assertJsonPath('data.series.0.cn_total_count', $cnSeries[0]['total_count'])
        ->assertJsonPath('data.series.0.cn_api_count', $cnSeries[0]['api_count'])
        ->assertJsonPath('data.series.0.en_total_count', $enSeries[0]['total_count']);

    expect($capturedPayloads)->toHaveCount(2);
    expect(array_column($capturedPayloads, 'lang'))->toBe([1, 2]);
    foreach ($capturedPayloads as $payload) {
        expect($payload['function'])->toBe('daily_counts');
        expect($payload['start_date'])->toBe('2026-11-29');
        expect($payload['end_date'])->toBe('2026-12-28');
        expect($payload['status'])->toBeNull();
    }
});

it('支持近7天、近90天与仅已激活口径且中英文两笔下游载荷均精确携带 status=1', function (int $days, string $expectedStart) {
    $cnSeries = publicStatsBuildSeries($expectedStart, $days, 80, 20);
    $enSeries = publicStatsBuildSeries($expectedStart, $days, 15, 0);
    $capturedPayloads = [];

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($expectedStart, $cnSeries, $enSeries, &$capturedPayloads) {
            $payload = publicStatsDecryptAndVerify($request->data());
            $capturedPayloads[] = $payload;

            $targetSeries = $payload['lang'] === 2 ? $enSeries : $cnSeries;

            return Http::response(
                publicStatsBuildUpstreamResponse($expectedStart, '2026-12-28', 1, $targetSeries, $payload['lang']),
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
        ->assertJsonPath('data.summary.en_total_sum', array_sum(array_column($enSeries, 'total_count')))
        ->assertJsonCount($days, 'data.series');

    expect($capturedPayloads)->toHaveCount(2);
    expect(array_column($capturedPayloads, 'lang'))->toBe([1, 2]);
    foreach ($capturedPayloads as $payload) {
        expect($payload['start_date'])->toBe($expectedStart);
        expect($payload['end_date'])->toBe('2026-12-28');
        expect($payload['status'])->toBe(1);
        expect($payload['function'])->toBe('daily_counts');
    }
})->with([
    '近 7 天 active' => [7, '2026-12-22'],
    '近 90 天 active' => [90, '2026-09-30'],
]);

it('相同参数二次请求命中 v2 缓存不发新请求且不同参数隔离缓存键', function () {
    $cn30 = publicStatsBuildSeries('2026-11-29', 30, 100, 25);
    $en30 = publicStatsBuildSeries('2026-11-29', 30, 20, 0);
    $cn7 = publicStatsBuildSeries('2026-12-22', 7, 90, 20);
    $en7 = publicStatsBuildSeries('2026-12-22', 7, 18, 0);

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => Http::sequence()
            ->push(publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $cn30, 1), 200)
            ->push(publicStatsBuildUpstreamResponse('2026-11-29', '2026-12-28', null, $en30, 2), 200)
            ->push(publicStatsBuildUpstreamResponse('2026-12-22', '2026-12-28', 1, $cn7, 1), 200)
            ->push(publicStatsBuildUpstreamResponse('2026-12-22', '2026-12-28', 1, $en7, 2), 200),
    ]);

    $first = $this->getJson('/api/public/stats/chemnet-toutiao?days=30&status=all');
    $second = $this->getJson('/api/public/stats/chemnet-toutiao?days=30&status=all');

    $first->assertOk();
    $second->assertOk();
    expect($second->json('data'))->toEqual($first->json('data'));
    expect(Cache::has('public_stats:v2:chemnet-toutiao:days:30:status:all:date:2026-12-28'))->toBeTrue();
    Http::assertSentCount(2);

    // 切换参数应命中新缓存键并再次触发中英文各一次下游请求
    $third = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=active');
    $third->assertOk()->assertJsonPath('data.days', 7);
    Http::assertSentCount(4);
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

it('下游 lang=1 HTTP 非 200 时直接抛异常透出错误且不缓存假数据', function () {
    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => Http::response('Bad Gateway', 500),
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=all');

    $response
        ->assertStatus(502)
        ->assertJsonPath('code', 502);
    expect((string) $response->json('msg'))->toContain('HTTP 500');
    expect(Cache::has('public_stats:v2:chemnet-toutiao:days:7:status:all:date:2026-12-28'))->toBeFalse();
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
    expect(Cache::has('public_stats:v2:chemnet-toutiao:days:7:status:all:date:2026-12-28'))->toBeFalse();
});

it('下游英文 lang=2 单边 HTTP 失败时返回 502 且不静默填 0 或写入脏缓存', function () {
    $cn7 = publicStatsBuildSeries('2026-12-22', 7, 90, 20);

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($cn7) {
            $payload = publicStatsDecryptAndVerify($request->data());
            if ($payload['lang'] === 2) {
                return Http::response('Service Unavailable', 503);
            }

            return Http::response(
                publicStatsBuildUpstreamResponse('2026-12-22', '2026-12-28', null, $cn7, 1),
                200
            );
        },
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=all');

    $response
        ->assertStatus(502)
        ->assertJsonPath('code', 502);
    expect((string) $response->json('msg'))->toContain('lang=2')->toContain('HTTP 503');
    expect(Cache::has('public_stats:v2:chemnet-toutiao:days:7:status:all:date:2026-12-28'))->toBeFalse();
});

it('下游英文 lang=2 单边业务码非 0 时返回 502 且不静默填 0 或写入脏缓存', function () {
    $cn7 = publicStatsBuildSeries('2026-12-22', 7, 90, 20);

    Http::fake([
        'http://chemnet-stats.test/toutiao/notify.php' => function (HttpClientRequest $request) use ($cn7) {
            $payload = publicStatsDecryptAndVerify($request->data());
            if ($payload['lang'] === 2) {
                return Http::response([
                    'code' => 5002,
                    'msg' => '英文库查询失败',
                ], 200);
            }

            return Http::response(
                publicStatsBuildUpstreamResponse('2026-12-22', '2026-12-28', null, $cn7, 1),
                200
            );
        },
    ]);

    $response = $this->getJson('/api/public/stats/chemnet-toutiao?days=7&status=active');

    $response
        ->assertStatus(502)
        ->assertJsonPath('code', 502);
    expect((string) $response->json('msg'))->toContain('lang=2')->toContain('英文库查询失败');
    expect(Cache::has('public_stats:v2:chemnet-toutiao:days:7:status:active:date:2026-12-28'))->toBeFalse();
});
