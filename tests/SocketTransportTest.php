<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SocketTransport;

class SocketTransportTest extends TestCase
{
    // ---------------------------------------------------------------
    // 1. Frame encode/decode roundtrip
    // ---------------------------------------------------------------

    public function testFrameEncodeDecodeRoundtrip(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();
        $original = ['type' => 'delta', 'data' => ['x' => 1, 'y' => 'hello']];

        $transport->sendFrame($pair[0], $original);
        $decoded = $transport->readFrame($pair[1]);

        $this->assertSame($original, $decoded);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    public function testFrameEncodePreservesUnicode(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();
        $original = ['text' => '中文内容 🎉'];

        $transport->sendFrame($pair[0], $original);
        $decoded = $transport->readFrame($pair[1]);

        $this->assertSame($original, $decoded);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    public function testFrameEncodeDecodeMultipleFrames(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();
        $frames = [
            ['type' => 'delta', 'data' => ['chunk' => 1]],
            ['type' => 'delta', 'data' => ['chunk' => 2]],
            ['type' => 'message_stop', 'data' => []],
        ];

        foreach ($frames as $frame) {
            $transport->sendFrame($pair[0], $frame);
        }

        $decoded = [];
        while (($f = $transport->readFrame($pair[1])) !== null) {
            $decoded[] = $f;
        }

        $this->assertSame($frames, $decoded);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    // ---------------------------------------------------------------
    // 2. Boundary tests
    // ---------------------------------------------------------------

    public function testReadFrameReturnsNullOnClosedSocket(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();

        fclose($pair[0]);

        $result = $transport->readFrame($pair[1]);
        $this->assertNull($result);

        fclose($pair[1]);
    }

    public function testReadFrameRejectsZeroLength(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();

        fwrite($pair[0], pack('N', 0));
        fclose($pair[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('zero-length');

        try {
            $transport->readFrame($pair[1]);
        } finally {
            fclose($pair[1]);
        }
    }

    public function testReadFrameRejectsOversizedFrame(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport(['max_frame_size' => 100]);

        fwrite($pair[0], pack('N', 200));
        fclose($pair[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');

        try {
            $transport->readFrame($pair[1]);
        } finally {
            fclose($pair[1]);
        }
    }

    public function testReadFrameRejectsMalformedJson(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();

        $badJson = '{not valid json}';
        fwrite($pair[0], pack('N', strlen($badJson)) . $badJson);
        fclose($pair[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('JSON');

        try {
            $transport->readFrame($pair[1]);
        } finally {
            fclose($pair[1]);
        }
    }

    // ---------------------------------------------------------------
    // 3. transact lifecycle with stream_socket_pair
    //
    // Strategy: override connect() to return one end of a socket pair.
    // Write server responses inside connect() AFTER the client socket is
    // returned, then shutdown the server write side (STREAM_SHUT_WR) so
    // the client sees EOF. The server socket stays open for the client's
    // sendFrame() write (the data is just discarded).
    // ---------------------------------------------------------------

    public function testTransactYieldsFramesAndClosesSocket(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $clientSocket = $pair[1];
        $serverSocket = $pair[0];

        $responses = [
            ['type' => 'delta', 'data' => ['chunk' => 1]],
            ['type' => 'delta', 'data' => ['chunk' => 2]],
            ['type' => 'message_stop', 'data' => []],
        ];

        $transport = new class($clientSocket, $serverSocket, $responses) extends SocketTransport {
            private $mockSocket;
            private $serverSocket;
            private array $responses;

            public function __construct($mockSocket, $serverSocket, array $responses, array $config = [])
            {
                parent::__construct($config);
                $this->mockSocket = $mockSocket;
                $this->serverSocket = $serverSocket;
                $this->responses = $responses;
            }

            public function connect()
            {
                // Write all response data to server end
                foreach ($this->responses as $frame) {
                    $json = json_encode($frame, JSON_UNESCAPED_UNICODE);
                    fwrite($this->serverSocket, pack('N', strlen($json)) . $json);
                }
                // Shutdown write side so client sees EOF, but keep socket alive
                // so the client's sendFrame() write doesn't get EPIPE
                stream_socket_shutdown($this->serverSocket, STREAM_SHUT_WR);

                return $this->mockSocket;
            }
        };

        $received = [];
        foreach ($transport->transact(['method' => 'test']) as $frame) {
            $received[] = $frame;
        }

        $this->assertSame($responses, $received);
        $this->assertFalse(is_resource($clientSocket));
    }

    // ---------------------------------------------------------------
    // Multi-widget: dashboard_context passthrough (tasks 3.1)
    //
    // Core assertion: SocketTransport is payload-agnostic — it encodes the
    // request frame (incl. dashboard_context) with JSON_UNESCAPED_UNICODE and
    // never reads/rewrites/strips any field end-to-end.
    // ---------------------------------------------------------------

    /**
     * Task 3.1: a request frame carrying dashboard_context (widget list, row
     * cap, etc.) is JSON-encoded verbatim by sendFrame and survives the
     * transact round-trip field-for-field; transact never strips it.
     */
    public function testSendFramePreservesDashboardContextVerbatim(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $transport = new SocketTransport();
        $requestFrame = [
            'method' => 'generate',
            'query' => 'SELECT 1',
            'dashboard_context' => [
                'widgets' => [
                    ['widget_id' => 'w1', 'chart_type' => 'bar'],
                    ['widget_id' => 'w2', 'chart_type' => 'line'],
                ],
                'row_limit' => 1000,
                'label' => '中文仪表盘',
            ],
        ];

        $transport->sendFrame($pair[0], $requestFrame);

        // Inspect raw wire bytes: dashboard_context fields present, unescaped
        $header = fread($pair[1], 4);
        $length = unpack('N', $header)[1];
        $wire = fread($pair[1], $length);

        $this->assertStringContainsString('"dashboard_context"', $wire);
        // JSON_UNESCAPED_UNICODE: the Chinese label is NOT \uXXXX-escaped
        $this->assertStringContainsString('中文仪表盘', $wire);
        $this->assertStringNotContainsString('\u', $wire);
        $this->assertStringContainsString('"row_limit":1000', $wire);

        // Decoded wire round-trips to the exact original frame
        $decoded = json_decode($wire, true);
        $this->assertSame($requestFrame, $decoded);

        fclose($pair[0]);
        fclose($pair[1]);
    }

    /**
     * Task 3.1 (cont.): transact() forwards the request frame (incl.
     * dashboard_context) to the upstream unchanged, and yields the response
     * frames — it never reads/rewrites/strips the request payload.
     */
    public function testTransactForwardsDashboardContextToUpstreamUnchanged(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $clientSocket = $pair[1];
        $serverSocket = $pair[0];

        $requestFrame = [
            'method' => 'generate',
            'dashboard_context' => [
                'widgets' => [['widget_id' => 'w1']],
                'row_limit' => 1000,
            ],
        ];

        $responses = [['type' => 'DASHBOARD_INIT', 'data' => ['dashboard_id' => 'd1']]];

        $transport = new class($clientSocket, $serverSocket, $responses) extends SocketTransport {
            private $mockSocket;
            private $serverSocket;
            private array $responses;
            public ?array $capturedRequest = null;

            public function __construct($mockSocket, $serverSocket, array $responses, array $config = [])
            {
                parent::__construct($config);
                $this->mockSocket = $mockSocket;
                $this->serverSocket = $serverSocket;
                $this->responses = $responses;
            }

            // Capture the frame the client forwards upstream (order: sendFrame
            // is called AFTER connect(), so capture here, not in connect()).
            public function sendFrame($socket, array $frame): void
            {
                $this->capturedRequest = $frame;
                parent::sendFrame($socket, $frame);
            }

            public function connect()
            {
                // Queue the response frames on the server end before the client
                // starts reading. The client's sendFrame() write is discarded
                // to this same socket pair (server read side flushed below).
                foreach ($this->responses as $frame) {
                    $json = json_encode($frame, JSON_UNESCAPED_UNICODE);
                    fwrite($this->serverSocket, pack('N', strlen($json)) . $json);
                }
                stream_socket_shutdown($this->serverSocket, STREAM_SHUT_WR);
                return $this->mockSocket;
            }
        };

        $received = [];
        foreach ($transport->transact($requestFrame) as $frame) {
            $received[] = $frame;
        }

        // Request frame reached upstream byte-faithfully (dashboard_context intact)
        $this->assertSame($requestFrame, $transport->capturedRequest);
        $this->assertArrayHasKey('dashboard_context', $transport->capturedRequest);

        // Response frames yielded unchanged
        $this->assertSame($responses, $received);
        $this->assertFalse(is_resource($clientSocket));
    }

    // ---------------------------------------------------------------
    // 4. transact exception safety
    // ---------------------------------------------------------------

    public function testTransactClosesSocketOnConsumerBreak(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $clientSocket = $pair[1];
        $serverSocket = $pair[0];

        $transport = new class($clientSocket, $serverSocket) extends SocketTransport {
            private $mockSocket;
            private $serverSocket;

            public function __construct($mockSocket, $serverSocket, array $config = [])
            {
                parent::__construct($config);
                $this->mockSocket = $mockSocket;
                $this->serverSocket = $serverSocket;
            }

            public function connect()
            {
                for ($i = 1; $i <= 2; $i++) {
                    $json = json_encode(['type' => 'delta', 'data' => ['n' => $i]]);
                    fwrite($this->serverSocket, pack('N', strlen($json)) . $json);
                }
                stream_socket_shutdown($this->serverSocket, STREAM_SHUT_WR);
                return $this->mockSocket;
            }
        };

        $count = 0;
        foreach ($transport->transact(['method' => 'test']) as $frame) {
            $count++;
            if ($count >= 1) {
                break;
            }
        }

        $this->assertFalse(is_resource($clientSocket));
    }

    public function testTransactClosesSocketOnReadFrameException(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);

        $clientSocket = $pair[1];
        $serverSocket = $pair[0];

        $transport = new class($clientSocket, $serverSocket) extends SocketTransport {
            private $mockSocket;
            private $serverSocket;

            public function __construct($mockSocket, $serverSocket, array $config = [])
            {
                parent::__construct($config);
                $this->mockSocket = $mockSocket;
                $this->serverSocket = $serverSocket;
            }

            public function connect()
            {
                fwrite($this->serverSocket, pack('N', 0));
                stream_socket_shutdown($this->serverSocket, STREAM_SHUT_WR);
                return $this->mockSocket;
            }
        };

        $this->expectException(\RuntimeException::class);

        try {
            foreach ($transport->transact(['method' => 'test']) as $frame) {
                // Should throw before yielding
            }
        } finally {
            $this->assertFalse(is_resource($clientSocket));
        }
    }

    // ---------------------------------------------------------------
    // 5. Connection failure
    // ---------------------------------------------------------------

    public function testConnectThrowsOnInvalidSocketPath(): void
    {
        $transport = new SocketTransport([
            'socket_path' => '/tmp/nonexistent_socket_for_test_' . bin2hex(random_bytes(4)) . '.sock',
        ]);

        $this->expectException(\RuntimeException::class);
        $transport->connect();
    }

    // ---------------------------------------------------------------
    // 6. Default configuration
    // ---------------------------------------------------------------

    public function testDefaultConfiguration(): void
    {
        $transport = new SocketTransport();

        $r = new \ReflectionClass($transport);

        $this->assertSame('/run/chat2viz.sock', $r->getProperty('socketPath')->getValue($transport));
        $this->assertSame(120, $r->getProperty('timeout')->getValue($transport));
        $this->assertSame(10485760, $r->getProperty('maxFrameSize')->getValue($transport));
        $this->assertNull($r->getProperty('host')->getValue($transport));
        $this->assertSame(9501, $r->getProperty('port')->getValue($transport));
    }

    public function testTcpConfiguration(): void
    {
        $transport = new SocketTransport([
            'host' => '127.0.0.1',
            'port' => 9501,
        ]);

        $r = new \ReflectionClass($transport);
        $this->assertSame('127.0.0.1', $r->getProperty('host')->getValue($transport));
        $this->assertSame(9501, $r->getProperty('port')->getValue($transport));
    }
}
