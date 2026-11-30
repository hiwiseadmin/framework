<?php

declare(strict_types=1);

namespace wise\taglib\exception;

/**
 * 标签编译期错误（属性非法 / 标签文件损坏 / 未知标签）
 *
 * 只会在**模板编译**时抛出：模板缓存命中后不会再走到这里。
 * 抛出即代表模板作者的写法有问题，消息必须直接给出「哪个标签、哪个属性、可用的值是什么」，
 * 因为模板作者通常不看 PHP 源码，只看后台报错或编译缓存日志。
 */
class TagCompileException extends \RuntimeException
{
    /**
     * @param string $prefix 标签前缀（如 cms）
     * @param string $tag    标签名（如 archives）
     * @param string $reason 具体原因（含可用值提示）
     */
    public static function make(string $prefix, string $tag, string $reason): self
    {
        return new self('[taglib] {' . $prefix . ':' . $tag . '} 编译失败：' . $reason);
    }
}
