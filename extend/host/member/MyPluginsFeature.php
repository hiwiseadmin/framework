<?php
declare(strict_types=1);

namespace host\member;

use plugin\member\contract\AbstractMemberFeature;

/**
 * 会员中心 · 我的插件
 *
 * 归属：`extend/host/`。页面是宿主页 `/member/plugins`（`app/member/controller/Plugins`），
 * 数据走 `GrantProviderInterface::grants()`（授权契约），不直读市场表。
 * 入口地址可由 `config/host.php` 的 `member.my_plugins_url` 覆盖。
 */
final class MyPluginsFeature extends AbstractMemberFeature
{
    public function code(): string
    {
        return 'host:my-plugins';
    }

    public function name(): string
    {
        return '我的插件';
    }

    public function url(): string
    {
        $url = trim((string) config('host.member.my_plugins_url', ''));

        return $url !== '' ? $url : '/member/plugins';
    }

    public function icon(): string
    {
        return 'bi bi-box-seam';
    }

    /**
     * 会员数据：必须登录后可见
     */
    public function requireAuth(): bool
    {
        return true;
    }

    public function group(): string
    {
        return self::GROUP_CONTENT;
    }

    public function sort(): int
    {
        return 61;
    }

    public function mode(): string
    {
        return self::MODE_PORTAL;
    }
}
