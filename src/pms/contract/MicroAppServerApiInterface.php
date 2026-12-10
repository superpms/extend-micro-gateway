<?php

namespace pms\contract;

use pms\extend\microGateway\MicroAppNode;
use pms\helper\microApp\MicroAppIdentity;

/**
 * 微服务回调宿主的内部接口，返回值作为统一响应的 data。
 */
interface MicroAppServerApiInterface
{
    /**
     * @param array $input JSON 请求体
     * @param MicroAppNode $caller 已核验 Key 的调用方微服务
     * @param MicroAppIdentity|null $identity 调用方转交的用户身份
     * @return mixed
     */
    public static function handle(array $input, MicroAppNode $caller, ?MicroAppIdentity $identity): mixed;
}
