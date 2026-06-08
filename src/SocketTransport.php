<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

/**
 * Binary frame socket transport for Unix domain and TCP sockets.
 *
 * Wire protocol: 4-byte big-endian length prefix + JSON payload.
 * Zero business semantics — does not know about method, auth, api_key, etc.
 */
class SocketTransport
{
    private string $socketPath;
    private int $timeout;
    private int $maxFrameSize;
    private ?string $host;
    private int $port;

    /**
     * @param array{
     *     socket_path?: string,
     *     host?: string|null,
     *     port?: int,
     *     timeout?: int,
     *     max_frame_size?: int,
     * } $config
     */
    public function __construct(array $config = [])
    {
        $this->socketPath = $config['socket_path'] ?? '/run/chat2viz.sock';
        $this->host = $config['host'] ?? null;
        $this->port = $config['port'] ?? 9501;
        $this->timeout = $config['timeout'] ?? 120;
        $this->maxFrameSize = $config['max_frame_size'] ?? 10 * 1024 * 1024; // 10MB
    }

    /**
     * Connect to the configured socket endpoint.
     *
     * @return resource Stream resource from stream_socket_client()
     * @throws RuntimeException on connection failure
     */
    public function connect()
    {
        $address = $this->host !== null
            ? "tcp://{$this->host}:{$this->port}"
            : "unix://{$this->socketPath}";

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            $this->timeout,
        );

        if ($socket === false) {
            throw new \RuntimeException(
                "Socket connection failed [{$errno}]: {$errstr}",
                $errno,
            );
        }

        stream_set_timeout($socket, $this->timeout);
        stream_set_blocking($socket, true);

        return $socket;
    }

    /**
     * Encode an array as a binary frame and write it to the socket.
     *
     * Wire format: pack('N', strlen($json)) . $json
     *
     * @param resource $socket
     */
    public function sendFrame($socket, array $frame): void
    {
        $json = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('Failed to JSON-encode frame: ' . json_last_error_msg());
        }

        $header = pack('N', strlen($json));
        $written = fwrite($socket, $header . $json);

        if ($written === false) {
            throw new \RuntimeException('Failed to write frame to socket');
        }
    }

    /**
     * Read and decode one binary frame from the socket.
     *
     * @param resource $socket
     * @return array|null Decoded frame, or null if peer closed connection
     * @throws RuntimeException on zero-length frame, oversized frame, or bad JSON
     */
    public function readFrame($socket): ?array
    {
        // Read 4-byte header
        $header = $this->readExact($socket, 4);
        if ($header === null) {
            return null; // peer closed
        }

        $length = unpack('N', $header)[1];

        if ($length === 0) {
            throw new \RuntimeException('Received zero-length frame');
        }

        if ($length > $this->maxFrameSize) {
            throw new \RuntimeException(
                "Frame too large: {$length} bytes (max: {$this->maxFrameSize})"
            );
        }

        // Read payload
        $payload = $this->readExact($socket, $length);
        if ($payload === null) {
            throw new \RuntimeException('Socket closed while reading frame payload');
        }

        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(
                'JSON decode failed: ' . json_last_error_msg()
            );
        }

        return $decoded;
    }

    /**
     * Full request-response lifecycle: connect -> send -> yield response frames -> close.
     *
     * The Generator's finally block guarantees fclose() on break, throw, or completion.
     *
     * @return \Generator<int, array, mixed, void>
     */
    public function transact(array $requestFrame): \Generator
    {
        $socket = $this->connect();

        try {
            $this->sendFrame($socket, $requestFrame);

            while (($frame = $this->readFrame($socket)) !== null) {
                yield $frame;
            }
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * Read exactly $length bytes from the socket.
     *
     * @param resource $socket
     * @return string|null The bytes read, or null if the socket closed before any data
     */
    private function readExact($socket, int $length): ?string
    {
        $buffer = '';
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = fread($socket, $remaining);
            if ($chunk === false || $chunk === '') {
                // If we got some data but socket closed mid-read, that's an error
                if ($buffer !== '') {
                    throw new \RuntimeException(
                        "Socket closed unexpectedly: got " . strlen($buffer) . "/{$length} bytes"
                    );
                }
                return null; // clean close before any data
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }
}
