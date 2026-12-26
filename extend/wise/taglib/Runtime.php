<?php

declare(strict_types=1);

namespace wise\taglib;

use wise\taglib\Attr\Schema;
use wise\taglib\contract\TagContext;

/**
 * 标签运行期执行器（编译产物唯一的运行期入口）
 *
 * 编译产物不再逐个调用各插件的门面方法，统一是：
 *
 *   $r = \wise\taglib\Runtime::listing('cms', 'archives', [...], ['content' => $content ?? []]);
 *   echo \wise\taglib\Runtime::render('cms', 'pager', [...], ['pager' => $pager ?? []]);
 *
 * 职责只有四件：取上下文（站点/开关/分页 URL）→ 按 schema 收敛参数 → 调标签文件的闭包 →
 * 组装 {@see TagResult}（含分页数组）。**不缓存**：缓存仍归各插件的服务层
 * （`TagQueryService`），否则标签层与业务层会出现两套 TTL 与失效路径。
 *
 * 失败语义：任何异常都只让当前标签输出为空，并记一条 warning，绝不 500 整页。
 */
final class Runtime
{
    /** @var array<string, TagContext|null> */
    private static array $contexts = [];

    /**
     * 列表标签：取当页数据 + 分页数组
     *
     * @param array $args 编译产物传入的属性值
     * @param array $ctx  编译期固定传入的模板上下文（content / pager）
     */
    public static function listing(string $prefix, string $tag, array $args, array $ctx = []): TagResult
    {
        $def = Registry::tag($prefix, $tag);

        if ($def === null) {
            self::log('未知标签 ' . $prefix . ':' . $tag);

            return TagResult::empty();
        }

        $ctx = array_merge(self::base($prefix), $ctx);

        if (($ctx['enabled'] ?? true) !== true) {
            return TagResult::empty();
        }

        $paginated = !empty($def['page']) && array_key_exists('page', $args);

        $args = Schema::cast($def, $args);

        $page  = 0;
        $limit = 0;

        if ($paginated) {
            $page  = max(1, (int) ($args['page'] ?? 1));
            $limit = max(1, (int) ($args['limit'] ?? 10));

            $args['page']   = $page;
            $args['limit']  = $limit;
            $args['offset'] = ($page - 1) * $limit;
        }

        try {
            $rows = ($def['query'])($args, $ctx);
        } catch (\Throwable $e) {
            self::log($prefix . ':' . $tag . ' 执行失败：' . $e->getMessage(), $e);

            return TagResult::empty();
        }

        $rows = is_array($rows) ? array_values($rows) : [];

        if ($page === 0 || !isset($def['count'])) {
            return new TagResult($rows);
        }

        try {
            $total = (int) ($def['count'])($args, $ctx);
        } catch (\Throwable $e) {
            self::log($prefix . ':' . $tag . ' count 失败：' . $e->getMessage(), $e);

            return new TagResult($rows);
        }

        return new TagResult($rows, self::pagerArray($total, $page, $limit, $ctx));
    }

    /**
     * 自闭合标签：直接产出 HTML
     *
     * @param array $args 编译产物传入的属性值
     * @param array $ctx  模板上下文（pager / content）
     */
    public static function render(string $prefix, string $tag, array $args, array $ctx = []): string
    {
        $def = Registry::tag($prefix, $tag);

        if ($def === null) {
            self::log('未知标签 ' . $prefix . ':' . $tag);

            return '';
        }

        $ctx = array_merge(self::base($prefix), $ctx);

        if (($ctx['enabled'] ?? true) !== true) {
            return '';
        }

        try {
            return (string) ($def['render'])(Schema::cast($def, $args), $ctx);
        } catch (\Throwable $e) {
            self::log($prefix . ':' . $tag . ' 渲染失败：' . $e->getMessage(), $e);

            return '';
        }
    }

    /**
     * 受控 URL 参数（模板里写 `@catid` 时编译成这里）
     *
     * 与「直接读 $_GET」的区别：值必须先在标签文件 / 标签库声明里登记，
     * 并按声明类型强转，模板拿不到未声明的请求数据。
     *
     * @param mixed $default
     *
     * @return mixed
     */
    public static function param(string $name, string $type, $default = null)
    {
        try {
            $value = request()->param($name);
        } catch (\Throwable) {
            return $default;
        }

        if ($value === null || $value === '' || $value === []) {
            return $default;
        }

        return match ($type) {
            'int'   => (int) $value,
            'ids'   => is_array($value) ? array_map('intval', $value) : array_map('intval', explode(',', (string) $value)),
            'bool'  => in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true),
            default => is_scalar($value) ? (string) $value : $default,
        };
    }

    /**
     * 当前前缀的上下文（站点 / 开关 / 分页 URL）
     *
     * @return array{site_id:int, enabled:bool, url:string}
     */
    private static function base(string $prefix): array
    {
        $context = self::context($prefix);

        return [
            'site_id' => $context->siteId(),
            'enabled' => $context->enabled(),
            'url'     => $context->pagerUrl(),
        ];
    }

    /**
     * 上下文实现按前缀缓存（常驻进程下也只是复用无状态对象）
     */
    private static function context(string $prefix): TagContext
    {
        if (isset(self::$contexts[$prefix]) && self::$contexts[$prefix] instanceof TagContext) {
            return self::$contexts[$prefix];
        }

        $class = (string) (Registry::get($prefix)['context'] ?? '');

        if ($class !== '' && class_exists($class) && is_subclass_of($class, TagContext::class)) {
            try {
                return self::$contexts[$prefix] = new $class();
            } catch (\Throwable $e) {
                self::log('上下文 ' . $class . ' 实例化失败：' . $e->getMessage(), $e);
            }
        }

        return self::$contexts[$prefix] = new class implements TagContext {
            public function siteId(): int
            {
                return 0;
            }

            public function enabled(): bool
            {
                return true;
            }

            public function pagerUrl(): string
            {
                return '';
            }
        };
    }

    /**
     * 分页数组（形状与 `controller/index/Base::pager()` 完全一致）
     *
     * @return array<string, mixed>
     */
    private static function pagerArray(int $total, int $page, int $limit, array $ctx): array
    {
        $limit    = max(1, $limit);
        $lastPage = (int) max(1, (int) ceil($total / $limit));
        $page     = min(max(1, $page), $lastPage);

        return [
            'total'     => $total,
            'page'      => $page,
            'limit'     => $limit,
            'last_page' => $lastPage,
            'has_prev'  => $page > 1,
            'has_next'  => $page < $lastPage,
            'prev'      => max(1, $page - 1),
            'next'      => min($lastPage, $page + 1),
            'url'       => self::pagerUrl($ctx),
        ];
    }

    /**
     * 分页链接模板：上下文给了就用，否则按当前 URL 重建（page 占位为 `__PAGE__`）
     */
    private static function pagerUrl(array $ctx): string
    {
        $url = trim((string) ($ctx['url'] ?? ''));

        if ($url !== '') {
            return $url;
        }

        try {
            $request = request();
            $query   = (array) $request->get();
            unset($query['page']);
            $query['page'] = '__PAGE__';

            return $request->baseUrl() . '?' . http_build_query($query);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 统一失败日志（日志不可用时静默）
     */
    private static function log(string $message, ?\Throwable $e = null): void
    {
        try {
            \think\facade\Log::warning('[taglib] ' . $message . ($e !== null ? ' @ ' . $e->getFile() . ':' . $e->getLine() : ''));
        } catch (\Throwable) {
        }
    }

    /**
     * 清空上下文缓存（测试用）
     */
    public static function reset(): void
    {
        self::$contexts = [];
    }
}
