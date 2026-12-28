<?php
declare(strict_types=1);

namespace app\admin\controller\traits;

use app\common\security\AccessPolicy;
use wise\config\ConfigManager;
use \wise\config\manager\TagManager;

/**
 * WiseConfig 系列控制器的共享基础设施
 *
 * 提供 ConfigManager 和 TagManager 的懒加载初始化，以及公共工具方法。
 */
trait WiseConfigTrait
{
    /** @var ConfigManager|null */
    protected $configManager;

    /** @var \wise\config\manager\TagManager|null */
    protected $tagManager = null;

    /**
     * 初始化 ConfigManager 和 TagManager
     */
    protected function initWiseConfig(): void
    {
        $this->configManager = app(ConfigManager::class);
        $this->tagManager = app(TagManager::class);
    }

    /**
     * 是否超级管理员（探测失败一律按非超管处理）
     */
    protected function isSuperAdmin(): bool
    {
        try {
            return (bool) \app\admin\facade\CurrentAdmin::isSuperAdmin();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 是否允许访问指定配置项（visibility=0 仅超管，与主控制器 WiseConfig 口径一致）
     *
     * @param mixed $config 配置模型或数组
     */
    protected function canAccessConfig($config): bool
    {
        $visibility = 1;
        if (is_object($config)) {
            $visibility = (int) ($config->visibility ?? 1);
        } elseif (is_array($config)) {
            $visibility = (int) ($config['visibility'] ?? 1);
        }

        return AccessPolicy::canAccessConfig($this->isSuperAdmin(), $visibility);
    }
}
