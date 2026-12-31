<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class FormatConvertException extends RuntimeException
{
    /**
     * 初始化格式转换异常。
     *
     * @param string $message
     * @param int $status
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function __construct(
        string $message,
        private readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    /**
     * 渲染格式转换异常响应。
     *
     * @return JsonResponse
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }
}
