<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建智能获客任务本地展示与状态副本表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::create('lead_radar_tasks', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('task_id', 120)->unique()->comment('全局唯一任务编号');
            $table->string('run_id', 120)->nullable()->index()->comment('113 固定执行编号');
            $table->string('batch_key', 64)->nullable()->index()->comment('同步完成后关联的获客批次标识');
            $table->string('source', 32)->default('mic-radar')->comment('雷达源标识');
            $table->string('mode', 32)->comment('获客执行模式');
            $table->json('params_json')->comment('经校验的任务业务参数快照');
            $table->string('account_owner', 24)->nullable()->index()->comment('服务端绑定的费用归属（personal/company）');
            $table->string('decision_mode', 24)->default('program')->comment('决策模式（program/deepseek）');
            $table->string('visibility', 16)->default('private')->index()->comment('可见范围（private/public）');
            $table->string('parse_id', 120)->nullable()->index()->comment('关联的自然语言解析编号');
            $table->unsignedBigInteger('created_by')->nullable()->index()->comment('发起人用户ID');
            $table->string('status', 24)->default('queued')->index()->comment('业务执行状态');
            $table->string('sync_status', 24)->default('not_ready')->index()->comment('结果同步状态');
            $table->string('current_stage', 64)->nullable()->comment('当前执行阶段');
            $table->unsignedInteger('discovered_count')->default(0)->comment('发现企业数');
            $table->unsignedInteger('history_duplicate_count')->default(0)->comment('历史重复数');
            $table->unsignedInteger('verified_count')->default(0)->comment('已核验数');
            $table->unsignedInteger('effective_new_count')->default(0)->comment('有效新增数');
            $table->unsignedInteger('pending_count')->default(0)->comment('待核实数');
            $table->unsignedInteger('target_count')->default(0)->comment('目标有效新增数');
            $table->unsignedInteger('budget_used')->default(0)->comment('已消耗搜索预算');
            $table->unsignedInteger('budget_limit')->default(0)->comment('搜索预算上限');
            $table->text('shortfall_reason')->nullable()->comment('未达目标缺口原因');
            $table->text('pause_reason')->nullable()->comment('暂停原因');
            $table->text('error_message')->nullable()->comment('异常信息摘要');
            $table->unsignedInteger('last_event_seq')->default(0)->comment('已同步最大事件序号');
            $table->json('usage_summary_json')->nullable()->comment('用量汇总快照');
            $table->json('account_binding_json')->nullable()->comment('绑定的脱敏账户版本快照');
            $table->unsignedInteger('sync_chunks_total')->nullable()->comment('同步总分片数');
            $table->json('sync_chunks_acked_json')->nullable()->comment('已确认同步分片序号列表');
            $table->boolean('owner_frozen')->default(false)->comment('是否因费用归属切换而冻结');
            $table->boolean('report_available')->default(false)->comment('是否可下载授权报告');
            $table->string('report_filename', 191)->nullable()->comment('报告文件名');
            $table->timestamp('started_at')->nullable()->comment('开始执行时间');
            $table->timestamp('finished_at')->nullable()->comment('结束执行时间');
            $table->timestamp('synced_at')->nullable()->comment('同步完成时间');
            $table->timestamps();
        });
    }

    /**
     * 回滚智能获客任务表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_tasks');
    }
};
