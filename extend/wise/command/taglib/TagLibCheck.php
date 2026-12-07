<?php

declare(strict_types=1);

namespace wise\command\taglib;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\command\concern\HasJsonOutput;
use wise\taglib\Registry;
use wise\taglib\TagLibrary;

/**
 * taglib:check — 校验已注册的模板标签库是否真的可用
 *
 * 覆盖注册期看不到的三类问题（`taglib:list` 只展示不判定）：
 *
 *   A. **注册期错误**：`Registry::errors()` 里被拒绝的声明（前缀冲突 / 保留字 / 末段不一致）；
 *   B. **可达性**：lib 是否继承 {@see TagLibrary}、runtime 门面是否可加载且有 public static 方法；
 *   C. **编译期陷阱**：标签定义里的两个「一写就炸」形态——
 *        · `alias` 写成裸字符串（引擎按字符串下标取，会产生脏属性）；
 *        · `attr` 非空且不含空串（引擎会强制要求标签至少带一个属性，
 *          `{x:page /}` 这类规范写法直接编译报错）。
 *
 * 只在**运行期**做判定：需要 `class_exists`，故必须插件已 boot（CLI 下会自动 boot）。
 * 包级别的静态判定在 `plugin:audit`（不加载代码）。
 *
 * 用法：
 *   php think taglib:check
 *   php think taglib:check --strict     # warn 也视为失败（CI）
 *   php think taglib:check --json
 *
 * 退出码：0 无 error（`--strict` 下无 warn）；1 存在问题。
 */
class TagLibCheck extends Command
{
    use HasJsonOutput;

    /** @var array<int, array{level: string, prefix: string, message: string}> */
    protected array $issues = [];

    protected function configure(): void
    {
        $this->setName('taglib:check')
            ->addJsonOption()
            ->addOption('strict', null, Option::VALUE_NONE, '把 warn 也视为失败（CI 用）')
            ->setDescription('校验模板标签库是否可用（继承关系 / 运行期门面 / 标签定义形态）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $this->issues = [];

        foreach (Registry::errors() as $message) {
            $this->add('error', '-', $message);
        }

        $defs = Registry::all();

        if ($defs === []) {
            $this->add('error', '-', '未发现已注册的标签库：确认插件已启用，且 config/taglib.php 在 boot 链 Step 2d 被加载');
        }

        foreach ($defs as $prefix => $def) {
            $this->checkLibrary($prefix, $def['lib']);
            $this->checkRuntime($prefix, $def['runtime']);
            $this->checkEnable($prefix, $def['enable']);
        }

        $errors = $this->countBy('error');
        $warns  = $this->countBy('warn');
        $strict = (bool) $input->getOption('strict');

        if ($this->isJsonOutput($input)) {
            $this->writeJson($output, [
                'ok'      => $errors === 0 && (!$strict || $warns === 0),
                'strict'  => $strict,
                'counts'  => ['error' => $errors, 'warn' => $warns, 'prefixes' => count($defs)],
                'issues'  => $this->issues,
            ]);

            return $this->exitCode($errors, $warns, $strict);
        }

        $this->renderText($defs, $errors, $warns, $output);

        return $this->exitCode($errors, $warns, $strict);
    }

    protected function checkLibrary(string $prefix, string $lib): void
    {
        if ($lib === '' || !class_exists($lib)) {
            $this->add('error', $prefix, "标签库类不存在或无法自动加载：{$lib}（检查命名空间与目录名是否一致）");

            return;
        }

        if (!is_subclass_of($lib, TagLibrary::class)) {
            $this->add('error', $prefix, "{$lib} 未继承 " . TagLibrary::class . '（编译期工具与安全白名单不会被应用）');

            return;
        }

        try {
            $defaults = (new \ReflectionClass($lib))->getDefaultProperties();
        } catch (\ReflectionException) {
            $this->add('error', $prefix, "无法反射标签库类：{$lib}");

            return;
        }

        $tags = $defaults['tags'] ?? null;

        if (!is_array($tags)) {
            $this->add('error', $prefix, "{$lib} 的 \$tags 不是数组");

            return;
        }

        if (Registry::tags($prefix) !== []) {
            $this->checkTagFiles($prefix);

            return;
        }

        if ($tags === []) {
            $this->add('warn', $prefix, "{$lib} 的 \$tags 默认值为空（若在构造期动态声明标签，可忽略）");

            return;
        }

        foreach ($tags as $name => $tag) {
            $this->checkTagDefinition($prefix, (string) $name, is_array($tag) ? $tag : []);
        }
    }

    /**
     * 单文件标签检查：文件可加载、handler 齐全、别名不冲突
     *
     * 具体错误已由 {@see Registry::tags()} 收集（损坏文件会进 `Registry::errors()`），
     * 这里负责把它们并入命令输出，并额外核对「声明了 page 就必须有 count」。
     */
    protected function checkTagFiles(string $prefix): void
    {
        foreach (Registry::errors() as $error) {
            if (str_contains($error, "\"{$prefix}\"")) {
                $this->add('error', $prefix, $error);
            }
        }

        $defs = Registry::tags($prefix);
        $seen = [];

        foreach ($defs as $name => $def) {
            if (($def['name'] ?? $name) !== $name) {
                continue;
            }

            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;

            if (!empty($def['page']) && !isset($def['count'])) {
                $this->add('warn', $prefix, "标签 {$name} 声明了 page 但没有 count()，分页会退化为单页");
            }

            if (($def['attrs'] ?? []) === []) {
                $this->add('warn', $prefix, "标签 {$name} 没有声明任何属性（attrs 为空）");
            }
        }

        if (count($seen) === 0) {
            $this->add('warn', $prefix, '标签目录为空（config/taglib.php 的 dir 是否正确？）');
        }
    }

    /**
     * 标签定义形态检查（两个引擎陷阱）
     *
     * @param array<string, mixed> $tag
     */
    protected function checkTagDefinition(string $prefix, string $name, array $tag): void
    {
        if (isset($tag['alias']) && !is_array($tag['alias'])) {
            $this->add('warn', $prefix, sprintf(
                '标签 %s 的 alias 不是数组：引擎会取 [1] 作为属性名，裸字符串会取到单个字符并产生脏属性',
                $name
            ));
        }

        $attr = $tag['attr'] ?? '';

        if ($attr !== '' && !in_array('', array_map('trim', explode(',', (string) $attr)), true)) {
            $this->add('warn', $prefix, sprintf(
                '标签 %s 的 attr 未包含空串：引擎会强制要求至少一个属性，无属性写法（如 {%s:%s /}）将编译失败',
                $name,
                $prefix,
                $name
            ));
        }
    }

    /**
     * 运行期门面检查（单轨：产物直接调它的同名静态方法）
     *
     * 不做「标签名 ↔ 方法名」逐一比对：编译期由 `buildLoop($method, ...)` 决定方法名
     * （`ad → ads`、`tag → tags`、`link → links`），静态分析无法还原这层映射，
     * 逐一比对只会制造误报。这里只保证「类可加载 + 有 public static 方法」。
     */
    protected function checkRuntime(string $prefix, ?string $runtime): void
    {
        if ($runtime === null || $runtime === '') {
            return;
        }

        if (!class_exists($runtime)) {
            $this->add('error', $prefix, "runtime 类不存在或无法自动加载：{$runtime}");

            return;
        }

        try {
            $reflection = new \ReflectionClass($runtime);
        } catch (\ReflectionException) {
            $this->add('error', $prefix, "无法反射 runtime 类：{$runtime}");

            return;
        }

        $statics = 0;

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                $statics++;
            }
        }

        if ($statics === 0) {
            $this->add('warn', $prefix, "{$runtime} 没有 public static 方法（编译产物会调用不到运行期实现）");
        }
    }

    /**
     * @param mixed $enable
     */
    protected function checkEnable(string $prefix, $enable): void
    {
        if (!is_string($enable) || trim($enable) === '') {
            return;
        }

        $value = config($enable, null);

        if ($value === null) {
            $this->add('warn', $prefix, "开关配置键 {$enable} 读不到值（拼写错误时标签会按默认 true 生效）");
        }
    }

    protected function add(string $level, string $prefix, string $message): void
    {
        $this->issues[] = ['level' => $level, 'prefix' => $prefix, 'message' => $message];
    }

    protected function countBy(string $level): int
    {
        $count = 0;

        foreach ($this->issues as $issue) {
            if ($issue['level'] === $level) {
                $count++;
            }
        }

        return $count;
    }

    protected function exitCode(int $errors, int $warns, bool $strict): int
    {
        return $errors > 0 || ($strict && $warns > 0) ? 1 : 0;
    }

    /**
     * @param array<string, array{prefix:string, lib:string, runtime:?string, owner:string, title:string, enable:mixed}> $defs
     */
    protected function renderText(array $defs, int $errors, int $warns, Output $output): void
    {
        $output->writeln(sprintf('<info>taglib:check</info>  %d 个前缀', count($defs)));
        $output->writeln('');

        foreach ($defs as $prefix => $def) {
            $output->writeln(sprintf(
                '  <comment>%-6s</comment> %s  ← %s',
                $prefix,
                $this->escape($def['title']),
                $this->escape($def['owner'])
            ));
        }

        $output->writeln('');

        if ($this->issues === []) {
            $output->writeln('<info>未发现问题。</info>');

            return;
        }

        foreach ($this->issues as $issue) {
            $tag   = $issue['level'] === 'error' ? 'error' : 'comment';
            $label = $issue['level'] === 'error' ? 'ERROR' : 'WARN ';

            $output->writeln(sprintf(
                '  <%s>[%s]</%s> %-6s %s',
                $tag,
                $label,
                $tag,
                $issue['prefix'],
                $this->escape($issue['message'])
            ));
        }

        $output->writeln('');
        $output->writeln(sprintf(
            '合计：<error>%d error</error> / <comment>%d warn</comment>',
            $errors,
            $warns
        ));
    }

    protected function escape(string $text): string
    {
        return str_replace('<', '\\<', $text);
    }
}
