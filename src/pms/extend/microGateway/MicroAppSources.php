<?php

namespace pms\extend\microGateway;

use pms\extend\microGateway\source\MicroAppSource;
use pms\facade\Path;

/**
 * 宿主本地微服务声明：读取 micro-app:sync 同步到 {root}/{dir}/{vendor}/{package} 的声明与声明文件。
 * 宿主为微服务保存的附加状态位于同目录 extra.json，同步不覆盖。
 */
final class MicroAppSources
{
    /** 同步后的服务声明文件名。 */
    public const MANIFEST_FILE = 'microApp.json';

    /** 宿主附加状态文件名。 */
    public const EXTRA_FILE = 'extra.json';

    /** 本地同步目录下的路径。 */
    public static function path(string ...$paths): string
    {
        return Path::getRoot(trim((string)config('micro-gateway.local_dir', 'microApp'), '/'), ...$paths);
    }

    /** 读取已登记且已同步的微服务声明，未同步时返回 null。 */
    public static function use(string $name): ?MicroAppSource
    {
        if (MicroAppRegistry::find($name) === null) {
            return null;
        }
        $path = self::path($name, self::MANIFEST_FILE);
        if (!is_file($path)) {
            return null;
        }
        return new MicroAppSource(json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * 全部已登记且已同步的微服务声明，按登记顺序。
     * @return list<MicroAppSource>
     */
    public static function list(): array
    {
        $list = [];
        foreach (MicroAppRegistry::all() as $app) {
            $source = self::use($app->name);
            if ($source !== null) {
                $list[] = $source;
            }
        }
        return $list;
    }

    /** 读取宿主为微服务保存的附加状态。 */
    public static function getExtra(string $name, ?string $key = null): mixed
    {
        return self::use($name)?->getExtra($key);
    }

    /** 已同步的原始声明数组。 */
    public static function manifest(string $name): ?array
    {
        $path = self::path($name, self::MANIFEST_FILE);
        return is_file($path) ? json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
    }
}
