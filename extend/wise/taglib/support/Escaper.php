<?php

declare(strict_types=1);

namespace wise\taglib\support;

/**
 * HTML 转义（标签内部所有用户数据输出的唯一出口）
 *
 * 单独成类而非散落在各门面里，是为了让「标签输出必须转义」这条约束
 * 只有一个实现点、可被静态检查定位。
 */
final class Escaper
{
    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
