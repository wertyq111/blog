<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\FormRequest;
use Illuminate\Validation\Rule;

class RadarUsageRequest extends FormRequest
{
    /**
     * 校验前兼容 GET 查询串中大小写不敏感的布尔字符串（仅转换 true/false，保留非法字符串交由规则拦截）。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $rawIncludeEntries = $this->input('include_entries');
        if (is_string($rawIncludeEntries)) {
            $normalized = strtolower(trim($rawIncludeEntries));
            if ($normalized === 'true') {
                $this->merge(['include_entries' => true]);
            } elseif ($normalized === 'false') {
                $this->merge(['include_entries' => false]);
            }
        }
    }

    /**
     * 获取智能获客用量查询接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'task_id' => ['nullable', 'string', 'max:120'],
            'parse_id' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', 'string', Rule::in(['tavily', 'serper', 'deepseek', 'siliconflow'])],
            'owner_type' => ['nullable', 'string', Rule::in(['personal', 'company'])],
            'account_id' => ['nullable', 'string', 'max:120'],
            'include_entries' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }

    /**
     * 获取字段中文别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function attributes(): array
    {
        return [
            'from' => '开始日期',
            'to' => '结束日期',
            'date_from' => '开始日期',
            'date_to' => '结束日期',
            'task_id' => '任务编号',
            'parse_id' => '解析编号',
            'provider' => '服务商',
            'owner_type' => '费用归属',
            'account_id' => '账户编号',
            'include_entries' => '是否返回明细',
        ];
    }
}
