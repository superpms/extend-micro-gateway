<?php

namespace pms\extend\microGateway;

use InvalidArgumentException;
use pms\contract\HttpEntrypointInterface;
use pms\facade\Path;
use pms\hook\HttpEntrypointHook;
use pms\interpreter\http\sandbox\HttpRoute;

/**
 * 宿主网关路由：微服务回调宿主的接口挂载在 /{prefix}/{name}/{B}，定位到宿主顶级目录的接口类
 * gateway\{name}\{package}\{B}，package 取 http.app.structure.package，
 * 经 HTTP 解释器完整执行中间件、参数校验与生命周期。
 */
class MicroAppServerRoute extends HttpRoute implements HttpEntrypointInterface
{
    /** 接口类所在的顶级目录与命名空间，同时作为路由层应用名与终端名。 */
    public const ROOT = 'gateway';

    /** 接口所属模块，即路径第一段。 */
    protected string $module = '';

    public static function prefixes(): array
    {
        $prefix = HttpEntrypointHook::normalizePrefix((string)config('micro-gateway.server.prefix', self::ROOT));
        if ($prefix === '/') {
            throw new InvalidArgumentException('宿主网关挂载路径需要非空固定路径段');
        }
        return [$prefix];
    }

    public function __construct(string $pathinfo, ?string $forward = null)
    {
        parent::__construct($pathinfo, $forward);
        $this->inStatic = false;
        $this->isStm = true;
        $this->app = self::ROOT;
        $this->terminal = self::ROOT;
        $this->inApp = true;
        $this->inTerminal = true;
        $relative = HttpEntrypointHook::relativePath($pathinfo, static::prefixes()[0]);
        $this->inPrefix = $relative !== null && preg_match(
            '#^/([A-Za-z][A-Za-z0-9_]*)/([A-Za-z][A-Za-z0-9_]*(?:/[A-Za-z][A-Za-z0-9_]*)*)/?$#D',
            $relative,
            $parts,
        ) === 1;
        if (!$this->inPrefix) {
            return;
        }
        $this->module = $parts[1];
        $this->interface = str_replace('/', '\\', $parts[2]);
        $this->pathinfo = '/' . $parts[1] . '/' . $parts[2];
        $this->interfaceClass = $forward ?? join('\\', [
            self::ROOT,
            $this->module,
            config('http.app.structure.package', 'http'),
            $this->interface,
        ]);
    }

    public function constructInterface(): array
    {
        return [];
    }

    /** @return list<string> HTTP 全局配置、宿主网关配置与模块配置目录 */
    public function configPaths(): array
    {
        $interpreter = config('http.app.structure.package', 'http');
        return [
            Path::getConfig('interpreter', $interpreter),
            Path::getConfig('interpreter', $interpreter, self::ROOT),
            Path::getRoot(self::ROOT, $this->module, config('http.app.structure.config', 'config')),
        ];
    }

    public function exceptionClass()
    {
        return config('micro-gateway.server.exception', MicroAppServerExceptionHandle::class);
    }
}
