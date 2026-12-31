<?php

declare(strict_types=1);

/**
 * 插件虚拟根目录：根文件响应器 + 插件路由中间件 自检
 *
 * 运行：php src/tests/root-file-dispatch-test.php
 *
 * 零数据库 / 零 Web 服务器：直接构造 Request 与临时插件目录（位于 src/plugins/ 下，结束即清理），
 * 覆盖：
 *   - RootFileResponder：200（流式）/ 304 / HEAD / 405 / 404 / 413 / 放行；
 *   - 提前文件名校验（多段 / 无扩展名不触发根目录解析器）；
 *   - 空 `extensions` 关闭服务、扩展名白名单（SVG 默认拒绝与配置开启）；
 *   - 相对根目录非法 / 软链逃逸拒绝；
 *   - PluginRootFileDispatch：命中、未命中放行、非文件路径放行、停用/不存在插件放行、已注册服务不重复初始化。
 */

require __DIR__ . '/../vendor/autoload.php';

use app\middleware\PluginRootFileDispatch;
use app\plugin\dispatch\RootFileResponder;
use app\plugin\dispatch\RootFileStreamResponse;
use think\App;
use think\facade\Config;
use think\Request;
use think\Response;
use think\Service;
use wise\plugin\PluginContainerKeys;
use wise\plugin\PluginManager;
use wise\plugin\scanner\PluginMetadata;
use wise\url\core\RootContext;
use wise\url\Url;

final class RfUnregisteredProvider extends Service
{
}

final class RfRegisteredProvider extends Service
{
}

final class RfFakeManager extends PluginManager
{
    public int $initCalls = 0;

    public function __construct(App $app, private PluginMetadata $meta)
    {
        parent::__construct($app);
    }

    public function getPlugin(string $name): PluginMetadata
    {
        if ($name !== $this->meta->getName()) {
            throw new RuntimeException('Plugin not found: ' . $name);
        }

        return $this->meta;
    }

    public function initServiceProvider(string $name): void
    {
        $this->initCalls++;
    }
}

$app = new App();
$app->initialize();

$GLOBALS['rf_failed'] = 0;
$GLOBALS['rf_total']  = 0;

function rf_check(string $name, bool $ok, string $detail = ''): void
{
    $GLOBALS['rf_total']++;
    if (!$ok) {
        $GLOBALS['rf_failed']++;
    }
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $name . (!$ok && $detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

function rf_request(string $method = 'GET', array $headers = []): Request
{
    $request = new Request();
    $request->setMethod($method);
    if ($headers !== []) {
        $request->withHeader($headers);
    }

    return $request;
}

/**
 * 读取响应正文：普通响应直接取内容，流式响应通过 sendData 输出到缓冲
 */
function rf_body(Response $response): string
{
    if (!$response instanceof RootFileStreamResponse) {
        return $response->getContent();
    }

    $method = new ReflectionMethod($response, 'sendData');
    $method->setAccessible(true);

    ob_start();
    try {
        $method->invoke($response, '');
    } finally {
        $body = (string) ob_get_clean();
    }

    return $body;
}

function rf_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            rf_remove_dir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$ident     = 'rootfiletest' . getmypid();
$pluginDir = rtrim((string) plugin_path(), '/\\') . DIRECTORY_SEPARATOR . $ident;
$rootDir   = $pluginDir . DIRECTORY_SEPARATOR . 'root';

mkdir($rootDir . DIRECTORY_SEPARATOR . 'sub', 0777, true);
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'verify.html', 'verify-ok');
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'robots.txt', "User-agent: *\nAllow: /\n");
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'evil.php', '<?php echo 1;');
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'icon.svg', '<svg/>');
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'big.html', str_repeat('a', 20));
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'nested.html', 'nested');

register_shutdown_function(static function () use ($pluginDir): void {
    rf_remove_dir($pluginDir);
});

$ctx           = new RootContext($ident, 'example.com', '/', RootContext::ENTRY_SPACE, 1, 1);
$origRootFile  = (array) config('wise-url.root_file');
$outsideFile   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rootfile-outside-' . getmypid() . '.txt';

try {
    Url::reset();

    $res = RootFileResponder::serve(rf_request('GET'), $ctx, 'verify.html');
    rf_check('GET 命中根文件返回 200', $res instanceof RootFileStreamResponse && $res->getCode() === 200);
    rf_check('GET 响应正文正确（流式读取）', $res !== null && rf_body($res) === 'verify-ok');
    rf_check('GET Content-Type 正确', $res !== null && $res->getHeader('Content-Type') === 'text/html; charset=utf-8');
    rf_check('GET 含 nosniff 头', $res !== null && $res->getHeader('X-Content-Type-Options') === 'nosniff');
    rf_check('GET Cache-Control 按扩展名覆盖（html=1 天）', $res !== null && str_contains((string) $res->getHeader('Cache-Control'), 'max-age=86400'));
    rf_check('GET Content-Length 与文件大小一致', $res !== null && $res->getHeader('Content-Length') === '9');

    $etag = $res !== null ? (string) $res->getHeader('ETag') : '';
    rf_check('GET 含 ETag', $etag !== '');

    $head = RootFileResponder::serve(rf_request('HEAD'), $ctx, 'verify.html');
    rf_check(
        'HEAD 返回 200 无正文且 Content-Length 保留',
        $head !== null && $head->getCode() === 200 && $head->getContent() === '' && $head->getHeader('Content-Length') === '9'
    );

    $notModified = RootFileResponder::serve(rf_request('GET', ['If-None-Match' => $etag]), $ctx, 'verify.html');
    rf_check('If-None-Match 命中返回 304', $notModified !== null && $notModified->getCode() === 304);

    $future = gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT';
    $ims    = RootFileResponder::serve(rf_request('GET', ['If-Modified-Since' => $future]), $ctx, 'verify.html');
    rf_check('If-Modified-Since 未过期返回 304', $ims !== null && $ims->getCode() === 304);

    $post = RootFileResponder::serve(rf_request('POST'), $ctx, 'verify.html');
    rf_check('POST 命中根文件返回 405 + Allow', $post !== null && $post->getCode() === 405 && $post->getHeader('Allow') === 'GET, HEAD');

    foreach (['missing.html', 'a/verify.html', 'sub/nested.html', 'about', ''] as $rest) {
        $miss = RootFileResponder::serve(rf_request('GET'), $ctx, $rest);
        rf_check('放行：' . ($rest === '' ? '(空路径)' : $rest), $miss === null);
    }

    $php = RootFileResponder::serve(rf_request('GET'), $ctx, 'evil.php');
    rf_check('禁止扩展名（.php）返回 404', $php !== null && $php->getCode() === 404);

    $svg = RootFileResponder::serve(rf_request('GET'), $ctx, 'icon.svg');
    rf_check('SVG 默认不在白名单（404）', $svg !== null && $svg->getCode() === 404);

    Config::set(['root_file' => array_merge($origRootFile, [
        'extensions' => array_merge((array) $origRootFile['extensions'], ['svg' => 'image/svg+xml']),
    ])], 'wise-url');
    $svgAllowed = RootFileResponder::serve(rf_request('GET'), $ctx, 'icon.svg');
    rf_check(
        'SVG 配置加入白名单后可服务',
        $svgAllowed !== null && $svgAllowed->getCode() === 200 && $svgAllowed->getHeader('Content-Type') === 'image/svg+xml'
    );

    Config::set(['root_file' => array_merge($origRootFile, ['extensions' => []])], 'wise-url');
    $disabled = RootFileResponder::serve(rf_request('GET'), $ctx, 'verify.html');
    rf_check('空 extensions 关闭根文件服务（存在根文件返回 404）', $disabled !== null && $disabled->getCode() === 404);
    Config::set(['root_file' => $origRootFile], 'wise-url');

    Config::set(['root_file' => array_merge($origRootFile, ['max_size' => 10])], 'wise-url');
    $tooLarge = RootFileResponder::serve(rf_request('GET'), $ctx, 'big.html');
    rf_check('超过 max_size 返回 413', $tooLarge !== null && $tooLarge->getCode() === 413);
    Config::set(['root_file' => $origRootFile], 'wise-url');

    $resolverCalls = 0;
    Url::rootDir($ident, static function () use (&$resolverCalls): string {
        $resolverCalls++;

        return 'root';
    });
    $fastMissA = RootFileResponder::serve(rf_request('GET'), $ctx, 'article/news/hello.html');
    $fastMissB = RootFileResponder::serve(rf_request('GET'), $ctx, 'about');
    rf_check('多段 / 无扩展名路径在解析器之前放行', $fastMissA === null && $fastMissB === null && $resolverCalls === 0);

    $fastHit = RootFileResponder::serve(rf_request('GET'), $ctx, 'verify.html');
    rf_check('合法根文件名才触发解析器', $fastHit !== null && $fastHit->getCode() === 200 && $resolverCalls === 1);

    Url::rootDir($ident, static fn (): string => '../outside');
    rf_check('非法相对根目录按无根目录放行', RootFileResponder::serve(rf_request('GET'), $ctx, 'verify.html') === null);

    Url::rootDir($ident, static fn (): ?string => null);
    rf_check('解析器显式返回 null 放行', RootFileResponder::serve(rf_request('GET'), $ctx, 'verify.html') === null);

    Url::reset();
    if (function_exists('symlink')) {
        file_put_contents($outsideFile, 'secret');
        $link = $rootDir . DIRECTORY_SEPARATOR . 'escape.txt';
        if (@symlink($outsideFile, $link)) {
            try {
                $escape = RootFileResponder::serve(rf_request('GET'), $ctx, 'escape.txt');
                rf_check('软链指向插件外文件被拒绝（404）', $escape !== null && $escape->getCode() === 404);
            } finally {
                @unlink($link);
            }
        } else {
            echo "  [SKIP] 软链逃逸（当前环境不支持 symlink）" . PHP_EOL;
        }
        @unlink($outsideFile);
    } else {
        echo "  [SKIP] 软链逃逸（当前环境不支持 symlink）" . PHP_EOL;
    }

    $middleware = new PluginRootFileDispatch();
    $sentinel   = static fn (Request $r): Response => response('next', 418);

    $meta = PluginMetadata::fromArray([
        'name'             => $ident,
        'title'            => 'Root File Test',
        'version'          => '1.0.0',
        'develop'          => true,
        'enabled'          => true,
        'service_provider' => RfUnregisteredProvider::class,
    ]);

    $manager = new RfFakeManager($app, $meta);
    $app->instance(PluginContainerKeys::MANAGER, $manager);

    $mwRequest = new Request();
    $mwRequest->withServer([
        'PATH_INFO'       => '/plugin/' . $ident . '/verify.html',
        'REQUEST_METHOD'  => 'GET',
        'HTTP_HOST'       => 'example.com',
    ]);
    $mwRes = $middleware->handle($mwRequest, $sentinel);
    rf_check('中间件命中 /plugin/{ident}/<file> 返回 200', $mwRes->getCode() === 200 && rf_body($mwRes) === 'verify-ok');
    rf_check('中间件在服务未注册时触发一次初始化', $manager->initCalls === 1);

    $registeredMeta = PluginMetadata::fromArray([
        'name'             => $ident,
        'title'            => 'Root File Test',
        'version'          => '1.0.0',
        'develop'          => true,
        'enabled'          => true,
        'service_provider' => RfRegisteredProvider::class,
    ]);
    $app->register(new RfRegisteredProvider($app));
    $managerRegistered = new RfFakeManager($app, $registeredMeta);
    $app->instance(PluginContainerKeys::MANAGER, $managerRegistered);
    $mwRes2 = $middleware->handle($mwRequest, $sentinel);
    rf_check('中间件命中且服务已注册不重复初始化', $mwRes2->getCode() === 200 && $managerRegistered->initCalls === 0);

    $missReq = new Request();
    $missReq->withServer(['PATH_INFO' => '/plugin/' . $ident . '/missing.html', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com']);
    $missRes = $middleware->handle($missReq, $sentinel);
    rf_check('中间件未命中根文件放行后续路由', $missRes->getCode() === 418 && $missRes->getContent() === 'next');

    $denyReq = new Request();
    $denyReq->withServer(['PATH_INFO' => '/plugin/' . $ident . '/evil.php', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com']);
    $denyRes = $middleware->handle($denyReq, $sentinel);
    rf_check('中间件命中禁止扩展名返回 404（不放行）', $denyRes->getCode() === 404);

    $nonFileReq = new Request();
    $nonFileReq->withServer(['PATH_INFO' => '/plugin/' . $ident . '/index', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com']);
    $nonFileRes = $middleware->handle($nonFileReq, $sentinel);
    rf_check('无扩展名插件路由不拦截', $nonFileRes->getCode() === 418);

    $multiReq = new Request();
    $multiReq->withServer(['PATH_INFO' => '/plugin/' . $ident . '/sub/nested.html', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com']);
    $multiRes = $middleware->handle($multiReq, $sentinel);
    rf_check('多段插件路径不拦截', $multiRes->getCode() === 418);

    $disabledMeta  = PluginMetadata::fromArray(['name' => $ident, 'title' => 'Disabled', 'develop' => false, 'enabled' => false]);
    $disabledMgr   = new RfFakeManager($app, $disabledMeta);
    $app->instance(PluginContainerKeys::MANAGER, $disabledMgr);
    $disabledRes   = $middleware->handle($mwRequest, $sentinel);
    rf_check('停用插件放行后续路由', $disabledRes->getCode() === 418 && $disabledMgr->initCalls === 0);
} finally {
    Url::reset();
    Config::set(['root_file' => $origRootFile], 'wise-url');
    rf_remove_dir($pluginDir);
    @unlink($outsideFile);
}

echo PHP_EOL . sprintf('通过 %d 项，失败 %d 项', $GLOBALS['rf_total'] - $GLOBALS['rf_failed'], $GLOBALS['rf_failed']) . PHP_EOL;
exit($GLOBALS['rf_failed'] === 0 ? 0 : 1);
