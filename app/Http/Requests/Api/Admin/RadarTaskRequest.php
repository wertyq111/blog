<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\FormRequest;
use App\Models\Admin\LeadRadarTask;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RadarTaskRequest extends FormRequest
{
    /** @var array<int, string> */
    private const FORBIDDEN_TASK_KEYS = [
        'api_key',
        'tavily_api_key',
        'serper_api_key',
        'deepseek_api_key',
        'siliconflow_api_key',
        'token',
        'blog_token',
        'service_token',
        'admin_token',
        'sync_token',
        'db',
        'db_path',
        'output',
        'output_dir',
        'cli_args',
        'argv',
        'cmd',
        'command',
        'shell',
        'host',
        'base_url',
        'api_base',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_REPORT_QUERY_KEYS = [
        'path',
        'file',
        'filename',
        'dir',
        'report_path',
    ];

    /**
     * 分别校验获客及零检索复核参数，限制 Tavily 账户仅在建单时指定。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function rules(): array
    {
        return match ($this->actionMethod()) {
            'index' => array_merge($this->paginationRules(), [
                'status' => ['nullable', 'string', Rule::in(LeadRadarTask::VALID_STATUSES)],
                'source' => ['nullable', 'string', 'max:32'],
                'mode' => ['nullable', 'string', 'max:32'],
                'account_owner' => ['nullable', 'string', Rule::in(['personal', 'company'])],
                'decision_mode' => ['nullable', 'string', Rule::in(['program', 'deepseek'])],
                'visibility' => ['nullable', 'string', Rule::in([
                    LeadRadarTask::VISIBILITY_PRIVATE,
                    LeadRadarTask::VISIBILITY_PUBLIC,
                ])],
                'keyword' => ['nullable', 'string', 'max:120'],
            ]),
            'parse' => [
                'query' => ['required', 'string', 'min:1', 'max:1000'],
            ],
            'review' => [
                'task_id' => ['required', 'string', 'regex:/^REV-[A-Za-z0-9_-]{6,60}$/D'],
                'mode' => ['required', Rule::in(['snapshot_replay', 'pending_review'])],
                'source_batches' => ['required', 'array', 'min:1', 'max:100'],
                'source_batches.*' => ['required', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,80}$/D'],
                'supplement_batches' => ['missing'],
                'visibility' => ['missing'],
                'max_searches' => ['missing'],
                'account_owner' => ['missing'],
            ],
            'add' => [
                'task_id' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._-]+$/'],
                'source' => ['nullable', 'string', Rule::in(['mic', 'mic-radar'])],
                'mode' => ['required', 'string', 'max:32', Rule::notIn(['snapshot_replay', 'pending_review'])],
                'material' => ['nullable', 'string', 'max:255'],
                'product' => ['nullable', 'string', 'max:255'],
                'category27' => ['nullable', 'string', 'max:128'],
                'query' => ['nullable', 'string', 'max:500'],
                'item' => ['nullable', 'string', 'max:255'],
                'url' => ['nullable', 'url', 'max:1000'],
                'region' => ['nullable', 'array', 'max:30'],
                'region.*' => ['required', 'string', 'max:64'],
                'target' => ['nullable', 'integer', 'min:1', 'max:500'],
                'search_provider' => ['nullable', 'string', Rule::in(['auto', 'smart', 'tavily', 'serper', 'deepseek', 'free'])],
                'tavily_account_id' => [
                    'required_if:search_provider,tavily',
                    'prohibited_if:search_provider,deepseek,serper,free',
                    'string',
                    'regex:/^acc_tavily_(personal|company)_[a-f0-9]{10}$/D',
                ],
                'max_searches' => ['nullable', 'integer', 'min:1', 'max:1000'],
                'decision_mode' => ['nullable', 'string', Rule::in(['program', 'deepseek', 'none'])],
                'account_owner' => ['nullable', 'string', Rule::in(['personal', 'company'])],
                'role' => ['nullable', 'string', 'max:64'],
                'goal_mode' => ['nullable', 'string', 'max:64'],
                'exclude_list' => ['nullable', 'string', 'max:255'],
                'run_id' => ['nullable', 'string', 'max:120'],
                'parse_id' => ['nullable', 'string', 'max:120'],
                'offer' => ['nullable', 'string', 'max:255'],
                'original_only' => ['nullable', 'boolean'],
                'chain' => ['nullable', 'boolean'],
                'downstream' => ['nullable', 'boolean'],
                'v37_explore' => ['nullable', 'boolean'],
                'low_credit' => ['nullable', 'boolean'],
                'match_mode' => ['nullable', 'string', 'max:64'],
                'interval' => ['nullable', 'integer', 'min:0', 'max:3600'],
                'scan_limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
                'visibility' => ['nullable', 'string', Rule::in([
                    LeadRadarTask::VISIBILITY_PRIVATE,
                    LeadRadarTask::VISIBILITY_PUBLIC,
                ])],
            ],
            'events' => [
                'after' => ['nullable', 'integer', 'min:0'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            ],
            'resume' => [
                'tavily_account_id' => ['missing'],
                'rebind_same_owner' => ['nullable', 'boolean'],
                'override_decision_mode' => ['nullable', 'string', Rule::in(['none', 'program'])],
            ],
            'report' => [
                'kind' => ['nullable', 'string', Rule::in(['default', 'excel', 'html'])],
            ],
            default => [],
        };
    }

    /**
     * 补充安全边界校验（拒绝危险执行参数与任意报告文件路径参数）。
     *
     * @param Validator $validator
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $action = $this->actionMethod();
            if ($action === 'add') {
                $inputKeys = array_map('strtolower', array_keys($this->all()));
                $forbiddenFound = array_values(array_intersect($inputKeys, self::FORBIDDEN_TASK_KEYS));
                if ($forbiddenFound !== []) {
                    $validator->errors()->add(
                        'params',
                        '禁止提交受限执行或凭证参数：' . implode(', ', $forbiddenFound)
                    );
                }
            }

            if ($action === 'report') {
                $queryKeys = array_map('strtolower', array_keys($this->query()));
                $forbiddenReportKeys = array_values(array_intersect($queryKeys, self::FORBIDDEN_REPORT_QUERY_KEYS));
                if ($forbiddenReportKeys !== []) {
                    $validator->errors()->add(
                        'kind',
                        '禁止通过参数指定任意报告文件路径'
                    );
                }
            }
        });
    }

    /**
     * 获取获客任务和 Tavily 账户字段中文别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2027/01/01
     */
    public function attributes(): array
    {
        return array_merge($this->paginationAttributes(), [
            'query' => '自然语言需求',
            'task_id' => '任务编号',
            'mode' => '获客模式',
            'target' => '目标有效新增数',
            'search_provider' => '检索渠道',
            'tavily_account_id' => 'Tavily 账户',
            'max_searches' => '最大搜索预算',
            'decision_mode' => '决策模式',
            'account_owner' => '费用归属',
            'after' => '起始事件序号',
            'kind' => '报告格式',
        ]);
    }

    /**
     * 解析增量事件查询的起始序号。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function afterSeq(): int
    {
        return (int) ($this->validated('after') ?? 0);
    }

    /**
     * 解析事件拉取条数上限。
     *
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function eventsLimit(): int
    {
        return (int) ($this->validated('limit') ?? 100);
    }

    /**
     * 解析报告下载格式标识。
     *
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function reportKind(): string
    {
        return (string) ($this->validated('kind') ?? 'default');
    }
}
