<?php

declare(strict_types=1);

namespace wise\taglib;

/**
 * 列表标签的运行期结果：当页数据 + 分页数组
 *
 * 编译产物只持有本对象，不落任何全局/静态状态——否则常驻进程（Swoole）下
 * 上一个请求的 `pager` 会漏到下一个请求。
 */
final class TagResult
{
    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>|null        $pager 仅声明了 page 的标签才有
     */
    public function __construct(
        public array $rows = [],
        public ?array $pager = null
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
