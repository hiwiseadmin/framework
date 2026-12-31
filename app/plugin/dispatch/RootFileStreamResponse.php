<?php

declare(strict_types=1);

namespace app\plugin\dispatch;

use think\Response;

/**
 * 根文件流式响应
 *
 * 虚拟根目录的根文件由 `RootFileResponder` 命中后使用本响应输出：
 *   - `getContent()` 返回空串（不把文件读入内存）；
 *   - `send()` 发送响应头后由 `sendData()` 分块读取文件并直接输出。
 *
 * HEAD / 304 / 错误响应仍走普通空响应，不经过本类。
 */
final class RootFileStreamResponse extends Response
{
    public function __construct(private readonly string $filePath)
    {
        $this->init('', 200);
    }

    /**
     * 不在构建阶段读取文件内容（内存恒定）
     */
    protected function output($data): string
    {
        return '';
    }

    /**
     * 分块输出文件内容（8 KiB/块）
     */
    protected function sendData(string $data): void
    {
        $handle = @fopen($this->filePath, 'rb');
        if ($handle === false) {
            return;
        }

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
            }
        } finally {
            fclose($handle);
        }
    }
}
