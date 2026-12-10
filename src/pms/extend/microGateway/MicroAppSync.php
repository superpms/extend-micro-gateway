<?php

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppException;

/**
 * 将登记微服务的声明与声明文件同步到宿主本地目录，供管理接口、连接器挂载与网关白名单读取。
 */
final class MicroAppSync
{
    /** 声明中可同步的文件字段。 */
    private const FILE_FIELDS = [
        ['icon'],
        ['manage', 'cfg_db'], ['manage', 'cfg_sql'], ['manage', 'cfg_pages'],
        ['customer', 'cfg_db'], ['customer', 'cfg_pages'],
        ['admin_assets', 'entry'], ['admin_assets', 'style'],
    ];

    /**
     * 同步全部登记微服务。
     * @return array<string, list<string>> 名称 => 已同步文件
     */
    public static function all(): array
    {
        $result = [];
        foreach (MicroAppRegistry::all() as $app) {
            $result[$app->name] = self::one($app);
        }
        return $result;
    }

    /**
     * 同步单个微服务：清除旧的声明文件，保留宿主附加状态。
     * @return list<string> 已同步文件
     */
    public static function one(MicroAppNode $app): array
    {
        $manifest = MicroApp::fetchManifest($app);
        $files = [];
        foreach (self::FILE_FIELDS as $field) {
            $value = $manifest;
            foreach ($field as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (is_string($value) && $value !== '') {
                $files[] = '/' . ltrim($value, '/');
            }
        }
        $root = MicroAppSources::path($app->name);
        self::clear($root);
        foreach (array_unique($files) as $file) {
            $response = MicroApp::asset($app->name, $file);
            if ($response->getErrno() !== 0 || (int)$response->getInfo(CURLINFO_HTTP_CODE) !== 200) {
                throw new MicroAppException($app->name . ' 声明文件同步失败：' . $file);
            }
            $target = $root . $file;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            file_put_contents($target, (string)$response->getBody());
        }
        file_put_contents($root . '/' . MicroAppSources::MANIFEST_FILE, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return $files;
    }

    /** 清除同步目录中除附加状态外的文件。 */
    private static function clear(string $root): void
    {
        if (!is_dir($root)) {
            mkdir($root, 0777, true);
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } elseif ($item->getPathname() !== $root . '/' . MicroAppSources::EXTRA_FILE) {
                unlink($item->getPathname());
            }
        }
    }
}
