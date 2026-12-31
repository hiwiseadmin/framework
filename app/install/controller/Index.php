<?php
namespace app\install\controller;

use think\facade\View;
use think\facade\Cache;
use think\facade\Request;
use app\install\service\InstallService;

class Index
{
    protected $steps = [
        'index'    => '系统介绍',
        'license'  => '安装协议',
        'check'    => '环境检测',
        'config'   => '数据库配置',
        'install'  => '开始安装',
        'complete' => '安装完成',
    ];
    
    /**
     * 系统介绍
     */
    public function index()
    {
        if (InstallService::checkInstalled()) {
            return $this->render('installed', [
                'install_info' => InstallService::getInstallStatus(),
            ]);
        }
        return $this->render('index', [
            'requirements' => [
                '服务器系统' => 'Linux / Windows',
                'Web服务器' => 'Nginx / Apache',
                'PHP版本' => '>=' . InstallService::MIN_PHP_VERSION,
                '数据库' => 'MySQL >=' . InstallService::MIN_MYSQL_VERSION,
            ],
            'features' => [
                'RBAC权限管理',
                '菜单管理',
                '用户管理',
                '操作日志',
                'API接口',
                '多语言支持',
            ],
        ]);
    }
    
    /**
     * 安装协议
     */
    public function license()
    {
        $blocked = $this->blockIfInstalled();
        if ($blocked !== null) {
            return $blocked;
        }

        $licenseFile = dirname(__DIR__) . '/license.txt';
        
        if (file_exists($licenseFile)) {
            $license = file_get_contents($licenseFile);
        } else {
            $license = "系统安装协议\n\n请同意协议以继续安装。";
        }
        
        return $this->render('license', [
            'license' => $license,
        ]);
    }
    
    /**
     * 环境检测
     */
    public function check()
    {
        $blocked = $this->blockIfInstalled();
        if ($blocked !== null) {
            return $blocked;
        }

        $requirements = InstallService::checkEnvironment();
        $permissions = InstallService::checkDirectoryPermissions();
        
        $allPassed = true;
        $errors = [];
        
        foreach ($requirements as $key => $req) {
            if (!$req['result']) {
                $allPassed = false;
                $errors[] = sprintf('%s 不满足要求（要求 %s，当前 %s）', $req['name'], $req['require'], $req['current']);
            }
        }
        
        foreach ($permissions as $key => $perm) {
            if (!$perm['result']) {
                $allPassed = false;
                $errors[] = sprintf('%s 权限不满足要求（要求%s，当前%s）', $perm['name'], $perm['require'], $perm['current']);
            }
        }
        
        return $this->render('check', [
            'requirements' => $requirements,
            'permissions' => $permissions,
            'all_passed' => $allPassed,
            'errors' => $errors,
        ]);
    }
    
    /**
     * 数据库配置
     */
    public function config()
    {
        $blocked = $this->blockIfInstalled();
        if ($blocked !== null) {
            return $blocked;
        }

        if (Request::isPost()) {
            $data = Request::post();
            $isTestConnection = (string) Request::post('action', '') === 'test';

            if ($isTestConnection) {
                $validate = new \think\Validate([
                    'hostname' => 'require',
                    'database' => 'require|alphaDash',
                    'username' => 'require',
                    'hostport' => 'require|number',
                ]);
            } else {
                $validate = new \think\Validate([
                    'hostname' => 'require',
                    'database' => 'require|alphaDash',
                    'username' => 'require',
                    'hostport' => 'require|number',
                    'prefix'   => 'alphaDash',
                    'admin_username' => 'require|alphaDash|min:3',
                    'admin_password' => 'require|min:8|confirm',
                    'admin_password_confirm' => 'require|min:8',
                    'admin_email'    => 'require|email',
                    'site_name'      => 'require|min:2',
                ]);

                $validate->message([
                    'admin_password.confirm' => '两次密码不一致',
                ]);
            }
            
            if (!$validate->check($data)) {
                return json([
                    'code' => 0,
                    'msg' => $validate->getError(),
                ]);
            }
            
            $result = InstallService::testDatabaseConnection([
                'hostname' => $data['hostname'],
                'database' => $data['database'],
                'username' => $data['username'],
                'password' => $data['password'] ?? '',
                'hostport' => $data['hostport'],
            ]);
            
            if (!$result['success']) {
                return json([
                    'code' => 0,
                    'msg' => $result['message'],
                ]);
            }

            if (!empty($result['hostname'])) {
                $data['hostname'] = (string) $result['hostname'];
            }
            
            if (isset($result['version_ok']) && !$result['version_ok']) {
                return json([
                    'code' => 0,
                    'msg' => '数据库版本过低，要求 MySQL >= ' . InstallService::MIN_MYSQL_VERSION
                        . '，当前版本：' . ($result['database_version'] ?? '未知'),
                ]);
            }

            if ($isTestConnection) {
                return json([
                    'code' => 1,
                    'msg' => '配置验证成功',
                    'data' => $result,
                ]);
            }
            
            Cache::set('install_config', $data, 7200);
            
            return json([
                'code' => 1,
                'msg' => '配置验证成功',
                'data' => $result,
            ]);
        }
        
        $siteName = (string) env('APP_NAME', '');
        if ($siteName === '') {
            $siteName = InstallService::PRODUCT_NAME;
        }

        return $this->render('config', [
            'default' => [
                'hostname' => '127.0.0.1',
                'hostport' => '3306',
                'username' => 'root',
                'prefix'   => 'ws_',
                'admin_username' => 'admin',
                'admin_email' => 'admin@example.com',
                'site_name' => $siteName,
            ],
        ]);
    }
    
    /**
     * 执行安装
     */
    public function install()
    {
        $blocked = $this->blockIfInstalled();
        if ($blocked !== null) {
            return $blocked;
        }

        if (Request::isPost()) {
            $config = Cache::get('install_config');
            
            if (!$config) {
                return json([
                    'code' => 0,
                    'msg' => '配置信息已过期，请返回重新填写',
                    'redirect' => (string) url('/install/index/config'),
                ]);
            }
            
            $result = InstallService::executeInstall($config);
            
            if ($result['success']) {
                Cache::delete('install_config');
                
                Cache::set('install_success_data', $result['data'], 3600);
                
                return json([
                    'code' => 1,
                    'msg' => '安装成功',
                    'redirect' => (string) url('/install/index/complete'),
                ]);
            } else {
                return json([
                    'code' => 0,
                    'msg' => $result['message'],
                    'error' => $result['error'] ?? '',
                ]);
            }
        }
        
        $config = Cache::get('install_config', []);
        
        if (empty($config)) {
            return redirect('/install/index/config');
        }
        
        return $this->render('install', [
            'config' => $config,
            'hide_password' => str_repeat('*', strlen($config['admin_password'] ?? '')),
        ]);
    }
    
    /**
     * 安装完成
     */
    public function complete()
    {
        $installStatus = InstallService::getInstallStatus();
        
        if (!$installStatus['installed']) {
            return redirect('/install');
        }
        
        $successData = Cache::get('install_success_data', [
            'admin_url' => '/admin/login',
            'admin_user' => 'admin',
        ]);
        
        Cache::delete('install_success_data');
        
        return $this->render('complete', [
            'install_info' => $installStatus,
            'admin_url' => $successData['admin_url'] ?? '/admin/login',
            'admin_user_masked' => self::maskAccount($successData['admin_user'] ?? 'admin'),
            'entry_enabled' => (bool) config('entry.enabled', false),
            'entry_configured' => InstallService::adminEntry() !== '',
        ]);
    }
    
    /**
     * 对管理员账号做掩码，仅保留首尾用于识别，避免账号明文出现在页面/接口中
     */
    protected static function maskAccount(string $account): string
    {
        $len = mb_strlen($account);
        if ($len <= 1) {
            return str_repeat('*', $len);
        }
        if ($len === 2) {
            return mb_substr($account, 0, 1) . '*';
        }
        return mb_substr($account, 0, 2) . str_repeat('*', $len - 3) . mb_substr($account, -1);
    }
    
    /**
     * 重新安装（谨慎使用）
     */
    public function reinstall()
    {
        $canReinstall = InstallService::canReinstall();
        $reinstallKey = (string) env('REINSTALL_KEY', '');
        $keyConfigured = $reinstallKey !== '';

        if (!Request::isPost()) {
            return $this->render('reinstall', [
                'can_reinstall'  => $canReinstall,
                'key_configured' => $keyConfigured,
            ]);
        }

        if (!$canReinstall) {
            return json([
                'code' => 0,
                'msg' => '当前环境已禁用网页重装（请在 .env 设置 ALLOW_REINSTALL = true）',
            ]);
        }

        if (!$keyConfigured) {
            return json([
                'code' => 0,
                'msg' => '未配置网页重装安全码（请在 .env 设置 REINSTALL_KEY）',
            ]);
        }

        $password = Request::post('password', '');
        if (!is_string($password) || $password !== $reinstallKey) {
            return json([
                'code' => 0,
                'msg' => '安全验证失败',
            ]);
        }

        $confirmText = Request::post('confirm', '');
        if (!is_string($confirmText) || $confirmText !== '确认重新安装') {
            return json([
                'code' => 0,
                'msg' => '请输入“确认重新安装”以确认操作',
            ]);
        }
        
        $lockFile = InstallService::getLockFilePath();
        
        if (file_exists($lockFile)) {
            if (!unlink($lockFile)) {
                return json([
                    'code' => 0,
                    'msg' => '删除安装锁文件失败',
                ]);
            }
        }
        
        Cache::clear();
        Cache::delete('install_config');
        Cache::delete('install_success_data');
        
        return json([
            'code' => 1,
            'msg' => '重置成功，即将跳转到安装页面',
            'redirect' => (string) url('/install/index'),
        ]);
    }
    
    /**
     * 检查安装状态（API接口）
     */
    public function status()
    {
        $status = InstallService::getInstallStatus();
        
        return json([
            'code' => 1,
            'data' => $status,
        ]);
    }
    
    /**
     * 已安装拦截：GET 跳转安装首页（首页会显示“已安装”提示），POST 返回错误
     *
     * @return \think\Response|null 已安装返回响应对象，未安装返回 null
     */
    protected function blockIfInstalled()
    {
        if (!InstallService::checkInstalled()) {
            return null;
        }
        if (Request::isPost()) {
            return json([
                'code' => 0,
                'msg' => '系统已安装，禁止执行安装操作',
            ]);
        }
        return redirect('/install');
    }

    /**
     * 渲染模板
     */
    protected function render(string $step, array $data = [])
    {
        $stepKeys = array_keys($this->steps);
        $index = array_search($step, $stepKeys, true);
        $isStep = $index !== false;

        $data['csp_nonce'] = (string) (request()->cspNonce ?? '');

        $data['system_name'] = InstallService::PRODUCT_NAME . ' 后台管理系统';
        $data['version'] = app_version();
        $data['author'] = InstallService::PRODUCT_NAME;
        $data['website'] = InstallService::WEBSITE;
        $data['php_version'] = PHP_VERSION;
        $data['php_min_version'] = InstallService::MIN_PHP_VERSION;
        $data['mysql_min_version'] = InstallService::MIN_MYSQL_VERSION;
        $data['server_software'] = (string) request()->server('SERVER_SOFTWARE', '') ?: '未知';
        $data['server_addr'] = (string) request()->server('SERVER_ADDR', '') ?: '未知';
        $data['can_reinstall'] = InstallService::canReinstall();

        $data['step'] = $step;
        $data['steps'] = $this->steps;
        $data['current_step'] = $isStep ? (int) $index : -1;
        $data['total_steps'] = count($this->steps);
        $data['progress'] = $isStep ? (int) round(($index + 1) / count($this->steps) * 100) : 0;
        $data['prev_step'] = $isStep && $index > 0 ? $stepKeys[$index - 1] : null;
        $data['next_step'] = $isStep && isset($stepKeys[$index + 1]) ? $stepKeys[$index + 1] : null;
        $data['base_url'] = Request::rootUrl();

        $data['installed'] = InstallService::checkInstalled();
        
        return View::fetch($step, $data);
    }
}