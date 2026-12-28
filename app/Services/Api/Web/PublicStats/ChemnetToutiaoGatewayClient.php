<?php

namespace App\Services\Api\Web\PublicStats;

use App\Exceptions\PublicStatsUpstreamException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ChemnetToutiaoGatewayClient
{
    /**
     * 使用字节级 ED 算法加密明文并返回 Base64 密文。
     *
     * @param string $plaintext
     * @param string $marketKey
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function encrypt(string $plaintext, string $marketKey): string
    {
        $key8 = substr(md5($marketKey), 0, 8);
        $streamKey = md5($key8);
        $randKey = md5((string) random_int(0, 32000));

        $interleaved = '';
        $plainLen = strlen($plaintext);
        for ($i = 0; $i < $plainLen; $i++) {
            $cipherByte = $randKey[$i % 32];
            $interleaved .= $cipherByte . ($plaintext[$i] ^ $cipherByte);
        }

        $xored = '';
        $interleavedLen = strlen($interleaved);
        for ($j = 0; $j < $interleavedLen; $j++) {
            $xored .= ($interleaved[$j] ^ $streamKey[$j % 32]);
        }

        return base64_encode($xored);
    }

    /**
     * 解密字节级 ED 算法生成的 Base64 密文并还原明文。
     *
     * @param string $encryptedBase64
     * @param string $marketKey
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function decrypt(string $encryptedBase64, string $marketKey): string
    {
        $raw = base64_decode($encryptedBase64, true);
        if ($raw === false || (strlen($raw) % 2) !== 0) {
            throw new PublicStatsUpstreamException('化工头条统计密文格式非法，无法解密');
        }

        $key8 = substr(md5($marketKey), 0, 8);
        $streamKey = md5($key8);

        $interleaved = '';
        $rawLen = strlen($raw);
        for ($j = 0; $j < $rawLen; $j++) {
            $interleaved .= ($raw[$j] ^ $streamKey[$j % 32]);
        }

        $plaintext = '';
        $interleavedLen = strlen($interleaved);
        for ($i = 0; $i < $interleavedLen; $i += 2) {
            $cipherByte = $interleaved[$i];
            $plaintext .= ($interleaved[$i + 1] ^ $cipherByte);
        }

        return $plaintext;
    }

    /**
     * 生成明文拼接密钥后的大写 MD5 签名。
     *
     * @param string $plaintext
     * @param string $marketKey
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function sign(string $plaintext, string $marketKey): string
    {
        return strtoupper(md5($plaintext . $marketKey));
    }

    /**
     * 校验明文与签名是否匹配。
     *
     * @param string $plaintext
     * @param string $sign
     * @param string $marketKey
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function verifySign(string $plaintext, string $sign, string $marketKey): bool
    {
        return hash_equals($this->sign($plaintext, $marketKey), strtoupper($sign));
    }

    /**
     * 调用化工头条下游统计接口获取每日资讯统计数据。
     *
     * @param string $startDate
     * @param string $endDate
     * @param int|null $status
     * @param int $lang
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function fetchDailyCounts(
        string $startDate,
        string $endDate,
        ?int $status = null,
        int $lang = 1,
    ): array {
        $notifyUrl = trim((string) config('public-stats.chemnet_toutiao.notify_url', ''));
        $marketKey = (string) config('public-stats.chemnet_toutiao.market_key', '');
        $timeout = max(1, (int) config('public-stats.chemnet_toutiao.timeout', 15));

        if ($notifyUrl === '' || $marketKey === '') {
            throw new PublicStatsUpstreamException('化工头条统计接口配置缺失');
        }

        $payload = [
            'function' => 'daily_counts',
            'lang' => $lang,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => $status,
        ];

        $plaintext = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($plaintext === false) {
            throw new PublicStatsUpstreamException('化工头条统计请求载荷序列化失败');
        }

        $requestBody = [
            'api' => 'news_stats',
            'status' => 'success',
            'data' => $this->encrypt($plaintext, $marketKey),
            'sign' => $this->sign($plaintext, $marketKey),
        ];

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->post($notifyUrl, $requestBody);
        } catch (ConnectionException $exception) {
            throw new PublicStatsUpstreamException(
                "化工头条统计接口（lang={$lang}）连接失败：" . $exception->getMessage(),
                0,
                $exception
            );
        }

        if (! $response->successful()) {
            throw new PublicStatsUpstreamException(
                "化工头条统计接口（lang={$lang}）请求失败（HTTP {$response->status()}）"
            );
        }

        $decoded = $response->json();
        if (! is_array($decoded) || ! array_key_exists('code', $decoded)) {
            throw new PublicStatsUpstreamException("化工头条统计接口（lang={$lang}）返回格式异常");
        }

        if ((int) $decoded['code'] !== 0) {
            $upstreamMsg = trim((string) ($decoded['msg'] ?? ''));
            $errorText = $upstreamMsg !== ''
                ? "化工头条统计接口（lang={$lang}）异常：{$upstreamMsg}"
                : "化工头条统计接口（lang={$lang}）返回错误码：{$decoded['code']}";

            throw new PublicStatsUpstreamException($errorText);
        }

        $responseData = $decoded['data'] ?? null;
        if (
            ! is_array($responseData)
            || ! isset($responseData['summary'], $responseData['series'])
            || ! is_array($responseData['summary'])
            || ! is_array($responseData['series'])
        ) {
            throw new PublicStatsUpstreamException("化工头条统计接口（lang={$lang}）返回数据结构缺失");
        }

        return $responseData;
    }
}
