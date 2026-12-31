<?php

declare(strict_types=1);

namespace wise\taglib\support;

/**
 * 区块片段直出（`{x:block name="footer" /}` 的通用实现）
 *
 * 只做三件事：按候选顺序找第一个存在的文件、做根目录越界防御、返回原文。
 * **不做模板解析**——片段里写 `{x:...}` / `{if}` 不会生效，需要标签能力请用 `{include}`。
 *
 * 候选路径与允许根目录由调用方给出：片段目录的归属（插件 view / 主题目录）属于
 * 调用方领域，框架层不假设任何具体路径。
 */
final class Fragment
{
    /**
     * @param string[] $files   候选文件绝对路径（按优先级排列）
     * @param string   $rootDir 允许访问的根目录（越界文件一律跳过）
     */
    public static function read(array $files, string $rootDir): string
    {
        $root = realpath($rootDir);

        if ($root === false) {
            return '';
        }

        $rootNorm = strtolower(rtrim(str_replace('\\', '/', $root), '/')) . '/';

        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }

            $real = realpath($file);

            if ($real === false) {
                continue;
            }

            if (!str_starts_with(strtolower(str_replace('\\', '/', $real)), $rootNorm)) {
                continue;
            }

            return (string) file_get_contents($real);
        }

        return '';
    }
}
