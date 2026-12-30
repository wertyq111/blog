<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 创建获客雷达跨批去重企业主表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function up(): void
    {
        Schema::create('lead_radar_companies', function (Blueprint $table) {
            $table->id()->comment('主键ID');
            $table->string('source', 32)->comment('雷达源标识');
            $table->string('lead_key', 128)->comment('规范化去重主键');
            $table->string('primary_batch_key', 64)->comment('首次入库批次标识');
            $table->json('batch_keys_json')->comment('关联出现过的批次标识列表');
            $table->string('sub_id', 64)->nullable()->comment('店铺子域名/线索编号');
            $table->string('company_name', 255)->comment('外呼核对主名称');
            $table->string('cn_name', 255)->nullable()->comment('中文主体名称');
            $table->string('en_name', 255)->nullable()->comment('英文企业名称');
            $table->string('origin_shop_en', 255)->nullable()->comment('原始店铺英文名');
            $table->string('address', 500)->nullable()->comment('企业地址');
            $table->string('match_tier', 16)->comment('匹配等级（A/B/C/legacy）');
            $table->string('tier_label', 64)->comment('匹配等级展示文案');
            $table->string('member_level', 32)->comment('会员等级（钻石/金牌/未知）');
            $table->string('member_display', 64)->comment('会员等级防误导展示文案');
            $table->string('member_filter_tag', 24)->comment('会员筛选标签（vip/pending_vip/normal）');
            $table->string('sector', 64)->nullable()->comment('行业板块');
            $table->string('commodity', 64)->comment('大宗品种');
            $table->string('role_type', 24)->comment('产业链角色类型（downstream/upstream）');
            $table->string('roles_label', 64)->comment('产业链角色展示文案');
            $table->string('recommend_product', 64)->comment('主推产品');
            $table->string('chain_label', 64)->comment('用料链条分级文案');
            $table->boolean('hold_for_contact')->default(false)->comment('是否暂缓外呼');
            $table->boolean('has_attention')->default(false)->comment('是否需重点核对关注');
            $table->string('review_method', 64)->nullable()->comment('复核方式');
            $table->string('matched_product', 500)->nullable()->comment('匹配产品依据');
            $table->text('follow_advice')->nullable()->comment('跟进建议');
            $table->json('group_siblings_json')->nullable()->comment('集团关联防撞单企业名列表');
            $table->json('material_relations_json')->nullable()->comment('V3.7 用料反推关系列表');
            $table->json('phones_json')->comment('已核实电话列表');
            $table->json('emails_json')->nullable()->comment('V3.6 已核实业务邮箱列表');
            $table->text('tel_pitch')->comment('电销/前台转接破冰话术');
            $table->string('wx_pitch', 120)->comment('手机号加微话术');
            $table->json('evidence_links_json')->nullable()->comment('溯源证据外链列表');
            $table->text('search_text')->comment('预拼接小写全文检索串');
            $table->integer('sort_priority')->default(0)->comment('预计算排序权重（越大越靠前）');
            $table->string('call_status', 24)->default('new')->comment('权威外呼状态（new/connected/recheck/invalid）');
            $table->unsignedBigInteger('status_updated_by')->nullable()->comment('外呼状态最后操作人ID');
            $table->timestamp('status_updated_at')->nullable()->comment('外呼状态最后更新时间');
            $table->timestamps();

            $table->unique(['source', 'lead_key'], 'uk_source_lead');
            $table->index(['source', 'match_tier'], 'idx_source_tier');
            $table->index(['source', 'commodity'], 'idx_source_commodity');
        });
    }

    /**
     * 回滚获客雷达跨批去重企业主表。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_radar_companies');
    }
};
