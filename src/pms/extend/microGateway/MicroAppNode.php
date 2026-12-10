<?php

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppException;

/**
 * 单个已登记微服务：名称、外部节点、服务地址与接入 Key。
 */
final class MicroAppNode
{
    private function __construct(
        public readonly string $name,
        public readonly string $node,
        public readonly string $url,
        public readonly string $apiKey,
    ) {
    }

    /**
     * 校验并读取登记文件中的单条登记。
     *
     * @param string $name vendor/package
     * @param mixed $app 登记内容 {url, api_key}
     */
    public static function fromRegistry(string $name, mixed $app): self
    {
        if (!preg_match('#^([A-Za-z][A-Za-z0-9_]*)/([A-Za-z][A-Za-z0-9_]*)$#D', $name)) {
            throw new MicroAppException('微服务名称须为 vendor/package：' . $name);
        }
        if (!is_array($app) || !is_string($app['url'] ?? null) || !preg_match('#^https?://[^/\s]+$#i', rtrim($app['url'], '/'))) {
            throw new MicroAppException('微服务 ' . $name . ' 的 url 须为 http(s)://主机[:端口]');
        }
        if (!is_string($app['api_key'] ?? null) || $app['api_key'] === '') {
            throw new MicroAppException('微服务 ' . $name . ' 须登记 api_key');
        }
        return new self($name, str_replace('/', '-', $name), rtrim($app['url'], '/'), $app['api_key']);
    }
}
