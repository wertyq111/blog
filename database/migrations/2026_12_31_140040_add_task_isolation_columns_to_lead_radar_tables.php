<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 为既有获客雷达批次、企业与待核实表无损增加任务关联、私有隔离与分片确认字段。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::table('lead_radar_batches', function (Blueprint $table) {
            $table->string('task_id', 120)->nullable()->after('batch_key')->comment('关联智能获客任务编号');
            $table->string('visibility', 16)->default('public')->after('mode')->comment('可见范围（public/private）');
            $table->text('shortfall_reason')->nullable()->after('shortfall_count')->comment('缺口原因说明');
            $table->unsignedInteger('sync_chunks_total')->nullable()->after('is_withdrawn')->comment('同步总分片数');
            $table->json('sync_chunks_acked_json')->nullable()->after('sync_chunks_total')->comment('已确认同步分片序号列表');

            $table->index('task_id', 'idx_batches_task_id');
            $table->index(['source', 'visibility'], 'idx_batches_source_visibility');
        });

        Schema::table('lead_radar_companies', function (Blueprint $table) {
            $table->string('visibility', 16)->default('public')->after('primary_batch_key')->comment('可见范围（public/private）');
            $table->index(['source', 'visibility'], 'idx_companies_source_visibility');
        });

        Schema::table('lead_radar_pending', function (Blueprint $table) {
            $table->string('visibility', 16)->default('public')->after('batch_key')->comment('可见范围（public/private）');
            $table->index(['source', 'visibility'], 'idx_pending_source_visibility');
        });
    }

    /**
     * 回滚获客雷达任务关联与私有隔离字段。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::table('lead_radar_pending', function (Blueprint $table) {
            $table->dropIndex('idx_pending_source_visibility');
            $table->dropColumn('visibility');
        });

        Schema::table('lead_radar_companies', function (Blueprint $table) {
            $table->dropIndex('idx_companies_source_visibility');
            $table->dropColumn('visibility');
        });

        Schema::table('lead_radar_batches', function (Blueprint $table) {
            $table->dropIndex('idx_batches_task_id');
            $table->dropIndex('idx_batches_source_visibility');
            $table->dropColumn([
                'task_id',
                'visibility',
                'shortfall_reason',
                'sync_chunks_total',
                'sync_chunks_acked_json',
            ]);
        });
    }
};
