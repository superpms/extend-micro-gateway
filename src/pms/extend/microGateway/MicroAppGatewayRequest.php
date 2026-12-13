<?php

namespace pms\extend\microGateway;

use pms\helper\microApp\MicroAppIdentity;
use pms\inject\HttpRequestInject;

/**
 * 网关请求上下文：目标微服务、微服务内路径、原始请求与中间件写入的身份。
 */
final class MicroAppGatewayRequest
{
    private ?MicroAppIdentity $identity = null;

    public function __construct(
        public readonly MicroAppNode $app,
        public readonly string $path,
        public readonly HttpRequestInject $request,
        public readonly ?string $panel,
        public readonly ?array $interface,
        public readonly bool $isPublic,
    ) {
    }

    /** 中间件鉴权通过后写入用户身份。 */
    public function setIdentity(MicroAppIdentity $identity): void
    {
        $this->identity = $identity;
    }

    public function identity(): ?MicroAppIdentity
    {
        return $this->identity;
    }
}
