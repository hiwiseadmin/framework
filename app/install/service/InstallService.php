<?php
declare(strict_types=1);

namespace app\install\service;

use think\facade\Db;
use think\facade\Config;
use think\facade\App;
use think\facade\Cache;
use think\facade\Env;

class InstallService
{
    /** 最低 PHP 版本要求（与 composer.json 的 require.php 保持一致） */
    public const MIN_PHP_VERSION = '8.1.0';

    /** 最低 MySQL 版本要求 */
    public const MIN_MYSQL_VERSION = '5.7.0';

    /** 产品名称（与 release/manifest.json / composer.json 保持同一品牌） */
    public const PRODUCT_NAME = 'WiseAdmin';

    /** 产品官网 */
    public const WEBSITE = 'https://www.wiseadmin.top';

    /**
     * 安装锁文件相对路径（与 CLI 安装命令 app/install/command/Install.php 保持一致）
     * 统一存放于 {root}/app/install/install.lock
     */
    public const LOCK_FILE_REL = 'app' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'install.lock';

    /**
     * 获取安装锁文件绝对路径
     */
    public static function getLockFilePath(): string
    {
        return App::getRootPath() . self::LOCK_FILE_REL;
    }

    /**
     * 检查是否已安装
     *
     * 判定 = 「存在 install.lock」**且**「.env 里有数据库配置」。
     *
     * 只看锁文件不够：发布包历史上误带过一份开发机的 `app/install/install.lock`，
     * 若只认文件，全新站点一落地就被判为“已安装”——CLI 直接拒绝安装、
     * 网页安装向导也只剩“已安装”提示。真实安装一定会把 DB_* 写进 .env，
     * 所以「有锁但 .env 无 DB_NAME」一律判为**陈旧锁**，视为未安装。
     *
     * 反向约束（安全）：已配置数据库、只是此刻连不上时，**仍然算已安装**。
     * 否则数据库抖动期间 /install 会重新开放，可被用来重建管理员账号。
     */
    public static function checkInstalled(): bool
    {
        if (!file_exists(self::getLockFilePath())) {
            return false;
        }

        return self::hasDatabaseConfig();
    }

    /**
     * .env 是否已有数据库配置（安装完成的前提条件，不判断连接是否可用）。
     *
     * 只做文件内容匹配，不依赖 Env 是否已加载，CLI / Web / 早期中间件都能调用。
     */
    public static function hasDatabaseConfig(): bool
    {
        if (!is_file(App::getRootPath() . '.env')) {
            return false;
        }

        $raw = (string) @file_get_contents(App::getRootPath() . '.env');
        if ($raw === '') {
            return false;
        }

        return preg_match('/^[ \t]*(?:export[ \t]+)?DB_NAME[ \t]*=[ \t]*\S+/m', $raw) === 1;
    }

    /**
     * 是否放开「重新安装」（CLI `--force` / 网页重装入口）。
     *
     * 安全默认是**拒绝**：只有 .env 显式写 `ALLOW_REINSTALL = true` 才放开。
     * 安装流程写出的 .env 模板自身就是 `false`，因此生产环境默认不可能被
     * `php think install --force` 或网页重装清库；需要重装时显式改 true
     * （网页重装还需同时配置 REINSTALL_KEY）。
     *
     * 兼容旧写法：`1/true/yes/on` 视为开启；其余（含缺省、false、空值）一律视为关闭。
     */
    public static function reinstallAllowed(): bool
    {
        $value = env('ALLOW_REINSTALL', false);
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * 判断当前是否允许网页版「重新安装」。
     *
     *   1. 未安装时不存在“重装”概念，返回 false；
     *   2. 已安装但未显式放开 ALLOW_REINSTALL 时，禁止网页重装
     *      （与 CLI 的 --force 守卫同源，防止生产环境误操作清空数据库）。
     *
     * 注意：本方法只判定“是否放开重装入口”，真正执行前还需校验 REINSTALL_KEY。
     */
    public static function canReinstall(): bool
    {
        if (!self::checkInstalled()) {
            return false;
        }

        return self::reinstallAllowed();
    }
    
    /**
     * 检查环境要求
     */
    public static function checkEnvironment(): array
    {
        $requirements = [
            'php_version' => [
                'name' => 'PHP版本',
                'require' => '>=' . self::MIN_PHP_VERSION,
                'current' => PHP_VERSION,
                'result' => version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>='),
            ],
            'pdo_mysql' => [
                'name' => 'PDO MySQL扩展',
                'require' => '必需',
                'current' => extension_loaded('pdo_mysql') ? '已安装' : '未安装',
                'result' => extension_loaded('pdo_mysql'),
            ],
            'openssl' => [
                'name' => 'OpenSSL扩展',
                'require' => '必需',
                'current' => extension_loaded('openssl') ? '已安装' : '未安装',
                'result' => extension_loaded('openssl'),
            ],
            'mbstring' => [
                'name' => 'Mbstring扩展',
                'require' => '必需',
                'current' => extension_loaded('mbstring') ? '已安装' : '未安装',
                'result' => extension_loaded('mbstring'),
            ],
            'json' => [
                'name' => 'JSON扩展',
                'require' => '必需',
                'current' => extension_loaded('json') ? '已安装' : '未安装',
                'result' => extension_loaded('json'),
            ],
        ];
        
        return $requirements;
    }
    
    /**
     * 检查目录权限
     *
     * 只对外展示相对路径（display），不暴露服务器绝对路径，避免信息泄露。
     */
    public static function checkDirectoryPermissions(): array
    {
        $rootPath = App::getRootPath();
        $directories = [
            'runtime' => [
                'path' => $rootPath . 'runtime',
                'display' => 'runtime/',
                'require' => '可读写',
                'mode' => 'writable',
            ],
            'public/uploads' => [
                'path' => $rootPath . 'public' . DIRECTORY_SEPARATOR . 'uploads',
                'display' => 'public/uploads/',
                'require' => '可读写',
                'mode' => 'writable',
            ],
            'config' => [
                'path' => App::getConfigPath(),
                'display' => 'config/',
                'require' => '可读',
                'mode' => 'readable',
            ],
            '.env' => [
                'path' => $rootPath . '.env',
                'display' => '项目根目录/.env',
                'label' => '环境配置文件',
                'require' => '可写',
                'mode' => 'env',
            ],
        ];

        $results = [];
        foreach ($directories as $name => $dir) {
            $ok = false;
            if ($dir['mode'] === 'writable') {
                if (!is_dir($dir['path'])) {
                    @mkdir($dir['path'], 0755, true);
                }
                $ok = is_dir($dir['path']) && is_writable($dir['path']);
            } elseif ($dir['mode'] === 'env') {
                $ok = file_exists($dir['path'])
                    ? is_writable($dir['path'])
                    : is_writable($rootPath);
            } else {
                $ok = is_dir($dir['path']) && is_readable($dir['path']);
            }

            $current = $ok
                ? ($dir['mode'] === 'readable' ? '可读' : '可写')
                : ($dir['mode'] === 'readable' ? '不可读' : '不可写');

            $results[$name] = [
                'name' => $dir['label'] ?? $name,
                'path' => $dir['display'],
                'require' => $dir['require'],
                'current' => $current,
                'result' => $ok,
            ];
        }

        return $results;
    }
    
    /**
     * 生成本机回环地址的候选主机名列表
     *
     * MySQL 把 'user'@'localhost' 与 'user'@'127.0.0.1' 当作两个独立账号，专用账号往往只授权了
     * 其中一个。用户按安装页默认填 127.0.0.1 时，自动依次尝试 localhost / 127.0.0.1，
     * 命中可用账号后沿用实际主机名，避免用户为适配框架去手动调整数据库授权。
     *
     * @return string[]
     */
    public static function candidateHosts(string $host): array
    {
        $host = trim($host);
        if ($host === '') {
            return [''];
        }

        $lower = strtolower($host);
        if ($lower === '127.0.0.1') {
            return ['127.0.0.1', 'localhost'];
        }
        if ($lower === 'localhost') {
            return ['localhost', '127.0.0.1'];
        }
        if ($lower === '::1') {
            return ['::1', '127.0.0.1', 'localhost'];
        }

        return [$host];
    }

    /**
     * 按候选主机依次尝试建立 PDO 连接，返回首个成功的连接与实际使用的主机名
     *
     * @return array{pdo:\PDO,hostname:string}
     */
    private static function connectDatabase(array $config): array
    {
        $lastError = null;
        foreach (self::candidateHosts((string) ($config['hostname'] ?? '')) as $host) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;charset=utf8mb4',
                $host,
                $config['hostport']
            );

            try {
                $pdo = new \PDO($dsn, $config['username'], $config['password'] ?? '', [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_TIMEOUT => 5,
                ]);

                return ['pdo' => $pdo, 'hostname' => $host];
            } catch (\PDOException $e) {
                $lastError = $e;
            }
        }

        throw $lastError ?? new \PDOException('无法连接到数据库服务器');
    }

    /**
     * 将数据库认证失败（1045）等 PDO 异常转为带排查提示的文案
     */
    private static function formatConnectionError(\Throwable $e): string
    {
        $raw = $e->getMessage();
        if (str_contains($raw, '1045')) {
            return '连接失败: ' . $raw
                . '。MySQL 将 localhost 与 127.0.0.1 视为两个独立账号，安装器已自动依次尝试这两个主机；'
                . '全部失败通常说明用户名/密码不匹配，或该账号未授权给本机（默认本地 MySQL 可直接使用 root 账号），'
                . '也可能是默认安装遗留的匿名账号遮蔽了授权。';
        }

        return '连接失败: ' . $raw;
    }

    /**
     * 测试数据库连接
     */
    public static function testDatabaseConnection(array $config): array
    {
        $requestedHost = (string) ($config['hostname'] ?? '');
        try {
            $conn = self::connectDatabase($config);
            $pdo = $conn['pdo'];
            $hostname = $conn['hostname'];

            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([(string) $config['database']]);
            $databaseExists = $stmt->fetchColumn() !== false;

            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $versionOk = version_compare($version, self::MIN_MYSQL_VERSION, '>=');

            $message = $databaseExists ?
                '数据库连接成功，数据库已存在' :
                '数据库连接成功，数据库不存在将自动创建';
            if ($hostname !== $requestedHost) {
                $message .= '（已自动匹配可用主机：' . $hostname . '）';
            }

            return [
                'success' => true,
                'hostname' => $hostname,
                'database_exists' => $databaseExists,
                'database_version' => $version,
                'version_ok' => $versionOk,
                'message' => $message,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'hostname' => $requestedHost,
                'message' => self::formatConnectionError($e),
                'error_code' => $e->getCode(),
            ];
        }
    }
    
    /**
     * 写入配置文件
     */
    public static function writeConfig(array $config): bool
    {
        $envPath = App::getRootPath() . '.env';
        
        if (file_exists($envPath)) {
            copy($envPath, $envPath . '.backup-' . date('YmdHis'));
        }
        
        $envContent = self::generateEnvContent($config);
        $result = file_put_contents($envPath, $envContent);

        try {
            $seed = new \wise\support\env\EnvSeedService();
            $report = $seed->seed($envPath, App::getRootPath() . 'vendor');
            foreach ($report['warnings'] as $warning) {
                error_log('[env-seed] ' . $warning);
            }
        } catch (\Throwable $e) {
        }

        try {
            app()->env->load($envPath);
        } catch (\Throwable $e) {
        }

        try {
            $dbConfig = config('database');
            if (is_array($dbConfig) && isset($dbConfig['connections'])) {
                foreach ($dbConfig['connections'] as $connName => $connConfig) {
                    $dbConfig['connections'][$connName]['hostname'] = env('DB_HOST', $connConfig['hostname'] ?? '');
                    $dbConfig['connections'][$connName]['hostport'] = env('DB_PORT', $connConfig['hostport'] ?? '');
                    $dbConfig['connections'][$connName]['database'] = env('DB_NAME', $connConfig['database'] ?? '');
                    $dbConfig['connections'][$connName]['username'] = env('DB_USER', $connConfig['username'] ?? '');
                    $dbConfig['connections'][$connName]['password'] = env('DB_PASS', $connConfig['password'] ?? '');
                    $dbConfig['connections'][$connName]['prefix']  = env('DB_PREFIX', $connConfig['prefix'] ?? '');
                }
                \think\facade\Config::set(['database' => $dbConfig], '');
            }
        } catch (\Throwable $e) {
        }

        return $result !== false;
    }
    
    /**
     * 执行安装
     */
    public static function executeInstall(array $config): array
    {
        set_time_limit(300);
        
        try {
            if (!self::writeConfig($config)) {
                throw new \Exception('配置文件写入失败，请检查目录权限');
            }

            self::clearMenuSyncState();
            
            self::createDatabase($config);

            try {
                self::clearDatabaseTables($config);
            } catch (\Throwable $e) {
                throw new \Exception('准备安装环境失败: ' . $e->getMessage());
            }
            
            $migrationResult = self::runMigrations();
            if (!$migrationResult['success']) {
                throw new \Exception('数据库迁移失败: ' . $migrationResult['message']);
            }
            
            $seedResult = self::runSeeds($config);
            if (!$seedResult['success']) {
                throw new \Exception('数据初始化失败: ' . $seedResult['message']);
            }
            
            self::importInitData($config);

            $packageResult = self::installPackages();
            if (!$packageResult['success']) {
                error_log('[package-install] ' . $packageResult['message']);
            }

            self::generatePermissions($config);
            
            self::createLockFile($config);
            
            self::clearCache();
            
            return [
                'success' => true,
                'message' => '安装成功',
                'data' => [
                    'admin_url' => url('/admin/login')->build(),
                    'admin_user' => $config['admin_username'],
                ],
            ];
        } catch (\Exception $e) {
            self::restoreBackup();
            
            return [
                'success' => false,
                'message' => '安装失败: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ];
        }
    }
    
    /**
     * 准备安装环境：删除目标数据库中与当前表前缀匹配的旧表
     *
     * 与 CLI `php think install --force` 的清库口径一致：只清理当前表前缀开头的表，
     * 同库其它应用的数据不受影响；空前缀无法安全界定归属，直接跳过。
     *
     * @return int 实际删除的表数量
     */
    public static function clearDatabaseTables(array $config): int
    {
        $prefix = trim((string) ($config['prefix'] ?? 'ws_'));
        if ($prefix === '') {
            return 0;
        }

        $conn = self::connectDatabase($config);
        $pdo = $conn['pdo'];

        $dbName = str_replace('`', '``', (string) $config['database']);
        $pdo->exec("USE `{$dbName}`");

        $allTables = $pdo->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM);
        $tables = [];
        foreach ($allTables as $row) {
            $table = (string) ($row[0] ?? '');
            $type = strtoupper((string) ($row[1] ?? ''));
            if ($type === 'BASE TABLE' && str_starts_with($table, $prefix)) {
                $tables[] = $table;
            }
        }

        if ($tables === []) {
            return 0;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $quoted = str_replace('`', '``', $table);
                $pdo->exec("DROP TABLE IF EXISTS `{$quoted}`");
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        return count($tables);
    }

    /**
     * 创建数据库
     */
    private static function createDatabase(array $config): void
    {
        try {
            $conn = self::connectDatabase($config);
            $pdo = $conn['pdo'];

            $pdo->exec("SET time_zone = '+8:00'");

            $sql = sprintf(
                "CREATE DATABASE IF NOT EXISTS `%s` 
                DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
                $config['database']
            );

            $pdo->exec($sql);

            $pdo->exec("USE `{$config['database']}`");

        } catch (\Throwable $e) {
            throw new \Exception('数据库创建失败: ' . $e->getMessage());
        }
    }
    
    /**
     * 运行迁移 - 调用命令行
     */
    private static function runMigrations(): array
    {
        try {
            $rootPath = App::getRootPath();

            $command = sprintf(
                '"%s" "%sthink" migrate:run 2>&1',
                PHP_BINARY,
                $rootPath
            );

            $output = [];
            $returnCode = 0;
            $executed = false;

            if (function_exists('exec')) {
                exec($command, $output, $returnCode);
                $executed = true;
            }

            if ($executed && $returnCode === 0) {
                return [
                    'success' => true,
                    'message' => '数据库迁移完成',
                    'output' => $output,
                ];
            }

            $consoleOutput = \think\facade\Console::call('migrate:run');
            $outputText = $consoleOutput !== null && method_exists($consoleOutput, 'fetch')
                ? trim((string) $consoleOutput->fetch())
                : '';
            if ($outputText !== '' && preg_match('/(Exception|SQLSTATE|Error\b)/i', $outputText)) {
                throw new \Exception($outputText);
            }

            if (!$executed) {
                return [
                    'success' => true,
                    'message' => '数据库迁移完成',
                    'output' => [$outputText],
                ];
            }

            throw new \Exception(implode("\n", $output));
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
    
    /**
     * 直接运行迁移（备选方案）
     */
    private static function runMigrationsDirectly(): void
    {
        $migratePath = App::getRootPath() . 'database/migrations/';
        
        if (!is_dir($migratePath)) {
            throw new \Exception('迁移目录不存在: ' . $migratePath);
        }
        
        $migrationFiles = glob($migratePath . '*.php');
        
        if (empty($migrationFiles)) {
            return;
        }
        
        foreach ($migrationFiles as $migrationFile) {
            $className = '\\app\\database\\migrations\\' . 
                        pathinfo($migrationFile, PATHINFO_FILENAME);
            
            if (!class_exists($className)) {
                require_once $migrationFile;
            }
            
            if (class_exists($className)) {
                $instance = new $className();
                if (method_exists($instance, 'up')) {
                    $instance->up();
                }
            }
        }
    }
    
    /**
     * 运行数据填充
     */
    private static function runSeeds(array $config): array
    {
        try {
            $seedsPath = App::getRootPath() . 'database/seeds/';
            
            if (!is_dir($seedsPath)) {
                return self::createDefaultData($config);
            }
            
            $seedFiles = glob($seedsPath . '*.php');
            
            if (empty($seedFiles)) {
                return self::createDefaultData($config);
            }
            
            $results = [];
            foreach ($seedFiles as $seedFile) {
                $fileName = pathinfo($seedFile, PATHINFO_FILENAME);
                
                try {
                    require_once $seedFile;
                    
                    $className = self::convertToClassName($fileName);
                    
                    if (!class_exists($className)) {
                        $className = '\\app\\database\\seeds\\' . $className;
                        
                        if (!class_exists($className)) {
                            $results[] = [
                                'file' => $fileName,
                                'success' => false,
                                'message' => '类不存在',
                            ];
                            continue;
                        }
                    }
                    
                    $instance = new $className();
                    
                    if (method_exists($instance, 'run')) {
                        $instance->run();
                        $results[] = [
                            'file' => $fileName,
                            'success' => true,
                            'message' => '执行成功',
                        ];
                    } else {
                        $results[] = [
                            'file' => $fileName,
                            'success' => false,
                            'message' => '无run方法',
                        ];
                    }
                } catch (\Exception $e) {
                    $results[] = [
                        'file' => $fileName,
                        'success' => false,
                        'message' => $e->getMessage(),
                    ];
                    throw $e;
                }
            }
            
            self::updateAdminAccount($config);
            
            return [
                'success' => true,
                'message' => '数据填充完成',
                'results' => $results,
            ];
            
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => '数据填充失败: ' . $e->getMessage(),
            ];
        }
    }
    
    /**
     * 执行接入型 Composer 包安装链（等价于 `php think wise:package:install --all`）
     *
     * 安装流程在「迁移 + 初始化数据」之后调用，补齐包级 seeds / 生命周期 / 菜单同步 /
     * 资源发布 / 卸载快照登记。命令本身幂等，重复执行安全；失败不阻断安装。
     *
     * @return array{success:bool,message:string,output:string}
     */
    public static function installPackages(): array
    {
        $shellOutput = '';

        try {
            if (function_exists('exec')) {
                $command = sprintf(
                    '"%s" "%sthink" wise:package:install --all 2>&1',
                    self::resolvePhpCliBinary(),
                    rtrim((string) App::getRootPath(), '/\\') . DIRECTORY_SEPARATOR
                );
                $lines   = [];
                $exitCode = 1;
                exec($command, $lines, $exitCode);
                $shellOutput = implode("\n", $lines);

                if ($exitCode === 0) {
                    return [
                        'success' => true,
                        'message' => '接入型 Composer 包安装完成',
                        'output'  => $shellOutput,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $shellOutput = $e->getMessage();
        }

        try {
            $consoleOutput = \think\facade\Console::call('wise:package:install', ['--all']);
            $text = trim($consoleOutput !== null && method_exists($consoleOutput, 'fetch')
                ? (string) $consoleOutput->fetch()
                : (string) $consoleOutput);

            if (!str_contains($text, '存在失败步骤')) {
                return [
                    'success' => true,
                    'message' => '接入型 Composer 包安装完成',
                    'output'  => $text,
                ];
            }

            return [
                'success' => false,
                'message' => '包安装存在失败步骤，可稍后重试：php think wise:package:install --all',
                'output'  => trim($shellOutput . "\n" . $text),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => '包安装失败：' . $e->getMessage(),
                'output'  => trim($shellOutput . "\n" . $e->getMessage()),
            ];
        }
    }

    /**
     * 解析可执行的 PHP CLI 二进制
     *
     * Web/FPM 下 PHP_BINARY 可能指向 php-fpm（不能直接执行 think 脚本），
     * 优先用 Symfony PhpExecutableFinder 定位 CLI，再回退到当前 CLI 进程或 PATH。
     */
    private static function resolvePhpCliBinary(): string
    {
        if (class_exists(\Symfony\Component\Process\PhpExecutableFinder::class)) {
            try {
                $found = (new \Symfony\Component\Process\PhpExecutableFinder())->find(false);
                if (is_string($found) && $found !== '') {
                    return $found;
                }
            } catch (\Throwable $e) {
            }
        }

        if (PHP_BINARY !== '' && in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true)) {
            return PHP_BINARY;
        }

        return 'php';
    }

    /**
     * 导入框架级初始化数据（SQL 文件）
     *
     * 在迁移与种子数据之后执行，此时 config 等表已就绪。
     * 导入失败不阻断安装，仅记录日志。
     */
    private static function importInitData(array $config): void
    {
        try {
            $result = InitDataService::import([
                '__SITE_NAME__'   => $config['site_name'] ?? '后台管理系统',
                '__ADMIN_EMAIL__' => $config['admin_email'] ?? (($config['admin_username'] ?? 'admin') . '@example.com'),
            ]);

            if (!$result['success']) {
                error_log('[init-data] 导入失败：' . implode('；', $result['errors']));
            }
        } catch (\Throwable $e) {
            error_log('[init-data] 异常：' . $e->getMessage());
        }
    }
    
    /**
     * 生成权限列表（菜单派生 + 控制器注解派生）
     *
     * 在迁移与初始化数据之后执行，此时 menus / auth_permissions 表已就绪。
     * 失败不阻断安装，仅记录日志。
     */
    private static function generatePermissions(array $config): void
    {
        try {
            $result = \app\install\service\PermissionInitService::build();
            error_log(sprintf(
                '[permission-init] 菜单派生 %d 条，Attribute 派生 %d 条',
                $result['menus'],
                $result['attributes']
            ));
        } catch (\Throwable $e) {
            error_log('[permission-init] 异常：' . $e->getMessage());
        }
    }
    
    /**
     * 创建默认数据（管理员账户）
     *
     * 与 CLI 安装命令 createAdmin() 保持同一落库口径：管理员表为 `{prefix}admins`。
     */
    private static function createDefaultData(array $config): array
    {
        try {
            self::upsertAdminAccount($config);

            return [
                'success' => true,
                'message' => '默认数据创建完成',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => '创建默认数据失败: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * 更新管理员账户信息
     */
    private static function updateAdminAccount(array $config): void
    {
        try {
            self::upsertAdminAccount($config);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 写入/更新管理员账户（按用户名 upsert，口径与 CLI createAdmin() 一致）
     */
    private static function upsertAdminAccount(array $config): void
    {
        $now = date('Y-m-d H:i:s');
        $username = (string) ($config['admin_username'] ?? 'admin');
        $password = password_hash((string) ($config['admin_password'] ?? ''), PASSWORD_DEFAULT);
        $email = (string) ($config['admin_email'] ?? $username . '@example.com');

        $exists = Db::name('admins')->where('username', $username)->find();
        if ($exists) {
            Db::name('admins')->where('username', $username)->update([
                'password' => $password,
                'email' => $email,
                'nickname' => '超级管理员',
                'status' => 1,
                'update_time' => $now,
            ]);
            return;
        }

        Db::name('admins')->insert([
            'username' => $username,
            'password' => $password,
            'nickname' => '超级管理员',
            'email' => $email,
            'status' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }
    
    /**
     * 安装方式常量（写入 install.lock 的 install_mode 字段）
     */
    public const INSTALL_MODE_CLI = 'cli';
    public const INSTALL_MODE_WEB = 'web';

    /**
     * 构建统一的安装锁数据（CLI / Web 共用同一格式）
     *
     * @param array<string,mixed> $config 安装配置（hostname/database/hostport/admin_username 或 admin_user/site_name）
     * @param string $installMode self::INSTALL_MODE_CLI | self::INSTALL_MODE_WEB
     * @return array<string,mixed>
     */
    public static function buildLockData(array $config, string $installMode): array
    {
        return [
            'install_time' => date('Y-m-d H:i:s'),
            'version'      => app_version(),
            'site_name'    => (string) ($config['site_name'] ?? '后台管理系统'),
            'admin_user'   => (string) ($config['admin_username'] ?? $config['admin_user'] ?? 'admin'),
            'db_host'      => (string) ($config['hostname'] ?? ''),
            'db_port'      => (string) ($config['hostport'] ?? '3306'),
            'db_name'      => (string) ($config['database'] ?? ''),
            'install_mode' => $installMode,
        ];
    }

    /**
     * 写入统一的安装锁文件（CLI / Web 共用，格式由 buildLockData() 定义）
     *
     * @param array<string,mixed> $config 安装配置
     * @param string $installMode self::INSTALL_MODE_CLI | self::INSTALL_MODE_WEB
     */
    public static function writeLockFile(array $config, string $installMode): string
    {
        $lockFile = self::getLockFilePath();
        $dir = dirname($lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $data = self::buildLockData($config, $installMode);
        if (file_put_contents($lockFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
            throw new \Exception('创建安装锁文件失败');
        }

        @chmod($lockFile, 0644);

        return $lockFile;
    }

    /**
     * 创建安装锁文件（Web 安装）
     */
    private static function createLockFile(array $config): void
    {
        self::writeLockFile($config, self::INSTALL_MODE_WEB);
    }
    
    /**
     * 清除缓存
     */
    private static function clearCache(): void
    {
        try {
            $cacheDir = App::getRootPath() . 'runtime/cache/';
            if (is_dir($cacheDir)) {
                array_map('unlink', glob($cacheDir . '*'));
            }
            
            Cache::clear();
            
        } catch (\Exception $e) {
        }
    }
    
    /**
     * 恢复备份配置
     */
    private static function restoreBackup(): void
    {
        $envPath = App::getRootPath() . '.env';
        $backups = glob($envPath . '.backup-*');
        
        if (!empty($backups)) {
            rsort($backups);
            $latestBackup = $backups[0];
            
            if (file_exists($latestBackup)) {
                copy($latestBackup, $envPath);
                unlink($latestBackup);
            }
        }
    }
    
    /**
     * 确保 .env 中存在后台安全入口 ADMIN_ENTRY（缺失时自动生成 24 位随机串）
     *
     * 目的：避免所有安装共用源码里写死的默认入口。入口写入 .env（不入版本库、
     * 发布不覆盖），由安装流程（CLI / Web）统一幂等生成。
     *
     * 幂等约束：键已存在则绝不动它——重装 / 二次安装不会洗掉用户已设置的入口，
     * 与 EnvSeedService 的「不覆盖已有键」策略保持一致。
     *
     * @param string $content .env 内容（引用传入/传出）
     * @return bool 是否生成了新入口（true=本次写入）
     */
    public static function ensureAdminEntryKey(string &$content): bool
    {
        if (preg_match('/^ADMIN_ENTRY\s*=/m', $content)) {
            return false;
        }

        try {
            $entry = self::generateRandomToken(24);
        } catch (\Throwable $e) {
            return false;
        }

        $content .= "\n; 后台安全入口：开启安全入口功能(config/entry.php 的 enabled)后，需先访问该地址才能进入 /admin；若泄露请删除本行后重新安装生成\nADMIN_ENTRY = {$entry}\n";

        return true;
    }

    /**
     * 读取当前安装写入的后台安全入口。
     *
     * 安装刚写完 .env 时，运行期 env() 可能仍是安装前的值，因此直接读 .env 兜底。
     */
    public static function adminEntry(): string
    {
        $entry = trim((string) env('ADMIN_ENTRY', ''));
        if ($entry !== '') {
            return $entry;
        }

        $envPath = App::getRootPath() . '.env';
        if (!is_file($envPath)) {
            return '';
        }

        $content = (string) @file_get_contents($envPath);
        if (preg_match('/^[ \t]*(?:export[ \t]+)?ADMIN_ENTRY[ \t]*=[ \t]*["\']?([^"\'\s]+)/m', $content, $m)) {
            return trim($m[1]);
        }

        return '';
    }

    /**
     * 生成 URL 路径可直接使用的随机 token（去除易混淆字符 0/O/1/l/I）
     */
    private static function generateRandomToken(int $length): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out   = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $out;
    }

    /**
     * 生成.env内容
     */
    private static function generateEnvContent(array $config): string
    {
        $envPath = App::getRootPath() . '.env';
        
        if (file_exists($envPath)) {
            $envContent = file_get_contents($envPath);
        } else {
            $envContent = <<<ENV
APP_DEBUG = false
ALLOW_REINSTALL = false
; 网页重装安全码：留空则网页重装入口禁用，需手动设置后方可启用
REINSTALL_KEY =

APP_NAME = 后台管理系统

DB_TYPE = mysql
DB_HOST = 127.0.0.1
DB_NAME = 
DB_USER = root
DB_PASS = 
DB_PORT = 3306
DB_CHARSET = utf8mb4
DB_PREFIX = ws_

ENV;
        }
        
        self::normalizeDbBlock($envContent, [
            'DB_HOST'   => $config['hostname'] ?? '127.0.0.1',
            'DB_NAME'   => $config['database'] ?? '',
            'DB_USER'   => $config['username'] ?? 'root',
            'DB_PASS'   => $config['password'] ?? '',
            'DB_PORT'   => $config['hostport'] ?? '3306',
            'DB_PREFIX' => $config['prefix'] ?? 'ws_',
        ]);
        
        $siteName = strtr((string) ($config['site_name'] ?? '后台管理系统'), ['\\' => '\\\\', '$' => '\\$']);
        if (preg_match('/^APP_NAME\s*=/m', $envContent)) {
            $envContent = preg_replace('/^APP_NAME\s*=\s*.*/m', 'APP_NAME = ' . $siteName, $envContent);
        } else {
            $envContent .= "\nAPP_NAME = {$siteName}";
        }
        
        foreach (['APP_DEBUG' => 'false', 'ALLOW_REINSTALL' => 'false'] as $envKey => $envValue) {
            if (preg_match('/^[ \t]*(?:export[ \t]+)?' . $envKey . '[ \t]*=/m', $envContent)) {
                $envContent = preg_replace(
                    '/^[ \t]*(?:export[ \t]+)?' . $envKey . '[ \t]*=.*/m',
                    $envKey . ' = ' . $envValue,
                    $envContent
                );
            } else {
                $envContent .= "\n{$envKey} = {$envValue}";
            }
        }

        self::ensureAdminEntryKey($envContent);

        return $envContent;
    }
    
    /**
     * 将数据库相关配置规整为「紧随 APP_NAME 之后的规范块」，杜绝重装时
     * DB_PORT 因在已有 .env 中缺失而被追加到文件末尾（wise-* 包播种之后）。
     *
     * 做法：
     *   1. 剔除 content 中所有零散的 DB_* 行（含可能散落在文件尾部的 DB_PORT）；
     *   2. 在 APP_NAME 行之后重建规范顺序的 DB 块。
     * wise-* 包配置不在此处理，恒由 EnvSeedService 幂等追加在文件末尾。
     *
     * @param string $content 引用传入/传出
     * @param array<string,string> $db 键 DB_HOST/DB_NAME/DB_USER/DB_PASS/DB_PORT/DB_PREFIX => 值
     */
    private static function normalizeDbBlock(string &$content, array $db): void
    {
        $lines = explode("\n", $content);
        $kept = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed !== '' && $trimmed[0] !== '#' && $trimmed[0] !== ';') {
                if (preg_match('/^(?:export\s+)?DB_[A-Za-z0-9_]*\s*=/', $trimmed)) {
                    continue;
                }
            }
            $kept[] = $line;
        }
        $content = implode("\n", $kept);

        $esc = static fn(string $v): string => strtr($v, ['\\' => '\\\\', '$' => '\\$']);
        $block = "DB_TYPE = mysql\n"
            . "DB_HOST = "   . $esc((string) ($db['DB_HOST']   ?? '127.0.0.1')) . "\n"
            . "DB_NAME = "   . $esc((string) ($db['DB_NAME']   ?? '')) . "\n"
            . "DB_USER = "   . $esc((string) ($db['DB_USER']   ?? 'root')) . "\n"
            . "DB_PASS = "   . $esc((string) ($db['DB_PASS']   ?? '')) . "\n"
            . "DB_PORT = "   . $esc((string) ($db['DB_PORT']   ?? '3306')) . "\n"
            . "DB_CHARSET = utf8mb4\n"
            . "DB_PREFIX = " . $esc((string) ($db['DB_PREFIX'] ?? 'ws_')) . "\n";

        if (preg_match('/^APP_NAME\s*=/m', $content)) {
            $content = preg_replace('/^APP_NAME\s*=\s*.*/m', "APP_NAME = " . $esc((string) ($db['APP_NAME'] ?? '后台管理系统')) . "\n" . $block, $content, 1);
        } else {
            $content = rtrim($content) . "\n\nAPP_NAME = " . $esc((string) ($db['APP_NAME'] ?? '后台管理系统')) . "\n" . $block;
        }
    }
    
    /**
     * 将文件名转换为类名
     */
    private static function convertToClassName(string $fileName): string
    {
        $fileName = preg_replace('/^\d+_/', '', $fileName);
        
        $parts = preg_split('/[-_]/', $fileName);
        $parts = array_map('ucfirst', $parts);
        
        return implode('', $parts);
    }
    
    /**
     * 清除菜单声明同步状态（runtime/menu_sync_state.json）
     *
     * 状态文件记录各 MENU_ITEM 实现的「声明指纹」，供后台懒同步判断是否需要同步；
     * 重装/安装会清空并重建数据库，旧指纹与库内菜单已失配。若保留该文件，
     * 声明未变化时 staleIdents() 返回空，懒同步不会补建 wise-* 包菜单。
     * 安装期删除后，后台首次 GET 即判定为 stale 并自动同步（也可执行 menu:sync）。
     *
     * 路径与 MenuItemSync 保持同源（App::getRuntimePath()），兼容自定义 runtime 路径。
     *
     * @return bool 是否实际删除了状态文件
     */
    public static function clearMenuSyncState(): bool
    {
        $file = rtrim(App::getRuntimePath(), '/\\') . DIRECTORY_SEPARATOR . 'menu_sync_state.json';

        if (!is_file($file)) {
            return false;
        }

        return @unlink($file);
    }

    /**
     * 获取安装状态
     */
    public static function getInstallStatus(): array
    {
        $lockFile = self::getLockFilePath();

        if (!file_exists($lockFile)) {
            return [
                'installed' => false,
                'message' => '未安装',
            ];
        }

        if (!self::hasDatabaseConfig()) {
            return [
                'installed' => false,
                'message' => '检测到陈旧安装锁（.env 无数据库配置），已视为未安装',
            ];
        }

        try {
            $data = json_decode((string) file_get_contents($lockFile), true);
            if (!is_array($data)) {
                $data = [];
            }

            $legacyConfig = is_array($data['config'] ?? null) ? $data['config'] : [];

            return [
                'installed' => true,
                'install_time' => $data['install_time'] ?? '未知',
                'version' => $data['version'] ?? app_version(),
                'site_name' => $data['site_name'] ?? '后台管理系统',
                'install_mode' => $data['install_mode'] ?? '',
                'db_host' => $data['db_host'] ?? $legacyConfig['host'] ?? '',
                'db_port' => $data['db_port'] ?? $legacyConfig['port'] ?? '',
                'db_name' => $data['db_name'] ?? $legacyConfig['database'] ?? '',
            ];
        } catch (\Exception $e) {
            return [
                'installed' => true,
                'message' => '已安装（锁文件解析失败）',
            ];
        }
    }
}