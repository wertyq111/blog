<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\FormRequest;

class FormatConvertRequest extends FormRequest
{
    /**
     * 获取格式转换接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'fetchUrl' => [
                'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            ],
            default => [],
        };
    }

    /**
     * 获取格式转换字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function attributes(): array
    {
        return [
            'url' => '目标 URL',
        ];
    }

    /**
     * 获取格式转换自定义校验提示。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function messages(): array
    {
        return [
            'url.url' => '请输入合法的 http 或 https URL 地址',
        ];
    }
}
