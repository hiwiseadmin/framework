<?php
declare(strict_types=1);

namespace wise\composer;

use app\common\service\PackageRegistry;
use app\common\service\PackageUninstaller;
use wise\support\runtime\RuntimeFile;

/**
 * Composer 事件钩子（根 composer.json 的 scripts 回调）
 *
 * ## 为什么需要它
 *
 * Composer **没有** `pre-remove-cmd` / `post-remove-cmd` 事件，但有
 * `post-package-uninstall` —— `composer remove <pkg>` 与"`composer update` 导致某包被移除"
 * 都会触发它，并且**能拿到被卸载的包名**（这是纯 shell 脚本拿不到的）。
 *
 * ## 为什么放在 extend/ 而不是包内
 *
 * - 依赖包自身 `composer.json` 里的 scripts **永远不会被执行**，只有**根包**的 scripts 会；
 * - 本类位于 `extend/wise/composer/`，命中根 `composer.json` 既有的 PSR-0 规则
 *   （`"psr-0": {"": "extend/"}` → `extend/wise/composer/PackageHook.php`），
 *   因此**不依赖任何被卸载的包**，也不需要额外 autoload 配置。
 *
 * ## 职责边界
 *
 * 取包名 → 转发给 `php think wise:package:cleanup <pkg> --apply --silent`；清理逻辑
 * 一律在 {@see \app\common\service\PackageUninstaller}，本类不碰数据库、
 * 也不调用 `composer dump-autoload`（会与当前 Composer 进程重入）。
 *
 * 例外：**宿主 `config/` 下的包配置副本必须在 pre 阶段就归档**（{@see self::purgePublishedConfigs()}）。
 * 这些副本由 `vendor:publish` 从 `extra.think.config` 复制而来，内容里常有真实类引用，
 * 包目录一删，`App::load()` 加载 `config/` 就抛 `Class not found` —— 那时
 * `php think wise:package:cleanup` **自身都无法启动**，post 钩子再清已经来不及。
 *
 * 异常一律吞掉并记日志：清理失败**不能**让 `composer remove` 失败；
 * 未清理干净的包会留在 `.wise/package_registry.json` 里，
 * 由 `post-autoload-dump` 的对账模式（`wise:package:cleanup --reconcile`）自动重试。
 *
 * @see \wise\command\package\PackageCleanup
 */
class PackageHook
{
    /**
     * post-package-uninstall 回调
     *
     * 签名保持宽松（不写 `Composer\...` 类型）：本文件只在 Composer 进程里被调用，
     * 但不应因此变成"只能在 Composer 环境加载"的类。
     *
     * @param mixed $event    Composer\Installer\PackageEvent
     * @param mixed $composer Composer\Composer
     */
    public static function onPackageUninstall($event = null, $composer = null): void
    {
        try {
            $package = self::packageName($event);

            if ($package === '') {
                self::log('SKIP', '未能从事件中解析包名');
                return;
            }

            $root = self::appRoot($composer);

            if (!self::shouldClean($root, $package)) {
                self::log('SKIP', $package . '：无库包清理登记（非 wise 库包或无需清理），跳过');
                return;
            }

            [$exitCode, $output] = self::runCleanup($root, $package);

            self::log(
                $exitCode === 0 ? 'OK' : 'FAIL',
                sprintf('%s：exit=%d %s', $package, $exitCode, trim($output))
            );
        } catch (\Throwable $e) {
            self::log('ERROR', $e->getMessage());
        }
    }

    /**
     * pre-package-uninstall 回调：在文件被删除**之前**写发布快照
     *
     * 为什么必须有这一步：快照记录了"静态资源发布到哪、建了哪些表"，而这些信息
     * 在包被删后就无从反查（包目录 / installed.json / composer.lock 全部更新）。
     * `pre-package-uninstall` 触发时**包文件仍在**，可以现场解析，因此不依赖
     * 任何持久文件是否完好 —— 即使 `runtime/` 被 `php think clear` 清空也能正确清理。
     *
     * @param mixed $event    Composer\Installer\PackageEvent
     * @param mixed $composer Composer\Composer
     */
    public static function onPackagePreUninstall($event = null, $composer = null): void
    {
        try {
            $package = self::packageName($event);

            if ($package === '') {
                self::log('SKIP', 'pre-uninstall：未能从事件中解析包名');
                return;
            }

            $root = self::appRoot($composer);
            $dir  = self::locatePackageDir($root, $package);

            if ($dir !== null) {
                self::runPackageUninstall($root, $package, $dir);
            }

            if (!self::shouldClean($root, $package)) {
                self::log('SKIP', 'pre-uninstall ' . $package . '：无库包清理登记，跳过');
                return;
            }

            if ($dir === null) {
                self::log('SKIP', 'pre-uninstall ' . $package . '：未定位到包目录，无法快照');
                return;
            }

            $entry = (new PackageRegistry($root))->record($package, $dir);

            self::log('SNAPSHOT', sprintf(
                '%s：ident=%s，发布目标 %d 个，配置文件 %d 个，迁移表 %d 张，版本 %d 个',
                $package,
                (string) $entry['ident'],
                count((array) $entry['targets']),
                count((array) ($entry['configs'] ?? [])),
                count((array) $entry['tables']),
                count((array) $entry['versions'])
            ));

            self::purgePublishedConfigs($root, $package, $entry);
        } catch (\Throwable $e) {
            self::log('ERROR', 'pre-uninstall：' . $e->getMessage());
        }
    }

    /**
     * 触发包声明的卸载副作用（`php think wise:package:uninstall <pkg> --silent`）
     *
     * 为什么走子进程：Composer 进程里没有 ThinkPHP App，而 `uninstall()` 是包内代码，
     * 需要完整框架环境（容器、配置、DB 连接）。用子进程还能保证「包文件仍在」这一前提。
     *
     * 快速预判：包 `composer.json` 没有 `extra.think.services` 时不可能实现契约，
     * 直接跳过，避免给每个无关包的移除都起一个 PHP 进程。
     */
    protected static function runPackageUninstall(string $root, string $package, string $dir): void
    {
        if (!self::declaresServices($dir)) {
            return;
        }

        try {
            [$exitCode, $output] = self::runThinkCommand(
                $root,
                ['wise:package:uninstall', $package, '--silent'],
                300
            );

            self::log(
                $exitCode === 0 ? 'UNINSTALL' : 'UNINSTALL_FAIL',
                sprintf('%s：exit=%d %s', $package, $exitCode, trim($output))
            );
        } catch (\Throwable $e) {
            self::log('UNINSTALL_ERROR', $package . '：' . $e->getMessage());
        }
    }

    /**
     * 包是否声明了 ServiceProvider（只有它们才可能实现 PackageInstallable）
     */
    protected static function declaresServices(string $dir): bool
    {
        $file = $dir . DIRECTORY_SEPARATOR . 'composer.json';

        if (!is_file($file)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return false;
        }

        $services = $data['extra']['think']['services'] ?? [];

        if (is_string($services)) {
            return trim($services) !== '';
        }

        return is_array($services) && $services !== [];
    }

    /**
     * 归档宿主 `config/` 下的包配置副本（**必须在包文件被删除之前执行**）
     *
     * `vendor:publish` 把 `extra.think.config` 指向的包内配置复制成 `config/{name}.php`，
     * 副本里常带真实类引用（`\wise\mcp\protocol\ProtocolVersion::CURRENT`、中间件/枚举常量）。
     * 包目录一删，`think\App::loadConfig()` 加载该文件就抛 `Class not found`：
     * 不是「清理命令报错」，而是**整个应用起不来**（含清理命令自身），
     * 因此只能在这里——pre-uninstall、包文件仍在、应用还能正常引导时——先归档移走。
     *
     * 归档而非删除：宿主可能改过参数，文件会被移到 `.wise/removed-config/`，
     * 重装后可对照还原。失败只记日志，绝不阻断 `composer remove`。
     *
     * @param array<string, mixed> $entry 快照条目（含 `configs`）
     */
    protected static function purgePublishedConfigs(string $root, string $package, array $entry): void
    {
        $configs = $entry['configs'] ?? [];

        if (!is_array($configs) || $configs === []) {
            return;
        }

        try {
            $result = (new PackageUninstaller(new PackageRegistry($root)))
                ->purgeConfigFiles($configs, true, $root);

            $archived = [];
            $failed   = [];

            foreach ((array) ($result['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $status = (string) ($item['status'] ?? '');

                if ($status === 'archived') {
                    $archived[] = (string) ($item['archive'] ?? $item['target'] ?? '');
                } elseif ($status === 'failed' || $status === 'unsafe') {
                    $failed[] = (string) ($item['target'] ?? $item['name'] ?? '');
                }
            }

            self::log($failed === [] ? 'CONFIG' : 'CONFIG_FAIL', sprintf(
                '%s：归档 %d 个宿主配置文件%s%s',
                $package,
                count($archived),
                $archived === [] ? '' : '（' . implode('、', $archived) . '）',
                $failed === [] ? '' : '；失败 ' . implode('、', $failed) . '（需手工删除，否则包缺失后站点无法启动）'
            ));
        } catch (\Throwable $e) {
            self::log('CONFIG_ERROR', $package . '：' . $e->getMessage());
        }
    }

    /**
     * 定位包目录（pre-package-uninstall 阶段文件仍在；path 仓库下 vendor 里是软链）
     */
    protected static function locatePackageDir(string $root, string $package): ?string
    {
        $relative = str_replace('/', DIRECTORY_SEPARATOR, $package);

        foreach ([
            $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . $relative,
            $root . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . $relative,
        ] as $candidate) {
            $real = realpath($candidate);

            if ($real !== false && is_dir($real) && is_file($real . DIRECTORY_SEPARATOR . 'composer.json')) {
                return $real;
            }
        }

        return null;
    }

    /**
     * 从 PackageEvent 取被卸载的包名
     *
     * @param mixed $event
     */
    public static function packageName($event): string
    {
        if (is_string($event)) {
            return trim($event);
        }

        if (!is_object($event)) {
            return '';
        }

        try {
            if (method_exists($event, 'getOperation')) {
                $operation = $event->getOperation();

                if (is_object($operation) && method_exists($operation, 'getPackage')) {
                    $package = $operation->getPackage();

                    if (is_object($package) && method_exists($package, 'getName')) {
                        return trim((string) $package->getName());
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

    /**
     * 应用根目录：优先问 Composer 的 vendor-dir，回退到本文件位置推导
     *
     * @param mixed $composer
     */
    public static function appRoot($composer = null): string
    {
        try {
            if (is_object($composer) && method_exists($composer, 'getConfig')) {
                $vendorDir = (string) $composer->getConfig()->get('vendor-dir');

                if ($vendorDir !== '') {
                    return rtrim(dirname($vendorDir), '/\\');
                }
            }
        } catch (\Throwable $e) {
        }

        return rtrim(dirname(__DIR__, 3), '/\\');
    }

    /**
     * 是否值得清理：登记过（快照）或包目录仍在且声明了清理相关的元数据
     *
     * 目的：避免对无关的普通 composer 包做任何动作。
     *
     * 快照读取一律走 {@see PackageRegistry}（优先 `.wise/`，并兼容旧位置 `runtime/`）：
     * 早期版本此处硬编码 `runtime/package_registry.json`，快照迁到 `.wise/` 之后，
     * 若启动时读不到 runtime 旧文件，`pre-package-uninstall` 就会误判为"无登记"而漏拍快照。
     */
    protected static function shouldClean(string $root, string $package): bool
    {
        if ((new PackageRegistry($root))->get($package) !== null) {
            return true;
        }

        if (str_starts_with($package, 'wiseadmin/')) {
            return true;
        }

        $dir = self::locatePackageDir($root, $package);

        if ($dir === null) {
            return false;
        }

        $composerFile = $dir . DIRECTORY_SEPARATOR . 'composer.json';

        if (!is_file($composerFile)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($composerFile), true);
        if (!is_array($data)) {
            return false;
        }

        if (isset($data['extra']['think']['publish']) || isset($data['extra']['think']['ident'])) {
            return true;
        }

        if (isset($data['extra']['think']['config']) && $data['extra']['think']['config'] !== []) {
            return true;
        }

        return is_dir($dir . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    }

    /**
     * 转发到 CLI
     *
     * @return array{0:int, 1:string} [退出码, 输出]
     */
    protected static function runCleanup(string $root, string $package): array
    {
        return self::runThinkCommand($root, ['wise:package:cleanup', $package, '--apply', '--silent']);
    }

    /**
     * 以子进程执行 `php think <args>`
     *
     * @param  string[] $args
     * @return array{0:int, 1:string} [退出码, 输出]
     */
    protected static function runThinkCommand(string $root, array $args, int $timeout = 600): array
    {
        $php   = PHP_BINARY !== '' ? PHP_BINARY : 'php';
        $think = $root . DIRECTORY_SEPARATOR . 'think';

        $command = escapeshellarg($php) . ' ' . escapeshellarg($think);

        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg((string) $arg);
        }

        $processClass = 'Symfony\\Component\\Process\\Process';

        if (class_exists($processClass)) {
            try {
                $process = $processClass::fromShellCommandline($command, $root, null, null, $timeout);
                $process->run();

                return [
                    (int) $process->getExitCode(),
                    (string) $process->getOutput() . (string) $process->getErrorOutput(),
                ];
            } catch (\Throwable $e) {
            }
        }

        $output   = [];
        $exitCode = 1;

        if (function_exists('exec')) {
            @exec($command . ' 2>&1', $output, $exitCode);
        }

        return [$exitCode, implode(PHP_EOL, $output)];
    }

    /**
     * 追加日志到 runtime/package_cleanup.log（与 CLI 共用）
     *
     * 走 {@see RuntimeFile}：目录 0775 / 文件 0664，避免 composer 以 root 运行时
     * 留下 Web 进程无法写入的日志文件。
     */
    protected static function log(string $action, string $message): void
    {
        try {
            $file = rtrim(self::appRoot(), '/\\')
                . DIRECTORY_SEPARATOR . 'runtime'
                . DIRECTORY_SEPARATOR . 'package_cleanup.log';

            $line = sprintf('[%s] composer:%s %s', date('Y-m-d H:i:s'), $action, $message);

            if (strlen($line) > 2000) {
                $line = substr($line, 0, 2000) . '…';
            }

            RuntimeFile::append($file, $line . PHP_EOL);
        } catch (\Throwable $e) {
        }
    }
}
