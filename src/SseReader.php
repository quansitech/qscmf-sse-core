<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

use Psr\Http\Message\StreamInterface;
use Qscmf\SseCore\Contracts\SseEventHandler;

/**
 * SSE stream reader — consumes a PSR-7 StreamInterface and dispatches parsed events.
 *
 * Core loop: read chunk → buffer → split on \n\n → parse → dispatch to handler.
 * Operates purely on StreamInterface; knows nothing about HTTP status codes or Guzzle clients.
 */
class SseReader
{
    private int $chunkSize;
    private string $buffer = '';

    public function __construct(
        private StreamInterface $body,
        int $chunkSize = 1024,
    ) {
        $this->chunkSize = max(256, min(8192, $chunkSize));
    }

    /**
     * Consume the stream until completion or error.
     *
     * All errors are reported via handler->onError(), never thrown.
     * Handler exceptions are caught and reported via onError to keep the loop alive
     * (handlers MUST NOT throw per spec, but we defend against bugs anyway).
     */
    public function consume(SseEventHandler $handler): void
    {
        try {
            while (!$this->body->eof()) {
                $chunk = $this->body->read($this->chunkSize);

                if ($chunk === '' && !$this->body->eof()) {
                    // Upstream disconnect with no data
                    break;
                }

                // Known limitation: if upstream sends data without \n\n delimiters,
                // buffer grows until EOF. Acceptable for MVP; add $maxBufferSize
                // parameter for production hardening if needed.
                $this->buffer .= $chunk;
                $this->dispatchBufferedEvents($handler);
            }

            // Check for residual incomplete data (upstream disconnect mid-event)
            if (trim($this->buffer) !== '') {
                $this->reportError($handler, new SseError(
                    'upstream_disconnected',
                    'Stream ended with incomplete data in buffer',
                ));
            }
        } catch (\Throwable $e) {
            $this->reportError($handler, new SseError('read_error', $e->getMessage()));
        } finally {
            try {
                $handler->onComplete();
            } catch (\Throwable) {
                // Swallow handler exceptions in completion — we're done anyway.
            }
        }
    }

    private function dispatchBufferedEvents(SseEventHandler $handler): void
    {
        while (($pos = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 2);

            $event = SseEvent::fromRaw($block);
            if ($event !== null) {
                $this->dispatchEvent($handler, $event);
            }
        }
    }

    /**
     * Wrap handler->onEvent() to defend against buggy handlers throwing.
     * Per spec, handlers MUST NOT throw — but if they do, we report via onError
     * rather than letting the exception escape consume().
     */
    private function dispatchEvent(SseEventHandler $handler, SseEvent $event): void
    {
        try {
            $handler->onEvent($event);
        } catch (\Throwable $e) {
            $this->reportError($handler, new SseError(
                'handler_error',
                'onEvent threw: ' . $e->getMessage(),
            ));
        }
    }

    /**
     * Wrap handler->onError() to defend against buggy handlers throwing.
     * Avoids infinite recursion if the error handler itself throws.
     */
    private function reportError(SseEventHandler $handler, SseError $error): void
    {
        try {
            $handler->onError($error);
        } catch (\Throwable) {
            // Swallow — nothing useful we can do; onError failure should not abort loop.
        }
    }
}
