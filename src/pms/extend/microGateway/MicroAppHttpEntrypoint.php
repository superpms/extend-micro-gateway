<?php

namespace pms\extend\microGateway;

use InvalidArgumentException;
use pms\contract\HttpEntrypointInterface;
use pms\contract\MicroAppMiddlewareInterface;
use pms\helper\fetch\Client;
use pms\helper\fetch\Envelope;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use pms\hook\HttpEntrypointHook;
use pms\inject\HttpRequestInject;
use pms\inject\HttpResponseInject;
use Throwable;

/**
 * 微服务网关入口：/{prefix}/[manage|customer/]{vendor-package}/{path} 经声明式中间件鉴权后整体转发微服务。
 */
final class MicroAppHttpEntrypoint implements HttpEntrypointInterface
{
    /** 转发时不传递的逐跳请求头与网关自有请求头。 */
    private const HOP_HEADERS = ['host', 'connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'te', 'trailer', 'upgrade', 'content-length'];

    /** 回传客户端时由传输层生成的响应头。 */
    private const HOP_RESPONSE_HEADERS = ['connection', 'keep-alive', 'transfer-encoding', 'content-length', 'trailer', 'upgrade'];

    public static function prefixes(): array
    {
        $prefix = HttpEntrypointHook::normalizePrefix((string)config('micro-gateway.http.prefix', 'microApp'));
        if ($prefix === '/') {
            throw new InvalidArgumentException('微服务网关挂载路径需要非空固定路径段');
        }
        return [$prefix];
    }

    public static function handle(HttpRequestInject $request, HttpResponseInject $response): void
    {
        $request->init();
        foreach (config('http.cors', []) as $key => $value) {
            $response->header($key, is_array($value) ? implode(',', $value) : (string)$value);
        }
        if ($request->isOptions()) {
            $response->end();
            return;
        }
        $relative = HttpEntrypointHook::relativePath($request->pathinfo(), self::prefixes()[0]) ?? '/';
        try {
            $gateway = self::resolve($relative, $request);
            foreach (config('micro-gateway.middleware', []) as $middleware) {
                $instance = new $middleware();
                if (!$instance instanceof MicroAppMiddlewareInterface) {
                    throw new MicroAppException('微服务网关中间件须实现 MicroAppMiddlewareInterface：' . $middleware);
                }
                $instance->handle($gateway);
            }
            if (!$gateway->isPublic && $gateway->identity() === null) {
                self::fail($response, 200, '未登录', 401);
                return;
            }
            self::forward($gateway, $response);
        } catch (MicroAppException $e) {
            self::fail($response, $e->getCode() === 404 ? 404 : 200, $e->getMessage(), $e->getCode() ?: 500, $e->error);
        } catch (Throwable $e) {
            error_log('微服务网关异常：' . $e::class . ' ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
            self::fail($response, 200, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /** 先核对路由和同步声明。面板归属、内部接口都不能通过更换前缀改变。 */
    public static function resolve(string $relative, HttpRequestInject $request): MicroAppGatewayRequest
    {
        if (!preg_match('#^/(?:(manage|customer)/)?([A-Za-z][A-Za-z0-9_]*-[A-Za-z][A-Za-z0-9_]*)(/[^\\x00]*)?$#D', $relative, $parts)) {
            throw new MicroAppException('微服务不存在', 404);
        }
        $panel = $parts[1] === '' ? null : $parts[1];
        $app = MicroAppRegistry::findByNode($parts[2]);
        $path = $parts[3] ?? '/';
        if ($app === null || str_starts_with($path, '/.micro-app')
            || !preg_match('#^/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*/?$#D', $path)) {
            throw new MicroAppException('微服务接口不存在', 404);
        }
        $manifest = MicroAppManifest::of($app);
        $publicPath = $manifest->publicPath($path);
        $public = $publicPath !== null;
        $interface = MicroAppStdio::resolveHttp($app->name, $request->method(), $publicPath ?? $path);
        if ($interface === null) {
            // 公开静态文件前缀不对应 PHP 接口类。
            if ($panel !== null || !$manifest->isPublicResource($path) || !in_array($request->method(), ['GET', 'HEAD'], true)) {
                throw new MicroAppException('微服务接口不存在', 404);
            }
        } elseif (($interface['internal'] ?? true) || !array_key_exists('panel', $interface)
            || $interface['panel'] !== $panel || ($panel !== null && $public)) {
            throw new MicroAppException('微服务接口不存在', 404);
        }
        return new MicroAppGatewayRequest($app, $path, $request, $panel, $interface, $public);
    }

    /** 以原方法、query、请求头、请求体转发并流式回传状态、响应头与响应体。 */
    private static function forward(MicroAppGatewayRequest $gateway, HttpResponseInject $response): void
    {
        $request = $gateway->request;
        $query = (string)$request->server('query_string', '');
        $strip = array_map('strtolower', config('micro-gateway.strip_headers', []));
        if ($gateway->isPublic) {
            $strip = array_diff($strip, array_map('strtolower', config('micro-gateway.public_pass_headers', [])));
        }
        $headers = [];
        foreach ($request->header() as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, self::HOP_HEADERS, true) || in_array($lower, $strip, true) || str_starts_with($lower, 'x-micro-app-')
                || str_starts_with($lower, 'x-forwarded-')) {
                continue;
            }
            $headers[$name] = is_array($value) ? array_values(array_map('strval', $value)) : [(string)$value];
        }
        $headers[MicroAppProtocol::HEADER_KEY] = [$gateway->app->apiKey];
        $headers[MicroAppProtocol::HEADER_CALLER] = [MicroAppProtocol::CALLER_GATEWAY];
        $headers[MicroAppProtocol::HEADER_GATEWAY] = [config('micro-gateway.caller')];
        $headers[MicroAppProtocol::HEADER_FORWARDED_PROTO] = [$request->scheme()];
        $headers[MicroAppProtocol::HEADER_FORWARDED_HOST] = [$request->host()];
        $headers[MicroAppProtocol::HEADER_FORWARDED_PREFIX] = [self::prefixes()[0] . '/' . $gateway->app->node];
        $headers[MicroAppProtocol::HEADER_FORWARDED_FOR] = [$request->ip()];
        if ($gateway->panel !== null) {
            $headers['X-Micro-App-Panel'] = [$gateway->panel];
        }
        if ($gateway->identity() !== null) {
            $headers[MicroAppProtocol::HEADER_IDENTITY] = [$gateway->identity()->encode()];
        }
        $raw = $request->rawContent();
        $envelope = Envelope::fromArray([
            'request' => [
                'url' => $gateway->app->url . $gateway->path . ($query !== '' ? '?' . $query : ''),
                'method' => $request->method(),
                'headers' => $headers,
                'body' => is_string($raw) && $raw !== ''
                    ? ['type' => 'binary', 'mime' => 'application/octet-stream', 'source' => ['type' => 'base64', 'content' => base64_encode($raw)]]
                    : null,
                'timeout' => (int)config('micro-gateway.http.timeout', 300),
                'options' => ['follow_redirects' => false, 'compressed' => false],
            ],
            'response' => ['mode' => 'stream', 'format' => 'raw'],
        ]);

        $status = 502;
        $reason = '';
        $upstreamHeaders = [];
        $started = false;
        $start = static function () use (&$started, &$status, &$reason, &$upstreamHeaders, $response): void {
            if ($started) {
                return;
            }
            $started = true;
            $response->status($status, $reason);
            foreach ($upstreamHeaders as $name => $value) {
                $response->header($name, $value, false);
            }
        };
        $result = Client::fromEnvelope($envelope)
            ->addOptions(CURLOPT_HEADERFUNCTION, static function ($curl, string $line) use (&$status, &$reason, &$upstreamHeaders): int {
                $trimmed = rtrim($line, "\r\n");
                if (preg_match('#^HTTP/\S+\s+(\d{3})\s*(.*)$#', $trimmed, $matches) === 1) {
                    $status = (int)$matches[1];
                    $reason = $matches[2];
                    $upstreamHeaders = [];
                } elseif (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    if (!in_array(strtolower(trim($name)), self::HOP_RESPONSE_HEADERS, true)) {
                        $upstreamHeaders[trim($name)] = trim($value);
                    }
                }
                return strlen($line);
            })
            ->onChunk(static function (string $chunk) use ($start, $response): void {
                $start();
                $response->write($chunk);
            })
            ->execute();
        if ($result->getErrno() !== 0 && !$started) {
            self::fail($response, 200, $gateway->app->name . ' 请求失败：' . $result->getError(), 503);
            return;
        }
        $start();
        $response->end();
    }

    private static function fail(HttpResponseInject $response, int $status, string $message, int $code = 0, ?string $error = null): void
    {
        $response->status($status);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $body = ['code' => $code ?: $status, 'data' => null, 'message' => $message];
        if ($error !== null) {
            $body['error'] = $error;
        }
        $response->end(json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
