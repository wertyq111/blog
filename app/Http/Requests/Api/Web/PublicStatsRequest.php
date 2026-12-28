<?php

namespace App\Http\Requests\Api\Web;

use App\Http\Requests\Api\FormRequest;

class PublicStatsRequest extends FormRequest
{
    /**
     * 获取公开数据统计接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'show' => [
                'days' => ['nullable', 'integer', 'in:7,30,90'],
                'status' => ['nullable', 'string', 'in:all,active'],
            ],
            default => [],
        };
    }

    /**
     * 获取公开数据统计接口字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function attributes(): array
    {
        return [
            'days' => '统计天数',
            'status' => '统计状态口径',
        ];
    }

    /**
     * 获取校验后的统计天数跨度。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function days(): int
    {
        $days = $this->validated('days');

        return $days === null ? 30 : (int) $days;
    }

    /**
     * 获取校验后的统计状态口径。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/28
     */
    public function statusFilter(): string
    {
        $status = $this->validated('status');

        return $status === null ? 'all' : (string) $status;
    }
}
