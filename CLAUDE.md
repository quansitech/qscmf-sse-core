# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## 项目说明

`quansitech/qscmf-sse-core` 是一个 Composer 库,为 PHP 实现 SSE(Server-Sent Events)线协议——独立于任何框架。它提供四个核心组件:

- **`SseReader`** — 消费 PSR-7 的 `StreamInterface`,将以 `\n\n` 分隔的块解析为 `SseEvent`,然后分发给 `SseEventHandler`。
- **`SseWriter`** — 将 SSE 事件输出到 PHP 输出缓冲区,设置正确的 `Content-Type: text/event-stream` 响应头,刷新缓冲区,并应用执行守护(`ignore_user_abort`、`set_time_limit(0)`)。
- **`SseProxy`** — 一键调用便捷类:`passthrough()` 透明转发上游 PSR-7 SSE 响应;`socket()` 把二进制 `SocketTransport` 桥接为 SSE 输出。
- **`SocketTransport`** — 基于 Unix domain 或 TCP 套接字的二进制帧传输。线协议格式:4 字节大端长度前缀 + JSON 载荷。零业务语义。

值对象:`SseEvent`(只读,解析后的事件,字段 `type` / `data` / `raw` / `id`)、`SseError`(只读错误封装)。`SseEventHandler` 契约位于 `src/Contracts/`,是解析器与业务逻辑之间的接缝;`SseEventMap`(按类型的流式路由)和 `SsePassthrough`(转发到 `SseWriter`)是内置实现。

虽然代码没有引入 QSCMF/ThinkPHP,但它是在 QSCMF 宿主项目中开发和测试的,且 `sendError` 的线协议格式(`{type, info}`)刻意对齐了下游 `qscmf-chat2viz` 前端契约(`sse-streaming-endpoint/spec.md`、`sse-progressive-frontend/spec.md`)。

## 测试

本包为纯 PHP 单元库,无数据库依赖,无独立 PHPUnit 安装。`phpunit.xml`(`.gitignore` 排除)从宿主项目 vendor 引导,用于宿主项目内运行;`phpunit.xml.dist`(入库版本)从本地 `vendor/autoload.php` 引导,用于独立运行。要求 PHP 8.1+。

## 架构:三个循环

本包的所有内容都围绕三个小循环构建。理解它们是最高效的上手路径。

1. **读取循环**(`SseReader::consume`,`src/SseReader.php:35`):
   `while (!$body->eof()) { chunk = body.read() ; buffer .= chunk ; dispatchBufferedEvents(handler) }`。
   `dispatchBufferedEvents` 以 `\n\n`(SSE 事件分隔符)切分缓冲区,对每个块调用 `SseEvent::fromRaw`,并跳过解析为 `null` 的块(真正为空)。
   错误绝不抛出——通过 `$handler->onError(SseError)` 报告,并保持循环存活。Handler 抛出的异常会被捕获并转换为 `handler_error`,这样有缺陷的 handler 不会中断流。

2. **写入发送**(`SseWriter::sendEvent`,`src/SseWriter.php:73`):
   如果 `$event->raw` 非空则原样使用(透传保真),否则调用 `$event->frame()` 序列化。**关键点**:`SseReader` 在抽取块时已经去掉了末尾的 `\n\n`,所以 `SseWriter` 在缺失时必须重新追加——否则下游客户端无法识别事件边界。echo 之后调用 `flush()`;所有 PHP 缓冲层必须已经清除(构造函数在 `$autoStart = true` 时会处理)。

3. **套接字桥接**(`SseProxy::socket`,`src/SseProxy.php:51`):
   调用 `transport->transact($requestFrame)`(产出帧),通过调用者提供的 `$frameToEvent` 或默认规则(`frame['type']` → 事件类型,`frame['data']` → 事件数据,跳过 `ping`/`pong`)将每帧映射为 `SseEvent`,然后用 `SseWriter` 写入。在帧之间检查 `connection_aborted()`,确保浏览器断开后不会继续为上游工作付出代价。

## 值得掌握的线格式不变量

- **事件分隔符**:事件之间用恰好一个 `\n\n` 分隔。Reader 把它从块中去掉;Writer 必须重新追加。不要只改一侧而忘了另一侧。
- **`data:` 字段语义**(`SseEvent::fromRaw`,`src/SseEvent.php:81`):原始 `data:` 载荷先 `json_decode`;成功时必须是数组,否则包成 `['text' => $raw]`;失败时若非空则回退为 `['text' => $raw]`,否则为 `[]`。契约保证 `$data` 始终是 `array`。
- **注释 / 心跳**:以 `:` 开头的行解析为 `SseEvent`,其 `type === ''`、`data === []`。`SseEventMap::onEvent` 静默丢弃它们;`SsePassthrough::onEvent` 转发它们(使 keep-alive 能到达浏览器)。根据意图选择合适的 handler。
- **`SseEventMap` 语义**:每个事件类型一个 callable,**最后一次注册生效**。未匹配的类型若设置了 `setDefault` 则交给它处理,否则丢弃。
- **错误线格式**(`SseWriter::sendError`,`src/SseWriter.php:97`):`data:` 载荷为 `{"type":"<错误码>","info":"<消息>"}`。`type` 承载具体错误码(`upstream_disconnected`、`read_error`、`handler_error`……),**不是**字面量字符串 `"error"`。该形态由下游 chat2viz 前端强制约束;不要把它嵌套在 `error` 块里。
- **`SseProxy::passthrough` 前置条件**:调用方必须先验证上游状态码为 `200`;`passthrough` 自身不检查状态。
- **`SocketTransport` 帧格式**(`src/SocketTransport.php`):4 字节大端无符号长度,后跟 JSON。`maxFrameSize`(`readFrame` 内部默认守卫)用于防止超长帧。传输层不知道 auth / method / api_key 等——这些是调用方的事。

## 修改解析器或写入器时

当改动 `SseEvent::fromRaw` / `frame` 或 `SseReader` / `SseWriter` 时:

- 任何对分隔符处理的修改必须在**两端**同时进行——`SseReader` 去掉 `\n\n`,`SseWriter::sendEvent` 重新追加。用 `tests/SseProxyTest.php`(透传保真)和 `tests/SseWriterTest.php` 验证往返。
- `SseReader::consume` 是顶层唯一捕获 `\Throwable` 的地方——内部 handler 异常被转换为 `handler_error`。保留此行为;契约要求 handler 缺陷永远不能中断流。
- `chunkSize` 构造参数被限制在 `[256, 8192]`;若改动请尊重该限制。
- `SseEvent` 是 `readonly`。任何需要变更它的操作都应返回新实例。
- `SseWriter::sendError` 的线形态是与下游前端的**公共契约**——在修改 `data:` 载荷之前与 chat2viz 使用方对齐。

## 修改套接字桥接时

`SocketTransport` 故意保持"笨"。新增功能时请:

- 保持帧编/解码的对称性。线协议是 `length(4 字节大端) | json`;不要在 `sendFrame` / `readFrame` 之外引入成帧逻辑。
- `SocketTransport::readFrame` 拒绝零长度和超长帧,并通过 `\RuntimeException` / `\JsonException` 暴露格式错误的 JSON。`SseProxy::socket` 中的调用方依赖"异常时迭代停止"的契约——请保持。
- `SseProxy::socket` 中默认的 `frame → SseEvent` 映射刻意保持极简(`type` / `data` 键,跳过 ping/pong)。若调用方需要更丰富的映射,他们会传 `$frameToEvent`;不要让默认实现臃肿。

## 测试

测试位于 `tests/`,与 `src/` 一一对应。覆盖率很高,测试就是规范——在改动行为前先读它们。重要的:

- `SseEventTest` — 线格式解析边界情况(仅注释、多行 data、JSON 与文本回退、`null` 字面量)。
- `SseReaderTest` — 块边界正确性、错误上报、`onComplete` 始终被调用。
- `SseWriterTest` — 响应头顺序、输出缓冲区清除、错误事件载荷形态。
- `SseEventMapTest` — 最后注册胜出语义、注释跳过、默认兜底。
- `SseProxyTest` — 透传保真(原样重发 `raw`、重新追加分隔符)。
- `SocketTransportTest` — 帧编解码往返、Unicode 保真、超长/零长/格式错误拒绝、TCP 路径。
- `SseProxySocketTest` — 基于真实 Unix 套接字的端到端桥接。

新增公开方法时,请添加断言线格式或循环语义的测试,而不只是返回值——下游集成方依赖这些测试。

## 相关工作

- 下游使用方 / 前端契约:`/var/www/qs_cmf_13/package/quansitech/qscmf-chat2viz`(参见 `phpunit.xml` 的 `DB_DATABASE` 环境变量与 `sendError` 线注释)。
- OpenSpec 变更历史(根目录 `openspec/changes/`,已归档至 `openspec/changes/archive/`)记录了最近的工作:v0.1.0 初始化、Unix 套接字支持、随后是多 widget SSE 渲染与 dashboard admin/public 拆分。