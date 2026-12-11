<?php
declare(strict_types=1);

namespace wise\plugin\market;

use think\facade\Cache;
use think\facade\Cookie;

/**
 * 会员市场会话（Cookie 模式）
 *
 * 浏览器只保存一个随机令牌 Cookie；真正的官网会员会话（PHPSESSID）
 * 保存在服务端缓存里。拉取市场列表时由服务端把官网 Cookie 转发给市场，
 * 避免把会员凭据暴露给前端，也避免依赖 JWT。
 */
class MarketSessionClient
{
    public const COOKIE_NAME = 'wise_market_session';

    private const CACHE_PREFIX = 'wise_market_session:';

    /** 默认 365 天，尽量接近“永久登录” */
    private const DEFAULT_TTL = 31536000;

    public function hasSession(): bool
    {
        return $this->cookieHeader() !== null;
    }

    /**
     * 返回转发给市场服务的 Cookie 头；未登录/缓存失效返回 null。
     */
    public function cookieHeader(): ?string
    {
        $token = (string) Cookie::get(self::COOKIE_NAME, '');

        if ($token === '' || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $cookie = Cache::get(self::CACHE_PREFIX . $token);

        return is_string($cookie) && $cookie !== '' ? $cookie : null;
    }

    /**
     * 服务端代登录官网会员，成功后持久化官网 Cookie。
     *
     * @return array{member_id:int}
     * @throws \RuntimeException
     */
    public function login(string $account, string $password): array
    {
        $account  = trim($account);
        $password = trim($password);

        if ($account === '' || $password === '') {
            throw new \RuntimeException('请输入会员账号和密码');
        }

        $response = $this->request($this->serviceUrl('/member/login'), [
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'account'  => $account,
                'password' => $password,
            ]),
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);

        $payload = json_decode($response['body'], true);

        if ($response['status'] !== 200 || !is_array($payload) || (int) ($payload['code'] ?? -1) !== 0) {
            $message = is_array($payload) && !empty($payload['msg'])
                ? (string) $payload['msg']
                : '会员登录失败，请检查账号密码';

            throw new \RuntimeException($message);
        }

        $cookies = $this->extractCookies($response['headers']);
        $session = trim((string) ($cookies['PHPSESSID'] ?? ''));

        if ($session === '') {
            throw new \RuntimeException('官网未返回会员会话 Cookie，无法保持登录');
        }

        $cookie = 'PHPSESSID=' . $session;

        $verify = $this->request($this->serviceUrl('/api/market/index/list?page=1&limit=1'), [
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Cookie: ' . $cookie,
            ],
        ]);

        if ($verify['status'] === 401) {
            throw new \RuntimeException('会员会话无效，请重新登录');
        }

        $this->store($cookie);

        return [
            'member_id' => (int) ($payload['data']['member_id'] ?? 0),
        ];
    }

    public function clear(): void
    {
        $token = (string) Cookie::get(self::COOKIE_NAME, '');

        if ($token !== '') {
            Cache::delete(self::CACHE_PREFIX . $token);
        }

        $cookie = app('cookie');

        if ($cookie instanceof \think\Cookie) {
            $cookie->delete(self::COOKIE_NAME, ['path' => '/admin']);
        }
    }

    private function store(string $cookie): void
    {
        $old = (string) Cookie::get(self::COOKIE_NAME, '');

        if ($old !== '') {
            Cache::delete(self::CACHE_PREFIX . $old);
        }

        $ttl   = max(3600, (int) config('plugin.market_session_ttl', self::DEFAULT_TTL));
        $token = bin2hex(random_bytes(32));

        Cache::set(self::CACHE_PREFIX . $token, $cookie, $ttl);

        Cookie::set(self::COOKIE_NAME, $token, [
            'expire'   => $ttl,
            'path'     => '/admin',
            'secure'   => (bool) config('cookie.secure', false),
            'httponly' => true,
            'samesite' => (string) config('cookie.samesite', 'lax'),
        ]);
    }

    /**
     * @param array<int,mixed> $options
     * @return array{status:int,headers:string,body:string}
     * @throws \RuntimeException
     */
    private function request(string $url, array $options): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('服务器缺少 curl 扩展，无法登录会员市场');
        }

        $ch = curl_init($url);

        if ($ch === false) {
            throw new \RuntimeException('无法初始化会员市场请求');
        }

        $defaults = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'WiseAdmin-MarketSession/1.0',
        ];

        curl_setopt_array($ch, $options + $defaults);

        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);

            throw new \RuntimeException('会员市场请求失败：' . $error);
        }

        curl_close($ch);

        return [
            'status'  => $status,
            'headers' => substr($raw, 0, $headerSize),
            'body'    => substr($raw, $headerSize),
        ];
    }

    /**
     * @return array<string,string>
     */
    private function extractCookies(string $headers): array
    {
        $cookies = [];

        foreach (preg_split('/\r\n|\n|\r/', $headers) ?: [] as $line) {
            if (stripos($line, 'Set-Cookie:') !== 0) {
                continue;
            }

            $pair = explode(';', trim(substr($line, 11)), 2)[0];

            if (!str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);
            $cookies[trim($name)] = trim($value);
        }

        return $cookies;
    }

    private function serviceUrl(string $path): string
    {
        $base = rtrim((string) config('plugin.service_url', ''), '/');

        if ($base === '') {
            throw new \RuntimeException('未配置插件市场地址 plugin.service_url');
        }

        return $base . $path;
    }
}
