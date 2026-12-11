<?php

namespace pms\extend\microGateway;

use pms\facade\Ctx;
use pms\helper\fetch\Client;
use pms\inject\HttpRequestInject;
use pms\helper\fetch\Envelope;
use pms\helper\fetch\Response;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 宿主内部调用微服务：按名称、路径与参数构造信封并发送，广播按声明订阅分发。
 */
final class MicroApp
{
    /**
     * 构造调用指定微服务的请求信封，可交给其他执行方发送。
     *
     * @param string $name 微服务名称 vendor/package
     * @param string $method 请求方法
     * @param string $path 微服务路径
     * @param array|null $input 业务参数
     * @param MicroAppIdentity|null $identity 转交的用户身份
     * @param int $timeout 整体超时秒数，0 为永不超时
     */
    public static function envelope(
        string $name,
        string $method,
        string $path,
        ?array $input = null,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
    ): Envelope {
        $app = MicroAppRegistry::get($name);
        $envelope = MicroAppProtocol::envelope($app->url, $app->apiKey, self::caller(), $method, $path, $input, $identity, $timeout);
        $request = Ctx::get(HttpRequestInject::class);
        if (!$request instanceof HttpRequestInject || $request->host() === '') {
            return $envelope;
        }
        return $envelope->with(['headers' => [
            ...$envelope->headers,
            MicroAppProtocol::HEADER_FORWARDED_PROTO => [$request->scheme()],
            MicroAppProtocol::HEADER_FORWARDED_HOST => [$request->host()],
        ]]);
    }

    /**
     * 调用微服务并返回统一响应的 data。
     *
     * @param string $name 微服务名称 vendor/package
     * @param string $method 请求方法
     * @param string $path 微服务路径
     * @param array|null $input 业务参数
     * @param MicroAppIdentity|null $identity 转交的用户身份
     * @param int $timeout 整体超时秒数，0 为永不超时
     * @return mixed
     */
    public static function call(
        string $name,
        string $method,
        string $path,
        ?array $input = null,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
    ): mixed {
        return MicroAppProtocol::send(self::envelope($name, $method, $path, $input, $identity, $timeout), $name);
    }

    /** 从微服务标准信息接口读取实时声明，名称须与登记一致。 */
    public static function fetchManifest(MicroAppNode $app): array
    {
        $data = MicroAppProtocol::send(
            MicroAppProtocol::envelope($app->url, $app->apiKey, self::caller(), 'GET', MicroAppProtocol::PATH_MANIFEST),
            $app->name,
        );
        if (!is_array($data) || ($data['name'] ?? null) !== $app->name) {
            throw new MicroAppException('微服务 ' . $app->name . ' 的声明名称与登记不一致');
        }
        return $data;
    }

    /** 读取安装项目为出站请求声明的调用方身份。 */
    private static function caller(): string
    {
        $caller = config('micro-gateway.caller');
        if (!is_string($caller) || !preg_match('~\A(?:server|[A-Za-z][A-Za-z0-9_]*/[A-Za-z][A-Za-z0-9_]*)\z~', $caller)) {
            throw new MicroAppException('micro-gateway.caller 须配置为 server 或微服务名称 vendor/package');
        }
        return $caller;
    }

    /** 读取微服务健康状态。 */
    public static function health(string $name): mixed
    {
        return self::call($name, 'GET', MicroAppProtocol::PATH_HEALTH, timeout: 5);
    }

    /**
     * 按接收回执中的任务号查询后台任务。
     *
     * @return array{delivery_id: string, status: string, result?: mixed, error?: string} status 为 queued、running、succeeded、failed
     */
    public static function job(string $name, string $deliveryId): array
    {
        return self::call($name, 'POST', MicroAppProtocol::PATH_JOB, ['delivery_id' => $deliveryId]);
    }

    /** 读取微服务声明文件原始响应。 */
    public static function asset(string $name, string $file): Response
    {
        return Client::fromEnvelope(self::envelope($name, 'GET', MicroAppProtocol::PATH_ASSET, ['file' => $file]))->execute();
    }

    /**
     * 向声明订阅该宿主广播的全部微服务同步投递，事件名为 {hook}:{lifecycle}。
     *
     * @param string $hook 宿主广播标识，见 micro-gateway.hooks
     * @param string $lifecycle 生命周期常量名
     * @param array $args 广播参数，按位置
     * @return array<string, mixed> 微服务名称 => 处理结果
     */
    public static function broadcast(string $hook, string $lifecycle, array $args): array
    {
        $results = [];
        foreach (MicroAppRegistry::all() as $app) {
            foreach (MicroAppManifest::of($app)->broadcasts() as $item) {
                if ($item['hook'] === $hook && $item['lifecycle'] === $lifecycle) {
                    $results[$app->name] = self::call($app->name, 'POST', MicroAppProtocol::PATH_BROADCAST, [
                        'event' => $hook . ':' . $lifecycle,
                        'args' => MicroAppArgs::encode($args),
                    ]);
                }
            }
        }
        return $results;
    }
}
