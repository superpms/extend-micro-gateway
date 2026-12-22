<?php

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 已同步到宿主本地的微服务声明：免登录白名单。
 */
final class MicroAppManifest
{
    private function __construct(public readonly array $data)
    {
    }

    /** 读取指定微服务的本地声明，未同步时抛出异常。 */
    public static function of(MicroAppNode $app): self
    {
        $data = MicroAppSources::manifest($app->name);
        if ($data === null) {
            throw new MicroAppException('微服务声明未同步：' . $app->name . '，请执行 micro-app:sync');
        }
        return new self($data);
    }

    /** 返回公开路径对应的接口路径，未公开时返回 null。 */
    public function publicPath(string $path): ?string
    {
        $rules = $this->data['public'] ?? [];
        $route = MicroAppProtocol::publicRoute($rules, $path);
        if ($route !== null) {
            return $route['path'];
        }
        return in_array($path, $rules, true) || $this->isPublicResource($path) ? $path : null;
    }

    public function isPublic(string $path): bool
    {
        return $this->publicPath($path) !== null;
    }

    /** 显式声明的公开资源目录。 */
    public function isPublicResource(string $path): bool
    {
        foreach ($this->data['public'] ?? [] as $rule) {
            if (str_ends_with($rule, '/*') && str_starts_with($path, substr($rule, 0, -1))) {
                return true;
            }
        }
        return false;
    }
}
