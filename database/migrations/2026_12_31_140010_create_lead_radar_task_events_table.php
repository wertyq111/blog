<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建智能获客任务事件日志表（按 task_id + seq 幂等去重）。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::create('lead_radar_task_events', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('task_id', 120)->index()->comment('所属任务编号');
            $table->unsignedInteger('seq')->comment('任务内严格递增事件序号');
            $table->string('event_type', 64)->comment('事件类型');
            $table->string('stage', 64)->nullable()->comment('所处执行阶段');
            $table->text('summary')->comment('可审计事件摘要');
            $table->json('payload_json')->nullable()->comment('结构化事件载荷');
            $table->timestamp('event_created_at')->nullable()->comment('远端事件发生时间');
            $table->timestamps();

            $table->unique(['task_id', 'seq'], 'uk_task_event_seq');
        });
    }

    /**
     * 回滚智能获客任务事件日志表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_task_events');
    }
};
