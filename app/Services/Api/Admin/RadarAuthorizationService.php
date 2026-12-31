<?php

namespace App\Services\Api\Admin;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RadarAuthorizationService
{
    public const PERM_VIEW = 'radar:view';
    public const PERM_TASK = 'radar:task';
    public const PERM_CONTROL = 'radar:control';
    public const PERM_REPORT = 'radar:report';
    public const PERM_USAGE = 'radar:usage';
    public const PERM_KEYS = 'radar:keys';
    public const PERM_SETTINGS = 'radar:settings';

    /** @var array<int, string> */
    public const ALL_PERMISSIONS = [
        self::PERM_VIEW,
        self::PERM_TASK,
        self::PERM_CONTROL,
        self::PERM_REPORT,
        self::PERM_USAGE,
        self::PERM_KEYS,
        self::PERM_SETTINGS,
    ];

    /**
     * 判断指定用户是否具备超级管理员（岛主）角色。
     *
     * @param User $user
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isSuperAdmin(User $user): bool
    {
        return $user->roles()->where('code', 'super')->exists();
    }

    /**
     * 查询用户实际获授的获客权限标识集合（默认拒绝，仅统计有效未删除的角色与菜单节点）。
     *
     * @param User $user
     * @return array<int, string>
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function resolveGrantedPermissions(User $user): array
    {
        if ($this->isSuperAdmin($user)) {
            return self::ALL_PERMISSIONS;
        }

        if (! Schema::hasTable('user_role') || ! Schema::hasTable('roles') || ! Schema::hasTable('role_menu') || ! Schema::hasTable('menus')) {
            return [];
        }

        return DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->join('role_menu', 'role_menu.role_id', '=', 'roles.id')
            ->join('menus', 'menus.id', '=', 'role_menu.menu_id')
            ->where('user_role.user_id', $user->id)
            ->where('roles.deleted_at', 0)
            ->where('menus.deleted_at', 0)
            ->where('menus.status', 1)
            ->whereNotNull('menus.permission')
            ->where('menus.permission', '!=', '')
            ->distinct()
            ->pluck('menus.permission')
            ->map(static fn ($permission): string => (string) $permission)
            ->values()
            ->all();
    }

    /**
     * 判断用户是否拥有指定单个获客权限。
     *
     * @param User $user
     * @param string $permission
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function hasPermission(User $user, string $permission): bool
    {
        return $this->hasAnyPermission($user, [$permission]);
    }

    /**
     * 判断用户是否满足所需权限集合中的任意一项。
     *
     * @param User $user
     * @param array<int, string> $requiredPermissions
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function hasAnyPermission(User $user, array $requiredPermissions): bool
    {
        if ($requiredPermissions === []) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $granted = $this->resolveGrantedPermissions($user);
        foreach ($requiredPermissions as $required) {
            if (in_array($required, $granted, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断通过后台 JWT 登录的用户是否具备调用结果同步接口的权限。
     *
     * @param User $user
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function canSyncViaJwt(User $user): bool
    {
        return $this->hasAnyPermission($user, [
            self::PERM_CONTROL,
            self::PERM_KEYS,
            self::PERM_TASK,
        ]);
    }
}
