<?php

namespace App\Services;

use App\Exceptions\RadarServiceException;
use App\Services\Api\Admin\RadarAuditService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class RadarClient
{
    private const ID_PATTERN = '/^[A-Za-z0-9._-]{1,120}$/';

    /**
     * 初始化 113 获客执行服务客户端依赖。
     *
     * @param RadarAuditService $auditService
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly RadarAuditService $auditService,
    ) {
    }

    /**
     * 查询 113 获客执行服务健康状态。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function health(): array
    {
        $url = $this->buildUrl('/v1/health');
        $serviceToken = trim((string) config('radar.service_token', ''));
        $client = $this->makeRequest($serviceToken !== '' ? $serviceToken : null, $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 查询 113 支持的获客模式、渠道与互斥约束能力定义。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function capabilities(): array
    {
        $url = $this->buildUrl('/v1/capabilities');
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 调用 113 自然语言需求解析接口（不直接创建执行任务）。
     *
     * @param string $query
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function parse(string $query): array
    {
        $url = $this->buildUrl('/v1/parse');
        $client = $this->makeRequest($this->requireServiceToken(), $this->parseTimeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url, ['query' => $query]));
    }

    /**
     * 查询 113 任务列表。
     *
     * @param array $filters
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function listTasks(array $filters = []): array
    {
        $query = array_filter([
            'status' => $filters['status'] ?? null,
            'limit' => $filters['limit'] ?? null,
            'offset' => $filters['offset'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        $url = $this->buildUrl('/v1/tasks', $query);
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 读取指定正式批次的证据和统计，使用普通服务令牌。
     *
     * @param string $batchKey
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function snapshot(string $batchKey): array
    {
        $url = $this->buildUrl('/v1/snapshots/'.rawurlencode($batchKey));
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 向 113 幂等提交获客或隔离复核任务（区分 202 新建与 200 幂等重放）。
     *
     * @param array $payload
     * @return array{status: int, task: array, idempotent_replay: bool}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function createTask(array $payload): array
    {
        $review = isset($payload['source_batches']);
        $url = $this->buildUrl($review ? '/v1/reviews' : '/v1/tasks');
        if ($review) {
            $payload = array_intersect_key($payload, array_flip(['mode', 'task_id', 'source_batches', 'supplement_batches']));
        }
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());
        $response = $this->send('POST', $client, $url, $payload);
        $data = $this->decodeJsonResponse($response);

        $isReplay = $response->status() === 200
            || strtolower((string) $response->header('X-Idempotent-Replay')) === 'true';

        return [
            'status' => $response->status(),
            'task' => $data,
            'idempotent_replay' => $isReplay,
        ];
    }

    /**
     * 查询 113 单个任务最新权威状态。
     *
     * @param string $taskId
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function getTask(string $taskId): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId));
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 增量拉取 113 任务事件流。
     *
     * @param string $taskId
     * @param int $after
     * @param int $limit
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function getTaskEvents(string $taskId, int $after = 0, int $limit = 100): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/events', [
            'after' => max(0, $after),
            'limit' => max(1, min($limit, 500)),
        ]);
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 请求暂停 113 指定任务。
     *
     * @param string $taskId
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function pauseTask(string $taskId): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/pause');
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url));
    }

    /**
     * 请求恢复 113 指定已暂停任务。
     *
     * @param string $taskId
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function resumeTask(string $taskId, array $payload = []): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/resume');
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url, $payload));
    }

    /**
     * 请求取消 113 指定任务。
     *
     * @param string $taskId
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function cancelTask(string $taskId): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/cancel');
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url));
    }

    /**
     * 触发 113 对指定已完成/部分完成任务补同步未确认分片。
     *
     * @param string $taskId
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function syncTask(string $taskId): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/sync');
        $client = $this->makeRequest($this->requireServiceToken(), $this->reportTimeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url));
    }

    /**
     * 从 113 下载指定任务的授权报告文件流并净化文件名。
     *
     * @param string $taskId
     * @param string $kind
     * @return array{body: string, content_type: string, filename: string}
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function downloadReport(string $taskId, string $kind = 'default'): array
    {
        $cleanId = $this->validateIdentifier($taskId, 'task_id');
        $safeKind = in_array($kind, ['default', 'excel', 'html'], true) ? $kind : 'default';
        $url = $this->buildUrl('/v1/tasks/' . rawurlencode($cleanId) . '/report', [
            'kind' => $safeKind,
        ]);

        $client = $this->makeRequest($this->requireServiceToken(), $this->reportTimeout(), false);
        $response = $this->send('GET', $client, $url);

        if ($response->failed()) {
            $this->throwUpstreamException($response);
        }

        $contentType = (string) ($response->header('Content-Type') ?: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $filename = $this->extractSafeFilename((string) $response->header('Content-Disposition'), $cleanId, $contentType);

        return [
            'body' => $response->body(),
            'content_type' => $contentType,
            'filename' => $filename,
        ];
    }

    /**
     * 查询 113 脱敏账户列表（仅限 admin_token）。
     *
     * @param array $filters
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function listAccounts(array $filters = []): array
    {
        $query = array_filter([
            'owner_type' => $filters['owner_type'] ?? null,
            'provider' => $filters['provider'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        $url = $this->buildUrl('/v1/accounts', $query);
        $client = $this->makeRequest($this->requireAdminToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 在 113 登记新服务商账户凭证（仅限 admin_token，异常路径自动脱敏 api_key）。
     *
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function registerAccount(array $payload): array
    {
        $secrets = isset($payload['api_key']) ? [(string) $payload['api_key']] : [];
        $url = $this->buildUrl('/v1/accounts');
        $client = $this->makeRequest($this->requireAdminToken(), $this->parseTimeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url, $payload, $secrets), $secrets);
    }

    /**
     * 更新 113 账户元数据（别名、优先级、启停或吊销，仅限 admin_token）。
     *
     * @param string $accountId
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function updateAccount(string $accountId, array $payload): array
    {
        $cleanId = $this->validateIdentifier($accountId, 'account_id');
        $url = $this->buildUrl('/v1/accounts/' . rawurlencode($cleanId));
        $client = $this->makeRequest($this->requireAdminToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('PUT', $client, $url, $payload));
    }

    /**
     * 触发 113 校验指定账户密钥有效性（仅限 admin_token）。
     *
     * @param string $accountId
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function verifyAccount(string $accountId, array $payload = []): array
    {
        $cleanId = $this->validateIdentifier($accountId, 'account_id');
        $url = $this->buildUrl('/v1/accounts/' . rawurlencode($cleanId) . '/verify');
        $client = $this->makeRequest($this->requireAdminToken(), $this->parseTimeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url, $payload));
    }

    /**
     * 触发 113 原子轮换指定账户密钥（仅限 admin_token，异常路径自动脱敏 new_api_key）。
     *
     * @param string $accountId
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rotateAccount(string $accountId, array $payload): array
    {
        $cleanId = $this->validateIdentifier($accountId, 'account_id');
        $secrets = isset($payload['new_api_key']) ? [(string) $payload['new_api_key']] : [];
        $url = $this->buildUrl('/v1/accounts/' . rawurlencode($cleanId) . '/rotate');
        $client = $this->makeRequest($this->requireAdminToken(), $this->parseTimeout());

        return $this->decodeJsonResponse($this->send('POST', $client, $url, $payload, $secrets), $secrets);
    }

    /**
     * 查询 113 当前费用归属、就绪度与每日限额设置（service_token）。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function getBillingSettings(): array
    {
        $url = $this->buildUrl('/v1/settings/billing');
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 更新 113 费用归属与每日限额配置（仅限 admin_token）。
     *
     * @param array $payload
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function updateBillingSettings(array $payload): array
    {
        $url = $this->buildUrl('/v1/settings/billing');
        $client = $this->makeRequest($this->requireAdminToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('PUT', $client, $url, $payload));
    }

    /**
     * 查询 113 用量账本汇总与明细（使用 http_build_query 拼装完整查询串）。
     *
     * @param array $filters
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function getUsage(array $filters = []): array
    {
        $query = array_filter([
            'owner_type' => $filters['owner_type'] ?? null,
            'task_id' => $filters['task_id'] ?? null,
            'parse_id' => $filters['parse_id'] ?? null,
            'provider' => $filters['provider'] ?? null,
            'account_id' => $filters['account_id'] ?? null,
            'date_from' => $filters['date_from'] ?? ($filters['from'] ?? null),
            'date_to' => $filters['date_to'] ?? ($filters['to'] ?? null),
            'include_entries' => array_key_exists('include_entries', $filters)
                ? ($filters['include_entries'] ? 'true' : 'false')
                : null,
            'limit' => $filters['limit'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        $url = $this->buildUrl('/v1/usage', $query);
        $client = $this->makeRequest($this->requireServiceToken(), $this->timeout());

        return $this->decodeJsonResponse($this->send('GET', $client, $url));
    }

    /**
     * 拼装完整 113 请求地址（显式使用 http_build_query，遵循 l70 规范）。
     *
     * @param string $path
     * @param array $query
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function buildUrl(string $path, array $query = []): string
    {
        $baseUrl = rtrim((string) config('radar.service_url', ''), '/');
        if ($baseUrl === '') {
            throw new RadarServiceException(
                '获客执行服务地址未配置',
                503,
                ['code' => 'service_url_missing'],
                'service_url_missing',
            );
        }

        $fullUrl = $baseUrl . '/' . ltrim($path, '/');
        if ($query !== []) {
            $fullUrl .= '?' . http_build_query($query);
        }

        return $fullUrl;
    }

    /**
     * 构造带认证与超时设置的 HTTP 客户端实例。
     *
     * @param string|null $bearerToken
     * @param int $timeoutSeconds
     * @param bool $expectJson
     * @return PendingRequest
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function makeRequest(?string $bearerToken, int $timeoutSeconds, bool $expectJson = true): PendingRequest
    {
        $request = Http::timeout($timeoutSeconds)
            ->connectTimeout(min(10, $timeoutSeconds));

        if ($expectJson) {
            $request = $request->acceptJson()->asJson();
        }

        if ($bearerToken !== null && $bearerToken !== '') {
            $request = $request->withToken($bearerToken);
        }

        return $request;
    }

    /**
     * 发送底层 HTTP 请求并将网络/超时异常规范映射为脱敏的 RadarServiceException。
     *
     * @param string $method
     * @param PendingRequest $client
     * @param string $url
     * @param array|null $payload
     * @param array<int, string> $secrets
     * @return Response
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function send(
        string $method,
        PendingRequest $client,
        string $url,
        ?array $payload = null,
        array $secrets = [],
    ): Response {
        try {
            return match ($method) {
                'GET' => $client->get($url),
                'POST' => match (true) {
                    $payload === null => $client->post($url),
                    $payload === [] => $client->withBody('{}', 'application/json')->post($url),
                    default => $client->post($url, $payload),
                },
                'PUT' => ($payload === null || $payload === [])
                    ? $client->withBody('{}', 'application/json')->put($url)
                    : $client->put($url, $payload),
                default => throw new RadarServiceException("不支持的远端请求方法: {$method}", 500),
            };
        } catch (ConnectionException $exception) {
            $rawMessage = $this->auditService->sanitizeText($exception->getMessage(), $secrets);
            $isTimeout = stripos($rawMessage, 'timed out') !== false
                || stripos($rawMessage, 'timeout') !== false;

            throw new RadarServiceException(
                $isTimeout ? '获客执行服务请求超时，请使用原任务编号查询状态或重试' : '获客执行服务暂不可达',
                $isTimeout ? 504 : 503,
                ['code' => $isTimeout ? 'radar_service_timeout' : 'radar_service_unreachable'],
                $isTimeout ? 'radar_service_timeout' : 'radar_service_unreachable',
            );
        }
    }

    /**
     * 解析 113 JSON 响应，失败状态码统一转为脱敏业务异常。
     *
     * @param Response $response
     * @param array<int, string> $secrets
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function decodeJsonResponse(Response $response, array $secrets = []): array
    {
        if ($response->failed()) {
            $this->throwUpstreamException($response, $secrets);
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new RadarServiceException(
                '获客执行服务返回了无效的响应格式',
                502,
                ['code' => 'radar_invalid_response'],
                'radar_invalid_response',
            );
        }

        return $decoded;
    }

    /**
     * 将 113 非 2xx 响应解析并脱敏后抛出 RadarServiceException。
     *
     * @param Response $response
     * @param array<int, string> $secrets
     * @return never
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function throwUpstreamException(Response $response, array $secrets = []): never
    {
        $status = $response->status();
        $json = $response->json();
        $detail = [];
        $errorCode = null;
        $message = "获客执行服务返回错误（HTTP {$status}）";

        if (is_array($json)) {
            $rawDetail = $json['detail'] ?? $json;
            if (is_string($rawDetail) && $rawDetail !== '') {
                $message = $rawDetail;
                $detail = ['detail' => $rawDetail];
            } elseif (is_array($rawDetail)) {
                $detail = $rawDetail;
                if (isset($rawDetail['message']) && is_string($rawDetail['message'])) {
                    $message = $rawDetail['message'];
                } elseif (isset($rawDetail[0]['msg']) && is_string($rawDetail[0]['msg'])) {
                    $message = $rawDetail[0]['msg'];
                }
                if (isset($rawDetail['code']) && is_string($rawDetail['code'])) {
                    $errorCode = $rawDetail['code'];
                }
            }
        }

        $sanitizedMessage = $this->auditService->sanitizeText($message, $secrets);
        $sanitizedDetail = $this->auditService->redactPayload($detail, $secrets) ?? [];
        $mappedStatus = ($status >= 400 && $status < 600) ? $status : 502;

        throw new RadarServiceException($sanitizedMessage, $mappedStatus, $sanitizedDetail, $errorCode);
    }

    /**
     * 校验路径参数标识（防止路径穿越与特殊字符注入）。
     *
     * @param string $value
     * @param string $field
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function validateIdentifier(string $value, string $field): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || str_contains($trimmed, '..') || ! preg_match(self::ID_PATTERN, $trimmed)) {
            throw new RadarServiceException(
                "非法的 {$field} 参数",
                422,
                ['code' => 'invalid_identifier', 'field' => $field],
                'invalid_identifier',
            );
        }

        return $trimmed;
    }

    /**
     * 从上游 Content-Disposition 响应头安全提取报告下载文件名。
     *
     * @param string $disposition
     * @param string $taskId
     * @param string $contentType
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function extractSafeFilename(string $disposition, string $taskId, string $contentType): string
    {
        $candidate = '';
        if (preg_match('/filename\*=UTF-8\'\'([^\s;]+)/i', $disposition, $matches)) {
            $candidate = rawurldecode($matches[1]);
        } elseif (preg_match('/filename="?([^";\r\n]+)"?/i', $disposition, $matches)) {
            $candidate = $matches[1];
        }

        $candidate = basename(str_replace('\\', '/', $candidate));
        $candidate = preg_replace('/[^A-Za-z0-9._-]/', '_', $candidate) ?? '';
        $candidate = ltrim($candidate, '.');

        if ($candidate !== '' && (str_ends_with(strtolower($candidate), '.xlsx') || str_ends_with(strtolower($candidate), '.html'))) {
            return $candidate;
        }

        $ext = str_contains(strtolower($contentType), 'text/html') ? 'html' : 'xlsx';

        return "{$taskId}-report.{$ext}";
    }

    /**
     * 读取并校验 113 常规服务访问令牌。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function requireServiceToken(): string
    {
        $token = trim((string) config('radar.service_token', ''));
        if ($token === '') {
            throw new RadarServiceException(
                '获客执行服务令牌未配置',
                503,
                ['code' => 'service_token_missing'],
                'service_token_missing',
            );
        }

        return $token;
    }

    /**
     * 读取并校验 113 密钥管理专用令牌。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function requireAdminToken(): string
    {
        $token = trim((string) config('radar.admin_token', ''));
        if ($token === '') {
            throw new RadarServiceException(
                '获客密钥管理令牌未配置',
                503,
                ['code' => 'admin_token_missing'],
                'admin_token_missing',
            );
        }

        return $token;
    }

    /**
     * 获取常规接口超时秒数。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function timeout(): int
    {
        return max(1, (int) config('radar.timeout', 15));
    }

    /**
     * 获取自然语言解析及密钥验证接口超时秒数。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function parseTimeout(): int
    {
        return max(1, (int) config('radar.parse_timeout', 45));
    }

    /**
     * 获取报告下载与补同步接口超时秒数。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function reportTimeout(): int
    {
        return max(1, (int) config('radar.report_timeout', 60));
    }
}
