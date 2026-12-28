<?php

declare(strict_types=1);

namespace wise\taglib\Attr;

/**
 * `where` 紧凑串解析器（标签条件查询的唯一入口）
 *
 * 语法（固定优先级，无括号）：
 *   `;` → AND，`|` → OR，`|` 高于 `;`，所以 `A|B;C|D` 恒等于 `(A|B) AND (C|D)`。
 *
 *   where="view_count>=1000;is_top=1"
 *   where="is_top=1|is_recommend=1"
 *   where="is_top=1|is_recommend=1;catid in 3,5"
 *   where="title like %缓存%"          ← 值原样作为 LIKE 模式，不自动包 %
 *
 * 安全：**不产生任何 SQL 片段**。每个叶子只解析为 `[列, 操作符, 类型化值]` 三元组，
 * 列必须来自标签 meta 声明的白名单，操作符来自枚举，值按列类型强转；
 * 插件侧拿到结构化数组后用查询构造器绑定，`whereRaw` 永不接触模板输入。
 *
 * 解析结果：`[[leaf, leaf], [leaf], ...]` —— 外层 AND，内层 OR。
 * leaf = `[string $column, string $operator, mixed $value]`。
 */
final class Where
{
    /** 允许的操作符（按优先级从长到短匹配，避免 `>` 抢在 `>=` 前面） */
    public const OPERATORS = ['not in', 'notin', '>=', '<=', '!=', '<>', '=', '>', '<', 'in', 'like'];

    /** 类型 → 允许的操作符（未列出的操作符视为非法） */
    private const ALLOWED = [
        'int'    => ['=', '!=', '>', '>=', '<', '<=', 'in', 'notin'],
        'date'   => ['=', '!=', '>', '>=', '<', '<=', 'in', 'notin'],
        'bool'   => ['=', '!=', '<>'],
        'ids'    => ['=', '!=', 'in', 'notin'],
        'like'   => ['like', '=', '!=', '<>'],
        'string' => ['=', '!=', '<>', 'like', 'in', 'notin'],
    ];

    /**
     * @param string                $raw     模板属性原文（空串返回 []）
     * @param array<string, string> $columns 列名 → 类型（来自标签 meta）
     *
     * @return array<int, array<int, array{0:string, 1:string, 2:mixed}>>
     *
     * @throws \InvalidArgumentException 列/操作符/值非法（消息面向模板作者）
     */
    public static function parse(string $raw, array $columns): array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return [];
        }

        $groups = [];

        foreach (explode(';', $raw) as $chunk) {
            $chunk = trim($chunk);

            if ($chunk === '') {
                continue;
            }

            $group = [];

            foreach (explode('|', $chunk) as $item) {
                $item = trim($item);

                if ($item === '') {
                    continue;
                }

                $group[] = self::leaf($item, $columns);
            }

            if ($group !== []) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /**
     * 解析单个叶子条件
     *
     * @param array<string, string> $columns
     *
     * @return array{0:string, 1:string, 2:mixed}
     */
    private static function leaf(string $item, array $columns): array
    {
        if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*(not\s+in|notin|>=|<=|!=|<>|=|>|<|in|like)\s*(.*)$/is', $item, $m) !== 1) {
            throw new \InvalidArgumentException("条件 `{$item}` 无法解析，格式应为 `列 操作符 值`");
        }

        $column = strtolower($m[1]);
        $op     = strtolower(preg_replace('/\s+/', ' ', $m[2]) ?? $m[2]);
        $op     = str_replace(['not in', '<>'], ['notin', '!='], $op);
        $value  = trim($m[3]);

        if (!array_key_exists($column, $columns)) {
            throw new \InvalidArgumentException(
                "where 不支持列 `{$column}`，可用：" . implode('、', array_keys($columns))
            );
        }

        $type = strtolower((string) $columns[$column]);

        if (!in_array($op, self::ALLOWED[$type] ?? ['=', '!='], true)) {
            throw new \InvalidArgumentException(
                "列 `{$column}`（{$type}）不支持操作符 `{$op}`，可用：" . implode(' ', self::ALLOWED[$type] ?? ['=', '!='])
            );
        }

        if ($value === '' && !in_array($op, ['in', 'notin'], true)) {
            throw new \InvalidArgumentException("条件 `{$item}` 缺少值");
        }

        return [$column, $op, self::cast($column, $type, $op, $value)];
    }

    /**
     * 按列类型强转值
     *
     * `like` 刻意**原样保留**（含首尾 `%`）：作者可能只想前缀/后缀匹配，
     * 自动包 `%` 会让 `缓存%` 变成 `%缓存%%`。LIKE 模式作为绑定参数传入，不存在注入面。
     *
     * @return mixed
     */
    private static function cast(string $column, string $type, string $op, string $value)
    {
        if ($op === 'in' || $op === 'notin') {
            $items = array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($v) => $v !== ''));

            if ($items === []) {
                throw new \InvalidArgumentException("条件 `{$column} {$op}` 缺少值");
            }

            if ($type === 'ids' || $type === 'int') {
                return array_map(static fn ($v) => (int) $v, $items);
            }

            return $items;
        }

        return match ($type) {
            'int'  => (int) $value,
            'ids'  => [(int) $value],
            'bool' => self::castBool($column, $value),
            'date' => self::castDate($column, $value),
            default => $value,
        };
    }

    private static function castBool(string $column, string $value): int
    {
        $value = strtolower($value);

        if (in_array($value, ['1', 'true', 'yes', 'on'], true)) {
            return 1;
        }

        if (in_array($value, ['0', 'false', 'no', 'off'], true)) {
            return 0;
        }

        throw new \InvalidArgumentException("列 `{$column}` 是布尔类型，值只能是 1/0（或 true/false）");
    }

    private static function castDate(string $column, string $value): string
    {
        $time = strtotime($value);

        if ($time === false) {
            throw new \InvalidArgumentException("列 `{$column}` 是日期类型，`{$value}` 无法解析（推荐 Y-m-d）");
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? date('Y-m-d 00:00:00', $time)
            : date('Y-m-d H:i:s', $time);
    }
}
