<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 新增「智能获客」后台菜单及细粒度操作权限节点并授权给管理员角色。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        $rootId = $this->upsertMenu('/lead-acquisition', [
            'pid' => 0,
            'title' => '智能获客',
            'icon' => 'el-icon-aim',
            'component' => '',
            'target' => '_self',
            'permission' => 'radar:view',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '智能获客中心',
            'sort' => 85,
        ]);

        $overviewId = $this->upsertMenu('/lead-acquisition/overview', [
            'pid' => $rootId,
            'title' => '获客概览',
            'icon' => 'el-icon-data-analysis',
            'component' => '/lead-acquisition/overview/index',
            'target' => '_self',
            'permission' => 'radar:view',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '获客指标与服务运行概览',
            'sort' => 10,
        ]);

        $createId = $this->upsertMenu('/lead-acquisition/create', [
            'pid' => $rootId,
            'title' => '发起获客',
            'icon' => 'el-icon-position',
            'component' => '/lead-acquisition/create/index',
            'target' => '_self',
            'permission' => 'radar:task',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '自然语言解析与手动发起获客任务',
            'sort' => 20,
        ]);

        $tasksId = $this->upsertMenu('/lead-acquisition/tasks', [
            'pid' => $rootId,
            'title' => '任务中心',
            'icon' => 'el-icon-tickets',
            'component' => '/lead-acquisition/tasks/index',
            'target' => '_self',
            'permission' => 'radar:view',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '远端获客任务进度、控制、补同步与报告下载',
            'sort' => 30,
        ]);

        $radarId = $this->upsertMenu('/lead-acquisition/radar', [
            'pid' => $rootId,
            'title' => '获客雷达',
            'icon' => 'el-icon-discover',
            'component' => '/lead-acquisition/radar/index',
            'target' => '_self',
            'permission' => 'radar:view',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '批次企业卡片、待核实候选池与外呼跟进管理',
            'sort' => 40,
        ]);

        $usageId = $this->upsertMenu('/lead-acquisition/usage', [
            'pid' => $rootId,
            'title' => '用量与成本',
            'icon' => 'el-icon-coin',
            'component' => '/lead-acquisition/usage/index',
            'target' => '_self',
            'permission' => 'radar:usage',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '搜索与模型消耗明细及汇总',
            'sort' => 50,
        ]);

        $accountsId = $this->upsertMenu('/lead-acquisition/accounts', [
            'pid' => $rootId,
            'title' => 'API 密钥管理',
            'icon' => 'el-icon-key',
            'component' => '/lead-acquisition/accounts/index',
            'target' => '_self',
            'permission' => 'radar:keys',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '个人与公司服务凭证、密钥验证及轮换管理',
            'sort' => 60,
        ]);

        $settingsId = $this->upsertMenu('/lead-acquisition/settings', [
            'pid' => $rootId,
            'title' => '获客设置',
            'icon' => 'el-icon-setting',
            'component' => '/lead-acquisition/settings/index',
            'target' => '_self',
            'permission' => 'radar:settings',
            'type' => 0,
            'status' => 1,
            'hide' => 0,
            'note' => '费用归属切换、每日预算与只读模型配置',
            'sort' => 70,
        ]);

        $controlNodeId = $this->upsertPermissionNode($tasksId, 'radar:control', '任务控制', 10);
        $reportNodeId = $this->upsertPermissionNode($tasksId, 'radar:report', '下载任务报告', 20);

        $this->grantToAdminRoles([
            $rootId,
            $overviewId,
            $createId,
            $tasksId,
            $radarId,
            $usageId,
            $accountsId,
            $settingsId,
            $controlNodeId,
            $reportNodeId,
        ]);
    }

    /**
     * 回滚「智能获客」后台菜单与细粒度权限节点。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        $menuPaths = [
            '/lead-acquisition',
            '/lead-acquisition/overview',
            '/lead-acquisition/create',
            '/lead-acquisition/tasks',
            '/lead-acquisition/radar',
            '/lead-acquisition/usage',
            '/lead-acquisition/accounts',
            '/lead-acquisition/settings',
        ];

        $ids = DB::table('menus')
            ->whereIn('path', $menuPaths)
            ->orWhereIn('permission', ['radar:control', 'radar:report'])
            ->pluck('id')
            ->all();

        if (! $ids) {
            return;
        }

        if (Schema::hasTable('role_menu')) {
            DB::table('role_menu')->whereIn('menu_id', $ids)->delete();
        }
        DB::table('menus')->whereIn('id', $ids)->delete();
    }

    /**
     * 幂等创建或更新侧边栏菜单项。
     *
     * @param string $path
     * @param array $data
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function upsertMenu(string $path, array $data): int
    {
        $now = time();
        $existing = DB::table('menus')
            ->where('path', $path)
            ->where('type', 0)
            ->first();

        $payload = array_merge($data, [
            'path' => $path,
            'update_user' => 0,
            'updated_at' => $now,
            'deleted_at' => 0,
        ]);

        if ($existing) {
            DB::table('menus')->where('id', $existing->id)->update($payload);

            return (int) $existing->id;
        }

        return (int) DB::table('menus')->insertGetId(array_merge($payload, [
            'create_user' => 0,
            'created_at' => $now,
        ]));
    }

    /**
     * 幂等创建或更新细粒度操作权限节点（type=1）。
     *
     * @param int $pid
     * @param string $permission
     * @param string $title
     * @param int $sort
     * @return int
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function upsertPermissionNode(int $pid, string $permission, string $title, int $sort): int
    {
        $now = time();
        $existing = DB::table('menus')
            ->where('permission', $permission)
            ->where('type', 1)
            ->first();

        $payload = [
            'pid' => $pid,
            'title' => $title,
            'icon' => '',
            'path' => '',
            'component' => '',
            'target' => '_self',
            'permission' => $permission,
            'type' => 1,
            'status' => 1,
            'hide' => 1,
            'note' => '',
            'sort' => $sort,
            'update_user' => 0,
            'updated_at' => $now,
            'deleted_at' => 0,
        ];

        if ($existing) {
            DB::table('menus')->where('id', $existing->id)->update($payload);

            return (int) $existing->id;
        }

        return (int) DB::table('menus')->insertGetId(array_merge($payload, [
            'create_user' => 0,
            'created_at' => $now,
        ]));
    }

    /**
     * 将菜单和权限节点授予超级管理员与管理员角色。
     *
     * @param array<int, int> $menuIds
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function grantToAdminRoles(array $menuIds): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_menu')) {
            return;
        }

        $roleIds = DB::table('roles')
            ->whereIn('code', ['super', 'admin'])
            ->pluck('id')
            ->all();

        if (! $roleIds) {
            return;
        }

        foreach ($roleIds as $roleId) {
            foreach ($menuIds as $menuId) {
                $exists = DB::table('role_menu')
                    ->where('role_id', $roleId)
                    ->where('menu_id', $menuId)
                    ->exists();

                if (! $exists) {
                    DB::table('role_menu')->insert([
                        'role_id' => $roleId,
                        'menu_id' => $menuId,
                    ]);
                }
            }
        }
    }
};
