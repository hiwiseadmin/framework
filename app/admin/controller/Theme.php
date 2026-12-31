<?php
namespace app\admin\controller;

use app\common\service\ThemeRepository;
use app\common\service\ThemeService;

/**
 * 主题设置（独立页面）
 *
 * 展示：
 *   - 框架默认主题（wise-default）
 *   - 官方主题（theme.json official=true，如 wise-glass）
 *   - 自定义主题（其余已安装主题包目录）
 *
 * 安装模型是「目录即安装」：本控制器只读文件系统与当前选择，不写任何安装记录；
 * 切换主题包仍由前端 Wise.theme.setPack() 调用现有 /admin/index/saveTheme 完成。
 */
class Theme extends BaseController
{
    /**
     * 主题设置页
     */
    public function index()
    {
        $currentPack = (string) (ThemeRepository::active()['id'] ?? ThemeRepository::DEFAULT_ID);

        $defaultPacks = [];
        $officialPacks = [];
        $customPacks = [];

        foreach (ThemeRepository::catalog() as $pack) {
            $pack['is_current'] = $pack['id'] === $currentPack;
            if ($pack['is_default']) {
                $defaultPacks[] = $pack;
            } elseif ($pack['official']) {
                $officialPacks[] = $pack;
            } else {
                $customPacks[] = $pack;
            }
        }

        $this->assign([
            'currentPack'  => $currentPack,
            'currentTheme' => ThemeService::resolve($this->clientThemeFromCookie()),
            'sections'     => [
                [
                    'key'        => 'default',
                    'title'      => '框架默认主题',
                    'hint'       => '不追加任意外观样式，使用核心令牌层与 4 套配色，是主题包的兜底项。',
                    'empty_text' => '默认主题包缺失',
                    'packs'      => $defaultPacks,
                ],
                [
                    'key'        => 'official',
                    'title'      => '官方主题',
                    'hint'       => '随框架分发或官方发布，与 4 套内置配色同属官方内容。',
                    'empty_text' => '暂无官方主题包',
                    'packs'      => $officialPacks,
                ],
                [
                    'key'        => 'custom',
                    'title'      => '自定义主题',
                    'hint'       => '将主题包目录复制到 public/statics/themes/{id}/ 后刷新本页即可出现。',
                    'empty_text' => '暂无自定义主题，放入主题包目录后刷新本页即可',
                    'packs'      => $customPacks,
                ],
            ],
        ]);

        return $this->fetch();
    }
}
