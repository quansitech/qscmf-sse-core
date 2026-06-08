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
