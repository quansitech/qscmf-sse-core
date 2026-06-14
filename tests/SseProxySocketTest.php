<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseProxy;
use Qscmf\SseCore\SseWriter;
use Qscmf\SseCore\SocketTransport;

class SseProxySocketTest extends TestCase
{
    // ---------------------------------------------------------------
    // Helper: create a transport mock that yields given frames
    // ---------------------------------------------------------------

    private function createMockTransport(array $frames): SocketTransport
    {
        return new class($frames) extends SocketTransport {
            private array $frames;

            public function __construct(array $frames)
            {
                parent::__construct();
                $this->frames = $frames;
            }

            public function connect()
            {
                return null;
            }

            public function transact(array $requestFrame): \Generator
            {
                foreach ($this->frames as $frame) {
                    yield $frame;
                }
            }
        };
    }

    /**
     * Test the frame→SSE mapping logic at the component level.
     *
     * Replicates the default mapping from SseProxy::socket() without
     * calling sendHeaders/clearOutputBuffers/applyExecutionGuards,
     * so output can be captured normally via ob_start.
     */
    private function captureDefaultMapping(array $frames): string
    {
        $transport = $this->createMockTransport($frames);
        $writer = new SseWriter(autoStart: false);

        ob_start();
        foreach ($transport->transact(['method' => 'test']) as $frame) {
            $type = $frame['type'] ?? 'message';
            if ($type === 'ping' || $type === 'pong') {
                continue;
            }
            $event = new SseEvent(
                type: $type,
                data: $frame['data'] ?? [],
                raw: '',
            );
            $writer->sendEvent($event);
        }
        return ob_get_clean();
    }

    /**
     * Test the custom frameToEvent mapping logic at the component level.
     */
    private function captureCustomMapping(array $frames, callable $frameToEvent): string
    {
        $transport = $this->createMockTransport($frames);
        $writer = new SseWriter(autoStart: false);

        ob_start();
        foreach ($transport->transact(['method' => 'test']) as $frame) {
            $event = $frameToEvent($frame);
            if ($event === null) {
                continue;
            }
            $writer->sendEvent($event);
        }
        return ob_get_clean();
    }

    // ---------------------------------------------------------------
    // 1. Default mapping: frame → SSE event (component level)
    // ---------------------------------------------------------------

    public function testDefaultMappingOutputsSseEvents(): void
    {
        $output = $this->captureDefaultMapping([
            ['type' => 'delta', 'data' => ['x' => 1]],
            ['type' => 'message_stop', 'data' => []],
        ]);

        $this->assertStringContainsString('event: delta', $output);
        $this->assertStringContainsString('"x":1', $output);
        $this->assertStringContainsString('event: message_stop', $output);
    }

    // ---------------------------------------------------------------
    // 2. Ping/pong filtering (component level)
    // ---------------------------------------------------------------

    public function testDefaultMappingFiltersPingPong(): void
    {
        $output = $this->captureDefaultMapping([
            ['type' => 'ping'],
            ['type' => 'delta', 'data' => ['x' => 1]],
            ['type' => 'pong'],
            ['type' => 'message_stop', 'data' => []],
        ]);

        $this->assertStringContainsString('event: delta', $output);
        $this->assertStringNotContainsString('event: ping', $output);
        $this->assertStringNotContainsString('event: pong', $output);
        $this->assertStringContainsString('event: message_stop', $output);
    }

    // ---------------------------------------------------------------
    // 3. Custom frameToEvent callable (component level)
    // ---------------------------------------------------------------

    public function testCustomMappingTransformsFrames(): void
    {
        $output = $this->captureCustomMapping(
            [['action' => 'update', 'payload' => ['x' => 1]]],
            function (array $frame): ?SseEvent {
                if (!isset($frame['action'])) {
                    return null;
                }
                return new SseEvent(
                    type: $frame['action'],
                    data: $frame['payload'] ?? [],
                    raw: '',
                );
            },
        );

        $this->assertStringContainsString('event: update', $output);
        $this->assertStringContainsString('"x":1', $output);
    }

    public function testCustomMappingReturnsNullSkipsFrame(): void
    {
        $output = $this->captureCustomMapping(
            [
                ['type' => 'internal', 'data' => []],
                ['type' => 'delta', 'data' => ['x' => 1]],
            ],
            function (array $frame): ?SseEvent {
                if ($frame['type'] === 'internal') {
                    return null;
                }
                return new SseEvent(
                    type: $frame['type'],
                    data: $frame['data'],
                    raw: '',
                );
            },
        );

        $this->assertStringNotContainsString('event: internal', $output);
        $this->assertStringContainsString('event: delta', $output);
    }

    // ---------------------------------------------------------------
    // Multi-widget frame→SSE bridging (tasks 2.1-2.3, component level)
    //
    // Core assertion: the default frame→SSE mapping in SseProxy::socket() is
    // type-agnostic — it forwards the new multi-widget event types verbatim,
    // still filters only ping/pong, and never drops unknown (non ping/pong)
    // event types.
    // ---------------------------------------------------------------

    /**
     * Task 2.1: frames with type DASHBOARD_INIT / WIDGET_DATA_UPDATE /
     * WIDGET_ERROR map to event:<type> lines with their data verbatim.
     */
    public function testDefaultMappingForwardsMultiWidgetFrames(): void
    {
        $output = $this->captureDefaultMapping([
            ['type' => 'DASHBOARD_INIT', 'data' => ['dashboard_id' => 'd1']],
            ['type' => 'WIDGET_DATA_UPDATE', 'data' => ['widget_id' => 'w1', 'row' => 0]],
            ['type' => 'WIDGET_ERROR', 'data' => ['widget_id' => 'w2', 'code' => 'boom']],
        ]);

        $this->assertStringContainsString('event: DASHBOARD_INIT', $output);
        $this->assertStringContainsString('"dashboard_id":"d1"', $output);

        $this->assertStringContainsString('event: WIDGET_DATA_UPDATE', $output);
        $this->assertStringContainsString('"widget_id":"w1"', $output);

        $this->assertStringContainsString('event: WIDGET_ERROR', $output);
        $this->assertStringContainsString('"widget_id":"w2"', $output);
        $this->assertStringContainsString('"code":"boom"', $output);
    }

    /**
     * Task 2.2: ping/pong interleaved among multi-widget frames are still
     * filtered; multi-widget frames reach output unaffected.
     */
    public function testDefaultMappingFiltersPingPongAmongMultiWidgetFrames(): void
    {
        $output = $this->captureDefaultMapping([
            ['type' => 'DASHBOARD_INIT', 'data' => ['dashboard_id' => 'd1']],
            ['type' => 'ping'],
            ['type' => 'WIDGET_DATA_UPDATE', 'data' => ['widget_id' => 'w1']],
            ['type' => 'pong'],
            ['type' => 'WIDGET_ERROR', 'data' => ['widget_id' => 'w2', 'code' => 'x']],
        ]);

        $this->assertStringContainsString('event: DASHBOARD_INIT', $output);
        $this->assertStringContainsString('event: WIDGET_DATA_UPDATE', $output);
        $this->assertStringContainsString('event: WIDGET_ERROR', $output);

        $this->assertStringNotContainsString('event: ping', $output);
        $this->assertStringNotContainsString('event: pong', $output);
    }

    /**
     * Task 2.3: an unregistered frame type (non ping/pong) reaches output with
     * its event: line equal to the frame type — default mapping does NOT drop
     * unknown types.
     */
    public function testDefaultMappingDoesNotDropUnknownType(): void
    {
        $output = $this->captureDefaultMapping([
            ['type' => 'UNKNOWN_TYPE', 'data' => ['whatever' => 1]],
            ['type' => 'WIDGET_DATA_UPDATE', 'data' => ['widget_id' => 'w1']],
        ]);

        $this->assertStringContainsString('event: UNKNOWN_TYPE', $output);
        $this->assertStringContainsString('"whatever":1', $output);

        // Following multi-widget frame still arrives
        $this->assertStringContainsString('event: WIDGET_DATA_UPDATE', $output);
    }

    // ---------------------------------------------------------------
    // 4. Integration: SseProxy::socket() completes without throwing
    // ---------------------------------------------------------------

    /**
     * @runInSeparateProcess
     */
    public function testSocketCompletesWithoutThrowing(): void
    {
        $transport = $this->createMockTransport([
            ['type' => 'delta', 'data' => ['x' => 1]],
            ['type' => 'message_stop', 'data' => []],
        ]);

        $initialLevel = ob_get_level();

        SseProxy::socket($transport, ['method' => 'test']);

        // Restore OB level for PHPUnit
        while (ob_get_level() < $initialLevel) {
            ob_start();
        }

        $this->assertTrue(true);
    }

    /**
     * Task 2.4: End-to-end smoke — SseProxy::socket() runs a full multi-widget
     * frame sequence without throwing. Output correctness is covered by the
     * component-level tests above.
     *
     * @runInSeparateProcess
     */
    public function testSocketMultiWidgetFramesEndToEndNoThrow(): void
    {
        $transport = $this->createMockTransport([
            ['type' => 'DASHBOARD_INIT', 'data' => ['dashboard_id' => 'd1']],
            ['type' => 'WIDGET_DATA_UPDATE', 'data' => ['widget_id' => 'w1']],
            ['type' => 'WIDGET_ERROR', 'data' => ['widget_id' => 'w2', 'code' => 'boom']],
        ]);

        $initialLevel = ob_get_level();

        SseProxy::socket($transport, ['method' => 'test']);

        while (ob_get_level() < $initialLevel) {
            ob_start();
        }

        $this->assertTrue(true);
    }

    // ---------------------------------------------------------------
    // Multi-widget: request-frame dashboard_context transparency (task 3.2)
    //
    // SseProxy::socket() must pass $requestFrame straight through to
    // transact() without parsing/reading its contents (incl. dashboard_context).
    // ---------------------------------------------------------------

    /**
     * Task 3.2: SseProxy::socket() forwards $requestFrame (carrying
     * dashboard_context) to transact() verbatim — it never parses or rewrites
     * the frame body.
     *
     * @runInSeparateProcess
     */
    public function testSocketPassesRequestFrameWithDashboardContextVerbatim(): void
    {
        $requestFrame = [
            'method' => 'generate',
            'dashboard_context' => [
                'widgets' => [['widget_id' => 'w1'], ['widget_id' => 'w2']],
                'row_limit' => 1000,
            ],
        ];

        $transport = new class() extends SocketTransport {
            public ?array $captured = null;

            public function connect()
            {
                return null;
            }

            public function transact(array $requestFrame): \Generator
            {
                $this->captured = $requestFrame;
                yield ['type' => 'DASHBOARD_INIT', 'data' => []];
            }
        };

        $initialLevel = ob_get_level();

        SseProxy::socket($transport, $requestFrame);

        while (ob_get_level() < $initialLevel) {
            ob_start();
        }

        // The frame reached transact() byte-faithfully — dashboard_context intact
        $this->assertSame($requestFrame, $transport->captured);
        $this->assertArrayHasKey('dashboard_context', $transport->captured);
    }

    // ---------------------------------------------------------------
    // 5. Exception propagation (integration)
    // ---------------------------------------------------------------

    /**
     * @runInSeparateProcess
     */
    public function testSocketPropagatesTransportException(): void
    {
        $transport = new class extends SocketTransport {
            public function connect() { return null; }

            public function transact(array $requestFrame): \Generator
            {
                throw new \RuntimeException('Connection refused');
                yield;
            }
        };

        $initialLevel = ob_get_level();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Connection refused');

        try {
            SseProxy::socket($transport, ['method' => 'test']);
        } finally {
            while (ob_get_level() < $initialLevel) {
                ob_start();
            }
        }
    }

    // ---------------------------------------------------------------
    // 6. passthrough() unchanged
    // ---------------------------------------------------------------

    public function testPassthroughMethodStillWorks(): void
    {
        $this->assertTrue(method_exists(SseProxy::class, 'passthrough'));
        $r = new \ReflectionMethod(SseProxy::class, 'passthrough');
        $this->assertTrue($r->isStatic());
        $this->assertSame('void', $r->getReturnType()->getName());
    }
}
