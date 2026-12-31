<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建智能获客用量与费用明细账本表（按 usage_id 幂等归集）。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::create('lead_radar_usage', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('usage_id', 120)->unique()->comment('全局唯一用量记录编号');
            $table->string('task_id', 120)->nullable()->index()->comment('关联任务编号');
            $table->string('parse_id', 120)->nullable()->index()->comment('关联自然语言解析编号');
            $table->string('provider', 32)->index()->comment('服务商标识（tavily/serper/deepseek/siliconflow）');
            $table->string('owner_type', 24)->index()->comment('费用归属（personal/company）');
            $table->string('account_id', 120)->nullable()->index()->comment('账户引用编号');
            $table->unsignedInteger('key_version')->nullable()->comment('调用时账户密钥版本');
            $table->string('stage', 64)->comment('调用阶段');
            $table->string('model', 120)->nullable()->comment('推理模型标识');
            $table->unsignedInteger('request_count')->default(0)->comment('请求次数');
            $table->decimal('provider_credits_used', 14, 4)->nullable()->comment('服务商实际扣除额度（未知保持 NULL）');
            $table->unsignedBigInteger('input_tokens')->default(0)->comment('模型输入 Token 数');
            $table->unsignedBigInteger('output_tokens')->default(0)->comment('模型输出 Token 数');
            $table->unsignedInteger('latency_ms')->nullable()->comment('请求耗时（毫秒）');
            $table->string('status', 32)->default('ok')->comment('调用状态（ok/failed/timeout_unreconciled）');
            $table->string('reconciliation_status', 32)->default('confirmed')->comment('对账状态（confirmed/pending_reconcile）');
            $table->string('error_code', 64)->nullable()->comment('错误码');
            $table->string('provider_request_id', 191)->nullable()->comment('服务商请求编号');
            $table->decimal('estimated_cost', 14, 6)->nullable()->comment('估算费用（未知保持 NULL）');
            $table->string('cost_currency', 16)->nullable()->comment('费用币种');
            $table->string('pricing_basis', 191)->nullable()->comment('计价依据说明');
            $table->timestamp('recorded_at')->nullable()->index()->comment('用量记录发生时间');
            $table->timestamps();
        });
    }

    /**
     * 回滚智能获客用量账本表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_usage');
    }
};
