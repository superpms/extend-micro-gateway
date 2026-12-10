<?php

namespace pms\extend\microGateway;

use InvalidArgumentException;
use pms\contract\HttpEntrypointInterface;
use pms\contract\MicroAppMiddlewareInterface;
use pms\contract\MicroAppServerApiInterface;
use pms\helper\fetch\Client;
use pms\helper\fetch\Envelope;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\hook\HttpEntrypointHook;
use pms\inject\HttpRequestInject;
use pms\inject\HttpResponseInject;
use Throwable;

/**
 * 微服务网关入口：/{prefix}/{vendor-package}/{path} 经声明式中间件鉴权后整体转发微服务，
 * /{prefix}/.server/{api} 为微服务回调宿主的内部接口。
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
            if (str_starts_with($relative, '/.server/')) {
                self::serverApi(substr($relative, strlen('/.server')), $request, $response);
                return;
            }
            if (preg_match('#^/([A-Za-z][A-Za-z0-9_]*-[A-Za-z][A-Za-z0-9_]*)(/[^\0]*)?$#D', $relative, $parts) !== 1) {
                self::fail($response, 404, '微服务不存在');
                return;
            }
            $app = MicroAppRegistry::findByNode($parts[1]);
            $path = ($parts[2] ?? '') === '' ? '/' : $parts[2];
            if ($app === null || str_starts_with($path, '/.micro-app')) {
                self::fail($response, 404, '微服务不存在');
                return;
            }
            $gateway = new MicroAppGatewayRequest($app, $path, $request);
            if (!MicroAppManifest::of($app)->isPublic($path)) {
                foreach (config('micro-gateway.middleware', []) as $middleware) {
                    $instance = new $middleware();
                    if (!$instance instanceof MicroAppMiddlewareInterface) {
                        throw new MicroAppException('微服务网关中间件须实现 MicroAppMiddlewareInterface：' . $middleware);
                    }
                    $instance->handle($gateway);
                }
                if ($gateway->identity() === null) {
                    self::fail($response, 200, '未登录', 401);
                    return;
                }
            }
            self::forward($gateway, $response);
        } catch (MicroAppException $e) {
            self::fail($response, 200, $e->getMessage(), $e->getCode() ?: 500, $e->error);
        } catch (Throwable $e) {
            error_log('微服务网关异常：' . $e::class . ' ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
            self::fail($response, 200, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /** 以原方法、query、请求头、请求体转发并流式回传状态、响应头与响应体。 */
    private static function forward(MicroAppGatewayRequest $gateway, HttpResponseInject $response): void
    {
        $request = $gateway->request;
        $query = (string)$request->server('query_string', '');
        $strip = array_map('strtolower', config('micro-gateway.strip_headers', []));
        if (MicroAppManifest::of($gateway->app)->isPublic($gateway->path)) {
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
        $headers[MicroAppProtocol::HEADER_FORWARDED_PROTO] = [$request->scheme()];
        $headers[MicroAppProtocol::HEADER_FORWARDED_HOST] = [$request->host()];
        $headers[MicroAppProtocol::HEADER_FORWARDED_PREFIX] = [self::prefixes()[0] . '/' . $gateway->app->node];
        $headers[MicroAppProtocol::HEADER_FORWARDED_FOR] = [$request->ip()];
        if ($gateway->identity() !== null) {
            $headers[MicroAppProtocol::HEADER_IDENTITY] = [$gateway->identity()->encode()];
        }
        $raw = $request->rawContent();
        $envelope = Envelope::fromArray([
            'version' => Envelope::VERSION,
            'url' => $gateway->app->url . $gateway->path . ($query !== '' ? '?' . $query : ''),
            'method' => $request->method(),
            'headers' => $headers,
            'body' => is_string($raw) && $raw !== '' ? ['type' => 'base64', 'content' => base64_encode($raw)] : null,
            'timeout' => (int)config('micro-gateway.http.timeout', 300),
            'response' => ['mode' => 'stream', 'format' => 'raw'],
            'options' => ['follow_redirects' => false, 'compressed' => false],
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

    /** 核验调用方微服务 Key 后执行宿主声明的内部接口。 */
    private static function serverApi(string $api, HttpRequestInject $request, HttpResponseInject $response): void
    {
        $caller = MicroAppRegistry::find((string)$request->header(MicroAppProtocol::HEADER_CALLER, ''));
        if ($caller === null || !MicroAppProtocol::keyMatches($caller->apiKey, $request->header(MicroAppProtocol::HEADER_KEY))) {
            self::fail($response, 401, '微服务身份核验失败', 401);
            return;
        }
        $handler = config('micro-gateway.server_api', [])[$api] ?? null;
        if ($handler === null) {
            self::fail($response, 404, '宿主内部接口不存在', 404);
            return;
        }
        if (!is_subclass_of($handler, MicroAppServerApiInterface::class)) {
            throw new MicroAppException('宿主内部接口须实现 MicroAppServerApiInterface：' . $handler);
        }
        $raw = (string)$request->rawContent();
        $input = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            self::fail($response, 200, '宿主内部接口请求体须为 JSON 对象', 400);
            return;
        }
        $identityHeader = $request->header(MicroAppProtocol::HEADER_IDENTITY);
        $identity = is_string($identityHeader) && $identityHeader !== '' ? MicroAppIdentity::decode($identityHeader) : null;
        $data = $handler::handle($input, $caller, $identity);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode(['code' => 200, 'data' => $data, 'message' => 'success'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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
