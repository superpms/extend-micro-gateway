<?php

namespace pms\contract;

use pms\extend\microGateway\MicroAppGatewayRequest;

/**
 * 微服务网关鉴权中间件：按宿主配置顺序执行，通过 setIdentity() 写入身份，拒绝时抛出异常。
 */
interface MicroAppMiddlewareInterface
{
    public function handle(MicroAppGatewayRequest $request): void;
}
