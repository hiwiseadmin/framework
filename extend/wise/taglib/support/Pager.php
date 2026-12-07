<?php

declare(strict_types=1);

namespace wise\taglib\support;

/**
 * 分页条渲染（`{x:page /}` 的通用实现）
 *
 * 输出结构与类名固定为 Bootstrap 5 的 `pagination`，与各插件
 * `view/index/pager.html` 保持视觉/行为一致；需要不同外观时由调用方
 * 传入 `class` / `prev` / `next` 定制，或自行实现渲染层。
 *
 * 页码占位符约定：分页 URL 中的 `__PAGE__` 会被替换为实际页码，
 * 未包含该占位符时所有页码链接指向同一地址（由生产分页数组的一方负责）。
 */
final class Pager
{
    /**
     * @param array $pager 分页数组：page / last_page / prev / next / has_prev / has_next / url
     * @param array $attrs ['class' => 'mt-4', 'prev' => '上一页', 'next' => '下一页']
     */
    public static function render(array $pager, array $attrs = []): string
    {
        if ($pager === [] || (int) ($pager['last_page'] ?? 1) <= 1) {
            return '';
        }

        $url      = (string) ($pager['url'] ?? '');
        $navClass = (string) ($attrs['class'] ?? 'mt-4');
        $prevText = (string) ($attrs['prev'] ?? '上一页');
        $nextText = (string) ($attrs['next'] ?? '下一页');

        $link = static function (int $page) use ($url): string {
            return $url === '' ? '#' : str_replace('__PAGE__', (string) $page, $url);
        };

        $prevClass = !empty($pager['has_prev']) ? '' : 'disabled';
        $nextClass = !empty($pager['has_next']) ? '' : 'disabled';

        return '<nav class="' . Escaper::e($navClass) . '">'
            . '<ul class="pagination justify-content-center">'
            . '<li class="page-item ' . $prevClass . '">'
            . '<a class="page-link" href="' . Escaper::e($link((int) ($pager['prev'] ?? 1))) . '">' . Escaper::e($prevText) . '</a>'
            . '</li>'
            . '<li class="page-item disabled">'
            . '<span class="page-link">第 ' . (int) ($pager['page'] ?? 1) . ' / ' . (int) ($pager['last_page'] ?? 1) . ' 页</span>'
            . '</li>'
            . '<li class="page-item ' . $nextClass . '">'
            . '<a class="page-link" href="' . Escaper::e($link((int) ($pager['next'] ?? 1))) . '">' . Escaper::e($nextText) . '</a>'
            . '</li>'
            . '</ul></nav>';
    }
}
