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
        $envelope = self::build($app, $method, $path, $input, $identity, $timeout);
        $request = Ctx::get(HttpRequestInject::class);
        if (!$request instanceof HttpRequestInject || $request->host() === '') {
            return $envelope;
        }
        return $envelope->with(['request' => ['headers' => [
            ...$envelope->request['headers'],
            MicroAppProtocol::HEADER_FORWARDED_PROTO => [$request->scheme()],
            MicroAppProtocol::HEADER_FORWARDED_HOST => [$request->host()],
        ]]]);
    }

    /** 按服务名和接口名称、唯一路径调用，HTTP 方法由同步描述决定。 */
    public static function call(
        string $name,
        string $path,
        ?array $input = null,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
    ): mixed {
        return self::invoke($name, MicroAppStdio::resolve($name, $path), $input, $identity, $timeout);
    }

    /** @internal 执行已经解析的接口，后台接口原样返回接收回执。 */
    public static function invoke(
        string $name,
        array $interface,
        ?array $input,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
    ): mixed {
        try {
            return self::request($name, $interface['method'], $interface['path'], MicroAppArgs::encode($input), $identity, $timeout);
        } catch (MicroAppException $e) {
            $translator = config('micro-gateway.error_translator');
            if ($e->error !== null && is_string($translator)) {
                throw $translator::translate($e);
            }
            throw $e;
        }
    }

    /** 同步时直接访问标准信息端点，无需预先存在调用表。 */
    public static function describe(MicroAppNode $app): array
    {
        $data = MicroAppProtocol::send(
            self::build($app, 'GET', MicroAppProtocol::PATH_DESCRIBE),
            $app->name,
        );
        if (!is_array($data)) {
            throw new MicroAppException($app->name . ' 的接口描述无效');
        }
        return $data;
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
    public static function request(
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
            self::build($app, 'GET', MicroAppProtocol::PATH_MANIFEST),
            $app->name,
        );
        if (!is_array($data) || ($data['name'] ?? null) !== $app->name) {
            throw new MicroAppException('微服务 ' . $app->name . ' 的声明名称与登记不一致');
        }
        return $data;
    }

    /** 网关以 server 角色调用并附带网关名称；仅出站调用的项目以自身微服务名称调用。 */
    private static function build(
        MicroAppNode $app,
        string $method,
        string $path,
        ?array $input = null,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
    ): Envelope {
        $name = config('micro-gateway.caller');
        [$caller, $gateway] = config('micro-gateway.client_only') ? [$name, null] : [MicroAppProtocol::CALLER_SERVER, $name];
        return MicroAppProtocol::envelope($app->url, $app->apiKey, $caller, $method, $path, $input, $identity, $timeout, $gateway);
    }

    /** 读取微服务健康状态。 */
    public static function health(string $name): mixed
    {
        return self::request($name, 'GET', MicroAppProtocol::PATH_HEALTH, timeout: 5);
    }

    /**
     * 按接收回执中的任务号查询后台任务。
     *
     * @return array{delivery_id: string, status: string, result?: mixed, error?: string} status 为 queued、running、succeeded、failed
     */
    public static function job(string $name, string $deliveryId): array
    {
        return self::request($name, 'POST', MicroAppProtocol::PATH_JOB, ['delivery_id' => $deliveryId]);
    }

    /** 读取微服务声明文件原始响应。 */
    public static function asset(string $name, string $file): Response
    {
        $envelope = self::envelope($name, 'GET', MicroAppProtocol::PATH_ASSET, ['file' => $file])
            ->with(['response' => ['mode' => 'buffer', 'format' => 'raw']]);
        return Client::fromEnvelope($envelope)->execute();
    }

    /** 只投递给已同步的订阅者。各服务持久化后返回回执，不等待后台业务结果。 */
    public static function broadcaster(string $event, array $input): array
    {
        $receipts = [];
        foreach (MicroAppRegistry::all() as $app) {
            $manifest = MicroAppSources::manifest($app->name);
            foreach ($manifest['broadcasts'] ?? [] as $subscription) {
                if (($subscription['event'] ?? null) !== $event) {
                    continue;
                }
                $interface = MicroAppStdio::resolve($app->name, $subscription['path']);
                if ($interface['execution'] === 'inline') {
                    throw new MicroAppException($app->name . ' 广播订阅须指向后台接口 ' . $event);
                }
                $receipts[$app->name] = self::invoke($app->name, $interface, $input);
            }
        }
        return $receipts;
    }
}
