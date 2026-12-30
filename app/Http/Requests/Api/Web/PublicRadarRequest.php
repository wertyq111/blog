<?php

namespace App\Http\Requests\Api\Web;

use App\Http\Requests\Api\FormRequest;

class PublicRadarRequest extends FormRequest
{
    /**
     * 获取公开获客雷达接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'show' => [
                'batch' => ['nullable', 'string', 'max:64'],
            ],
            default => [],
        };
    }

    /**
     * 获取公开获客雷达接口字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function attributes(): array
    {
        return [
            'batch' => '获客批次标识',
        ];
    }

    /**
     * 获取校验后的批次筛选标识（未传时为 ALL）。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function batchKey(): string
    {
        $batch = $this->validated('batch');

        return $batch === null ? 'ALL' : (string) $batch;
    }
}
