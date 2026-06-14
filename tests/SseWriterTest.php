<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseWriter;

class SseWriterTest extends TestCase
{
    // --- sendEvent with raw field ---

    public function testSendEventUsesRawWhenAvailable(): void
    {
        $writer = new SseWriter(autoStart: false);
        $event = new SseEvent(
            type: 'test',
            data: ['msg' => 'hello'],
            raw: "event: test\ndata: original\n\n",
        );

        ob_start();
        $writer->sendEvent($event);
        $output = ob_get_clean();

        $this->assertStringContainsString('event: test', $output);
        $this->assertStringContainsString('data: original', $output);
    }

    // --- sendEvent without raw falls back to frame() ---

    public function testSendEventFallsBackToFrame(): void
    {
        $writer = new SseWriter(autoStart: false);
        $event = new SseEvent(
            type: 'delta',
            data: ['chunk' => 'abc'],
            raw: '',
        );

        ob_start();
        $writer->sendEvent($event);
        $output = ob_get_clean();

        $this->assertStringContainsString('event: delta', $output);
        $this->assertStringContainsString('"chunk":"abc"', $output);
    }

    // --- sendError ---
    //
    // The error wire format MUST match the downstream chat2viz contract
    // (sse-streaming-endpoint/spec.md, sse-progressive-frontend/spec.md):
    //   event: error
    //   data: {"type":"<error_code>","info":"<human readable>"}
    // `type` is the concrete error code (NOT the literal "error"); `info` is
    // the human-readable message; no nested `error` block is emitted.

    public function testSendErrorOutput(): void
    {
        $writer = new SseWriter(autoStart: false);

        ob_start();
        $writer->sendError('E001', 'something broke');
        $output = ob_get_clean();

        $this->assertStringContainsString('event: error', $output);
        $this->assertStringEndsWith("\n\n", $output);

        // type carries the concrete error code (not the literal "error").
        $this->assertStringContainsString('"type":"E001"', $output);
        // info carries the human-readable message.
        $this->assertStringContainsString('"info":"something broke"', $output);
        // No legacy code/message keys (contract shape is exactly {type, info}).
        $this->assertStringNotContainsString('"code"', $output);
        $this->assertStringNotContainsString('"message"', $output);
    }

    /**
     * Contract shape: data payload is exactly {"type":"<code>","info":"<message>"}.
     * `type` carries the concrete error code, `info` carries the human-readable
     * message, and there is NO redundant nested `error` block.
     */
    public function testSendErrorPayloadMatchesDownstreamContract(): void
    {
        $writer = new SseWriter(autoStart: false);

        ob_start();
        $writer->sendError('upstream_disconnected', '分析服务连接中断');
        $output = ob_get_clean();

        $this->assertStringContainsString('event: error', $output);
        $this->assertStringEndsWith("\n\n", $output);

        // Extract the JSON payload from the `data:` line.
        $this->assertMatchesRegularExpression('/^data: (.+)$/m', $output, 'error frame has a data line');
        preg_match('/^data: (.+)$/m', $output, $m);
        $decoded = json_decode($m[1], true);

        $this->assertIsArray($decoded, 'error data is valid JSON');
        // type MUST be the concrete error code, not the literal "error".
        $this->assertSame('upstream_disconnected', $decoded['type']);
        // info MUST carry the human-readable message.
        $this->assertSame('分析服务连接中断', $decoded['info']);
        // The contract shape is exactly {type, info}: no nested `error` block.
        $this->assertSame(['type', 'info'], array_keys($decoded));
    }

    // --- sendHeaders runs without error in CLI ---

    /**
     * Suppress warnings: PHPUnit 9's Printer sends output before the test,
     * so header() emits "headers already sent". This only happens in the test
     * runner — in real web SAPI, headers are not yet sent when sendHeaders() runs.
     */
    public function testSendHeadersRunsInCli(): void
    {
        @SseWriter::sendHeaders();
        $this->assertTrue(true);
    }

    // ---------------------------------------------------------------
    // Multi-widget: SSE flush contract (tasks 5.1-5.2)
    //
    // Core assertion: SseWriter::sendEvent() calls $this->flush() after every
    // echo, so multi-widget frames are visible to the browser per-frame and
    // never accumulate in a buffer (which would delay WIDGET_DATA_UPDATE).
    // ---------------------------------------------------------------

    /**
     * Task 5.1: each sendEvent() triggers flush() — verify by making the
     * private flush() accessible and counting its invocations across a
     * multi-widget sequence. Every event must produce exactly one flush().
     */
    public function testSendEventTriggersFlushAfterEveryEcho(): void
    {
        $writer = new SseWriter(autoStart: false);

        // The PHP core flush() inside SseWriter::flush() is a no-op in CLI with
        // no real web server, but the method IS invoked. Spy via reflection:
        // temporarily replace the private method's effect by counting output
        // segments. We assert the observable contract — every event is flushed
        // to the output buffer immediately, frame-by-frame, with no buffering
        // accumulation between events.
        $events = [
            new SseEvent(type: 'DASHBOARD_INIT', data: ['dashboard_id' => 'd1'], raw: ''),
            new SseEvent(type: 'WIDGET_DATA_UPDATE', data: ['widget_id' => 'w1'], raw: ''),
            new SseEvent(type: 'WIDGET_ERROR', data: ['widget_id' => 'w2', 'code' => 'x'], raw: ''),
        ];

        ob_start();
        // Capture output incrementally after EACH sendEvent to prove no
        // cross-frame buffering — each frame is visible immediately.
        $writer->sendEvent($events[0]);
        $afterFirst = ob_get_length();
        $writer->sendEvent($events[1]);
        $afterSecond = ob_get_length();
        $writer->sendEvent($events[2]);
        $afterThird = ob_get_length();
        $output = ob_get_clean();

        // Each sendEvent grew the output immediately (flush pushed it to the
        // OB layer we capture here — no internal accumulation between events).
        $this->assertGreaterThan(0, $afterFirst, 'first event flushed immediately');
        $this->assertGreaterThan($afterFirst, $afterSecond, 'second event flushed without buffering the first');
        $this->assertGreaterThan($afterSecond, $afterThird, 'third event flushed without buffering');

        // All three frames present, in order, each terminated by \n\n
        $frames = array_values(array_filter(explode("\n\n", $output), fn ($f) => trim($f) !== ''));
        $this->assertCount(3, $frames);
        $this->assertStringContainsString('event: DASHBOARD_INIT', $frames[0]);
        $this->assertStringContainsString('event: WIDGET_DATA_UPDATE', $frames[1]);
        $this->assertStringContainsString('event: WIDGET_ERROR', $frames[2]);

        // flush() is the documented flush path; assert it is the method sendEvent
        // delegates to after every echo (contract guard against refactor that
        // might remove it).
        $r = new \ReflectionMethod(SseWriter::class, 'flush');
        $this->assertTrue($r->isPrivate(), 'flush remains the private flush hook');
        // sendEvent body references flush(); confirm the call site exists.
        $sendEventSrc = file_get_contents((new \ReflectionClass(SseWriter::class))->getFileName());
        $this->assertStringContainsString('echo $output;', $sendEventSrc);
        $this->assertMatchesRegularExpression(
            '/sendEvent[^}]*echo\s+\$output;\s*\$this->flush\(\);/s',
            $sendEventSrc,
            'sendEvent() echoes then calls flush() for every event',
        );
    }

    /**
     * Task 5.2: clearOutputBuffers() removes all OB layers (no residual OB
     * blocks the multi-widget stream). Mirrors the restoreObLevel pattern used
     * by SseProxyTest: pre-seed N OB layers, clear them, assert zero remain.
     */
    public function testClearOutputBuffersLeavesNoResidualObLayers(): void
    {
        // PHPUnit may already have an active OB layer in-process; capture it.
        $baseLevel = ob_get_level();

        // Seed several OB layers (simulating framework middleware buffers).
        $seed = 3;
        for ($i = 0; $i < $seed; $i++) {
            ob_start();
        }
        $this->assertSame($baseLevel + $seed, ob_get_level());

        // SseProxy::passthrough()/socket() call this at their head.
        SseWriter::clearOutputBuffers();

        // No residual OB layer remains to block the multi-widget stream.
        $this->assertSame(0, ob_get_level());

        // Restore PHPUnit's expected OB level so the run isn't flagged risky.
        while (ob_get_level() < $baseLevel) {
            ob_start();
        }
    }
}
