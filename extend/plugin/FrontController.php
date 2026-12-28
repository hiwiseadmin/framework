<?php
namespace plugin;

use app\common\controller\FrontController as CommonFrontController;
use plugin\attribute\CanonicalEntity;
use plugin\contract\CanonicalEntityInterface;
use plugin\traits\PluginTrait;

/**
 * 插件前端控制器基类
 *
 * 面向公众/非后台访问的插件控制器应继承此类。
 * 与 BaseController（后台）的区别：无 AdminTrait、无管理权限中间件。
 *
 * 继承链: app\BaseController → app\common\controller\FrontController → plugin\FrontController
 *
 * 常规插件 URL 归一（`/plugin/{ident}/{controller}/{action}` → URL 空间地址）也在这里挂载：
 * 子类只需在方法上加 `#[CanonicalEntity(Provider::class)]`，无需任何其它代码。
 *
 * ⚠️ 子类若重写 initialize()，**必须**调用 parent::initialize()，否则归一不生效。
 */
abstract class FrontController extends CommonFrontController
{
    use PluginTrait;

    /**
     * 初始化
     */
    protected function initialize()
    {
        $this->mountCanonicalRedirect();

        $this->pluginInitialize();

        $this->bindViewScope();

        $this->initPlugin();

        parent::initialize();
    }

    /**
     * 插件自定义初始化钩子（子类可重写）
     */
    protected function initPlugin(): void
    {
    }

    /**
     * 读当前方法上的 #[CanonicalEntity]，命中才注册归一中间件
     *
     * 无注解时不注册中间件、不读库，零开销；新增方法默认不会被 301。
     */
    private function mountCanonicalRedirect(): void
    {
        $action = $this->request->action(true);
        if ($action === '') {
            return;
        }

        try {
            $method = new \ReflectionMethod(static::class, $action);
        } catch (\ReflectionException) {
            return;
        }

        $attributes = $method->getAttributes(CanonicalEntity::class);
        if ($attributes === []) {
            return;
        }

        $provider = $this->canonicalEntityProvider($attributes[0]->newInstance()->provider);
        if ($provider === null) {
            return;
        }

        $this->middleware = array_merge(
            [\app\plugin\middleware\CanonicalRedirect::class],
            (array) $this->middleware
        );
        $this->request->withMiddleware([
            'canonical_meta' => [
                'entity_provider' => $provider,
                'app'             => $this->canonicalApp(),
            ],
        ]);
    }

    /**
     * 解析 #[CanonicalEntity] 指定的实体 provider
     */
    private function canonicalEntityProvider(string $class): ?CanonicalEntityInterface
    {
        try {
            $instance = $this->app->make($class);
        } catch (\Throwable) {
            return null;
        }

        return $instance instanceof CanonicalEntityInterface ? $instance : null;
    }

    /**
     * 当前控制器的插件标识：`plugin\wisedocs\controller\Index` → `wisedocs`
     */
    private function canonicalApp(): string
    {
        $parts = explode('\\', static::class);

        return ($parts[0] ?? '') === 'plugin' ? (string) ($parts[1] ?? '') : '';
    }
}
