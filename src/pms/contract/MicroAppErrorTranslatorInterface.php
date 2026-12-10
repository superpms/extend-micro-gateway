<?php

namespace pms\contract;

use pms\helper\microApp\MicroAppException;
use Throwable;

/**
 * 将微服务带 error 机器标识的失败转为宿主异常，未识别的标识原样返回 MicroAppException。
 */
interface MicroAppErrorTranslatorInterface
{
    public static function translate(MicroAppException $exception): Throwable;
}
