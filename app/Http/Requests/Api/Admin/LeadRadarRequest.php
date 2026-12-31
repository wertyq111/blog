<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\FormRequest;
use App\Models\Admin\LeadRadarBatch;
use App\Models\Admin\LeadRadarCompany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LeadRadarRequest extends FormRequest
{
    /**
     * 请求校验前仅对状态编辑动作做驼峰转下划线，避免改写批量同步载荷中的 summary 原始键名。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    protected function prepareForValidation(): void
    {
        if ($this->actionMethod() === 'add') {
            return;
        }

        parent::prepareForValidation();
    }

    /**
     * 获取获客雷达后台鉴权接口校验规则。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function rules(): array
    {
        $enabledSources = array_keys(config('lead-radar.sources', []));

        return match ($this->actionMethod()) {
            'info' => [
                'mode' => ['nullable', 'string', Rule::in(['day', 'all'])],
                'date' => ['nullable', 'date_format:Y-m-d'],
                'batch' => ['nullable', 'string', 'max:64'],
            ],
            'add' => [
                'source' => ['required', 'string', 'max:32', Rule::in($enabledSources)],
                'task_id' => ['nullable', 'string', 'max:120'],
                'chunk_index' => ['nullable', 'integer', 'min:0'],
                'chunks_total' => ['nullable', 'integer', 'min:1'],
                'usage' => ['nullable', 'array'],
                'shortfall_reason' => ['nullable', 'string', 'max:1000'],
                'visibility' => ['nullable', 'string', Rule::in([
                    LeadRadarBatch::VISIBILITY_PRIVATE,
                    LeadRadarBatch::VISIBILITY_PUBLIC,
                ])],

                'batches' => ['nullable', 'array'],
                'batches.*.batch_key' => ['required', 'string', 'max:64'],
                'batches.*.task_id' => ['nullable', 'string', 'max:120'],
                'batches.*.visibility' => ['sometimes', 'string', Rule::in([
                    LeadRadarBatch::VISIBILITY_PRIVATE,
                    LeadRadarBatch::VISIBILITY_PUBLIC,
                ])],
                'batches.*.shortfall_reason' => ['nullable', 'string', 'max:1000'],
                'batches.*.title' => ['required', 'string', 'max:191'],
                'batches.*.origin_source' => ['required', 'string', 'max:64'],
                'batches.*.mode' => ['required', 'string', 'max:32'],
                'batches.*.target_count' => ['sometimes', 'integer', 'min:0'],
                'batches.*.delivered_count' => ['sometimes', 'integer', 'min:0'],
                'batches.*.contactable_count' => ['sometimes', 'integer', 'min:0'],
                'batches.*.hold_count' => ['sometimes', 'integer', 'min:0'],
                'batches.*.shortfall_count' => ['sometimes', 'integer', 'min:0'],
                'batches.*.budget_used' => ['nullable', 'integer', 'min:0'],
                'batches.*.budget_limit' => ['nullable', 'integer', 'min:0'],
                'batches.*.reasons' => ['nullable', 'array'],
                'batches.*.reasons.*' => ['required', 'string'],
                'batches.*.summary' => ['nullable', 'array'],
                'batches.*.is_withdrawn' => ['sometimes', 'boolean'],
                'batches.*.batch_created_at' => ['nullable', 'date'],

                'companies' => ['nullable', 'array'],
                'companies.*.lead_key' => ['required', 'string', 'max:128'],
                'companies.*.primary_batch_key' => ['required', 'string', 'max:64'],
                'companies.*.batch_keys' => ['required', 'array', 'min:1'],
                'companies.*.batch_keys.*' => ['required', 'string', 'max:64'],
                'companies.*.sub_id' => ['nullable', 'string', 'max:64'],
                'companies.*.company_name' => ['required', 'string', 'max:255'],
                'companies.*.cn_name' => ['nullable', 'string', 'max:255'],
                'companies.*.en_name' => ['nullable', 'string', 'max:255'],
                'companies.*.origin_shop_en' => ['nullable', 'string', 'max:255'],
                'companies.*.address' => ['nullable', 'string', 'max:500'],
                'companies.*.match_tier' => ['required', 'string', Rule::in(LeadRadarCompany::MATCH_TIERS)],
                'companies.*.tier_label' => ['required', 'string', 'max:64'],
                'companies.*.member_level' => ['required', 'string', 'max:32'],
                'companies.*.member_display' => ['required', 'string', 'max:64'],
                'companies.*.member_filter_tag' => ['required', 'string', Rule::in(LeadRadarCompany::MEMBER_FILTER_TAGS)],
                'companies.*.sector' => ['nullable', 'string', 'max:64'],
                'companies.*.commodity' => ['required', 'string', 'max:64'],
                'companies.*.role_type' => ['required', 'string', Rule::in(LeadRadarCompany::ROLE_TYPES)],
                'companies.*.roles_label' => ['required', 'string', 'max:64'],
                'companies.*.recommend_product' => ['required', 'string', 'max:64'],
                'companies.*.chain_label' => ['required', 'string', 'max:64'],
                'companies.*.hold_for_contact' => ['required', 'boolean'],
                'companies.*.has_attention' => ['required', 'boolean'],
                'companies.*.review_method' => ['nullable', 'string', 'max:64'],
                'companies.*.matched_product' => ['nullable', 'string', 'max:500'],
                'companies.*.follow_advice' => ['nullable', 'string'],
                'companies.*.group_siblings' => ['nullable', 'array'],
                'companies.*.group_siblings.*' => ['required', 'string'],
                'companies.*.material_relations' => ['nullable', 'array'],
                'companies.*.material_relations.*' => ['array'],
                'companies.*.material_relations.*.evidence_grade' => ['nullable', 'string', 'max:32'],
                'companies.*.material_relations.*.product_cn' => ['nullable', 'string', 'max:255'],
                'companies.*.material_relations.*.material' => ['nullable', 'string', 'max:255'],
                'companies.*.material_relations.*.supply_mode' => ['nullable', 'string', 'max:64'],
                'companies.*.phones' => ['present', 'array'],
                'companies.*.phones.*' => ['array'],
                'companies.*.phones.*.number' => ['required', 'string', 'max:64'],
                'companies.*.phones.*.is_mobile' => ['required', 'boolean'],
                'companies.*.phones.*.kind_label' => ['nullable', 'string', 'max:64'],
                'companies.*.phones.*.usage' => ['nullable', 'string', 'max:128'],
                'companies.*.phones.*.proof_keys' => ['nullable', 'array'],
                'companies.*.phones.*.proof_keys.*' => ['required', 'string'],
                'companies.*.phones.*.url' => ['nullable', 'string', 'max:1000'],
                'companies.*.phones.*.snippet' => ['nullable', 'string'],
                'companies.*.emails' => ['nullable', 'array'],
                'companies.*.emails.*' => ['array'],
                'companies.*.emails.*.email' => ['required', 'string', 'max:255'],
                'companies.*.emails.*.usage' => ['nullable', 'string', 'max:128'],
                'companies.*.emails.*.attribution' => ['nullable', 'string', 'max:255'],
                'companies.*.emails.*.url' => ['nullable', 'string', 'max:1000'],
                'companies.*.emails.*.snippet' => ['nullable', 'string'],
                'companies.*.tel_pitch' => ['required', 'string'],
                'companies.*.wx_pitch' => ['required', 'string', 'max:120'],
                'companies.*.evidence_links' => ['nullable', 'array'],
                'companies.*.evidence_links.*' => ['array'],
                'companies.*.evidence_links.*.label' => ['required', 'string', 'max:128'],
                'companies.*.evidence_links.*.url' => ['required', 'string', 'max:1000'],
                'companies.*.search_text' => ['required', 'string'],
                'companies.*.sort_priority' => ['required', 'integer'],

                'pending' => ['nullable', 'array'],
                'pending.*.batch_key' => ['required', 'string', 'max:64'],
                'pending.*.sub_id' => ['required', 'string', 'max:64'],
                'pending.*.shop_en' => ['required', 'string', 'max:255'],
                'pending.*.shop_url' => ['nullable', 'string', 'max:500'],
                'pending.*.commodity' => ['nullable', 'string', 'max:64'],
                'pending.*.member_level' => ['nullable', 'string', 'max:32'],
                'pending.*.reason' => ['nullable', 'string'],
                'pending.*.checked_date' => ['nullable', 'string', 'max:32'],
                'pending.*.retry_date' => ['nullable', 'string', 'max:32'],
                'pending.*.checked_urls' => ['nullable', 'array'],
                'pending.*.checked_urls.*' => ['required', 'string'],

                'withdraw_batches' => ['nullable', 'array'],
                'withdraw_batches.*' => ['required', 'string', 'max:64'],
            ],
            'edit' => [
                'call_status' => ['required', 'string', Rule::in(LeadRadarCompany::CALL_STATUSES)],
            ],
            default => [],
        };
    }

    /**
     * 补充校验分片序号与总分片数的合法关系。
     *
     * @param Validator $validator
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->actionMethod() !== 'add') {
                return;
            }

            $chunkIndex = $this->input('chunk_index');
            $chunksTotal = $this->input('chunks_total');
            if ($chunkIndex !== null && $chunksTotal !== null && (int) $chunkIndex >= (int) $chunksTotal) {
                $validator->errors()->add('chunk_index', '分片序号必须小于总分片数');
            }
        });
    }

    /**
     * 获取获客雷达接口字段别名。
     *
     * @return array
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function attributes(): array
    {
        return [
            'mode' => '查看视图模式',
            'date' => '新增统计日期',
            'batch' => '获客批次标识',
            'source' => '雷达源标识',
            'batches' => '批次列表',
            'companies' => '企业列表',
            'pending' => '待核实候选列表',
            'withdraw_batches' => '待撤回批次列表',
            'call_status' => '外呼跟进状态',
        ];
    }

    /**
     * 获取岛主管理接口校验后的视图模式（未传时默认为 day）。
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
     * 获取岛主管理接口校验后的按日筛选日期（未传时为 null）。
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

    /**
     * 获取岛主管理接口校验后的单批次筛选键（未传时为 null）。
     *
     * @return string|null
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function batchKey(): ?string
    {
        $batch = $this->validated('batch');

        return is_string($batch) && $batch !== '' ? $batch : null;
    }
}
