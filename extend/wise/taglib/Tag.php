<?php

declare(strict_types=1);

namespace wise\taglib;

use wise\taglib\Attr\Schema;
use wise\taglib\exception\TagCompileException;

/**
 * 单个标签的编译器（由 {@see TagDispatcher} 按标签文件定义创建）
 *
 * 负责把「模板写法 + 标签文件声明」编译成纯 PHP：
 *
 *   闭合（close=1）：Runtime::listing() → 序号注入 → foreach 标签体 → endforeach
 *   自闭合（close=0）：Runtime::render() → echo
 *
 * 编译产物里的变量名规则（与旧 `TagLibrary::buildLoop()` 保持一致，便于排查编译缓存）：
 *   `$__cms_archives_1`  结果对象
 *   `$__cms_key_1`       原始键
 *   `$__cms_idx_1`       序号（`index="i"` 时改用 `$i`）
 */
final class Tag
{
    /** @var array<string, mixed> */
    private array $def;

    /**
     * @param string               $prefix 标签前缀（cms）
     * @param array<string, mixed> $def    标签定义（来自标签文件）
     */
    public function __construct(private string $prefix, array $def)
    {
        $this->def = $def;
    }

    /**
     * @param array $attrs 引擎解析出的属性
     *
     * @throws TagCompileException
     */
    public function compile(TagDispatcher $lib, array $attrs, string $content): string
    {
        $name  = (string) ($this->def['name'] ?? '');
        $args  = Schema::compile($this->prefix, $name, $this->def, $attrs, [$lib, 'compileValue']);
        $ctx   = "['content' => \$content ?? [], 'pager' => \$pager ?? []]";
        $call  = '\\' . Runtime::class . '::';

        if ((int) ($this->def['close'] ?? 1) !== 1) {
            return '<?php echo ' . $call . 'render(' . var_export($this->prefix, true) . ', '
                . var_export($name, true) . ', ' . $args . ', ' . $ctx . '); ?>';
        }

        $seq     = $lib->nextSeq();
        $prefix  = $lib->varPrefixName();
        $item    = TagLibrary::safeVarName((string) ($attrs['id'] ?? ''), $prefix);
        $result  = '$' . $prefix . 'tag_' . $seq;
        $key     = '$' . $prefix . 'key_' . $seq;
        $counter = $this->counter($attrs, $prefix, $seq, $item);

        $code = '<?php ' . $result . ' = ' . $call . 'listing(' . var_export($this->prefix, true) . ', '
            . var_export($name, true) . ', ' . $args . ', ' . $ctx . ');'
            . ' if (!empty(' . $result . '->rows)): ';

        if (!empty($this->def['page']) && array_key_exists('page', $attrs)) {
            $code .= '$pager = ' . $result . '->pager; ';
        }

        $code .= $counter . ' = 0; foreach (' . $result . '->rows as ' . $key . ' => $' . $item . '): ++' . $counter . ';'
            . ' if (is_array($' . $item . ')) { $' . $item . '[' . var_export(TagLibrary::INDEX_FIELD, true) . '] = ' . $counter
            . '; $' . $item . '[' . var_export(TagLibrary::KEY_FIELD, true) . '] = ' . $key . '; } ?>'
            . $content
            . '<?php endforeach; endif; ?>';

        return $code;
    }

    /**
     * 序号变量：`index="i"` 用作者命名（1 起）；非法名 / 保留字 / 与循环变量同名一律回落内部名
     *
     * @param array $attrs
     */
    private function counter(array $attrs, string $prefix, int $seq, string $item): string
    {
        $raw = trim((string) ($attrs['index'] ?? ''));

        if ($raw === '') {
            return '$' . $prefix . 'idx_' . $seq;
        }

        $named = TagLibrary::safeVarName($raw, $prefix);

        return $named === $raw && $named !== $item ? '$' . $named : '$' . $prefix . 'idx_' . $seq;
    }
}
