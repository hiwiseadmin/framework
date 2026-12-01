<?php

declare(strict_types=1);

namespace wise\taglib;

use think\template\TagLib;

/**
 * 模板标签库编译基类（框架层 · 内嵌于 extend/wise/taglib）
 *
 * 定位：把「编译期标签 → 安全纯 PHP 产物」这套最易做错的工具收口一次。
 * 插件继承本类即获得 buildLoop / buildArgs / buildValue / safeVarName 与
 * 两条安全常量（变量形态白名单 + 危险变量黑名单），不需要再自己实现一遍。
 *
 * 与 think-template 的契约（均已实测，改动前先读引擎 TagLib::parseTag）：
 *   1. 闭合标签的 `$content` 参数是引擎传入的「占位标记」，**不是**标签体内容。
 *      产物必须把该标记原样放回「循环体应出现的位置」；引擎再按标记切分，
 *      用前半段替换开始标签、后半段替换结束标签，中间内容原地保留并继续解析。
 *   2. 标签定义里的 `attr` 必须含 `''`，才会关闭「标签至少带一个属性」的编译期校验；
 *      否则 `{x:page /}` 这类规范写法会抛 `tag error:xxx`。
 *   3. `alias` 必须写成数组（`['tags']`）：引擎取 `$tag['alias'][1]` 作为
 *      「命中别名的属性名」，裸字符串会被当作字符串下标取到单个字符，产生脏属性。
 *
 * 两个必须由子类决定的点（框架不做任何假设）：
 *   · {@see runtimeClass()}：编译产物调用哪个运行期门面类；
 *   · {@see varPrefix()}：产物中局部变量前缀，避免与模板变量撞名。
 *
 * 循环索引＼�所有列表标签自动获得，无需插件改代码）：
 *   · 编译期在循环体内注入 `$item['_index']`（1 起）与 `$item['_key']`（原始键），
 *     内层嵌套标签各自维护序号，互不覆盖，模板写 `{$vo._index}` 即可；
 *   · 行数据不是数组（对象行）时跳过注入，此时用 `index="i"` 属性拿 `$i`；
 *   · `index="i"` 是编译期属性（不下传运行期），语义与 `{volist key="i"}` 一致（1 起）；
 *   · 字段名由 {@see self::INDEX_FIELD} / {@see self::KEY_FIELD} 固定，若行数据自带同名字段
 *     会被覆盖（保留 `_` 前缀正是为了避免与业务字段撞名）。
 *
 * 安全边界＼�：
 *   · 属性值只有两种形态——受信动态变量（`$a` / `$a.b.c`）或字面量常量；
 *   · 动态变量同时过形态白名单与根变量黑名单，任一不通过即按空串处理（fail-closed）；
 *   · 不支持 `:func()` 函数式入参，避免与「以 : 开头的字面量」冲突；
 *   · 循环变量名经 safeVarName 收敛，非法名回落 `vo`。
 */
abstract class TagLibrary extends TagLib
{
    /** 编译期自增序号：保证同页多个标签的局部变量互不覆盖 */
    protected static int $seq = 0;

    /**
     * 动态变量白名单
     *
     * 仅允许 `$var` 与 `$var.key.subkey` 两种形态，阻断 think-template
     * `autoBuildVar()` 可能支持的过滤器/表达式写法（如 `$x|system`、`$a.b()`），
     * 避免模板属性被编译成可执行表达式。
     */
    const VAR_PATTERN = '/^\$[A-Za-z_]\w*(?:\.[A-Za-z0-9_]+)*$/';

    /**
     * 危险变量名（小写比较）：请求对象 / 超全局 / 引擎保留变量
     *
     * 模板不得绕过控制器直接读取请求数据或写入超全局。
     */
    const VAR_DENY = [
        'request', 'think', 'globals', 'this',
        '_get', '_post', '_cookie', '_session', '_request', '_server', '_env', '_files',
    ];

    /**
     * 循环体内自动注入的序号字段名（1 起）
     *
     * 注入在数组行的副本上（`foreach` 按值遍历），不回写运行期数据源，也不进缓存。
     */
    const INDEX_FIELD = '_index';

    /**
     * 循环体内自动注入的原始键字段名（列表为 0 起，关联数组为原键）
     */
    const KEY_FIELD = '_key';

    /**
     * 运行期门面类名（编译产物调用其静态方法）
     *
     * 返回值不带前导反斜杠即可，buildLoop 会统一补 `\`，保证产物是绝对类名。
     *
     * @return class-string
     */
    abstract protected function runtimeClass(): string;

    /**
     * 产物局部变量前缀（如 `__cms_`），用于同页多标签序号隔离
     */
    protected function varPrefix(): string
    {
        return '__tl_';
    }

    /**
     * 生成「取数 → foreach → 标签体 → endforeach」的编译片段
     *
     * 循环体首行注入序号：数组行补 `_index`（1 起）/ `_key`（原始键），
     * 内层标签用自己的序号变量，嵌套时互不覆盖。
     *
     * @param string   $method  运行期方法名（如 arclist / channel）
     * @param array    $tag     解析后的标签属性
     * @param string   $content 引擎传入的占位标记（须原样放回循环体位置）
     * @param string[] $allow   允许下传给运行期的属性名（编译期白名单，其余直接丢弃）
     * @param string   $extra   追加到运行期调用的参数片段（如 `, $content ?? []`）
     */
    protected function buildLoop(string $method, array $tag, string $content, array $allow, string $extra = ''): string
    {
        $seq    = ++static::$seq;
        $prefix = $this->varPrefix();
        $item   = static::safeVarName((string) ($tag['id'] ?? ''), $prefix);
        $args   = $this->buildArgs($tag, $allow);
        $var    = '$' . $prefix . $method . '_' . $seq;
        $key    = '$' . $prefix . 'key_' . $seq;
        $target = '\\' . ltrim($this->runtimeClass(), '\\') . '::' . $method;

        $counter  = '$' . $prefix . 'idx_' . $seq;
        $rawIndex = trim((string) ($tag['index'] ?? ''));
        $named    = $rawIndex === '' ? '' : static::safeVarName($rawIndex, $prefix);
        if ($named !== '' && $named === $rawIndex && $named !== $item) {
            $counter = '$' . $named;
        }

        $indexField = var_export(self::INDEX_FIELD, true);
        $keyField   = var_export(self::KEY_FIELD, true);

        return '<?php ' . $var . ' = ' . $target . '(' . $args . $extra . ');'
            . ' if (!empty(' . $var . ')): ' . $counter . ' = 0;'
            . ' foreach (' . $var . ' as ' . $key . ' => $' . $item . '): ++' . $counter . ';'
            . ' if (is_array($' . $item . ')) { $' . $item . '[' . $indexField . '] = ' . $counter
            . '; $' . $item . '[' . $keyField . '] = ' . $key . '; } ?>'
            . $content
            . '<?php endforeach; endif; ?>';
    }

    /**
     * 按白名单把属性编译为 PHP 数组字面量
     *
     * 白名单同时解决两件事：① 属性名收口；② 丢弃引擎因别名回填的脏键（如 `type`）。
     *
     * @param array    $tag
     * @param string[] $allow 允许的属性名（同时决定产物中的参数顺序）
     */
    protected function buildArgs(array $tag, array $allow): string
    {
        $parts = [];
        foreach ($allow as $key) {
            if (!array_key_exists($key, $tag)) {
                continue;
            }

            $parts[] = var_export($key, true) . ' => ' . $this->buildValue((string) $tag[$key]);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * 单个属性值编译
     *
     * 形如 `$var` 的动态值走 autoBuildVar（仅允许控制器 assign 的受信变量）；
     * 其余一律按字符串常量直传，且**不 trim**——`separator=" &gt; "` / `default=" - "`
     * 等展示型属性的首尾空白是有意义的。
     */
    protected function buildValue(string $value): string
    {
        if ($value === '') {
            return "''";
        }

        $trimmed = ltrim($value);
        if (str_starts_with($trimmed, '$')) {
            if (preg_match(static::VAR_PATTERN, $trimmed) !== 1) {
                return "''";
            }

            $root = (string) strtok(substr($trimmed, 1), '.');
            if (in_array(strtolower($root), static::VAR_DENY, true)) {
                return "''";
            }

            return $this->autoBuildVar($trimmed);
        }

        return var_export($value, true);
    }

    /**
     * 循环变量名安全化：非法/保留名回落 vo
     *
     * 单文件标签（{@see Tag}）也要用同一套规则，故为 public static；
     * 子类与旧插件代码的调用方式不变。
     *
     * @param string $name   模板 `id="..."` 声明的变量名
     * @param string $prefix 产物局部变量前缀（命中即视为内部保留名）
     */
    public static function safeVarName(string $name, string $prefix = '__tl_'): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9_]/', '', $name);
        if ($name === '' || ctype_digit($name[0]) || str_starts_with($name, $prefix)) {
            return 'vo';
        }

        $reserved = [
            'this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_COOKIE',
            '_SESSION', '_REQUEST', '_FILES', '_ENV',
        ];

        return in_array($name, $reserved, true) ? 'vo' : $name;
    }
}
