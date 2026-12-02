<?php

declare(strict_types=1);

namespace wise\taglib;

use wise\taglib\exception\TagCompileException;

/**
 * 前缀分派器：think-template 只认「一个类声明整库标签」，本类就是那个类
 *
 * 每个插件/包只写一个 3 行的子类：
 *
 *   final class Cms extends TagDispatcher
 *   {
 *       protected function prefix(): string { return 'cms'; }
 *   }
 *
 * 标签本体全在 `config/taglib.php` 声明的 `dir` 目录里，一个文件一个标签。
 * 声明来源是 {@see Registry::declarations()}（懒扫描，boot 期零 include）。
 *
 * 为什么用 `__call`：引擎 `TagLib::parseTag()` 直接 `$this->$method()` 调用，没有
 * `method_exists` 守卫，所以未定义方法会落到这里；PHP 方法名大小写不敏感，
 * 引擎传进来的是 `tagarchives` 这种全小写形态，这里统一转小写查表。
 *
 * **没有 legacy 分支**：查不到标签就抛 {@see TagCompileException}（消息带可用标签名），
 * 不做「先找旧方法、再找新文件」的双路径——两套分派会让「改了没生效」变成常态。
 */
abstract class TagDispatcher extends TagLibrary
{
    /**
     * @param mixed $tpl 模板引擎实例（引擎传入；单测可为 null）
     */
    public function __construct($tpl = null)
    {
        parent::__construct($tpl);

        $this->tags = Registry::declarations($this->prefix());
    }

    /**
     * 模板前缀（= 类名末段小写，引擎约束）
     */
    abstract protected function prefix(): string;

    /**
     * 满足父类契约：单文件标签不用 `buildLoop()`，产物统一调 {@see Runtime}
     *
     * 保留该实现只是为了让 `TagLibrary` 的旧 API（第三方插件仍在用 `buildLoop`）
     * 在这个抽象层上自洽；子类若需要旧式产物可自行覆写。
     */
    protected function runtimeClass(): string
    {
        return Runtime::class;
    }

    /**
     * 引擎分派入口：`tagArchives` → `archives`
     *
     * @param array $arguments [属性数组, 标签体占位标记]
     *
     * @throws TagCompileException 未知标签（含可用标签清单）
     */
    public function __call(string $method, array $arguments): string
    {
        $name = strtolower((string) substr($method, 3));
        $def  = Registry::tag($this->prefix(), $name);

        if ($def === null) {
            $available = Registry::tagNames($this->prefix());

            throw TagCompileException::make(
                $this->prefix(),
                $name,
                '未知标签；可用标签：' . ($available === [] ? '（无，检查 config/taglib.php 的 dir 与标签文件）' : implode('、', $available))
            );
        }

        return (new Tag($this->prefix(), $def))->compile(
            $this,
            (array) ($arguments[0] ?? []),
            (string) ($arguments[1] ?? '')
        );
    }

    /**
     * 供 {@see Tag} 编译属性值（受信变量白名单在 `TagLibrary::buildValue()`）
     */
    public function compileValue(string $raw): string
    {
        return $this->buildValue($raw);
    }

    /**
     * 分配编译期序号（同页多标签变量隔离）
     */
    public function nextSeq(): int
    {
        return ++static::$seq;
    }

    /**
     * 产物局部变量前缀（如 `__cms_`）
     */
    public function varPrefixName(): string
    {
        return $this->varPrefix();
    }
}
