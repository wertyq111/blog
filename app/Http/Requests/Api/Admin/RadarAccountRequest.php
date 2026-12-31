<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RadarAccountRequest extends FormRequest
{
    /** @var array<int, string> */
    private const PROVIDERS = ['tavily', 'serper', 'deepseek', 'siliconflow'];

    /** @var array<int, string> */
    private const OWNERS = ['personal', 'company'];

    /**
     * 获取账户密钥、费用归属设置与审计日志接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'index' => [
                'owner_type' => ['nullable', 'string', Rule::in(self::OWNERS)],
                'provider' => ['nullable', 'string', Rule::in(self::PROVIDERS)],
            ],
            'add' => [
                'provider' => ['required', 'string', Rule::in(self::PROVIDERS)],
                'owner_type' => ['required', 'string', Rule::in(self::OWNERS)],
                'alias' => ['required', 'string', 'min:1', 'max:80'],
                'api_key' => ['required', 'string', 'min:4', 'max:512'],
                'priority' => ['nullable', 'integer', 'min:1', 'max:10000'],
                'enabled' => ['nullable', 'boolean'],
                'verify' => ['nullable', 'boolean'],
                'allow_paid_verify' => ['nullable', 'boolean'],
            ],
            'edit' => [
                'alias' => ['nullable', 'string', 'min:1', 'max:80'],
                'priority' => ['nullable', 'integer', 'min:1', 'max:10000'],
                'enabled' => ['nullable', 'boolean'],
                'revoke' => ['nullable', 'boolean'],
            ],
            'verify' => [
                'allow_paid_verify' => ['nullable', 'boolean'],
            ],
            'rotate' => [
                'new_api_key' => ['required', 'string', 'min:4', 'max:512'],
                'expected_key_version' => ['nullable', 'integer', 'min:0'],
                'allow_paid_verify' => ['nullable', 'boolean'],
            ],
            'billingEdit' => [
                'active_owner' => ['nullable', 'string', Rule::in(self::OWNERS)],
                'dry_run' => ['nullable', 'boolean'],
                'freeze_personal_tasks' => ['nullable', 'boolean'],
                'daily_search_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
                'daily_model_request_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
                'daily_model_token_limit' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
                'default_max_searches' => ['nullable', 'integer', 'min:1', 'max:1000'],
            ],
            'auditLogs' => array_merge($this->paginationRules(), [
                'action' => ['nullable', 'string', 'max:64'],
                'target_type' => ['nullable', 'string', 'max:64'],
                'target_id' => ['nullable', 'string', 'max:120'],
                'owner_type' => ['nullable', 'string', Rule::in(self::OWNERS)],
            ]),
            default => [],
        };
    }

    /**
     * 禁止编辑账户时篡改不可变的服务商与费用归属字段，避免改写历史归属账。
     *
     * @param Validator $validator
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->actionMethod() === 'edit') {
                if ($this->has('owner_type') || $this->has('ownerType')) {
                    $validator->errors()->add('owner_type', '账户费用归属不可修改，请新建对应归属账户');
                }
                if ($this->has('provider')) {
                    $validator->errors()->add('provider', '账户服务商不可修改');
                }
            }
        });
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
        return array_merge($this->paginationAttributes(), [
            'provider' => '服务商',
            'owner_type' => '费用归属',
            'alias' => '账户别名',
            'api_key' => 'API 密钥',
            'new_api_key' => '新 API 密钥',
            'expected_key_version' => '期望密钥版本号',
            'active_owner' => '当前费用归属',
            'daily_search_limit' => '每日搜索上限',
            'daily_model_request_limit' => '每日模型请求上限',
            'daily_model_token_limit' => '每日模型 Token 上限',
            'default_max_searches' => '默认单任务搜索上限',
        ]);
    }
}
