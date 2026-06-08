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
