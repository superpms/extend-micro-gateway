<?php

declare(strict_types=1);

namespace pms\extend\microGateway;

use pms\facade\Path;
use pms\helper\microApp\MicroAppException;

/** 将 PHP 和 SMAC 的标准描述编译成同一份调用表和 IDE 声明。 */
final class MicroAppSdk
{
    public const FILE = 'api.stdio.json';

    /** 服务名的两段分别对应目录和命名空间，保留登记时的大小写。 */
    private static function segments(string $service): array
    {
        if (!preg_match('~^([a-zA-Z]\w*)/([a-zA-Z]\w*)$~D', $service, $parts)) {
            throw new MicroAppException('微服务名无效 ' . $service);
        }
        return [$parts[1], $parts[2]];
    }

    public static function directory(string $service): string
    {
        return Path::getRoot('maintain', 'microApp', ...self::segments($service));
    }

    /** @return array<string,string> 文件名 => 内容 */
    public static function compile(string $service, array $description): array
    {
        $namespace = implode('\\', self::segments($service));
        $items = $description['interfaces'] ?? null;
        if (($description['service'] ?? null) !== $service || ($description['format_version'] ?? null) !== 1
            || !is_array($items) || !array_is_list($items) || !$items) {
            throw new MicroAppException($service . ' 接口描述名称、版本或列表无效');
        }
        $groups = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw new MicroAppException($service . ' 接口缺少标识');
            }
            $groups[explode('.', $id)[0]] = true;
        }

        $interfaces = $routes = $names = [];
        $doc = [];
        foreach ($items as $item) {
            $path = $item['path'] ?? '';
            $methods = (array)($item['method'] ?? []);
            if (!is_string($path) || !preg_match('~^/[\w./-]+$~D', $path) || str_contains($path, '..')
                || !$methods || !is_array($item['validate'] ?? null) || !is_array($item['must'] ?? null)
                || !is_array($item['result'] ?? null) || !isset($item['execution'])) {
                throw new MicroAppException($service . ' 接口描述不完整 ' . $item['id']);
            }
            $id = $item['id'];
            if (count($groups) === 1 && str_contains($id, '.')) {
                $id = explode('.', $id, 2)[1];
            }
            $base = lcfirst(implode('', array_map('ucfirst', preg_split('/[^\w]+|_+/', $id, -1, PREG_SPLIT_NO_EMPTY))));
            $parameters = self::parameters($item);
            foreach ($methods as $method) {
                if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], true)) {
                    throw new MicroAppException($service . ' 未知 HTTP 方法 ' . $path);
                }
                $name = count($methods) > 1 ? strtolower($method) . ucfirst($base) : $base;
                if (!preg_match('/^[a-zA-Z]\w*$/D', $name) || method_exists(MicroAppStdio::class, $name) || isset($names[strtolower($name)]) || isset($routes[$method . $path])) {
                    throw new MicroAppException($service . ' 方法名无效或路由重复 ' . $name);
                }
                $names[strtolower($name)] = $routes[$method . $path] = true;
                $interfaces[$name] = ['method' => $method, 'parameters' => $parameters] + $item;
                $args = implode(', ', array_map(self::argument(...), $parameters));
                $result = $item['execution'] !== 'inline' || $item['result'] ? 'array' : 'mixed';
                $summary = $item['execution'] === 'inline' ? '' : '接收回执 · ';
                $line = " * @method static $result $name($args) " . $summary . ($item['description'] ?? '');
                $doc[] = str_replace(["\r", "\n", '*/', '?>', "\0"], [' ', ' ', '* /', '? >', ''], $line);
            }
        }
        $description['interfaces'] = $interfaces;
        $methods = implode("\n", $doc);
        $php = <<<PHP
        <?php

        declare(strict_types=1);

        namespace maintain\\microApp\\{$namespace};

        use pms\\extend\\microGateway\\MicroAppStdio;

        /**
         * 由 micro-app:sync 根据 {$service} 的接口描述生成。
        {$methods}
         */
        final class Action extends MicroAppStdio
        {
            public const SERVICE = '{$service}';
        }

        PHP;
        return [
            self::FILE => json_encode($description, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n",
            'Action.php' => $php,
        ];
    }

    /** PHP 按声明顺序排列，SMAC 先取 required 的顺序，比较规则中被引用的可选参数排在依赖方之前。 */
    private static function parameters(array $item): array
    {
        $validate = $item['validate'];
        $schema = ($validate['type'] ?? null) === 'object';
        $properties = $schema ? ($validate['properties'] ?? []) : $validate;
        $required = $schema ? ($validate['required'] ?? []) : array_keys(array_filter($properties, fn($v) => !empty($v['required'])));
        $keys = $required;
        if ($schema) {
            foreach ($item['must'] as $rule) {
                $field = substr($rule['right']['field'] ?? '', 1);
                if (isset($properties[$field])) {
                    $keys[] = $field;
                }
            }
        }
        $parameters = [];
        foreach (array_unique([...$keys, ...array_keys($properties)]) as $key) {
            if (!preg_match('/^[a-zA-Z_]\w*$/D', (string)$key) || !is_array($properties[$key] ?? null)) {
                throw new MicroAppException($item['path'] . ' 参数声明无效 ' . $key);
            }
            $rule = $properties[$key];
            $type = $rule['type'] ?? get_debug_type($rule['const'] ?? ($rule['enum'][0] ?? null));
            $php = match ($type) {
                'string', 'int', 'float', 'array', 'bool' => $type,
                'object', 'package' => 'array',
                'integer' => 'int',
                'number' => 'float',
                'boolean' => 'bool',
                'enum' => is_string($rule['enum'][0] ?? null) ? 'string' : 'mixed',
                default => 'mixed',
            };
            $parameters[] = [
                'name' => $key, 'type' => $php, 'required' => in_array($key, $required, true),
                'object' => $type === 'object',
            ] + array_intersect_key($rule, ['default' => true]);
        }
        return $parameters;
    }

    private static function argument(array $parameter): string
    {
        $type = $parameter['type'];
        $suffix = '';
        if (!$parameter['required']) {
            $default = $parameter['default'] ?? null;
            if ($default === null && $type !== 'mixed') {
                $type .= '|null';
            }
            $suffix = ' = ' . match (true) {
                $default === null => 'null',
                is_array($default) => json_encode($default, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                default => var_export($default, true),
            };
        }
        return $type . ' $' . $parameter['name'] . $suffix;
    }
}
