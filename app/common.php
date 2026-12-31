<?php
// 应用公共文件

use think\facade\Config;
use think\facade\Cookie;
use wise\support\tools\Random;
use think\facade\Route;

// +----------------------------------------------------------------------
// | 宿主标识：WiseAdmin 框架宿主
// +----------------------------------------------------------------------
if (!defined('WISEADMIN')) {
    define('WISEADMIN', true);
}

// +----------------------------------------------------------------------
// | 版本号
// +----------------------------------------------------------------------

if (!function_exists('app_version')) {
    /**
     * 获取当前框架内部版本号（形如 1.0.1）
     *
     * 读取应用根目录 version.json（见 app\common\library\Version），
     * 文件缺失或非法时返回 0.0.0。
     *
     */
    function app_version(): string
    {
        return \app\common\library\Version::get();
    }
}

// +----------------------------------------------------------------------
// | CSRF令牌相关函数
// +----------------------------------------------------------------------

if (!function_exists('csrf_token')) {
    /**
     * 获取CSRF Token值
     * 如果Cookie中不存在，则生成一个新的Token并设置Cookie
     */
    function csrf_token(): string
    {
        $cookieKey = Config::get('csrf.cookie_key', 'csrf_token');
        $token = Cookie::get($cookieKey);
        if (!$token) {
            $token = sha1(uniqid(mt_rand(), true) . Random::alpha(32));
            // 与 VerifyCsrfToken::setTokenCookie() 保持同一套 Cookie 选项：
            // httponly 必须为 false，否则前端 JS 读不到最新 Token（每次写请求后轮换），
            // 只能拿到页面加载时的旧 <meta> 值，导致第二次写请求 419。
            Cookie::set($cookieKey, $token, [
                'expire'   => Config::get('csrf.expire', 3600),
                'httponly' => false,
                'samesite' => 'Lax',
                'path'     => '/',
                'secure'   => Config::get('cookie.secure', Config::get('csrf.secure', false)),
            ]);
        }
        return $token;
    }
}

if (!function_exists('csrf_field')) {
    /**
     * 生成包含CSRF Token隐藏域的表单HTML
     */
    function csrf_field(): string
    {
        $paramKey = Config::get('csrf.param_key', '_token');
        return sprintf('<input type="hidden" name="%s" value="%s">%s', $paramKey, csrf_token(), PHP_EOL);
    }
}

if (!function_exists('csrf_meta')) {
    /**
     * 生成包含CSRF Token的Meta标签HTML，用于AJAX
     */
    function csrf_meta(): string
    {
        return sprintf('<meta name="csrf-token" content="%s">%s', csrf_token(), PHP_EOL);
    }
}

if (!function_exists('plugin_path')) {
    /**
     * 获取插件根目录路径
     */
    function plugin_path(): string
    {
        return root_path() . 'plugins/';
    }
}

// +----------------------------------------------------------------------
// | 主题相关函数
// +----------------------------------------------------------------------

if (!function_exists('theme_bootstrap_script')) {
    /**
     * 生成主题防闪烁（FOUC）引导脚本
     *
     * 必须在 <head> 内、所有样式表之前同步输出。
     * 脚本在首帧渲染前确定并写入 <html> 的主题属性，
     * 避免「先按默认主题绘制、再切换」造成的白屏闪烁。
     *
     * 取值优先级：localStorage（本浏览器最近选择）> 服务端注入（DB/网站配置）> 默认值
     *
     * 供前端读取的服务端上下文写入 window.__WS_THEME__，
     * 随后由 wise-theme.js 接管后续切换与持久化。
     *
     * @param string $nonce CSP nonce，空字符串表示不启用 CSP
     * @return string
     */
    function theme_bootstrap_script(string $nonce = ''): string
    {
        $theme = \think\facade\View::get('wstheme');
        if (!is_array($theme)) {
            $theme = \app\common\service\ThemeService::toBootstrapContext();
        }

        $json = json_encode([
            'mode'     => (string) ($theme['mode'] ?? 'dark'),
            'scheme'   => (string) ($theme['scheme'] ?? 'blue'),
            'sidebar'  => (string) ($theme['sidebar'] ?? 'auto'),
            'pack'     => (string) ($theme['pack'] ?? 'wise-default'),
            'packs'    => is_array($theme['packs'] ?? null) ? $theme['packs'] : [],
            'editable' => !empty($theme['editable']),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $nonceAttr = $nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"' : '';

        return <<<HTML
<script{$nonceAttr}>window.__WS_THEME__={$json};</script>
<script{$nonceAttr}>
(function(){
  var MODES=['light','dark','auto'],SCHEMES=['blue','green','red','purple'],SIDEBARS=['auto','dark','light'];
  var PACKS=window.__WS_THEME__.packs||{},AVAILABLE=[];
  for(var k in PACKS){AVAILABLE.push(k);}
  var D={mode:'dark',scheme:'blue',sidebar:'auto',pack:'wise-default'},K='wise.theme';
  function pick(v,a,f){return a.indexOf(v)>-1?v:f;}
  function norm(t){t=(t&&typeof t==='object')?t:{};return{
    mode:pick(t.mode,MODES,D.mode),
    scheme:pick(t.scheme,SCHEMES,D.scheme),
    sidebar:pick(t.sidebar,SIDEBARS,D.sidebar),
    pack:pick(t.pack,AVAILABLE,D.pack)};}
  function merge(a,b){var o={},k;for(k in a){o[k]=a[k];}for(k in b){o[k]=b[k];}return o;}
  var server=norm(window.__WS_THEME__),local=null;
  try{local=JSON.parse(localStorage.getItem(K)||'null');}catch(e){local=null;}
  // 明暗/配色/侧栏：本地优先，缺项用服务端补齐；
  // 主题包以服务端（Cookie 感知）为准，保证 data-ws-theme 与已渲染的 CSS link 同源。
  var t=local?norm(merge(server,local)):server;
  t.pack=server.pack;
  var dark=false;
  try{dark=window.matchMedia('(prefers-color-scheme: dark)').matches;}catch(e){}
  var mode=(t.mode==='auto')?(dark?'dark':'light'):t.mode;
  var side=(t.sidebar==='auto')?mode:t.sidebar;
  var r=document.documentElement;
  r.setAttribute('data-bs-theme',mode);
  r.setAttribute('data-color-scheme',t.scheme);
  r.setAttribute('data-ws-sidebar',side);
  r.setAttribute('data-ws-theme',t.pack);
  r.style.colorScheme=mode;
  // 子框架页（ws-layer iframe）由主题包 CSS 自行决定是否画光斑
  try{
    var sf=document.querySelector('meta[name="site-subframe"]');
    if(sf&&sf.getAttribute('content')==='true'){r.setAttribute('data-ws-subframe','1');}
  }catch(e){}
  window.__WS_THEME__={mode:t.mode,scheme:t.scheme,sidebar:t.sidebar,pack:t.pack,packs:PACKS};
})();
</script>
HTML;
    }
}

if (!function_exists('theme_css')) {
    /**
     * 输出后台主题样式表 <link> 标签
     * 
     * 模板里不要逐行手写 <link>：新增配色包或安装主题包时漏改一处，
     * 就会表现成「装了但没生效」，而排查时又看不出异常。
     *
     * @param string $indent 每行前缀缩进
     */
    function theme_css(string $indent = '    '): string
    {
        return \app\common\service\ThemeRepository::renderStyleLinks($indent);
    }
}

// +----------------------------------------------------------------------
// | 模板自定义函数文件
// +----------------------------------------------------------------------

if (!function_exists('plugin_url')) {
    /**
     * 生成插件URL
     *
     * @param string      $url    插件路由地址，如 'wisecms/category/index'
     * @param array       $vars   变量
     * @param bool|string $suffix 生成的URL后缀
     * @param bool|string $domain 域名
     * @return \think\route\Url
     */
    function plugin_url(string $url = '', array $vars = [], $suffix = false, $domain = false)
    {
        $url = '/plugin/' . ltrim($url, '/');

        return Route::buildUrl($url, $vars)->suffix($suffix)->domain($domain);
    }
}
