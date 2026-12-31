<?php
declare(strict_types=1);

namespace wise\plugin\market;

use wise\support\tools\HttpClient;

/**
 * 市场访问令牌客户端（框架插件中心 / 评价网关共用）
 *
 * 以 `Authorization: Bearer <token>` 调用市场会员鉴权接口（JWT 或 PAT 均支持），
 * 并统一解析市场响应信封 `{code,msg,data}`。
 *
 * 返回结构（所有方法一致）：
 * ```php
 * [
 *   'ok'      => bool,               // HTTP 成功且 code === 0
 *   'status'  => int,                // HTTP 状态码
 *   'code'    => int,                // 业务码（0 成功；2000 鉴权失败；2200 权限不足 …）
 *   'message' => string,             // 服务端 msg（或本地可读错误）
 *   'data'    => array,              // 业务数据
 *   'auth'    => array|null,         // 鉴权失败元信息（auth_required/auth_action/reason/required_scope）
 *   'error'   => string,             // 传输/协议层错误分类：'' | network | protocol
 * ]
 * ```
 *
 * 鉴权失败的业务语义完全由市场服务端决定（`auth_action` / `reason` / `msg`），
 * 本客户端只做透传，不自行推断是否需要弹令牌输入框。
 */
class MarketTokenClient
{
    /** 读取市场列表的组合接口路径 */
    private const LIST_PATH = 'api/market/index/list';

    protected string $marketBase;

    protected HttpClient $http;

    public function __construct(
        string $marketBase,
        protected string $token,
        ?HttpClient $http = null,
        protected int $timeout = 20
    ) {
        $this->marketBase = rtrim(trim($marketBase), '/');
        $this->http       = $http ?? new HttpClient([
            'timeout'         => $timeout,
            'connect_timeout' => min(10, max(3, $timeout)),
            'http_errors'     => false,
            'max_retries'     => 1,
        ]);
    }

    /**
     * 解析市场根地址（不含 `/api/market/...`）
     *
     * 优先 `config('plugin.service_url')`；留空时从 `list_url` / `update_url` / `download_url`
     * 的 `/api/market/` 处截断推导。
     */
    public static function resolveBaseUrl(): string
    {
        $base = trim((string) config('plugin.service_url', ''));

        if ($base !== '' && preg_match('#^https?://#i', $base) === 1) {
            return rtrim($base, '/');
        }

        foreach (['list_url', 'update_url', 'download_url'] as $key) {
            $url = trim((string) config('plugin.' . $key, ''));

            if ($url === '') {
                continue;
            }

            $pos = strpos($url, '/api/market/');

            if ($pos !== false) {
                $derived = rtrim(substr($url, 0, $pos), '/');

                if ($derived !== '' && preg_match('#^https?://#i', $derived) === 1) {
                    return $derived;
                }
            }
        }

        return '';
    }

    /**
     * 获取在线插件列表
     *
     * @param array<string,mixed> $query    查询参数（page/limit/catid/keyword/framework）
     * @param string              $endpoint 完整列表地址（可选；缺省用 base + 标准路径）
     *
     * @return array<string,mixed>
     */
    public function list(array $query = [], string $endpoint = ''): array
    {
        $url = trim($endpoint);

        if ($url === '') {
            $url = $this->marketBase . '/' . self::LIST_PATH;
        }

        return $this->request('GET', $url, ['query' => $query]);
    }

    /**
     * GET 相对路径（或不带 scheme 的路径）
     *
     * @param array<string,mixed> $query
     *
     * @return array<string,mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $this->urlOf($path), ['query' => $query]);
    }

    /**
     * POST 表单请求
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>
     */
    public function post(string $path, array $params = []): array
    {
        return $this->request('POST', $this->urlOf($path), ['form_params' => $params]);
    }

    /**
     * 发送请求并归一化响应
     *
     * @param array<string,mixed> $options HttpClient 选项（query / form_params）
     *
     * @return array{ok:bool,status:int,code:int,message:string,data:array<string,mixed>,auth:array<string,mixed>|null,error:string}
     */
    public function request(string $method, string $url, array $options = []): array
    {
        $method  = strtoupper($method);
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept'        => 'application/json',
        ];

        $opts = $options;
        $opts['headers'] = array_merge($headers, (array) ($options['headers'] ?? []));
        $opts['timeout'] = $options['timeout'] ?? $this->timeout;

        try {
            $response = $method === 'POST'
                ? $this->http->post($url, $opts)
                : $this->http->get($url, $opts);
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'status'  => 0,
                'code'    => 0,
                'message' => '市场服务不可达：' . $e->getMessage(),
                'data'    => [],
                'auth'    => null,
                'error'   => 'network',
            ];
        }

        $status = (int) $response->getStatusCode();
        $json   = $response->getJson();

        if (!is_array($json)) {
            return [
                'ok'      => false,
                'status'  => $status,
                'code'    => 0,
                'message' => sprintf('市场返回非 JSON 响应（HTTP %d）', $status),
                'data'    => [],
                'auth'    => null,
                'error'   => 'protocol',
            ];
        }

        $code    = (int) ($json['code'] ?? -1);
        $message = trim((string) ($json['msg'] ?? $json['message'] ?? ''));
        $data    = is_array($json['data'] ?? null) ? $json['data'] : [];

        $auth = $this->extractAuth($data);

        if ($code === 0 && $status < 400) {
            return [
                'ok'      => true,
                'status'  => $status,
                'code'    => 0,
                'message' => $message,
                'data'    => $data,
                'auth'    => null,
                'error'   => '',
            ];
        }

        return [
            'ok'      => false,
            'status'  => $status,
            'code'    => $code,
            'message' => $message !== '' ? $message : ('市场请求失败（code=' . $code . '）'),
            'data'    => $data,
            'auth'    => $auth,
            'error'   => '',
        ];
    }

    /**
     * 拼出绝对地址（已是 http(s) 的原样返回）
     */
    protected function urlOf(string $path): string
    {
        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        return $this->marketBase . '/' . ltrim($path, '/');
    }

    /**
     * 从响应 data 中提取鉴权失败元信息（仅当服务端标记 auth_required 时）
     *
     * @param array<string,mixed> $data
     *
     * @return array<string,mixed>|null
     */
    protected function extractAuth(array $data): ?array
    {
        if (empty($data['auth_required'])) {
            return null;
        }

        $auth = ['auth_required' => true];

        foreach (['auth_action', 'reason', 'required_scope'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') {
                $auth[$key] = $data[$key];
            }
        }

        return $auth;
    }
}
