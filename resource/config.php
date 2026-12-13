<?php

return [
    // 出站请求的调用方身份，由安装项目填写。
    'caller' => null,
    // 仅提供出站调用，不挂载 HTTP 网关、连接器和广播。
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
        // 宿主网关挂载前缀，入口为 /{prefix}/{A}/{B}，定位宿主顶级目录 gateway 下的接口类 gateway\A\B。
        'prefix' => 'gateway',
        // 宿主网关异常处理类，继承 pms\extend\microGateway\MicroAppServerExceptionHandle。
        'exception' => \pms\extend\microGateway\MicroAppServerExceptionHandle::class,
    ],
    // 微服务声明同步副本目录，相对宿主根目录，内容由 micro-app:sync 生成。
    'local_dir' => 'microApp/synced',
    // 服务声明 provides、broadcasts 可引用的宿主钩子：标识 => AdapterApp 或 LifecycleHookApp 子类。
    'hooks' => [],
    // 连接器、广播调用失败带 error 机器标识时的宿主异常转换类，实现 pms\contract\MicroAppErrorTranslatorInterface。
    'error_translator' => null,
];
