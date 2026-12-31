<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarCompany extends Model
{
    public const STATUS_NEW = 'new';
    public const STATUS_CONNECTED = 'connected';
    public const STATUS_RECHECK = 'recheck';
    public const STATUS_INVALID = 'invalid';

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_PRIVATE = 'private';

    /** @var array<int, string> */
    public const CALL_STATUSES = [
        self::STATUS_NEW,
        self::STATUS_CONNECTED,
        self::STATUS_RECHECK,
        self::STATUS_INVALID,
    ];

    /** @var array<int, string> */
    public const MATCH_TIERS = ['A', 'B', 'C', 'legacy'];

    /** @var array<int, string> */
    public const MEMBER_FILTER_TAGS = ['vip', 'pending_vip', 'normal'];

    /** @var array<int, string> */
    public const ROLE_TYPES = ['downstream', 'upstream'];

    /** @var string */
    protected $table = 'lead_radar_companies';

    /** @var array<int, string> */
    protected $fillable = [
        'source',
        'lead_key',
        'primary_batch_key',
        'visibility',
        'first_formal_date',
        'batch_keys_json',
        'sub_id',
        'company_name',
        'cn_name',
        'en_name',
        'origin_shop_en',
        'address',
        'match_tier',
        'tier_label',
        'member_level',
        'member_display',
        'member_filter_tag',
        'sector',
        'commodity',
        'role_type',
        'roles_label',
        'recommend_product',
        'chain_label',
        'hold_for_contact',
        'has_attention',
        'review_method',
        'matched_product',
        'follow_advice',
        'group_siblings_json',
        'material_relations_json',
        'phones_json',
        'emails_json',
        'tel_pitch',
        'wx_pitch',
        'evidence_links_json',
        'search_text',
        'sort_priority',
        'call_status',
        'status_updated_by',
        'status_updated_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'first_formal_date' => 'date:Y-m-d',
        'batch_keys_json' => 'array',
        'hold_for_contact' => 'boolean',
        'has_attention' => 'boolean',
        'group_siblings_json' => 'array',
        'material_relations_json' => 'array',
        'phones_json' => 'array',
        'emails_json' => 'array',
        'evidence_links_json' => 'array',
        'sort_priority' => 'integer',
        'status_updated_by' => 'integer',
        'status_updated_at' => 'datetime',
    ];

    /**
     * 判断企业线索是否处于私有隔离状态。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isPrivate(): bool
    {
        return ($this->visibility ?? self::VISIBILITY_PUBLIC) === self::VISIBILITY_PRIVATE;
    }

    /**
     * 统一按应用时区格式化序列化日期字符串。
     *
     * @param DateTimeInterface $date
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
