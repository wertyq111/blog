<?php

namespace App\Models\Admin;

use App\Models\User\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeadRadarTask extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_DECIDING = 'deciding';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    /** @var array<int, string> */
    public const VALID_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_DECIDING,
        self::STATUS_PAUSED,
        self::STATUS_COMPLETED,
        self::STATUS_PARTIAL,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    /** @var array<int, string> */
    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_PARTIAL,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    /** @var array<int, string> */
    public const ACTIVE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_DECIDING,
        self::STATUS_PAUSED,
    ];

    public const SYNC_NOT_READY = 'not_ready';
    public const SYNC_PENDING = 'pending';
    public const SYNC_SYNCING = 'syncing';
    public const SYNC_SYNCED = 'synced';
    public const SYNC_FAILED = 'failed';

    public const VISIBILITY_PRIVATE = 'private';
    public const VISIBILITY_PUBLIC = 'public';

    /** @var string */
    protected $table = 'lead_radar_tasks';

    /** @var array<int, string> */
    protected $fillable = [
        'task_id',
        'run_id',
        'batch_key',
        'source',
        'mode',
        'params_json',
        'account_owner',
        'decision_mode',
        'visibility',
        'parse_id',
        'created_by',
        'status',
        'sync_status',
        'current_stage',
        'discovered_count',
        'history_duplicate_count',
        'verified_count',
        'effective_new_count',
        'pending_count',
        'target_count',
        'budget_used',
        'budget_limit',
        'shortfall_reason',
        'pause_reason',
        'error_message',
        'last_event_seq',
        'usage_summary_json',
        'account_binding_json',
        'sync_chunks_total',
        'sync_chunks_acked_json',
        'owner_frozen',
        'report_available',
        'report_filename',
        'started_at',
        'finished_at',
        'synced_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'params_json' => 'array',
        'created_by' => 'integer',
        'discovered_count' => 'integer',
        'history_duplicate_count' => 'integer',
        'verified_count' => 'integer',
        'effective_new_count' => 'integer',
        'pending_count' => 'integer',
        'target_count' => 'integer',
        'budget_used' => 'integer',
        'budget_limit' => 'integer',
        'last_event_seq' => 'integer',
        'usage_summary_json' => 'array',
        'account_binding_json' => 'array',
        'sync_chunks_total' => 'integer',
        'sync_chunks_acked_json' => 'array',
        'owner_frozen' => 'boolean',
        'report_available' => 'boolean',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    /**
     * 判断当前任务是否已进入不可逆终态。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isTerminal(): bool
    {
        return in_array((string) $this->status, self::TERMINAL_STATUSES, true);
    }

    /**
     * 关联任务事件流。
     *
     * @return HasMany
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function events(): HasMany
    {
        return $this->hasMany(LeadRadarTaskEvent::class, 'task_id', 'task_id')->orderBy('seq');
    }

    /**
     * 关联任务用量明细记录。
     *
     * @return HasMany
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(LeadRadarUsage::class, 'task_id', 'task_id');
    }

    /**
     * 关联任务发起人。
     *
     * @return BelongsTo
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 统一按应用时区格式化序列化日期字符串。
     *
     * @param DateTimeInterface $date
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
