<?php
declare(strict_types=1);

namespace host\member;

use plugin\member\contract\AbstractMemberFeature;

/**
 * 会员中心 · 插件市场（可用插件）
 *
 * 归属：`extend/host/` —— 宿主私有实现，通过 `config/host.php` 的 `ext_points`
 * 注册到 `member.feature`，不修改 member 插件或 wise-market 包。
 *
 * 形态：独立门户（MODE_PORTAL），会员中心只渲染一张跳转卡片；
 * 浏览免登录（requireAuth=false），与官网档案页的匿名只读口径一致。
 *
 * 说明：本功能只负责「入口」，不承载市场数据；档案由 wisecms 的 plugin 模型渲染。
 */
final class PluginMarketFeature extends AbstractMemberFeature
{
    public function code(): string
    {
        return 'host:plugin-market';
    }

    public function name(): string
    {
        return '插件市场';
    }

    /**
     * 入口地址：官网档案页（根相对路径，随宿主域名变化）
     */
    public function url(): string
    {
        if (function_exists('cms_url')) {
            return (string) cms_url('market', null, 1, false);
        }

        return '/market';
    }

    public function icon(): string
    {
        return 'bi bi-plugin';
    }

    /**
     * 浏览免登录：游客也能看到入口
     */
    public function requireAuth(): bool
    {
        return false;
    }

    public function group(): string
    {
        return self::GROUP_CONTENT;
    }

    public function sort(): int
    {
        return 60;
    }

    public function mode(): string
    {
        return self::MODE_PORTAL;
    }
}
