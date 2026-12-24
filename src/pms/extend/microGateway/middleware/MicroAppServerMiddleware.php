<?php

namespace pms\extend\microGateway\middleware;

use pms\app\HttpMiddlewareApp;
use pms\extend\microGateway\MicroAppNode;
use pms\extend\microGateway\MicroAppRegistry;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;

/**
 * 宿主网关鉴权：核验微服务名称与其回调 Key，核对所调用接口、所上报事件已获宿主授权，解析转交的用户身份，写入请求附加数据。
 */
class MicroAppServerMiddleware extends HttpMiddlewareApp
{
    /** 已核验的调用方微服务 MicroAppNode。 */
    public const ATTACH_CALLER = 'micro_app_server_caller';

    /** 调用方转交的用户身份 MicroAppIdentity，未转交时为 null。 */
    public const ATTACH_IDENTITY = 'micro_app_server_identity';

    /** 事件上报的唯一入口，按 event 参数核对授权。 */
    public const API_EVENT_REPORT = '/event/Report';

    public function entry(): void
    {
        $caller = MicroAppRegistry::find((string)$this->request->header(MicroAppProtocol::HEADER_CALLER, ''));
        if ($caller?->callbackKey === null || !MicroAppProtocol::keyMatches($caller->callbackKey, $this->request->header(MicroAppProtocol::HEADER_KEY))) {
            throw new MicroAppException('微服务身份核验失败', 401);
        }
        $api = $this->route->pathinfo;
        if ($api === self::API_EVENT_REPORT) {
            $event = $this->request->params('event', '');
            if (!in_array($event, MicroAppRegistry::gatewayEvents($caller->name), true)) {
                throw new MicroAppException('微服务 ' . $caller->name . ' 未获授权上报事件：' . $event, 403);
            }
        } elseif (!in_array($api, MicroAppRegistry::gatewayApis($caller->name), true)) {
            throw new MicroAppException('微服务 ' . $caller->name . ' 未获授权调用宿主网关接口：' . $api, 403);
        }
        $header = $this->request->header(MicroAppProtocol::HEADER_IDENTITY);
        $this->request->setAttach(self::ATTACH_CALLER, $caller);
        $this->request->setAttach(self::ATTACH_IDENTITY, is_string($header) && $header !== '' ? MicroAppIdentity::decode($header) : null);
    }

    /** 当前请求已核验的调用方微服务。 */
    public static function caller(HttpRequestInject $request): MicroAppNode
    {
        return $request->getAttach(self::ATTACH_CALLER);
    }

    /** 当前请求转交的用户身份。 */
    public static function identity(HttpRequestInject $request): ?MicroAppIdentity
    {
        return $request->getAttach(self::ATTACH_IDENTITY);
    }
}
