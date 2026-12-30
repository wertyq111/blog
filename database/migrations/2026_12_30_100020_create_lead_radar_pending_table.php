<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建获客雷达单批待核实候选池表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function up(): void
    {
        Schema::create('lead_radar_pending', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('source', 32)->comment('雷达源标识');
            $table->string('batch_key', 64)->comment('所属批次标识');
            $table->string('sub_id', 64)->comment('店铺子域名/线索编号');
            $table->string('shop_en', 255)->comment('店铺英文名称');
            $table->string('shop_url', 500)->nullable()->comment('原始店铺链接');
            $table->string('commodity', 64)->nullable()->comment('关联大宗品种');
            $table->string('member_level', 32)->nullable()->comment('会员等级');
            $table->text('reason')->nullable()->comment('待核实/待补查原因');
            $table->string('checked_date', 32)->nullable()->comment('核查日期');
            $table->string('retry_date', 32)->nullable()->comment('建议复查日期');
            $table->json('checked_urls_json')->nullable()->comment('已核查链接列表');
            $table->timestamps();

            $table->unique(['source', 'batch_key', 'sub_id'], 'uk_source_batch_sub');
        });
    }

    /**
     * 回滚获客雷达单批待核实候选池表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_pending');
    }
};
