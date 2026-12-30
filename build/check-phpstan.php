<?php
declare(strict_types=1);

/**
 * composer analyse / analyse:plugins 的前置检查。
 *
 * PHPStan 是纯开发期工具，不在 composer.json 中声明，常规安装不带；这里给出明确的
 * 安装提示，避免直接执行 vendor/bin/phpstan 时报「文件不存在」或 CI 静默跳过。
 */

$projectRoot = dirname(__DIR__);
$configArg   = $argv[1] ?? '../phpstan.neon';
$configPath  = $projectRoot . '/' . ltrim(str_replace('\\', '/', $configArg), '/');
$binPaths    = [
    $projectRoot . '/vendor/bin/phpstan',
    $projectRoot . '/vendor/bin/phpstan.bat',
    $projectRoot . '/vendor/phpstan/phpstan/phpstan.phar',
];

$installed = false;
foreach ($binPaths as $path) {
    if (file_exists($path)) {
        $installed = true;
        break;
    }
}

if (!$installed) {
    fwrite(STDERR, "[analyse] PHPStan 未安装（开发期工具，未在 composer.json 中声明）。\n");
    fwrite(STDERR, "[analyse] 需要静态分析时请执行：composer require --dev \"phpstan/phpstan:^2.0\"\n");
    exit(1);
}

if (!is_file($configPath)) {
    fwrite(STDERR, "[analyse] 静态分析配置不存在：{$configPath}\n");
    fwrite(STDERR, "[analyse] composer analyse / analyse:plugins 主要用于框架仓库开发期。\n");
    exit(1);
}

exit(0);
