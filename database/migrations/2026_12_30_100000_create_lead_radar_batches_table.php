<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建获客雷达批次元数据表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function up(): void
    {
        Schema::create('lead_radar_batches', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('source', 32)->comment('雷达源标识（如 mic-radar / ppi-radar）');
            $table->string('batch_key', 64)->comment('批次唯一标识');
            $table->string('title', 191)->comment('批次展示标题');
            $table->string('origin_source', 64)->comment('数据来源分类（正式获客/历史快照复核/旧库/盲测归档）');
            $table->string('mode', 32)->comment('运行模式（sales/offline/history/legacy）');
            $table->unsignedInteger('target_count')->default(0)->comment('目标家数');
            $table->unsignedInteger('delivered_count')->default(0)->comment('交付家数');
            $table->unsignedInteger('contactable_count')->default(0)->comment('可直接外呼家数');
            $table->unsignedInteger('hold_count')->default(0)->comment('暂缓外呼家数');
            $table->unsignedInteger('shortfall_count')->default(0)->comment('缺口家数');
            $table->unsignedInteger('budget_used')->nullable()->comment('已消耗预算');
            $table->unsignedInteger('budget_limit')->nullable()->comment('预算上限');
            $table->json('reasons_json')->nullable()->comment('选品与调度理由数组');
            $table->json('summary_json')->nullable()->comment('完整 summary.json 扩展快照');
            $table->boolean('is_withdrawn')->default(false)->comment('是否已撤回隐藏');
            $table->timestamp('batch_created_at')->nullable()->comment('批次创建时间');
            $table->timestamps();

            $table->unique(['source', 'batch_key'], 'uk_source_batch');
        });
    }

    /**
     * 回滚获客雷达批次元数据表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_batches');
    }
};
