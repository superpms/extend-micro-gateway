<?php

namespace pms\extend\microGateway;

use pms\contract\LifecycleInterface;
use pms\hook\HttpEntrypointHook;

/**
 * 启动时挂载微服务网关入口、宿主网关路由，并按本地声明挂载连接器与广播。
 */
class Setup implements LifecycleInterface
{
    public static function entry(string $rootPath): void
    {
        if (config('micro-gateway.client_only', false)) {
            return;
        }
        if (class_exists(HttpEntrypointHook::class)) {
            HttpEntrypointHook::mount(MicroAppHttpEntrypoint::class);
            HttpEntrypointHook::mount(MicroAppServerRoute::class);
        }
        MicroAppHooks::mount();
    }
}
