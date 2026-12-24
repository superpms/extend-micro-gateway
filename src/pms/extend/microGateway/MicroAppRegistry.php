<?php

namespace pms\extend\microGateway;

use pms\facade\Path;
use pms\helper\microApp\MicroAppException;

/**
 * 宿主微服务登记文件：每个微服务的地址、接入 Key、回调 Key 与宿主设置 extra。
 * 地址与两项 Key 由人工维护，启动后缓存；extra 由管理端保存，每次从文件读取。
 */
final class MicroAppRegistry
{
    /** @var array<string, MicroAppNode>|null */
    private static ?array $nodes = null;

    /**
     * 返回全部已登记微服务。
     *
     * @return array<string, MicroAppNode> 名称为 vendor/package
     */
    public static function all(): array
    {
        if (self::$nodes !== null) {
            return self::$nodes;
        }
        $nodes = [];
        foreach (self::read() as $name => $app) {
            $nodes[$name] = MicroAppNode::fromRegistry($name, $app);
        }
        return self::$nodes = $nodes;
    }

    /** 读取指定名称的已登记微服务，未登记时返回 null。 */
    public static function find(string $name): ?MicroAppNode
    {
        return self::all()[$name] ?? null;
    }

    /** 读取指定名称的已登记微服务，未登记时抛出异常。 */
    public static function get(string $name): MicroAppNode
    {
        return self::find($name) ?? throw new MicroAppException('微服务未登记：' . $name);
    }

    /** 按外部节点 vendor-package 查找已登记微服务。 */
    public static function findByNode(string $node): ?MicroAppNode
    {
        foreach (self::all() as $app) {
            if ($app->node === $node) {
                return $app;
            }
        }
        return null;
    }

    /** 读取宿主为指定微服务保存的设置。 */
    public static function extra(string $name): array
    {
        return self::read()[$name]['extra'] ?? [];
    }

    /**
     * 宿主授权指定微服务调用的宿主网关接口，保存在 extra.gateway_apis。
     *
     * @return list<string> 接口路径，如 /identity/UserRead
     */
    public static function gatewayApis(string $name): array
    {
        return self::extra($name)['gateway_apis'] ?? [];
    }

    /**
     * 宿主授权指定微服务上报的事件，保存在 extra.gateway_events。
     *
     * @return list<string> 事件名称，如 payment.paid
     */
    public static function gatewayEvents(string $name): array
    {
        return self::extra($name)['gateway_events'] ?? [];
    }

    /** 保存宿主为指定微服务设置的 extra，其余登记内容保持原样。 */
    public static function saveExtra(string $name, array $extra): void
    {
        $file = self::open('r+', LOCK_EX);
        try {
            $registry = json_decode(stream_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
            if (!isset($registry->apps->{$name})) {
                throw new MicroAppException('微服务未登记：' . $name);
            }
            $registry->apps->{$name}->extra = (object)$extra;
            $content = json_encode($registry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
            rewind($file);
            if (fwrite($file, $content) !== strlen($content) || !ftruncate($file, strlen($content))) {
                throw new MicroAppException('微服务登记文件写入失败');
            }
        } finally {
            fclose($file);
        }
    }

    /** 读取登记文件的 apps。 */
    private static function read(): array
    {
        $file = self::open('r', LOCK_SH);
        try {
            $registry = json_decode(stream_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            fclose($file);
        }
        $apps = $registry['apps'] ?? null;
        if (!is_array($apps)) {
            throw new MicroAppException('微服务登记文件须包含 apps 对象');
        }
        return $apps;
    }

    /**
     * 打开登记文件并加锁，关闭时释放。
     * @return resource
     */
    private static function open(string $mode, int $lock): mixed
    {
        $path = Path::getRoot(config('micro-gateway.registry', 'microApp/apps.json'));
        $file = is_file($path) ? fopen($path, $mode) : false;
        if ($file === false) {
            throw new MicroAppException('微服务登记文件无法打开：' . $path);
        }
        if (!flock($file, $lock)) {
            fclose($file);
            throw new MicroAppException('微服务登记文件加锁失败：' . $path);
        }
        return $file;
    }
}
