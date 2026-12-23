<?php

return [
    // 网关名称，随每次调用传给微服务，对应微服务 microApp.json 中 gateways 的键；client_only 项目填写自身微服务名称。
    'caller' => null,
    // 微服务回调本网关时提交的 Key，与微服务 microApp.json 中 gateways.{caller}.api_key 相同。
    'apikey' => '',
    // 仅提供出站调用，不挂载 HTTP 网关。
    'client_only' => false,
    'http' => [
        // 微服务网关挂载前缀，入口为 /{prefix}/{vendor-package}/{path}。
        'prefix' => 'microApp',
        // 网关转发整体超时秒数，0 为永不超时。
        'timeout' => 300,
    ],
    // 微服务登记文件，相对宿主根目录，保存地址、接入 Key 与宿主设置。
    'registry' => 'microApp/apps.json',
    // 网关鉴权中间件，按顺序执行，实现 pms\contract\MicroAppMiddlewareInterface。
    'middleware' => [],
    // 转发时剔除的请求头，宿主在此登记登录凭据请求头。
    'strip_headers' => [],
    // 免登录接口原样转交的请求头，从 strip_headers 中豁免。
    'public_pass_headers' => [],
    'server' => [
        // 宿主网关挂载前缀，入口为 /{prefix}/{name}/{B}，定位宿主顶级目录 gateway 下的接口类 gateway\{name}\http\{B}。
        'prefix' => 'gateway',
        // 宿主网关异常处理类，继承 pms\extend\microGateway\MicroAppServerExceptionHandle。
        'exception' => \pms\extend\microGateway\MicroAppServerExceptionHandle::class,
    ],
    // 微服务声明同步副本目录，相对宿主根目录，内容由 micro-app:sync 生成。
    'local_dir' => 'microApp/synced',
    // 微服务调用失败带 error 机器标识时的宿主异常转换类，实现 pms\contract\MicroAppErrorTranslatorInterface。
    'error_translator' => null,
];
