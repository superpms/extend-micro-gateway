<?php

return [
    'http' => [
        // 微服务网关挂载前缀，入口为 /{prefix}/{vendor-package}/{path}。
        'prefix' => 'microApp',
        // 网关转发整体超时秒数，0 为永不超时。
        'timeout' => 300,
    ],
    // 微服务登记文件，相对宿主根目录。
    'registry' => 'microGateway.json',
    // 网关鉴权中间件，按顺序执行，实现 pms\contract\MicroAppMiddlewareInterface。
    'middleware' => [],
    // 转发时剔除的请求头，宿主在此登记登录凭据请求头。
    'strip_headers' => [],
    // 免登录接口原样转交的请求头，从 strip_headers 中豁免。
    'public_pass_headers' => [],
    // 微服务回调宿主的内部接口：路径 => 实现 pms\contract\MicroAppServerApiInterface 的类。
    'server_api' => [],
    // 微服务声明本地同步目录，相对宿主根目录。
    'local_dir' => 'microApp',
    // 服务声明 provides、broadcasts 可引用的宿主钩子：标识 => AdapterApp 或 LifecycleHookApp 子类。
    'hooks' => [],
    // 连接器、广播调用失败带 error 机器标识时的宿主异常转换类，实现 pms\contract\MicroAppErrorTranslatorInterface。
    'error_translator' => null,
];
