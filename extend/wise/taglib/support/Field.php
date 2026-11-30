<?php

declare(strict_types=1);

namespace wise\taglib\support;

/**
 * 详情页字段取值（`{x:field name="custom_price" default="-" /}` 的通用实现）
 *
 * 支持点号路径（`author.name`）；缺失或非标量时返回默认值。
 * 输出默认 HTML 转义（与模板 `{$var}` 的默认转义一致，防存储型 XSS）；
 * 富文本正文如需直出，请改用 `{$content.content|raw}`。
 */
final class Field
{
    /**
     * @param array  $content 当前内容（详情页 assign 的数组）
     * @param string $name    字段名，支持 `a.b.c` 点号路径
     * @param string $default 缺失时的默认输出（**不转义**，由调用方保证安全）
     */
    public static function get(array $content, string $name, string $default = ''): string
    {
        $value = self::read($content, $name);
        if ($value === null || $value === '' || !is_scalar($value)) {
            return $default;
        }

        return Escaper::e((string) $value);
    }

    /**
     * 读字段：先精确匹配，再按点号路径下钻（支持数组 / ArrayAccess）
     *
     * @return mixed 缺失返回 null
     */
    protected static function read(array $content, string $name)
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        if (array_key_exists($name, $content)) {
            return $content[$name];
        }

        $value = $content;
        foreach (explode('.', $name) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
                continue;
            }
            if ($value instanceof \ArrayAccess && $value->offsetExists($segment)) {
                $value = $value[$segment];
                continue;
            }

            return null;
        }

        return $value;
    }
}
