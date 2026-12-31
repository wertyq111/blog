<?php

namespace App\Services\Api\Admin;

use App\Exceptions\FormatConvertException;
use Closure;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;

class FormatConvertService
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 15;

    private const MAX_REDIRECTS = 3;

    private const MAX_BODY_BYTES = 5 * 1024 * 1024;

    private const MAX_CNAME_DEPTH = 5;

    /**
     * 禁止访问的 IPv4 非公网网段（环回、私有、链路本地、多播、CGNAT、保留段）。
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private const BLOCKED_IPV4_CIDRS = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.88.99.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    /**
     * 禁止访问的 IPv6 非公网网段（环回、私有、链路本地、多播、IPv4 映射及隧道/保留段）。
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private const BLOCKED_IPV6_CIDRS = [
        ['::', 128],
        ['::1', 128],
        ['::', 96],
        ['::ffff:0:0', 96],
        ['::ffff:0:0:0', 96],
        ['64:ff9b::', 96],
        ['64:ff9b:1::', 48],
        ['100::', 64],
        ['2001::', 32],
        ['2001:2::', 48],
        ['2001:10::', 28],
        ['2001:20::', 28],
        ['2001:db8::', 32],
        ['2002::', 16],
        ['fc00::', 7],
        ['fe80::', 10],
        ['fec0::', 10],
        ['ff00::', 8],
    ];

    /**
     * 常见上游字符集别名映射表。
     *
     * @var array<string, string>
     */
    private const CHARSET_ALIASES = [
        'UTF8' => 'UTF-8',
        'UTF-8' => 'UTF-8',
        'GBK' => 'GB18030',
        'GB2312' => 'GB18030',
        'GB_2312-80' => 'GB18030',
        'GB18030' => 'GB18030',
        'CP936' => 'GB18030',
        'MS936' => 'GB18030',
        'X-GBK' => 'GB18030',
        'BIG5' => 'BIG-5',
        'BIG-5' => 'BIG-5',
        'ISO-8859-1' => 'ISO-8859-1',
        'LATIN1' => 'ISO-8859-1',
        'WINDOWS-1252' => 'Windows-1252',
        'CP1252' => 'Windows-1252',
        'SHIFT_JIS' => 'SJIS-win',
        'SHIFT-JIS' => 'SJIS-win',
        'SJIS' => 'SJIS-win',
        'EUC-JP' => 'EUC-JP',
        'EUC-KR' => 'EUC-KR',
    ];

    /**
     * 初始化格式转换服务。
     *
     * @param Factory $http
     * @param Closure|null $dnsResolver
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        private readonly Factory $http,
        private readonly ?Closure $dnsResolver = null,
    ) {
    }

    /**
     * 安全拉取远程 URL 的原始响应文本（不做 HTML 解析，自动规范化为 UTF-8）。
     *
     * @param string $url
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function fetchUrl(string $url): array
    {
        [$response, $finalUrl] = $this->sendWithRedirects($url);

        $contentLength = $this->contentLength($response);
        if ($contentLength !== null && $contentLength > self::MAX_BODY_BYTES) {
            $this->closeResponse($response);
            throw new FormatConvertException('目标响应体积超过 5MB 限制', 413);
        }

        $rawBody = $this->readBody($response, self::MAX_BODY_BYTES);
        $contentType = trim((string) $response->header('Content-Type'));
        $normalizedContent = $this->normalizeEncoding($rawBody, $contentType);

        return [
            'content' => $normalizedContent,
            'content_type' => $contentType,
            'status_code' => $response->status(),
            'byte_length' => strlen($rawBody),
            'final_url' => $finalUrl,
        ];
    }

    /**
     * 禁用自动重定向并逐跳校验 SSRF，最多手动跟随 3 次重定向。
     *
     * @param string $url
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function sendWithRedirects(string $url): array
    {
        $currentUrl = $this->stripFragment($url);

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            [$host, $port, $pinnedIp, $isIpLiteral] = $this->validateAndResolveUrl($currentUrl);

            $options = [
                'allow_redirects' => false,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'timeout' => self::REQUEST_TIMEOUT_SECONDS,
                'stream' => true,
                'verify' => true,
            ];

            if (!$isIpLiteral) {
                $options['curl'] = [
                    CURLOPT_RESOLVE => [
                        sprintf('%s:%d:%s', $host, $port, $this->curlResolveAddress($pinnedIp)),
                    ],
                ];
            }

            try {
                $response = $this->http
                    ->withHeaders([
                        'Accept' => '*/*',
                        'User-Agent' => 'Mozilla/5.0 (compatible; BlogFormatConvert/1.0)',
                    ])
                    ->withOptions($options)
                    ->send('GET', $currentUrl);
            } catch (ConnectionException|TransferException) {
                throw new FormatConvertException('远程地址连接失败或超时', 502);
            }

            if ($this->isRedirect($response)) {
                if ($redirects === self::MAX_REDIRECTS) {
                    $this->closeResponse($response);
                    throw new FormatConvertException('目标地址重定向次数超过上限（最多 3 次）', 502);
                }

                $location = $response->header('Location');
                $this->closeResponse($response);
                if (!is_string($location) || trim($location) === '') {
                    throw new FormatConvertException('目标地址重定向位置无效', 502);
                }

                $currentUrl = (string) UriResolver::resolve(
                    Utils::uriFor($currentUrl),
                    Utils::uriFor(trim($location))
                )->withFragment('');
                continue;
            }

            return [$response, $currentUrl];
        }

        throw new FormatConvertException('远程地址请求失败', 502);
    }

    /**
     * 校验 URL 协议、主机名及全部解析 IP，拒绝任何非公网目标。
     *
     * @param string $url
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function validateAndResolveUrl(string $url): array
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new FormatConvertException('目标 URL 包含非法控制字符', 422);
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new FormatConvertException('目标 URL 格式无效', 422);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new FormatConvertException('仅支持 http 或 https 协议地址', 422);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new FormatConvertException('目标 URL 不允许包含认证信息', 422);
        }

        $rawHost = strtolower((string) ($parts['host'] ?? ''));
        if ($rawHost === '') {
            throw new FormatConvertException('目标 URL 缺少主机地址', 422);
        }

        $isBracketedIpv6 = str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']');
        $host = $isBracketedIpv6 ? substr($rawHost, 1, -1) : rtrim($rawHost, '.');
        if ($host === '' || str_contains($host, '%')) {
            throw new FormatConvertException('目标 URL 主机地址无效', 422);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new FormatConvertException('目标 URL 端口无效', 422);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$this->isPublicIp($host)) {
                throw new FormatConvertException('禁止访问私有、环回、链路本地或保留 IP 地址', 422);
            }

            return [$host, $port, $host, true];
        }

        if ($isBracketedIpv6) {
            throw new FormatConvertException('目标 URL 主机地址无效', 422);
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new FormatConvertException('禁止访问本地环回地址', 422);
        }

        if ($this->isAmbiguousNumericIp($host)) {
            throw new FormatConvertException('禁止使用非标准数字格式 IP 地址', 422);
        }

        if (!str_contains($host, '.')) {
            throw new FormatConvertException('禁止访问无域名的本地主机地址', 422);
        }

        $normalizedHost = $this->normalizeHostname($host);
        $addresses = $this->resolveHostIps($normalizedHost);
        if (empty($addresses)) {
            throw new FormatConvertException('目标域名无法解析', 502);
        }

        foreach ($addresses as $address) {
            if (!is_string($address) || !$this->isPublicIp($address)) {
                throw new FormatConvertException('目标域名解析到私有、环回、链路本地或保留地址，已拒绝访问', 422);
            }
        }

        $ipv4Addresses = array_values(array_filter(
            $addresses,
            static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        ));
        $pinnedIp = $ipv4Addresses[0] ?? $addresses[0];

        return [$normalizedHost, $port, $pinnedIp, false];
    }

    /**
     * 判断主机名是否为非标准数字、八进制、十六进制或缩写 IPv4 表示。
     *
     * @param string $host
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function isAmbiguousNumericIp(string $host): bool
    {
        if (ip2long($host) !== false) {
            return true;
        }

        if (preg_match('/^(?:0x[0-9a-f]+|0[0-7]*|[0-9]+)(?:\.(?:0x[0-9a-f]+|0[0-7]*|[0-9]+))*$/i', $host) === 1) {
            return true;
        }

        $labels = explode('.', $host);
        $lastLabel = end($labels);

        return is_string($lastLabel) && preg_match('/^(?:0x[0-9a-f]+|[0-9]+)$/i', $lastLabel) === 1;
    }

    /**
     * 规范化并校验域名格式（支持国际化域名转 Punycode）。
     *
     * @param string $host
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function normalizeHostname(string $host): string
    {
        $asciiHost = $host;
        if (preg_match('/^[a-z0-9.-]+$/', $asciiHost) !== 1) {
            if (!function_exists('idn_to_ascii')) {
                throw new FormatConvertException('目标 URL 主机名格式无效', 422);
            }

            $converted = idn_to_ascii($asciiHost, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($converted) || $converted === '') {
                throw new FormatConvertException('目标 URL 主机名格式无效', 422);
            }
            $asciiHost = strtolower($converted);
        }

        if (preg_match('/^[a-z0-9.-]+$/', $asciiHost) !== 1
            || str_contains($asciiHost, '..')
            || str_starts_with($asciiHost, '-')
            || str_ends_with($asciiHost, '-')) {
            throw new FormatConvertException('目标 URL 主机名格式无效', 422);
        }

        return $asciiHost;
    }

    /**
     * 解析域名对应的全部 A / AAAA 记录。
     *
     * @param string $host
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            $resolved = ($this->dnsResolver)($host);

            return is_array($resolved) ? array_values(array_unique($resolved)) : [];
        }

        return $this->resolveDnsRecords($host, 0, []);
    }

    /**
     * 递归解析 CNAME 链并收集全部 A / AAAA 记录。
     *
     * @param string $host
     * @param int $depth
     * @param array $visited
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function resolveDnsRecords(string $host, int $depth, array $visited): array
    {
        if ($depth > self::MAX_CNAME_DEPTH || isset($visited[$host])) {
            return [];
        }

        $visited[$host] = true;
        $records = @dns_get_record($host, DNS_A | DNS_AAAA | DNS_CNAME);
        if (!is_array($records)) {
            return [];
        }

        $addresses = [];
        $canonicalHosts = [];
        foreach ($records as $record) {
            if (isset($record['ip']) && is_string($record['ip'])) {
                $addresses[] = $record['ip'];
            }
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
            if (($record['type'] ?? null) === 'CNAME' && isset($record['target']) && is_string($record['target'])) {
                $canonicalHosts[] = rtrim(strtolower($record['target']), '.');
            }
        }

        foreach (array_unique($canonicalHosts) as $canonicalHost) {
            $addresses = array_merge($addresses, $this->resolveDnsRecords($canonicalHost, $depth + 1, $visited));
        }

        return array_values(array_unique($addresses));
    }

    /**
     * 判断 IP 是否属于可安全访问的公网地址（覆盖 IPv4 / IPv6 及映射地址）。
     *
     * @param string $address
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function isPublicIp(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $ipBin = @inet_pton($address);
        if ($ipBin === false) {
            return false;
        }

        $blockedCidrs = strlen($ipBin) === 4 ? self::BLOCKED_IPV4_CIDRS : self::BLOCKED_IPV6_CIDRS;
        foreach ($blockedCidrs as [$subnet, $prefixLength]) {
            if ($this->ipInCidr($ipBin, $subnet, $prefixLength)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 判断二进制 IP 是否命中指定 CIDR 网段。
     *
     * @param string $ipBin
     * @param string $subnet
     * @param int $prefixLength
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function ipInCidr(string $ipBin, string $subnet, int $prefixLength): bool
    {
        $subnetBin = @inet_pton($subnet);
        if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
            return false;
        }

        $fullBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    /**
     * 流式读取带体积上限的响应正文，超限时立即中断关闭。
     *
     * @param Response $response
     * @param int $limit
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function readBody(Response $response, int $limit): string
    {
        $stream = $response->toPsrResponse()->getBody();
        $content = '';

        try {
            while (!$stream->eof()) {
                $content .= $stream->read(8192);
                if (strlen($content) > $limit) {
                    throw new FormatConvertException('目标响应体积超过 5MB 限制', 413);
                }
            }
        } catch (FormatConvertException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new FormatConvertException('读取远程响应正文失败', 502);
        } finally {
            $stream->close();
        }

        return $content;
    }

    /**
     * 按上游 Content-Type 声明字符集或自动探测将原始字节规范化为合法 UTF-8。
     *
     * @param string $rawBody
     * @param string $contentType
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function normalizeEncoding(string $rawBody, string $contentType): string
    {
        if ($rawBody === '') {
            return '';
        }

        $declaredCharset = $this->extractCharset($contentType);
        $normalized = $rawBody;

        if ($declaredCharset !== null && $declaredCharset !== 'UTF-8') {
            $normalized = $this->convertToUtf8($rawBody, $declaredCharset);
        } elseif (!mb_check_encoding($rawBody, 'UTF-8')) {
            $detected = mb_detect_encoding($rawBody, ['UTF-8', 'GB18030', 'GBK', 'BIG-5', 'ISO-8859-1'], true);
            if (is_string($detected) && $detected !== 'UTF-8') {
                $normalized = mb_convert_encoding($rawBody, 'UTF-8', $detected);
            }
        }

        if (!mb_check_encoding($normalized, 'UTF-8')) {
            $normalized = mb_scrub($normalized, 'UTF-8');
        }

        return $normalized;
    }

    /**
     * 从 Content-Type 响应头提取标准化字符集名称。
     *
     * @param string $contentType
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function extractCharset(string $contentType): ?string
    {
        if ($contentType === '') {
            return null;
        }

        if (preg_match('/;\s*charset\s*=\s*"?([^";\s]+)"?/i', $contentType, $matches) !== 1) {
            return null;
        }

        $rawCharset = strtoupper(trim($matches[1]));

        return self::CHARSET_ALIASES[$rawCharset] ?? $rawCharset;
    }

    /**
     * 将指定字符集文本转换为 UTF-8。
     *
     * @param string $rawBody
     * @param string $charset
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function convertToUtf8(string $rawBody, string $charset): string
    {
        $supported = [];
        foreach (mb_list_encodings() as $encoding) {
            $supported[strtoupper($encoding)] = $encoding;
        }

        $upper = strtoupper($charset);
        if (isset($supported[$upper])) {
            return mb_convert_encoding($rawBody, 'UTF-8', $supported[$upper]);
        }

        if (function_exists('iconv')) {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $rawBody);
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $rawBody;
    }

    /**
     * 移除 URL 末尾片段标识。
     *
     * @param string $url
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function stripFragment(string $url): string
    {
        $hashPos = strpos($url, '#');

        return $hashPos === false ? $url : substr($url, 0, $hashPos);
    }

    /**
     * 读取响应 Content-Length 头数值。
     *
     * @param Response $response
     * @return int|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function contentLength(Response $response): ?int
    {
        $value = $response->header('Content-Length');

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * 判断响应状态码是否为 HTTP 重定向。
     *
     * @param Response $response
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    /**
     * 关闭底层响应流。
     *
     * @param Response $response
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function closeResponse(Response $response): void
    {
        $response->toPsrResponse()->getBody()->close();
    }

    /**
     * 格式化 curl CURLOPT_RESOLVE 目标 IP。
     *
     * @param string $ip
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function curlResolveAddress(string $ip): string
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$ip}]" : $ip;
    }
}
