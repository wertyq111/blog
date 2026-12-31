<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class RadarServiceException extends RuntimeException
{
    /**
     * 初始化获客远端服务异常（携带规范化状态码与脱敏详情）。
     *
     * @param string $message
     * @param int $statusCode
     * @param array $detail
     * @param string|null $errorCode
     * @param Throwable|null $previous
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        public readonly array $detail = [],
        public readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
