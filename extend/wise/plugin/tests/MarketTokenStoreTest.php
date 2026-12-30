<?php
declare(strict_types=1);

namespace wise\plugin\tests;

use PHPUnit\Framework\TestCase;
use wise\plugin\market\MarketTokenStore;

/**
 * 插件中心市场访问令牌存储（加密 / 脱敏）单测。
 *
 * 断言：
 *  1. 令牌落库前加密（`enc$` 前缀），相同明文每次密文不同（随机 IV）；
 *  2. 正确密钥可解密还原，错误密钥解不出（返回空串，不抛异常）；
 *  3. 兼容历史明文（无 `enc$` 前缀原样返回）；
 *  4. 状态只暴露 12 位前缀，不泄露完整令牌。
 */
final class MarketTokenStoreTest extends TestCase
{
    private const SAMPLE_TOKEN = 'wspat_abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGH';

    public function testEncryptDecryptRoundTrip(): void
    {
        $store = new MarketTokenStore('unit-test-key');

        $cipher = $store->encrypt(self::SAMPLE_TOKEN);

        $this->assertStringStartsWith('enc$', $cipher);
        $this->assertStringNotContainsString(self::SAMPLE_TOKEN, $cipher);
        $this->assertSame(self::SAMPLE_TOKEN, $store->decrypt($cipher));

        $this->assertNotSame($cipher, $store->encrypt(self::SAMPLE_TOKEN));
    }

    public function testWrongKeyAndLegacyPlaintext(): void
    {
        $store = new MarketTokenStore('key-a');
        $other = new MarketTokenStore('key-b');
        $cipher = $store->encrypt(self::SAMPLE_TOKEN);

        $this->assertSame('', $other->decrypt($cipher), '错误密钥必须解不出');

        $this->assertSame(self::SAMPLE_TOKEN, $store->decrypt(self::SAMPLE_TOKEN));
    }

    public function testMaskPrefixTruncatesToTwelveChars(): void
    {
        $this->assertSame(substr(self::SAMPLE_TOKEN, 0, 12), MarketTokenStore::maskPrefix(self::SAMPLE_TOKEN));
        $this->assertSame('', MarketTokenStore::maskPrefix(''));
    }
}
