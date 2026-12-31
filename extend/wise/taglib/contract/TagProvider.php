<?php

declare(strict_types=1);

namespace wise\taglib\contract;

/**
 * 模板标签的「可探测」协议（**备选方案 A**，非必选）
 *
 * ── 先读这段再决定要不要实现 ──
 *
 * 模板标签有两条路，主推 B（具名静态方法），本接口是可选加强：
 *
 *   B（默认，推荐）：`{cms:arclist}` → `Cms::tagArclist()` → `TagRuntime::arclist()`
 *     优点：三段同名、IDE 可跳转、产物可读、可 grep；缺点：框架无法通用调用它
 *          （每个插件的运行期方法名与参数都不同），因此无法做通用冒烟/治理。
 *
 *   A（本接口，可选）：在 B 的基础上额外实现 `query()` / `render()`，把标签能力
 *      收敛为一个可被框架通用调用的入口。
 *     代价：多实现两个方法、多一层字符串分派；
 *     收益：`taglib:probe`、`plugin:audit --probe`、未来的标签级缓存/trace/权限
 *          都能不看插件业务就作用到它。
 *
 * 何时实现：
 *   · 插件要上架市场（审核方需要对标签做自动冒烟）；
 *   · 插件标签会被后台/运营工具通用调度；
 *   · 预期未来要接入统一缓存、慢标签告警、AI 生成数据源。
 *
 * 何时不实现：
 *   · 自用插件、标签只在自己的模板里出现——B 足够，不必付这份成本。
 *
 * 注意：**实现本接口不会改变模板编译产物**。产物永远调 B 路径的具名方法；
 * 本接口只被框架侧工具调用，不存在「两套运行路径」。
 *
 * 实现约定（框架不做数据兜底）：
 *   1. `query()` / `render()` 必须自行 try/catch 或保证不抛——探测工具会原样调用，
 *      依赖表未迁移、参数缺失时应返回 `[]` / `''`；
 *   2. 输出 HTML 必须经 {@see \wise\taglib\support\Escaper} 转义；
 *   3. 不得读取其它前缀所属插件的数据（前缀隔离由 {@see \wise\taglib\Registry} 保证）。
 */
interface TagProvider
{
    /**
     * 列表类标签取数
     *
     * @param string $tag   标签名（已小写、不含前缀）
     * @param array  $attrs 编译期白名单过滤后的属性
     * @param array  $ctx   模板作用域上下文（site_id / content / pager 等）
     * @return array<int, array<string, mixed>>
     */
    public function query(string $tag, array $attrs, array $ctx = []): array;

    /**
     * 自闭合标签渲染
     *
     * @param string $tag   标签名（已小写、不含前缀）
     * @param array  $attrs 编译期白名单过滤后的属性
     * @param array  $ctx   模板作用域上下文
     */
    public function render(string $tag, array $attrs, array $ctx = []): string;
}
