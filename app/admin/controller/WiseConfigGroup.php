<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\traits\WiseConfigTrait;
use wise\config\model\ConfigModel;
use wise\operationlog\attribute\OperationLog;

/**
 * 配置分组管理控制器
 *
 * 路由: admin/wise_config/group/*
 * 实际使用 admin/wise_config/renameGroup 等旧路由（通过路由映射保持兼容）
 */
class WiseConfigGroup extends BaseController
{
    use WiseConfigTrait;

    protected function _initialize()
    {
        $this->initWiseConfig();
    }

    /**
     * 重命名分组
     */
    #[OperationLog(template: '重命名配置分组 {old_group} → {new_group}', level: 'WARNING')]
    public function renameGroup()
    {
        $namespace  = $this->request->post('namespace', 'default');
        $oldGroup   = $this->request->post('old_group', '');
        $newGroup   = $this->request->post('new_group', '');

        if (empty($oldGroup) || empty($newGroup)) {
            return $this->error('分组名不能为空');
        }
        if ($oldGroup === $newGroup) {
            return $this->success('分组名未变化');
        }

        $query = ConfigModel::where('namespace', $namespace)->where('group', $oldGroup);
        $hasPrivate = ConfigModel::where('namespace', $namespace)
            ->where('group', $oldGroup)
            ->where('visibility', 0)
            ->count() > 0;
        if (!$this->isSuperAdmin() && $hasPrivate) {
            return $this->error('无权限操作含私有配置的分组');
        }

        $count = $query->update(['group' => $newGroup]);

        $this->configManager->clearAllCache();
        return $this->success("已将 {$count} 条配置移至新分组");
    }

    /**
     * 删除分组（含组内所有配置）
     */
    #[OperationLog(template: '删除配置分组 {group}', level: 'WARNING')]
    public function deleteGroup()
    {
        $namespace = $this->request->post('namespace', 'default');
        $group     = $this->request->post('group', '');
        $force     = $this->request->post('force/d', 0);

        if (empty($group)) {
            return $this->error('分组名不能为空');
        }

        $query = ConfigModel::where('namespace', $namespace)->where('group', $group);
        $hasPrivate = ConfigModel::where('namespace', $namespace)
            ->where('group', $group)
            ->where('visibility', 0)
            ->count() > 0;
        if (!$this->isSuperAdmin() && $hasPrivate) {
            return $this->error('无权限删除含私有配置的分组');
        }

        $count = $query->count();
        if ($count > 0 && !$force) {
            return $this->error('group_has_items', ['count' => $count]);
        }

        $deleted = 0;
        $configs = ConfigModel::where('namespace', $namespace)
            ->where('group', $group)
            ->select();
        foreach ($configs as $config) {
            $path = $config->namespace . ':' . $config->group . ':' . $config->key;
            if ($this->configManager->namespace($namespace)->delete($path)) {
                $deleted++;
            }
        }

        $this->configManager->clearAllCache();
        return $this->success("分组 '{$group}' 已删除（共 {$deleted} 条配置）");
    }

    /**
     * 获取适用于当前命名空间的所有分组（含空分组的虚拟占位）
     */
    public function availableGroups()
    {
        $namespace = $this->request->param('namespace', 'default');
        $groups = ConfigModel::where('namespace', $namespace)
            ->distinct(true)
            ->order('sort', 'asc')
            ->column('group');

        return $this->success('ok', $groups ?: []);
    }
}
