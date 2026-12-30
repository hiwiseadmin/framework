<?php
declare(strict_types=1);

namespace app\listener;

use wise\support\context\ContextualLogger;
use wise\config\event\ConfigSaved;
use wise\config\event\ConfigReverted;
use wise\config\event\DictChangedEvent;

/**
 * WiseConfig 配置变更监听器
 *
 * 通用职责：记录配置 / 字典变更日志。具体模块的缓存刷新由各模块自行订阅这些事件
 * （如 member 插件的 RefreshMemberConfig），框架不 class_exists 反向依赖具体插件。
 *
 * 监听事件：
 *  - ConfigSaved    : 配置保存后
 *  - ConfigReverted : 配置回滚后
 *  - DictChangedEvent : 字典变更后
 */
class WiseConfigChanged
{
    /**
     * 处理事件
     *
     * @param ConfigSaved|ConfigReverted|DictChangedEvent $event
     * @return void
     */
    public function handle($event): void
    {
        $eventName = get_class($event);
        $details   = '';

        if ($event instanceof ConfigSaved) {
            $details = "key={$event->key}, ns={$event->namespace}, old={$event->oldValue}, new={$event->newValue}";
        } elseif ($event instanceof ConfigReverted) {
            $details = "key={$event->key}, ns={$event->namespace}, toValue={$event->toValue}";
        } elseif ($event instanceof DictChangedEvent) {
            $details = "dictCode={$event->getDictCode()}, action={$event->getAction()}";
        }

        ContextualLogger::info("[WiseConfig] 配置变更: {$eventName} | {$details}");
    }
}
