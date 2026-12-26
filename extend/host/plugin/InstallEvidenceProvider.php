<?php
declare(strict_types=1);

namespace host\plugin;

use think\facade\Db;
use wise\market\contract\InstallEvidenceProviderInterface;

/**
 * 安装证据（宿主实现）
 *
 * 归属：`extend/host/`。市场评价资格需要「本站是否装过该插件、装了多久」，
 * 但安装状态属于宿主事实；本类只回答安装时间，不暴露任何业务配置。
 *
 * 取数顺序：
 *   1. `ws_plugins.install_time`（有记录时最准确）；
 *   2. `ws_plugin_config` 中 `__state.installed` 行的更新时间（安装动作写入）。
 */
final class InstallEvidenceProvider implements InstallEvidenceProviderInterface
{
    public function installedAt(string $ident): ?string
    {
        $ident = trim($ident);

        if ($ident === '') {
            return null;
        }

        try {
            $row = Db::name('plugins')->where('ident', $ident)->find();

            if (is_array($row) && !empty($row['install_time'])) {
                return (string) $row['install_time'];
            }
        } catch (\Throwable $e) {
        }

        try {
            $row = Db::name('plugin_config')
                ->where('plugin_name', $ident)
                ->where('key', '__state.installed')
                ->find();

            if (is_array($row) && !empty($row['update_time'])) {
                return (string) $row['update_time'];
            }
        } catch (\Throwable $e) {
        }

        return null;
    }
}
