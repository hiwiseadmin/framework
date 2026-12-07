<?php

declare(strict_types=1);

namespace wise\taglib;

use think\facade\Config;

/**
 * 标签库注册器：把声明交给 {@see Registry} 并同步到全局 `view.taglib_pre_load`
 *
 * 为什么需要它：
 *   think-template 只认 `view.taglib_pre_load`（逗号分隔的类名列表），而插件
 *   不该知道这个引擎配置键、更不该自己 `Config::set()`。注册器把「声明」与
 *   「引擎配置」之间的这层翻译收口到一个地方：
 *     插件 → `config/taglib.php`（声明） → Registrar → Registry（隔离校验）
 *                                              ↘ view.taglib_pre_load（并集）
 *
 * 时机：必须在「首次 `View::fetch()` 构造驱动」之前写入。
 *   · 插件：boot 链 Step 2d（中间件阶段，早于 fetch）；
 *   · 包：自身 ServiceProvider::register()（App::initialize 阶段，更早）。
 *   `view` 域在这两个时点都尚未快照，故写入有效（对比 `lang` 域会被提前冻结）。
 *
 * 并集语义：与引擎已有的 `taglib_pre_load` 取并集、去重、保持既有顺序在前，
 * 多个插件/包共存时互不覆盖；重复调用幂等。
 */
final class Registrar
{
    /**
     * 注册一个来源的全部标签前缀
     *
     * @param string $owner 归属标识（插件 ident / 包名）
     * @param array  $defs  `{前缀: {lib, runtime?, title?, enable?}}`
     */
    public static function register(string $owner, array $defs): void
    {
        Registry::register($owner, $defs);
        self::sync();
    }

    /**
     * 把注册表中的标签库类名并入 `view.taglib_pre_load`
     *
     * 每次注册后全量重算（而不是增量 append），因为 Registry 可能拒绝某个前缀；
     * 全量重算保证「注册表即真相」，不会残留被拒绝项。
     */
    public static function sync(): void
    {
        $defs = Registry::all();

        if ($defs === []) {
            return;
        }

        $incoming = [];
        foreach ($defs as $def) {
            $incoming[] = $def['lib'];
        }

        $current = Config::get('view.taglib_pre_load', '');

        Config::set(['taglib_pre_load' => self::mergeList($current, $incoming)], 'view');
    }

    /**
     * 逗号列表并集（纯函数，可脱离框架单测）
     *
     * 语义：既有项在前、新增项在后，去空白、去前导反斜杠、去重，保持首次出现顺序。
     *
     * @param mixed    $current 引擎当前的 taglib_pre_load（逗号串 / 数组 / 空）
     * @param string[] $libs    本次新增的标签库类名
     */
    public static function mergeList($current, array $libs): string
    {
        $list = [];

        foreach ([$current, implode(',', $libs)] as $chunk) {
            $items = is_array($chunk) ? $chunk : explode(',', (string) $chunk);

            foreach ($items as $item) {
                $item = ltrim(trim((string) $item), '\\');

                if ($item !== '') {
                    $list[] = $item;
                }
            }
        }

        return implode(',', array_values(array_unique($list)));
    }
}
