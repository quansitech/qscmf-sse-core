# qscmf-sse-core

QSCMF 脚手架的 SSE（Server-Sent Events）线协议 SDK，提供 **Reader**、**Writer** 和 **Handler** 三个核心组件。

代码层面不依赖 QSCMF 或 ThinkPHP，仅依赖 `psr/http-message` 和 `guzzle`，理论上可用于其他 PHP 项目，但目前在 QSCMF 环境中开发和测试。

## 环境要求

- PHP >= 8.1
- `psr/http-message` ^1.0 || ^2.0
- `guzzlehttp/guzzle` ^7.0

## 安装

```bash
composer require quansitech/qscmf-sse-core
```

## 快速上手

### 服务端推送事件

```php
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseWriter;

// 默认自动发送 headers、清理 output buffer、设置执行守护
$writer = new SseWriter();

$writer->sendEvent(new SseEvent(
    type: 'delta',
    data: ['text' => 'Hello, SSE!'],
    raw: '',
));

$writer->sendEvent(new SseEvent(
    type: 'done',
    data: ['status' => 'complete'],
    raw: '',
));
```

输出内容：

```
event: delta
data: {"text":"Hello, SSE!"}

event: done
data: {"status":"complete"}

```

### 客户端消费 SSE 流

```php
use GuzzleHttp\Client;
use Qscmf\SseCore\SseReader;
use Qscmf\SseCore\SseEventMap;

$response = (new Client())->get('https://example.com/sse', ['stream' => true]);

// 按事件类型注册处理器
$map = (new SseEventMap())
    ->on('delta', function (SseEvent $e) {
        echo $e->data['text'];
    })
    ->on('done', function (SseEvent $e) {
        echo "\nComplete.\n";
    })
    ->handleError(function ($error) {
        fprintf(STDERR, "Error: %s\n", $error->message);
    });

(new SseReader($response->getBody()))->consume($map);
```

### 透明转发（代理模式）

将上游 SSE 响应直接转发给浏览器：

```php
use GuzzleHttp\Client;
use Qscmf\SseCore\SseProxy;

$response = (new Client())->get('https://api.example.com/stream', ['stream' => true]);

if ($response->getStatusCode() === 200) {
    SseProxy::passthrough($response);
}
```

## API 参考

### SseWriter

SSE 响应写入器，管理 HTTP headers、output buffer 和事件输出。

| 方法 | 说明 |
|------|------|
| `__construct(bool $autoStart = true)` | 自动发送 headers、清理 buffer、设置执行守护 |
| `sendEvent(SseEvent $event)` | 输出一个 SSE 事件 |
| `sendError(string $code, string $message)` | 输出一个错误事件 |
| `sendHeaders()` `static` | 发送 SSE HTTP 响应头 |
| `clearOutputBuffers()` `static` | 清除所有 PHP output buffering 层 |
| `applyExecutionGuards()` `static` | 设置 `ignore_user_abort(false)` + `set_time_limit(0)` |

### SseReader

SSE 流读取器，消费 PSR-7 StreamInterface 并分发解析后的事件。

| 方法 | 说明 |
|------|------|
| `__construct(StreamInterface $body, int $chunkSize = 1024)` | 包装一个 PSR-7 流 |
| `consume(SseEventHandler $handler)` | 持续读取直到 EOF，将事件分发到 handler |

### SseEvent（readonly）

不可变的 SSE 事件值对象。

| 属性 | 类型 | 说明 |
|------|------|------|
| `$type` | `string` | 事件类型（默认 `"message"`） |
| `$data` | `array` | 解析后的数据（JSON 解码或文本回退） |
| `$raw` | `string` | 原始线协议内容 |
| `$id` | `?string` | 事件 ID |

| 方法 | 说明 |
|------|------|
| `fromRaw(string $block): ?self` | 从原始 SSE 块解析 |
| `isComment(): bool` | 是否为注释/心跳 |
| `frame(): string` | 序列化为 SSE 线协议格式 |

### SseError（readonly）

不可变的 SSE 错误值对象。

| 属性 | 类型 | 说明 |
|------|------|------|
| `$code` | `string` | 错误码（如 `read_error`、`handler_error`） |
| `$message` | `string` | 错误描述 |

### SseEventMap（实现 SseEventHandler）

按事件类型路由的 fluent handler，支持链式调用：

```php
$map = (new SseEventMap())
    ->on('delta', $deltaHandler)       // 注册类型处理器
    ->on('done', $doneHandler)
    ->handleError($errorHandler)       // 错误回调
    ->handleComplete($completeHandler) // 完成回调
    ->setDefault($fallback);           // 未匹配类型的兜底处理器
```

### SseEventHandler（接口）

自定义事件处理需实现此接口：

```php
interface SseEventHandler {
    public function onEvent(SseEvent $event): void;
    public function onError(SseError $error): void;
    public function onComplete(): void;
}
```

### SseProxy

| 方法 | 说明 |
|------|------|
| `passthrough(ResponseInterface $response)` `static` | 一键将上游 SSE 响应转发到浏览器 |

## 测试

需要根项目安装 PHPUnit 9.x：

```bash
vendor/bin/phpunit -c package/quansitech/qscmf-sse-core/phpunit.xml
```

## 许可证

MIT
