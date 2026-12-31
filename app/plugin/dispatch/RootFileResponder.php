<?php

declare(strict_types=1);

namespace app\plugin\dispatch;

use think\Request;
use think\Response;
use wise\url\core\RootContext;
use wise\url\core\RootFile;
use wise\url\core\RootFileLocator;
use wise\url\Url;

/**
 * 虚拟根目录根级文件响应器（空间入口与插件路由入口共用）
 *
 * 流程：
 *   1. 从 wise-url 取插件的相对根目录（`Url::rootDirFor()`，未注册时为 `root`）；
 *   2. 拼接插件目录并校验真实路径严格位于该插件子目录内（防越界 / 软链逃逸）；
 *   3. 在虚拟根目录内定位「单段带扩展名」的根文件；
 *   4. 未命中返回 null（放行给后续调度）；命中则输出只读响应。
 *
 * 只服务静态内容，永不 include；扩展名白名单与响应头来自 `wise-url.root_file` 配置。
 */
final class RootFileResponder
{
    /**
     * 尝试以根文件响应请求
     *
     * @param string $rest 去掉空间前缀 / 插件挂载前缀后的路径（只匹配单段根文件）
     * @return Response|null 命中或明确拒绝（404/413/405/304/200）时返回响应；未命中返回 null 交回调用方放行
     */
    public static function serve(Request $request, RootContext $ctx, string $rest): ?Response
    {
        $rest = ltrim(trim($rest), '/');

        if (RootFileLocator::filename($rest) === null) {
            return null;
        }

        $relative = Url::rootDirFor($ctx->app, $ctx);
        if ($relative === null) {
            return null;
        }

        $rootDir = self::resolveRootDir($ctx->app, $relative);
        if ($rootDir === null) {
            return null;
        }

        $config = (array) config('wise-url.root_file', []);

        $extensions = array_key_exists('extensions', $config) && is_array($config['extensions'])
            ? $config['extensions']
            : RootFileLocator::defaultExtensions();

        $maxSize = (int) ($config['max_size'] ?? RootFileLocator::DEFAULT_MAX_SIZE);

        $file = RootFileLocator::locate($rootDir, $rest, $extensions, $maxSize);

        if ($file->isMiss()) {
            return null;
        }

        if ($file->status === RootFile::STATUS_DENIED) {
            return response('', 404);
        }

        if ($file->status === RootFile::STATUS_TOO_LARGE) {
            return response('', 413);
        }

        $method = strtoupper($request->method());
        if ($method !== 'GET' && $method !== 'HEAD') {
            return response('', 405, ['Allow' => 'GET, HEAD']);
        }

        $mime         = RootFileLocator::mimeType($extensions, $file->ext) ?? 'application/octet-stream';
        $cacheControl = RootFileLocator::cacheControl((array) ($config['cache_control'] ?? []), $file->ext);
        $lastModified = gmdate('D, d M Y H:i:s', $file->mtime) . ' GMT';
        $etag         = 'W/"' . $file->mtime . '-' . $file->size . '"';

        if (self::notModified($request, $etag, $file->mtime)) {
            return response('', 304, [
                'Last-Modified' => $lastModified,
                'ETag'          => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        $headers = [
            'Content-Type'           => $mime,
            'Content-Length'         => (string) $file->size,
            'Last-Modified'          => $lastModified,
            'ETag'                   => $etag,
            'Cache-Control'          => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($method === 'HEAD') {
            return response('', 200, $headers);
        }

        return (new RootFileStreamResponse($file->path))->header($headers);
    }

    /**
     * 解析并校验虚拟根目录绝对路径
     *
     * 必须位于 `plugins/{ident}/` 的真实子目录内；目录不存在视为无根目录（返回 null）。
     */
    private static function resolveRootDir(string $app, string $relative): ?string
    {
        $app = trim($app);
        if ($app === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $app) !== 1) {
            return null;
        }

        $pluginBase = rtrim(function_exists('plugin_path') ? plugin_path() : root_path() . 'plugins/', '/\\');
        $pluginReal = realpath($pluginBase . DIRECTORY_SEPARATOR . $app);
        if ($pluginReal === false || !is_dir($pluginReal)) {
            return null;
        }

        $relativePath = str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $rootReal     = realpath($pluginReal . DIRECTORY_SEPARATOR . $relativePath);
        if ($rootReal === false || !is_dir($rootReal)) {
            return null;
        }

        $boundary = rtrim($pluginReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($rootReal === $pluginReal || !str_starts_with($rootReal, $boundary)) {
            self::warn('虚拟根目录越出插件目录，已忽略', [
                'app'      => $app,
                'relative' => $relative,
                'resolved' => $rootReal,
            ]);

            return null;
        }

        return $rootReal;
    }

    /**
     * 条件请求判定（If-None-Match 优先于 If-Modified-Since）
     */
    private static function notModified(Request $request, string $etag, int $mtime): bool
    {
        $ifNoneMatch = trim((string) $request->header('if-none-match', ''));
        if ($ifNoneMatch !== '') {
            $mine = str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
            foreach (explode(',', $ifNoneMatch) as $tag) {
                $tag = trim($tag);
                if ($tag === '*') {
                    return true;
                }
                if (str_starts_with($tag, 'W/')) {
                    $tag = substr($tag, 2);
                }
                if ($tag === $mine) {
                    return true;
                }
            }

            return false;
        }

        $ifModifiedSince = trim((string) $request->header('if-modified-since', ''));
        if ($ifModifiedSince !== '') {
            $time = strtotime($ifModifiedSince);
            if ($time !== false && $mtime <= $time) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function warn(string $message, array $context = []): void
    {
        try {
            \think\facade\Log::warning('[url-root-file] ' . $message, $context);
        } catch (\Throwable) {
        }
    }
}
