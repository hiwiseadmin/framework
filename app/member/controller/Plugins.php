<?php
declare(strict_types=1);

namespace app\member\controller;

use app\BaseController;
use app\common\contract\PluginNameResolverInterface;
use think\Request;
use wise\support\contracts\entitlement\Subject;
use wise\support\entitlement\EntitlementGate;

/**
 * 会员中心 · 我的插件（宿主页）
 *
 * 数据来源：授权契约 `GrantProviderInterface::grants()`（由 wise-market 注册实现），
 * **不直读市场表**。名称映射优先用 wisecms 已同步的档案模型，未安装时回退 ident。
 *
 * 页面只做「展示」：安装/下载/续期仍回市场档案页，避免在会员中心复制一套交易流程。
 */
class Plugins extends BaseController
{
    public function index(Request $request)
    {
        $member = $request->member ?? null;

        if (!$member) {
            return redirect('/member/login');
        }

        $grants = [];

        try {
            $set = app(EntitlementGate::class)->grants(new Subject('member', (int) $member->id));

            foreach ($set->items as $grant) {
                $resource = (string) ($grant->resource ?? '');

                if (!str_starts_with($resource, 'plugin:')) {
                    continue;
                }

                $ident = substr($resource, strlen('plugin:'));

                if ($ident !== '') {
                    $grants[$ident] = $grant->expiresAt;
                }
            }
        } catch (\Throwable $e) {
            $grants = [];
        }

        $names = $this->resolveNames(array_keys($grants));
        $items = [];

        foreach ($grants as $ident => $expiresAt) {
            $items[] = [
                'ident'        => $ident,
                'name'         => $names[$ident] ?? $ident,
                'expires_text' => $expiresAt ? ('到期 ' . $expiresAt) : '永久授权',
                'detail_url'   => '/market?plugin=' . rawurlencode($ident),
            ];
        }

        return $this->fetch('plugins/index', [
            'member'    => $member,
            'items'     => $items,
            'web_base'  => '/member',
            'site_name' => '会员中心',
        ]);
    }

    /**
     * ident → 插件名（宿主绑定；未绑定 / 解析失败时回退 ident）
     *
     * 框架侧不引用 wisecms 或市场包，名称来源由宿主在 extend/host 实现。
     *
     * @param array<int, string> $idents
     * @return array<string, string>
     */
    private function resolveNames(array $idents): array
    {
        $contract = PluginNameResolverInterface::class;

        if ($idents === [] || !app()->bound($contract)) {
            return [];
        }

        try {
            $resolver = app($contract);

            if (!$resolver instanceof PluginNameResolverInterface) {
                return [];
            }

            return (array) $resolver->names($idents);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
