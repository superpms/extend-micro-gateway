<?php

declare(strict_types=1);

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppException;

/** 生成的 Action 只提供类型提示。运行时的路由、参数顺序都取自同一份描述。 */
abstract class MicroAppStdio
{
    public static function __callStatic(string $name, array $arguments): mixed
    {
        $interface = self::resolve(static::SERVICE, $name);
        $parameters = $interface['parameters'];
        $byName = array_column($parameters, null, 'name');
        $input = [];
        foreach ($arguments as $key => $value) {
            $field = is_int($key) ? ($parameters[$key]['name'] ?? null) : $key;
            if (!isset($byName[$field]) || array_key_exists($field, $input)) {
                throw new MicroAppException(static::SERVICE . "::$name 参数未知或重复 " . $key);
            }
            $input[$field] = $value;
        }
        foreach ($parameters as $parameter) {
            $key = $parameter['name'];
            if (!array_key_exists($key, $input)) {
                if ($parameter['required']) {
                    throw new MicroAppException(static::SERVICE . "::$name 缺少参数 " . $key);
                }
                // 缺省参数交给服务自身填充，保留未传、null 和空对象的区别。
                continue;
            }
            if ($parameter['object'] && is_array($input[$key])) {
                $input[$key] = (object)$input[$key];
            }
        }
        return MicroApp::invoke(static::SERVICE, $interface, $input);
    }

    /** 读取同步后的接口表，内部调用与网关使用同一份声明。 */
    private static function interfaces(string $service): array
    {
        $path = MicroAppSdk::directory($service) . '/' . MicroAppSdk::FILE;
        if (!is_file($path)) {
            throw new MicroAppException($service . ' 尚未生成接口，请执行 micro-app:sync');
        }
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($data['service'] ?? null) !== $service || ($data['format_version'] ?? null) !== 1) {
            throw new MicroAppException($service . ' 本地接口描述不匹配');
        }
        return $data['interfaces'];
    }

    /** 外部 HTTP 请求只按方法和完整路径匹配，不能用 SDK 方法别名。 */
    final public static function resolveHttp(string $service, string $method, string $path): ?array
    {
        foreach (self::interfaces($service) as $item) {
            if ($item['method'] === $method && $item['path'] === $path) {
                return $item;
            }
        }
        return null;
    }

    /** 支持方法名和唯一的路径，多 HTTP 方法的路径必须使用具体方法名。 */
    final public static function resolve(string $service, string $name): array
    {
        $interfaces = self::interfaces($service);
        if (isset($interfaces[$name])) {
            return $interfaces[$name];
        }
        $matched = array_filter($interfaces, static fn($item) => $item['path'] === $name);
        if (count($matched) !== 1) {
            throw new MicroAppException($service . ' 接口不存在或路径有多个 HTTP 方法，请指定方法名 ' . $name);
        }
        return reset($matched);
    }
}
