<?php

namespace pms\extend\microGateway;

use BackedEnum;
use Closure;
use Generator;
use JsonSerializable;
use pms\helper\microApp\MicroAppException;
use UnitEnum;

/**
 * 宿主调用、广播参数转为可 JSON 传输的值：结构体取 toArray()、jsonSerialize()，枚举取值，其他对象取公开属性；闭包、生成器不可传输。
 */
final class MicroAppArgs
{
    public static function encode(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if (is_array($value)) {
            return array_map([self::class, 'encode'], $value);
        }
        if ($value instanceof \stdClass) {
            return (object)self::encode(get_object_vars($value));
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if (method_exists($value, 'toArray')) {
            return self::encode(get_object_vars($value) + $value->toArray());
        }
        if ($value instanceof JsonSerializable) {
            return self::encode($value->jsonSerialize());
        }
        if ($value instanceof Closure || $value instanceof Generator) {
            throw new MicroAppException('无法传输给微服务的参数类型：' . $value::class);
        }
        return self::encode(get_object_vars($value));
    }
}
