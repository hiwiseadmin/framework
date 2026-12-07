<?php

declare(strict_types=1);

namespace wise\taglib;

/**
 * 模板标签库注册表（前缀 → 标签库 + 运行期门面 + 归属）
 *
 * 只做「注册期」的纯数据校验，**不触发任何类加载**：
 *   · 插件 boot 时命名空间可能尚未注册，此处 `class_exists()` 必然失败；
 *   · `taglib_pre_load` 只需类名字符串，引擎在编译模板时才 `new`，那时插件已 boot；
 *
 * 四道隔离闸（全部落在注册期，运行期无需再查表）：
 *   1. 前缀格式合法（小写字母开头，≤16 位）；
 *   2. 前缀不在保留清单（think-template 普通标签名 / 引擎关键字）；
 *   3. 前缀独占：同一前缀只能有一个 owner，重复注册拒绝而非静默覆盖；
 *      同一 owner 重复注册视为幂等，静默跳过；
 *   4. 前缀与标签库类名末段一致（引擎用末段小写作为 `{prefix:tag}` 前缀，
 *      不一致会导致「声明了 cms、模板里却要写 foo:」的隐性错配）。
 *
 * 单文件标签＼�：声明里的 `dir` 指向标签目录，目录内**一个文件一个标签**，
 * 文件名（小写）即标签名。扫描是**懒执行**的（第一次 `tag()` / `declarations()`
 * 或 CLI 命令时），boot 期零文件 IO、零 include——保持「注册期不做重活」的约定。
 * 单个标签文件返回一个数组＼�。
 */
final class Registry
{
    /**
     * 前缀格式
     *
     * 引擎 `getRegex()` 把标签名直接拼进正则，故只允许 `[a-z0-9_]`；
     * 首字符限定字母，避免与 `{1:xxx}` 这类数字开头写法混淆。
     */
    private const PREFIX_PATTERN = '/^[a-z][a-z0-9_]{0,15}$/';

    /**
     * 保留前缀：think-template 普通标签名与引擎关键字
     *
     * 带冒号的标签才会走 taglib 解析，理论上与 `{if}` 不冲突；保留清单的作用是
     * 拦住「未来引擎把某个标签也做成 taglib」以及 `{php:...}` 这类运维敏感名。
     */
    private const RESERVED = [
        'if', 'else', 'elseif', 'foreach', 'for', 'volist', 'switch', 'case', 'default',
        'compare', 'range', 'present', 'notpresent', 'empty', 'notempty', 'defined',
        'notdefined', 'load', 'assign', 'define', 'literal', 'php', 'taglib', 'include',
        'extend', 'block', 'function', 'raw', 'js', 'css', 'eq', 'neq', 'gt', 'lt',
        'egt', 'elt', 'heq', 'nheq', 'in', 'notin', 'between', 'notbetween',
    ];

    /**
     * 已注册定义
     *
     * @var array<string, array{prefix:string, lib:string, runtime:?string, dir:?string, context:?string, request:array<string,string>, owner:string, title:string, enable:mixed}>
     */
    private static array $defs = [];

    /**
     * 标签目录扫描结果（前缀 → 标签名 → 定义）
     *
     * 懒加载：值为 `null` 表示该前缀尚未扫描；扫描后即使为空也留空数组，避免重复 glob。
     *
     * @var array<string, array<string, array<string, mixed>>|null>
     */
    private static array $tags = [];

    /**
     * 注册期错误（不抛异常，供 taglib:check 与后台展示）
     *
     * @var string[]
     */
    private static array $errors = [];

    /**
     * 批量注册一个 owner 声明的全部前缀
     *
     * @param string $owner 归属标识：插件 ident（`wisecms`）或包名（`wiseadmin/wise-docs`）
     * @param array  $defs  `{前缀: {lib, runtime?, title?, enable?}}`
     */
    public static function register(string $owner, array $defs): void
    {
        foreach ($defs as $prefix => $def) {
            self::add(strtolower(trim((string) $prefix)), $owner, $def);
        }
    }

    /**
     * 单个声明的纯校验（不读注册表、不写状态）
     *
     * 之所以公开：`plugin:audit` 需要在**不 include 第三方 PHP** 的前提下
     * 校验包内 `config/taglib.php` 的声明，只能静态解析后交给同一套规则判定。
     *
     * @return string|null null = 通过；否则为失败原因（可直接展示给作者）
     */
    public static function validate(string $prefix, string $lib, ?string $runtime = null): ?string
    {
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            return '前缀非法（小写字母开头，仅字母数字下划线，≤16 位）';
        }

        if (in_array($prefix, self::RESERVED, true)) {
            return '前缀为保留字，与 think-template 标签冲突';
        }

        if ($lib === '') {
            return '缺少 lib（标签库类全名）';
        }

        if (!str_contains($lib, '\\')) {
            return 'lib 必须是含命名空间的完整类名';
        }

        $short = strtolower((string) substr($lib, (int) strrpos($lib, '\\') + 1));

        if ($short !== $prefix) {
            return '标签库类名末段须为 ' . ucfirst($prefix) . "（当前 {$lib}），否则模板前缀会变成 {$short}:";
        }

        if ($runtime !== null && $runtime !== '' && !str_contains($runtime, '\\')) {
            return 'runtime 必须是含命名空间的完整类名';
        }

        return null;
    }

    /**
     * @param mixed $def
     */
    private static function add(string $prefix, string $owner, $def): void
    {
        if (!is_array($def)) {
            self::$errors[] = self::msg($owner, $prefix, '定义必须是数组');

            return;
        }

        $lib = ltrim(trim((string) ($def['lib'] ?? '')), '\\');

        $runtime = $def['runtime'] ?? null;
        $runtime = $runtime === null || $runtime === '' ? null : ltrim(trim((string) $runtime), '\\');

        $reason = self::validate($prefix, $lib, $runtime);

        if ($reason !== null) {
            self::$errors[] = self::msg($owner, $prefix, $reason);

            return;
        }

        if (isset(self::$defs[$prefix])) {
            $current = self::$defs[$prefix];

            if ($current['owner'] === $owner) {
                return;
            }

            self::$errors[] = self::msg($owner, $prefix, "前缀已被 {$current['owner']} 占用，拒绝覆盖");

            return;
        }

        foreach (self::$defs as $existing) {
            if ($existing['lib'] === $lib && $existing['owner'] !== $owner) {
                self::$errors[] = self::msg($owner, $prefix, "标签库类 {$lib} 已被 {$existing['owner']} 注册");

                return;
            }
        }

        self::$defs[$prefix] = [
            'prefix'  => $prefix,
            'lib'     => $lib,
            'runtime' => $runtime,
            'dir'     => self::dirOf((string) ($def['dir'] ?? '')),
            'context' => $def['context'] ?? null,
            'request' => self::requestOf($def['request'] ?? null),
            'owner'   => $owner,
            'title'   => (string) ($def['title'] ?? $prefix),
            'enable'  => $def['enable'] ?? true,
        ];

        self::$tags[$prefix] = null;
    }

    /**
     * 标签目录规整：支持相对路径（相对应用根目录）与绝对路径
     */
    private static function dirOf(string $dir): ?string
    {
        $dir = trim($dir);

        if ($dir === '') {
            return null;
        }

        if (!preg_match('#^([A-Za-z]:[\\\\/]|/|[\\\\]{2})#', $dir) && function_exists('root_path')) {
            $dir = root_path() . ltrim($dir, '/\\');
        }

        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    /**
     * URL 参数声明规整：接受 `'page:int,catid:ids'` 字符串或 `['page' => 'int']` 数组
     *
     * 之所以主推字符串：`plugin:audit` 是纯静态扫描（不 include 第三方 PHP），
     * 它用「`'key' => [`」匹配前缀声明，嵌套数组会被误当成新前缀。
     * 字符串既避开这个歧义，读起来也足够清楚。
     *
     * @param mixed $raw
     *
     * @return array<string, string>
     */
    private static function requestOf($raw): array
    {
        if (is_array($raw)) {
            return array_map(static fn ($v) => strtolower((string) $v), $raw);
        }

        $declared = [];

        foreach (explode(',', (string) $raw) as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            [$name, $type] = array_pad(explode(':', $pair, 2), 2, 'string');
            $name = trim($name);
            $type = strtolower(trim($type));

            if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                continue;
            }

            $declared[$name] = in_array($type, ['int', 'ids', 'bool', 'string'], true) ? $type : 'string';
        }

        return $declared;
    }

    /**
     * 全部已注册定义（按注册顺序）
     *
     * @return array<string, array{prefix:string, lib:string, runtime:?string, owner:string, title:string, enable:mixed}>
     */
    public static function all(): array
    {
        return self::$defs;
    }

    /**
     * 单个前缀定义
     *
     * @return array{prefix:string, lib:string, runtime:?string, owner:string, title:string, enable:mixed}|null
     */
    public static function get(string $prefix): ?array
    {
        return self::$defs[strtolower(trim($prefix))] ?? null;
    }

    /**
     * 前缀归属（未注册返回 null）
     */
    public static function owner(string $prefix): ?string
    {
        return self::$defs[strtolower(trim($prefix))]['owner'] ?? null;
    }


    /**
     * 扫描某前缀的标签目录（懒执行 + 结果缓存）
     *
     * 目录里**一个 .php 文件一个标签**，文件名（小写）即标签名；文件需返回一个数组：
     *
     *   ['title' => '内容列表', 'close' => 1, 'aliases' => ['arclist'],
     *    'page' => true, 'attrs' => [...], 'query' => callable, 'count' => callable]
     *
     * 单文件损坏（语法错、返回值不是数组、缺 handler）不会让整站 500：
     * 记录到 {@see errors()} 并跳过该标签，模板里用到时按「未知标签」报编译错误。
     *
     * @return array<string, array<string, mixed>> 标签名（含别名）→ 定义
     */
    public static function tags(string $prefix): array
    {
        $prefix = strtolower(trim($prefix));

        if (array_key_exists($prefix, self::$tags) && self::$tags[$prefix] !== null) {
            return self::$tags[$prefix];
        }

        self::$tags[$prefix] = [];

        $dir = self::$defs[$prefix]['dir'] ?? null;
        $owner = (string) (self::$defs[$prefix]['owner'] ?? $prefix);

        if ($dir === null || !is_dir($dir)) {
            return [];
        }

        $files = glob($dir . '/*.php') ?: [];

        foreach ($files as $file) {
            $name = strtolower((string) basename($file, '.php'));

            if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                self::$errors[] = self::msg($owner, $prefix, "标签文件 {$file} 的文件名非法（须小写字母开头，仅字母数字下划线）");

                continue;
            }

            $def = self::loadFile($prefix, $owner, $name, $file);

            if ($def === null) {
                continue;
            }

            self::$tags[$prefix][$name] = $def;

            foreach ($def['aliases'] as $alias) {
                if (isset(self::$tags[$prefix][$alias])) {
                    self::$errors[] = self::msg($owner, $prefix, "别名 \"{$alias}\"（来自 {$name}）与已有标签冲突，已忽略");

                    continue;
                }

                self::$tags[$prefix][$alias] = $def;
            }
        }

        return self::$tags[$prefix];
    }

    /**
     * 单个标签定义（含别名解析；不存在返回 null）
     *
     * @return array<string, mixed>|null
     */
    public static function tag(string $prefix, string $tag): ?array
    {
        return self::tags($prefix)[strtolower(trim($tag))] ?? null;
    }

    /**
     * 标签名清单（含别名，按目录顺序）
     *
     * @return string[]
     */
    public static function tagNames(string $prefix): array
    {
        return array_keys(self::tags($prefix));
    }

    /**
     * 标签是闭合标签（列表）还是自闭合（片段）
     */
    public static function closeFlag(string $prefix, string $tag): int
    {
        return (int) (self::tag($prefix, $tag)['close'] ?? 1);
    }

    /**
     * 引擎需要的 `$tags` 声明：`{名称: {attr:'', close:0|1}}`
     *
     * `attr` 恒为空串是引擎契约（详见 {@see \wise\taglib\TagLibrary} 类注释）；
     * 别名单独占一个键，与真名指向同一份定义，不用引擎的 `alias` 机制
     * （引擎那套会把 `alias[1]` 当属性名，很容易产生脏属性）。
     *
     * @return array<string, array{attr:string, close:int}>
     */
    public static function declarations(string $prefix): array
    {
        $out = [];

        foreach (self::tags($prefix) as $name => $def) {
            $out[$name] = ['attr' => '', 'close' => (int) $def['close']];
        }

        return $out;
    }

    /**
     * 读取并校验单个标签文件
     *
     * @return array<string, mixed>|null 校验失败返回 null（错误已入 errors）
     */
    private static function loadFile(string $prefix, string $owner, string $name, string $file): ?array
    {
        try {
            $def = require $file;
        } catch (\Throwable $e) {
            self::$errors[] = self::msg($owner, $prefix, "标签文件 {$file} 加载失败：{$e->getMessage()}");

            return null;
        }

        if (!is_array($def)) {
            self::$errors[] = self::msg($owner, $prefix, "标签文件 {$file} 必须 return 一个数组");

            return null;
        }

        $def['name']    = $name;
        $def['file']    = $file;
        $def['close']   = (int) ($def['close'] ?? 1) === 1 ? 1 : 0;
        $def['aliases'] = self::aliasOf($def, $name);

        $close  = $def['close'] === 1;
        $need   = $close ? ['query' => 'callable'] : ['render' => 'callable'];

        if (!empty($def['page']) && $close) {
            $need['count'] = 'callable';
        }

        foreach ($need as $key => $type) {
            if (!isset($def[$key]) || !is_callable($def[$key])) {
                self::$errors[] = self::msg($owner, $prefix, "标签 {$name} 缺少可调用的 `{$key}`");

                return null;
            }
        }

        return $def;
    }

    /**
     * 别名收敛：小写、去重、剔除自身与非法名
     *
     * @param array<string, mixed> $def
     *
     * @return string[]
     */
    private static function aliasOf(array $def, string $name): array
    {
        $aliases = [];

        foreach ((array) ($def['aliases'] ?? []) as $alias) {
            $alias = strtolower(trim((string) $alias));

            if ($alias === '' || $alias === $name || in_array($alias, $aliases, true)) {
                continue;
            }

            if (preg_match('/^[a-z][a-z0-9_]*$/', $alias) !== 1) {
                continue;
            }

            $aliases[] = $alias;
        }

        return $aliases;
    }

    /**
     * 注册期错误明细
     *
     * @return string[]
     */
    public static function errors(): array
    {
        return self::$errors;
    }

    /**
     * 清空注册表与错误（测试 / 长驻进程重载用）
     */
    public static function reset(): void
    {
        self::$defs   = [];
        self::$tags   = [];
        self::$errors = [];
    }

    private static function msg(string $owner, string $prefix, string $reason): string
    {
        return "[taglib] {$owner} 的前缀 \"{$prefix}\" 注册失败：{$reason}";
    }
}
