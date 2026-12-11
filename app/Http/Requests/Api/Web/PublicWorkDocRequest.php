<?php

namespace App\Http\Requests\Api\Web;

use App\Http\Requests\Api\FormRequest;

class PublicWorkDocRequest extends FormRequest
{
    /**
     * 获取公开开发文档接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'tree' => [
                'keyword' => ['nullable', 'string', 'max:100'],
                'tag' => ['nullable', 'string', 'max:50'],
            ],
            default => [],
        };
    }

    /**
     * 获取公开开发文档字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/11
     */
    public function attributes(): array
    {
        return [
            'keyword' => '关键词',
            'tag' => '标签',
        ];
    }
}
