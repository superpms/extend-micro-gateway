<?php

namespace pms\extend\microGateway;

use Closure;
use pms\exception\ClassNotFoundException;
use pms\helper\microApp\MicroAppException;
use pms\HttpExceptionHandle;
use Throwable;

/**
 * 宿主网关异常输出统一响应 {code, data: null, message, error?}：code 取异常码，为 0 时为 500；
 * 接口不存在为 404；MicroAppException 附带机器标识 error。宿主可继承并覆写 code() 映射自身异常。
 */
class MicroAppServerExceptionHandle extends HttpExceptionHandle
{
    public function handle(Throwable $exception, Closure $statusCode): array
    {
        if ($exception instanceof ClassNotFoundException) {
            return ['code' => 404, 'data' => null, 'message' => '宿主网关接口不存在'];
        }
        $content = ['code' => $this->code($exception), 'data' => null, 'message' => $exception->getMessage()];
        if (!$exception instanceof MicroAppException) {
            error_log('宿主网关异常：' . $exception::class . ' ' . $exception->getMessage() . ' ' . $exception->getFile() . ':' . $exception->getLine());
        } elseif ($exception->error !== null) {
            $content['error'] = $exception->error;
        }
        return $content;
    }

    /** 异常对应的统一响应 code。 */
    protected function code(Throwable $exception): int
    {
        return (int)$exception->getCode() ?: 500;
    }
}
