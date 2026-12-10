<?php

namespace pms\extend\microGateway;

use pms\app\AdapterApp;
use pms\app\LifecycleHookApp;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 按本地服务声明把微服务挂载到宿主连接器与广播：
 * provides 挂载为连接器回调，调用 POST {path}，请求体 {args}；
 * broadcasts 挂载为生命周期回调，投递标准广播接口，请求体 {event, args}。
 * 声明中的 hook 为宿主 micro-gateway.hooks 中登记的标识，lifecycle 为常量名。
 * 微服务返回带 error 机器标识的失败时，由宿主 micro-gateway.error_translator 转为宿主异常。
 */
final class MicroAppHooks
{
    public static function mount(): void
    {
        foreach (MicroAppRegistry::all() as $app) {
            if (MicroAppSources::manifest($app->name) === null) {
                continue;
            }
            $manifest = MicroAppManifest::of($app);
            foreach ($manifest->provides() as $item) {
                $hook = self::hookClass($app, $item['hook'], AdapterApp::class);
                $path = $item['path'];
                $name = $app->name;
                $mounted = $hook::mount(self::lifecycle($app, $item['lifecycle']), $item['adapter'],
                    static fn(...$args) => self::invoke($name, $path, ['args' => MicroAppArgs::encode($args)]));
                if (!$mounted) {
                    throw new MicroAppException($app->name . ' 连接器挂载失败：' . $item['hook'] . ':' . $item['lifecycle']);
                }
            }
            foreach ($manifest->broadcasts() as $item) {
                $hook = self::hookClass($app, $item['hook'], LifecycleHookApp::class);
                $event = $item['hook'] . ':' . $item['lifecycle'];
                $name = $app->name;
                $mounted = $hook::mount(self::lifecycle($app, $item['lifecycle']),
                    static fn(...$args) => self::invoke($name, MicroAppProtocol::PATH_BROADCAST, ['event' => $event, 'args' => MicroAppArgs::encode($args)]));
                if (!$mounted) {
                    throw new MicroAppException($app->name . ' 广播订阅失败：' . $event);
                }
            }
        }
    }

    /** 调用微服务；带机器标识的失败交给宿主 micro-gateway.error_translator 转为宿主异常。 */
    private static function invoke(string $name, string $path, array $input): mixed
    {
        try {
            return MicroApp::call($name, 'POST', $path, $input);
        } catch (MicroAppException $e) {
            $translator = config('micro-gateway.error_translator');
            if ($e->error !== null && is_string($translator)) {
                throw $translator::translate($e);
            }
            throw $e;
        }
    }

    /** @return class-string 宿主登记的钩子类 */
    private static function hookClass(MicroAppNode $app, string $hook, string $type): string
    {
        $class = config('micro-gateway.hooks', [])[$hook] ?? null;
        if (!is_string($class) || !is_subclass_of($class, $type)) {
            throw new MicroAppException($app->name . ' 声明的钩子未在宿主登记：' . $hook);
        }
        return $class;
    }

    private static function lifecycle(MicroAppNode $app, string $name): string
    {
        if (!defined($name)) {
            throw new MicroAppException($app->name . ' 声明的生命周期不存在：' . $name);
        }
        return (string)constant($name);
    }
}
