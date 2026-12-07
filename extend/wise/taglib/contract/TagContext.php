<?php

declare(strict_types=1);

namespace wise\taglib\contract;

/**
 * 标签上下文提供者（框架不假设站点 / 开关 / 详情页语义）
 *
 * 每个前缀在 `config/taglib.php` 里可选声明一个实现类：
 *
 *   'cms' => ['lib' => Cms::class, 'dir' => ..., 'context' => CmsContext::class]
 *
 * 框架层的 `Runtime` 在调用标签取数前先取本上下文，再与编译产物传入的
 * `content` / `pager` 合并成 `$ctx` 送给标签的闭包。**实现类不要在这里查业务表**：
 * 它会在每个标签调用前执行一次，只该做「取当前站点」「读开关」这类廉价操作。
 */
interface TagContext
{
    /**
     * 当前站点 ID（多站隔离的唯一来源）
     */
    public function siteId(): int;

    /**
     * 标签总开关；false 时该前缀下所有标签输出为空
     */
    public function enabled(): bool;

    /**
     * 分页 URL 模板（含 `__PAGE__` 占位符）；返回空串则框架用当前 URL 自动生成
     */
    public function pagerUrl(): string;
}
