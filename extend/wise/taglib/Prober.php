<?php

declare(strict_types=1);

namespace wise\taglib;

use wise\taglib\contract\TagProvider;

/**
 * 标签探针：在不理解插件业务的前提下，对任意已注册标签做一次真实调用
 *
 * 这是「备选方案 A」存在的实际理由——B（具名静态方法）可读可跳转，但方法名与
 * 参数各插件不同，框架无法通用调用；A 用 `query()`/`render()` 把入口标准化后，
 * 框架工具（`taglib:probe`、`plugin:audit --probe`）才能「不问业务、只问结果」。
 *
 * 调用方：`wise\command\taglib\TagLibProbe`、`wise\plugin\command\tool\PluginAudit --probe`。
 * 本类只负责调用与计时，不写日志、不吞异常——异常作为 `error` 字段返回，由调用方决定展示方式。
 */
final class Prober
{
    public const KIND_QUERY  = 'query';
    public const KIND_RENDER = 'render';

    /**
     * 探测单条标签
     *
     * @param array<string, string> $attrs 标签属性（如 `['limit' => '3']`）
     * @param array<string, mixed>  $ctx   上下文（如 `['site_id' => 1]`）
     *
     * @return array{
     *     prefix: string,
     *     tag: string,
     *     kind: string,
     *     runtime: string,
     *     ok: bool,
     *     count: int,
     *     sample: array<string, mixed>,
     *     html: string,
     *     error: string,
     *     elapsed: float
     * }
     */
    public static function run(string $prefix, string $tag, array $attrs = [], array $ctx = []): array
    {
        $result = [
            'prefix'  => $prefix,
            'tag'     => $tag,
            'kind'    => '',
            'runtime' => '',
            'ok'      => false,
            'count'   => 0,
            'sample'  => [],
            'html'    => '',
            'error'   => '',
            'elapsed' => 0.0,
        ];

        $def = Registry::get($prefix);

        if ($def === null) {
            $result['error'] = "前缀 {$prefix} 未注册（插件未启用，或 config/taglib.php 未在 Step 2d 被加载）";

            return $result;
        }

        $runtime           = (string) ($def['runtime'] ?? '');
        $result['runtime'] = $runtime;

        if ($runtime === '') {
            $result['error'] = "前缀 {$prefix} 未声明 runtime，无运行期入口可探测";

            return $result;
        }

        if (!class_exists($runtime)) {
            $result['error'] = "runtime 类不存在或无法自动加载：{$runtime}";

            return $result;
        }

        if (!is_subclass_of($runtime, TagProvider::class)) {
            $result['error'] = "{$runtime} 未实现备选协议 " . TagProvider::class
                . '；该标签只能按 B 方案直接调用，无法被通用探测（如需探测请在 runtime 上实现 query/render）';

            return $result;
        }

        $kind           = self::kindOf($prefix, $tag);
        $result['kind'] = $kind;

        $start = microtime(true);

        try {
            $provider = new $runtime();

            if ($kind === self::KIND_RENDER) {
                $result['html'] = $provider->render($tag, $attrs, $ctx);
            } else {
                $rows             = $provider->query($tag, $attrs, $ctx);
                $result['count']  = count($rows);
                $result['sample'] = $rows[0] ?? [];
            }

            $result['ok'] = true;
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['elapsed'] = round((microtime(true) - $start) * 1000, 2);

        return $result;
    }

    /**
     * 判断标签应走 query 还是 render
     *
     * 两条来源，优先级从高到低：
     *   1. **单文件标签**：读标签文件声明的 `close`（`Registry::tag()`），dispatcher 的
     *      `$tags` 是构造期动态填充的，反射默认属性读不到；
     *   2. **老式标签库**（插件直接继承 `TagLibrary`、静态声明 `$tags`）：仍按反射读默认属性。
     *
     * 都读不到时按 query（列表）处理，与历史行为一致。
     */
    public static function kindOf(string $prefix, string $tag): string
    {
        $def = Registry::tag($prefix, $tag);

        if ($def !== null) {
            return ((int) ($def['close'] ?? 1)) === 1 ? self::KIND_QUERY : self::KIND_RENDER;
        }

        $def = Registry::get($prefix);

        if ($def === null) {
            return self::KIND_QUERY;
        }

        $lib = (string) ($def['lib'] ?? '');

        if ($lib === '' || !class_exists($lib)) {
            return self::KIND_QUERY;
        }

        try {
            $defaults = (new \ReflectionClass($lib))->getDefaultProperties();
        } catch (\ReflectionException) {
            return self::KIND_QUERY;
        }

        $tags = $defaults['tags'] ?? [];

        if (!is_array($tags) || !isset($tags[$tag])) {
            return self::KIND_QUERY;
        }

        $close = $tags[$tag]['close'] ?? 1;

        return $close ? self::KIND_QUERY : self::KIND_RENDER;
    }

    /**
     * 解析 `--attrs="limit=3,catid=1"` 为属性数组
     *
     * @return array<string, string>
     */
    public static function parseAttrs(string $raw): array
    {
        $attrs = [];

        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            $parts = explode('=', $pair, 2);
            $key   = trim($parts[0]);
            $value = isset($parts[1]) ? trim($parts[1]) : '';

            if ($key !== '') {
                $attrs[$key] = $value;
            }
        }

        return $attrs;
    }
}
