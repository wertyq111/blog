<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建智能获客操作审计日志表（严格禁存明文密钥）。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::create('lead_radar_audit_logs', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->unsignedBigInteger('actor_id')->nullable()->index()->comment('操作人用户ID');
            $table->string('actor_name', 120)->nullable()->comment('操作人用户名');
            $table->string('action', 64)->index()->comment('审计动作编码');
            $table->string('target_type', 64)->comment('目标资源类型');
            $table->string('target_id', 120)->nullable()->index()->comment('目标资源标识');
            $table->string('owner_type', 24)->nullable()->comment('关联费用归属');
            $table->json('before_json')->nullable()->comment('变更前脱敏快照');
            $table->json('after_json')->nullable()->comment('变更后脱敏快照');
            $table->string('ip_address', 64)->nullable()->comment('请求来源 IP');
            $table->string('user_agent', 500)->nullable()->comment('请求客户端标识');
            $table->timestamp('created_at')->nullable()->index()->comment('审计记录时间');
        });
    }

    /**
     * 回滚智能获客操作审计日志表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_audit_logs');
    }
};
