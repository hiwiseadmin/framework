<?php
declare(strict_types=1);

namespace wise\plugin\market;

use RuntimeException;

/**
 * 插件中心市场访问令牌存储（站点级）
 *
 * 存储位置：WiseConfig 配置表 `plugin:market:access_token`（服务端持久化，
 * 不随浏览器下发，接口只回显前缀）。
 *
 * 安全约定：
 *  - 令牌在落库前加密（AES-256-CBC + HMAC-SHA256，格式 `enc$` + base64(HMAC+IV+CIPHERTEXT)）；
 *  - 密钥来源优先级：`config('plugin.market_token_key')`（env `PLUGIN_MARKET_TOKEN_KEY`）
 *    → `config('wise-oauth.encrypt_key')` → `config('app.app_key')` → env `APP_KEY`；
 *  - 无可用密钥时拒绝保存（不静默降级明文）；读取时兼容历史明文（无 `enc$` 前缀）。
 *
 * 与 CLI 的 `plugin.publish_token`（`PLUGIN_PUBLISH_TOKEN`，`market:publish`）相互独立：
 * 插件中心只应保存只读/评价用途的令牌（`market:read`，评价还需 `market:review`）。
 */
class MarketTokenStore
{
    /** WiseConfig 路径：namespace:group:key */
    public const CONFIG_PATH = 'plugin:market:access_token';

    /** 加密值前缀（与 OAuthTokenEncryptor 同款约定） */
    private const CIPHER_PREFIX = 'enc$';

    private const CIPHER = 'AES-256-CBC';

    /** 展示用前缀长度（含 `wspat_`） */
    private const DISPLAY_PREFIX_LENGTH = 12;

    /** @var string|null 显式注入的加密密钥（单测用；null 时按配置现算） */
    private ?string $explicitKey;

    public function __construct(?string $encryptKey = null)
    {
        $this->explicitKey = ($encryptKey !== null && $encryptKey !== '') ? $encryptKey : null;
    }

    /**
     * 读取访问令牌明文（未配置 / 解密失败返回空串）
     */
    public function get(): string
    {
        $raw = $this->readRaw();

        if ($raw === '') {
            return '';
        }

        return $this->decrypt($raw);
    }

    /**
     * 是否已配置可用令牌
     */
    public function has(): bool
    {
        return $this->get() !== '';
    }

    /**
     * 保存访问令牌（加密落库）
     *
     * @throws RuntimeException 令牌为空 / 未配置加密密钥 / 写入失败
     */
    public function save(string $token): void
    {
        $token = trim($token);

        if ($token === '') {
            throw new RuntimeException('访问令牌不能为空');
        }

        if (preg_match('/\s/', $token) === 1) {
            throw new RuntimeException('访问令牌格式不正确（不应包含空白字符）');
        }

        $cipher = $this->encrypt($token);

        if (!class_exists(\wise\config\facade\WiseConfig::class)) {
            throw new RuntimeException('配置组件不可用，无法保存访问令牌');
        }

        $ok = \wise\config\facade\WiseConfig::set(self::CONFIG_PATH, $cipher, [
            'type'        => 'text',
            'title'       => '插件中心市场访问令牌',
            'description' => '加密存储的会员个人访问令牌（market:read；评价还需 market:review），由后台插件中心维护',
            'visibility'  => 0,
        ]);

        if (!$ok) {
            throw new RuntimeException('访问令牌写入配置表失败');
        }

        if ($this->get() !== $token) {
            throw new RuntimeException('访问令牌保存后校验失败，请检查配置组件');
        }

        $this->clearCategoryCache();
    }

    /**
     * 清除访问令牌
     */
    public function clear(): void
    {
        if (class_exists(\wise\config\facade\WiseConfig::class)) {
            try {
                \wise\config\facade\WiseConfig::delete(self::CONFIG_PATH);
            } catch (\Throwable) {
            }
        }

        $this->clearCategoryCache();
    }

    /**
     * 对外可展示的状态（绝不返回明文）
     *
     * `required_scope` 保留为列表浏览的最低要求（`market:read`）；
     * `required_scopes` 区分不同用途所需权限（评价还需 `market:review`，CLI 发布另需 `market:publish`）。
     *
     * @return array{
     *     configured:bool,
     *     token_prefix:string,
     *     token_type:string,
     *     required_scope:string,
     *     required_scopes:array{list:string, review:string, publish:string}
     * }
     */
    public function status(): array
    {
        $token = $this->get();
        $scopes = [
            'list'    => 'market:read',
            'review'  => 'market:review',
            'publish' => 'market:publish',
        ];

        if ($token === '') {
            return [
                'configured'      => false,
                'token_prefix'    => '',
                'token_type'      => '',
                'required_scope'  => $scopes['list'],
                'required_scopes' => $scopes,
            ];
        }

        return [
            'configured'      => true,
            'token_prefix'    => self::maskPrefix($token),
            'token_type'      => str_starts_with($token, 'wspat_') ? 'personal_access_token' : 'jwt',
            'required_scope'  => $scopes['list'],
            'required_scopes' => $scopes,
        ];
    }

    /**
     * 展示用前缀（仅取前 12 位，不足以还原令牌）
     */
    public static function maskPrefix(string $token): string
    {
        $token = trim($token);

        return $token === '' ? '' : substr($token, 0, self::DISPLAY_PREFIX_LENGTH);
    }

    /**
     * 加密明文令牌
     *
     * @throws RuntimeException 未配置密钥 / 加密失败
     */
    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        $key = $this->resolveKey(true);

        try {
            $ivLength  = (int) openssl_cipher_iv_length(self::CIPHER);
            $iv        = random_bytes($ivLength);
            $encrypted = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

            if ($encrypted === false) {
                throw new RuntimeException('令牌加密失败：' . (string) openssl_error_string());
            }

            $hmac = hash_hmac('sha256', $iv . $encrypted, $key, true);

            return self::CIPHER_PREFIX . base64_encode($hmac . $iv . $encrypted);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RuntimeException('令牌加密异常：' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 解密密文（无 `enc$` 前缀视为历史明文，原样返回；解密失败返回空串）
     */
    public function decrypt(string $ciphertext): string
    {
        if ($ciphertext === '') {
            return '';
        }

        if (!str_starts_with($ciphertext, self::CIPHER_PREFIX)) {
            return $ciphertext;
        }

        $key = $this->resolveKey(false);

        if ($key === '') {
            return '';
        }

        $raw = base64_decode(substr($ciphertext, strlen(self::CIPHER_PREFIX)), true);

        if (!is_string($raw) || strlen($raw) <= 48) {
            return '';
        }

        $hmac       = substr($raw, 0, 32);
        $ivLength   = (int) openssl_cipher_iv_length(self::CIPHER);
        $iv         = substr($raw, 32, $ivLength);
        $encrypted  = substr($raw, 32 + $ivLength);
        $expected   = hash_hmac('sha256', $iv . $encrypted, $key, true);

        if (!hash_equals($expected, $hmac)) {
            return '';
        }

        $plain = openssl_decrypt($encrypted, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        return is_string($plain) ? $plain : '';
    }

    /**
     * 读取存储的原始值（密文或历史明文）
     */
    protected function readRaw(): string
    {
        if (!class_exists(\wise\config\facade\WiseConfig::class)) {
            return '';
        }

        try {
            $value = \wise\config\facade\WiseConfig::get(self::CONFIG_PATH, '');
        } catch (\Throwable) {
            return '';
        }

        return is_string($value) ? trim($value) : '';
    }

    /**
     * 解析加密密钥（32 字节二进制）
     *
     * @param bool $required true 时无密钥抛异常（保存路径）；false 时返回空串（读取路径，解密失败按未配置处理）
     */
    protected function resolveKey(bool $required): string
    {
        if ($this->explicitKey !== null) {
            return hash('sha256', $this->explicitKey, true);
        }

        $rawKey = '';

        foreach ([
            (string) config('plugin.market_token_key', ''),
            (string) config('wise-oauth.encrypt_key', ''),
            (string) config('app.app_key', ''),
        ] as $candidate) {
            if (trim($candidate) !== '') {
                $rawKey = trim($candidate);
                break;
            }
        }

        if ($rawKey === '') {
            try {
                if (function_exists('env')) {
                    $rawKey = trim((string) env('APP_KEY', ''));
                }
            } catch (\Throwable) {
                $rawKey = '';
            }
        }

        if ($rawKey === '') {
            if ($required) {
                throw new RuntimeException('未配置令牌加密密钥：请在 .env 配置 APP_KEY 或 PLUGIN_MARKET_TOKEN_KEY 后重试');
            }

            return '';
        }

        return hash('sha256', $rawKey, true);
    }

    /**
     * 清除远程分类映射缓存（令牌变更后立即失效）
     */
    protected function clearCategoryCache(): void
    {
        try {
            \think\facade\Cache::delete('plugin_remote_category_index');
        } catch (\Throwable) {
        }
    }
}
