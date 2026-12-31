<?php

namespace App\Http\Requests\Api\Web;

use App\Http\Requests\Api\FormRequest;
use Illuminate\Validation\Rule;

class PublicRadarRequest extends FormRequest
{
    /**
     * 获取公开获客雷达接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'show' => [
                'mode' => ['nullable', 'string', Rule::in(['day', 'all'])],
                'date' => ['nullable', 'date_format:Y-m-d'],
            ],
            default => [],
        };
    }

    /**
     * 获取公开获客雷达接口字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function attributes(): array
    {
        return [
            'mode' => '查看视图模式',
            'date' => '新增统计日期',
        ];
    }

    /**
     * 获取校验后的视图模式（未传时默认为按日新增 day）。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function viewMode(): string
    {
        $mode = $this->validated('mode');

        return $mode === 'all' ? 'all' : 'day';
    }

    /**
     * 获取校验后的按日筛选日期（北京时间 YYYY-MM-DD，未传时为 null）。
     *
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function dateFilter(): ?string
    {
        $date = $this->validated('date');

        return is_string($date) && $date !== '' ? $date : null;
    }
}
