<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\traits\WiseConfigTrait;
use wise\config\model\ConfigHistoryModel;
use wise\config\model\ConfigModel;
use wise\operationlog\attribute\OperationLog;

/**
 * 配置历史记录控制器
 *
 * 路由: admin/wise_config/history/*
 * 实际使用 admin/wise_config/history 等旧路由（通过路由映射保持兼容）
 */
class WiseConfigHistory extends BaseController
{
    use WiseConfigTrait;

    protected function _initialize()
    {
        $this->initWiseConfig();
    }

    /**
     * 获取单个配置的变更历史
     */
    public function history()
    {
        $configId = $this->request->param('config_id/d', 0);
        if ($configId <= 0) {
            return $this->error('缺少有效的配置项 ID');
        }

        $config = ConfigModel::find($configId);
        if (!$config) {
            return $this->error('配置项不存在');
        }
        if (!$this->canAccessConfig($config)) {
            return $this->error('无权限查看私有配置的历史');
        }

        $page  = (int)($this->request->param('page', 1));
        $limit = (int)($this->request->param('limit', 20));

        $query = (new ConfigHistoryModel())->search([
            'config_id' => $configId,
        ]);

        $total = $query->count();
        $list  = $query->page($page, $limit)->select()->toArray();

        return $this->success('ok', [
            'list'  => $list,
            'total' => $total,
            'page'  => $page,
        ]);
    }

    /**
     * 回滚到指定历史版本
     */
    #[OperationLog(template: '回滚配置历史 #{id}', level: 'WARNING')]
    public function historyRevert()
    {
        $id = $this->request->post('id/d', 0);
        if ($id <= 0) {
            return $this->error('缺少有效的历史记录 ID');
        }

        $history = ConfigHistoryModel::find($id);
        if (!$history) {
            return $this->error('历史记录不存在');
        }

        $config = ConfigModel::find($history->config_id);
        if (!$config && $history->namespace && $history->key) {
            $config = ConfigModel::where('namespace', $history->namespace)
                ->where('key', $history->key)
                ->find();
        }
        if (!$config) {
            return $this->error('历史记录对应的配置项不存在');
        }
        if (!$this->canAccessConfig($config)) {
            return $this->error('无权限回滚私有配置');
        }

        try {
            if ($this->configManager->revert($id)) {
                return $this->success('回滚成功');
            }
            return $this->error('回滚失败');
        } catch (\Exception $e) {
            return $this->error('回滚失败: ' . $e->getMessage());
        }
    }
}
