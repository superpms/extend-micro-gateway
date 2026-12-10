<?php

namespace pms\extend\microGateway;

use pms\facade\Path;
use pms\helper\microApp\MicroAppException;

/**
 * 宿主微服务登记：读取宿主根目录登记文件中的名称、地址与接入 Key。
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
        $path = Path::getRoot(config('micro-gateway.registry', 'microGateway.json'));
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new MicroAppException('微服务登记文件不存在：' . $path);
        }
        $registry = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $apps = $registry['apps'] ?? null;
        if (!is_array($apps)) {
            throw new MicroAppException('微服务登记文件须包含 apps 对象');
        }
        $nodes = [];
        foreach ($apps as $name => $app) {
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
}
