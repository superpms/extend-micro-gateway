<?php

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppException;

/**
 * 将登记微服务的声明与声明文件同步到宿主本地目录，供管理接口、内部调用与网关白名单读取。
 */
final class MicroAppSync
{
    /** 声明中可同步的文件字段。 */
    private const FILE_FIELDS = [
        ['icon'],
        ['manage', 'cfg_db'], ['manage', 'cfg_sql'], ['manage', 'cfg_pages'],
        ['customer', 'cfg_db'], ['customer', 'cfg_pages'],
    ];

    /**
     * 同步全部登记微服务。
     * @return array<string, list<string>> 名称 => 已同步文件
     */
    public static function all(): array
    {
        $result = $errors = [];
        foreach (MicroAppRegistry::all() as $app) {
            try {
                $result[$app->name] = self::one($app);
            } catch (MicroAppException | \JsonException $error) {
                $errors[] = $app->name . ' ' . $error->getMessage();
            }
        }
        if ($errors) {
            throw new MicroAppException('已同步 ' . count($result) . ' 个服务，失败 ' . implode('，', $errors));
        }
        return $result;
    }

    /**
     * 同步单个微服务：先下载和编译，再替换上次成功的副本。
     * @return list<string> 已同步文件
     */
    public static function one(MicroAppNode $app): array
    {
        $manifest = MicroApp::fetchManifest($app);
        $sdk = MicroAppSdk::compile($app->name, MicroApp::describe($app));
        $files = [];
        foreach (self::FILE_FIELDS as $field) {
            $value = $manifest;
            foreach ($field as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (is_string($value) && $value !== '') {
                if (str_contains($value, '..') || str_contains($value, '\\') || str_contains($value, "\0")) {
                    throw new MicroAppException($app->name . ' 声明文件路径无效');
                }
                $files[] = '/' . ltrim($value, '/');
            }
        }
        $assets = $manifest['admin_assets'] ?? null;
        if ($assets !== null) {
            if (!is_array($assets) || !is_string($assets['entry'] ?? null)
                || !preg_match('~^resource/admin/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:[.][a-zA-Z0-9_-]+)*[.]vue$~D', $assets['entry'])) {
                throw new MicroAppException($app->name . ' UI 入口必须为 resource/admin 下的 Vue 单文件组件');
            }
            $files[] = '/' . $assets['entry'];
        }
        $sources = $assets['files'] ?? [];
        if (!is_array($sources) || !array_is_list($sources)) {
            throw new MicroAppException($app->name . ' UI 源文件清单无效');
        }
        foreach ($sources as $source) {
            if (!is_string($source) || !preg_match('~^resource/admin/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:[.][a-zA-Z0-9_-]+)*[.](vue|js|css)$~D', $source)) {
                throw new MicroAppException($app->name . ' UI 源文件路径无效');
            }
            $files[] = '/' . $source;
        }
        $root = MicroAppSources::path($app->name);
        $copy = [];
        foreach (array_unique($files) as $file) {
            $response = MicroApp::asset($app->name, $file);
            if ($response->getErrno() !== 0 || (int)$response->getInfo(CURLINFO_HTTP_CODE) !== 200) {
                throw new MicroAppException($app->name . ' 声明文件同步失败：' . $file);
            }
            $copy[$file] = (string)$response->getBody();
        }
        $copy['/' . MicroAppSources::MANIFEST_FILE] = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        self::publish($app->name, $sdk, $root, $copy);
        return [...array_unique($files), ...array_keys($sdk)];
    }

    /** 两个生成文件与声明副本一起提交，保留目录内的自定义命令。 */
    public static function publish(string $service, array $sdk, ?string $root = null, array $copy = []): void
    {
        $dir = MicroAppSdk::directory($service);
        self::ensure($dir);
        $lock = fopen($dir, 'r');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new MicroAppException($service . ' 无法锁定调用目录');
        }
        $suffix = '.' . bin2hex(random_bytes(8));
        $staged = $saved = $installed = [];
        try {
            $file = $dir . '/' . MicroAppSdk::FILE;
            if (is_file($file) && (json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['service'] ?? null) !== $service) {
                throw new MicroAppException($service . ' 与其他微服务的调用目录冲突');
            }
            foreach ([MicroAppSdk::FILE, 'Action.php'] as $name) {
                $target = $dir . '/' . $name;
                $staged[$target] = $target . $suffix;
                self::write($staged[$target], $sdk[$name]);
            }
            if ($root !== null) {
                $staged[$root] = $root . $suffix;
                foreach ($copy as $name => $content) {
                    self::write($staged[$root] . $name, $content);
                }
            }
            foreach ($staged as $target => $tmp) {
                if (file_exists($target)) {
                    $backup = $target . $suffix . '.old';
                    $ok = is_dir($target) ? rename($target, $backup) : link($target, $backup);
                    if (!$ok) {
                        throw new MicroAppException('同步备份失败 ' . $target);
                    }
                    $saved[$target] = $backup;
                }
                if (!rename($tmp, $target)) {
                    throw new MicroAppException('同步替换失败 ' . $target);
                }
                $installed[] = $target;
            }
        } catch (\Throwable $error) {
            foreach (array_reverse($installed) as $target) {
                self::remove($target);
            }
            foreach ($saved as $target => $backup) {
                rename($backup, $target);
            }
            throw $error;
        } finally {
            fclose($lock);
            foreach ($staged as $tmp) {
                self::remove($tmp);
            }
        }
        foreach ($saved as $backup) {
            self::remove($backup);
        }
    }

    private static function write(string $path, string $content): void
    {
        self::ensure(dirname($path));
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new MicroAppException('同步写入失败 ' . $path);
        }
    }

    private static function ensure(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new MicroAppException('无法创建同步目录 ' . $dir);
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (new \FilesystemIterator($path) as $item) {
                self::remove($item->getPathname());
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
