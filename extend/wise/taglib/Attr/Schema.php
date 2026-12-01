<?php

declare(strict_types=1);

namespace wise\taglib\Attr;

use wise\taglib\exception\TagCompileException;

/**
 * 标签属性 schema：编译期校验 + 运行期类型收敛
 *
 * 一个标签能接受哪些属性、属性怎么取值，全部写在标签文件的 `attrs` 里：
 *
 *   'limit'   => ['type' => 'int',    'min' => 1, 'max' => 50, 'default' => 10],
 *   'orderby' => ['type' => 'column', 'columns' => [...],      'default' => 'id'],
 *   'flag'    => ['type' => 'enum',   'enum' => ['top', 'hot'], 'default' => ''],
 *   'catid'   => ['type' => 'ids',    'default' => ''],
 *   'where'   => ['type' => 'conditions', 'columns' => ['view_count' => 'int', ...]],
 *   'page'    => ['type' => 'page'],
 *   'id'      => ['type' => 'var',    'default' => 'vo'],
 *   'index'   => ['type' => 'var'],
 *
 * 两个阶段：
 *   · compile()：模板首次编译时调用，未知属性 / 非法枚举 / 非法列 / 非法 where 直接抛
 *     {@see TagCompileException}（消息含可用值），把「拼错属性名静默不生效」变成可见错误；
 *     `$var` 形态的属性值无法在编译期取值，原样编译为表达式，留给运行期 cast()。
 *   · cast()：运行期调用（尤其是 `$var` 与 `@param` 传进来的值），按同一条 schema 收敛类型；
 *     非法值回落 default 而不是报错——运行期出错只该让区块空白，不该 500 整页。
 *
 * 与旧 `$allow` 白名单的差别：白名单只做「丢不丢」，schema 还做「类型、上下界、枚举、列」。
 */
final class Schema
{
    /** 永远由编译器消费、不下传运行期的属性 */
    private const COMPILER_ATTRS = ['id', 'index'];

    /**
     * 编译期：把模板属性编译成运行期参数数组字面量
     *
     * @param string   $prefix       标签前缀（仅用于错误消息）
     * @param string   $tag          标签名（仅用于错误消息）
     * @param array    $def          标签定义
     * @param array    $attrs        引擎解析出的原始属性
     * @param callable $buildVar     受信变量编译器（TagLibrary::buildValue）
     *
     * @throws TagCompileException
     */
    public static function compile(string $prefix, string $tag, array $def, array $attrs, callable $buildVar): string
    {
        $spec     = is_array($def['attrs'] ?? null) ? $def['attrs'] : [];
        $allowed  = array_merge(array_keys($spec), self::COMPILER_ATTRS);
        $unknown  = array_diff(array_keys($attrs), $allowed);

        if ($unknown !== []) {
            throw TagCompileException::make(
                $prefix,
                $tag,
                '未知属性 ' . implode('、', array_map(static fn ($k) => '`' . $k . '`', $unknown))
                . '；可用属性：' . ($allowed === [] ? '（无）' : implode('、', $allowed))
            );
        }

        $parts = [];

        foreach ($spec as $name => $rule) {
            if (!array_key_exists($name, $attrs)) {
                continue;
            }

            $value = (string) $attrs[$name];
            $type  = strtolower((string) ($rule['type'] ?? 'string'));

            if (in_array($type, ['var'], true)) {
                continue;
            }

            $parts[] = var_export((string) $name, true) . ' => ' . self::compileValue($prefix, $tag, $name, $rule, $value, $buildVar);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * 运行期：按 schema 收敛参数（补齐默认值、裁掉未声明属性）
     *
     * @param array $def  标签定义
     * @param array $args 编译产物传入的原始值（可能含 `$var` / `@param` 的运行期结果）
     */
    public static function cast(array $def, array $args): array
    {
        $spec = is_array($def['attrs'] ?? null) ? $def['attrs'] : [];
        $out  = [];

        foreach ($spec as $name => $rule) {
            $type    = strtolower((string) ($rule['type'] ?? 'string'));
            $default = $rule['default'] ?? null;

            if (!array_key_exists($name, $args)) {
                if ($default !== null) {
                    $out[$name] = $default;
                }

                continue;
            }

            $out[$name] = self::castValue($name, $type, $rule, $args[$name], $default);
        }

        return $out;
    }

    /**
     * 编译期单值编译
     */
    private static function compileValue(string $prefix, string $tag, string $name, array $rule, string $value, callable $buildVar): string
    {
        $type = strtolower((string) ($rule['type'] ?? 'string'));

        if (str_starts_with($value, '@')) {
            $param = substr($value, 1);

            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $param)) {
                throw TagCompileException::make($prefix, $tag, "属性 `{$name}` 的 URL 参数写法非法：{$value}");
            }

            $declared = $type === 'page' ? ['page' => 'int'] : (array) ($rule['request'] ?? []);
            if (!array_key_exists($param, $declared) && !self::requestDeclared($prefix, $param)) {
                throw TagCompileException::make(
                    $prefix,
                    $tag,
                    "属性 `{$name}` 使用了未声明的 URL 参数 `@{$param}`；"
                    . '允许的参数：' . (self::requestDeclared($prefix) === [] ? '（无）' : implode('、', array_keys(self::requestDeclared($prefix))))
                );
            }

            $default = $rule['default'] ?? ($type === 'page' ? 1 : '');

            return '\wise\taglib\Runtime::param(' . var_export($param, true) . ', '
                . var_export((string) ($type === 'ids' ? 'ids' : (self::isNumericType($type) ? 'int' : 'string')), true) . ', '
                . self::literal($default) . ')';
        }

        if (str_starts_with(ltrim($value), '$')) {
            return $buildVar($value);
        }

        return match ($type) {
            'int', 'page'  => self::literal(self::clamp($value, $rule)),
            'bool'         => self::literal(self::boolOf($value) ? 1 : 0),
            'ids'          => self::literal(self::idsOf($value)),
            'enum'         => self::literal(self::enumOf($prefix, $tag, $name, $rule, $value)),
            'column'       => self::literal(self::columnOf($prefix, $tag, $name, $rule, $value)),
            'conditions'   => self::arrayLiteral(self::conditionsOf($prefix, $tag, $name, $rule, $value)),
            default        => self::literal($value),
        };
    }

    /**
     * 运行期单值收敛（非法值回落 default，不抛）
     *
     * @param mixed $value
     * @param mixed $default
     *
     * @return mixed
     */
    private static function castValue(string $name, string $type, array $rule, $value, $default)
    {
        if (is_string($value) && str_starts_with($value, '@')) {
            return $default;
        }

        switch ($type) {
            case 'int':
            case 'page':
                $int = is_string($value) && $value !== '' ? (int) $value : (int) $value;
                $int = self::clamp((string) $int, $rule);

                return $type === 'page' ? max(1, $int) : $int;

            case 'bool':
                return self::boolOf($value) ? 1 : 0;

            case 'ids':
                return self::idsOf($value);

            case 'enum':
                $candidate = strtolower(trim((string) $value));
                $enum      = array_map('strtolower', (array) ($rule['enum'] ?? []));

                return in_array($candidate, $enum, true) ? $candidate : $default;

            case 'column':
                $candidate = trim((string) $value);
                $columns   = array_keys((array) ($rule['columns'] ?? []));

                return in_array($candidate, $columns, true) ? $candidate : $default;

            case 'conditions':
                if (is_array($value)) {
                    return $value;
                }

                try {
                    return Where::parse((string) $value, (array) ($rule['columns'] ?? []));
                } catch (\InvalidArgumentException) {
                    return [];
                }

            case 'var':
                return $value;

            default:
                return is_scalar($value) ? (string) $value : $default;
        }
    }


    /**
     * 当前前缀声明的可用 URL 参数（来自标签库 def['request']）
     *
     * @return array<string, string>
     */
    private static function requestDeclared(string $prefix, ?string $param = null)
    {
        $declared = (array) (\wise\taglib\Registry::get($prefix)['request'] ?? []);

        return $param === null ? $declared : (isset($declared[$param]) ? [$param => $declared[$param]] : []);
    }

    private static function isNumericType(string $type): bool
    {
        return in_array($type, ['int', 'page', 'bool'], true);
    }

    /**
     * @param mixed $value
     */
    private static function boolOf($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param mixed $value
     *
     * @return int[]
     */
    private static function idsOf($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('intval', $value), static fn ($v) => $v > 0));
        }

        $parts = array_filter(array_map('trim', explode(',', (string) $value)), static fn ($v) => $v !== '');

        return array_values(array_filter(array_map('intval', $parts), static fn ($v) => $v > 0));
    }

    private static function clamp(string $value, array $rule): int
    {
        $int = (int) $value;

        if (isset($rule['min'])) {
            $int = max((int) $rule['min'], $int);
        }
        if (isset($rule['max'])) {
            $int = min((int) $rule['max'], $int);
        }

        return $int;
    }

    private static function enumOf(string $prefix, string $tag, string $name, array $rule, string $value): string
    {
        $candidate = strtolower(trim($value));
        $enum      = array_map('strtolower', (array) ($rule['enum'] ?? []));

        if ($candidate !== '' && !in_array($candidate, $enum, true)) {
            throw TagCompileException::make(
                $prefix,
                $tag,
                "属性 `{$name}` 只能是 " . implode(' / ', $enum) . "，当前为 `{$value}`"
            );
        }

        return $candidate === '' ? (string) ($rule['default'] ?? '') : $candidate;
    }

    private static function columnOf(string $prefix, string $tag, string $name, array $rule, string $value): string
    {
        $candidate = trim($value);
        $columns   = array_keys((array) ($rule['columns'] ?? []));

        if ($candidate !== '' && !in_array($candidate, $columns, true)) {
            throw TagCompileException::make(
                $prefix,
                $tag,
                "属性 `{$name}` 只接受列 " . implode(' / ', $columns) . "，当前为 `{$value}`"
            );
        }

        return $candidate === '' ? (string) ($rule['default'] ?? '') : $candidate;
    }

    private static function conditionsOf(string $prefix, string $tag, string $name, array $rule, string $value): array
    {
        if (str_starts_with(ltrim($value), '$')) {
            throw TagCompileException::make($prefix, $tag, "属性 `{$name}` 只支持字面量条件串，不支持变量");
        }

        try {
            return Where::parse($value, (array) ($rule['columns'] ?? []));
        } catch (\InvalidArgumentException $e) {
            throw TagCompileException::make($prefix, $tag, "属性 `{$name}`：" . $e->getMessage());
        }
    }

    /**
     * @param mixed $value
     */
    private static function literal($value): string
    {
        if (is_array($value)) {
            return '[' . implode(', ', array_map([self::class, 'literal'], $value)) . ']';
        }

        return var_export($value, true);
    }

    private static function arrayLiteral(array $value): string
    {
        if ($value === []) {
            return '[]';
        }

        $groups = [];

        foreach ($value as $group) {
            $leaves = [];
            foreach ($group as $leaf) {
                $leaves[] = '[' . var_export((string) $leaf[0], true) . ', ' . var_export((string) $leaf[1], true) . ', ' . self::literal($leaf[2]) . ']';
            }
            $groups[] = '[' . implode(', ', $leaves) . ']';
        }

        return '[' . implode(', ', $groups) . ']';
    }
}
