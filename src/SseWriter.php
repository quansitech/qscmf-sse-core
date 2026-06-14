<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

/**
 * SSE response writer.
 *
 * Manages HTTP headers, output buffering, and event emission for SSE streams.
 * Uses direct echo + flush — no framework Response dependency.
 */
class SseWriter
{
    /**
     * Send all required SSE HTTP response headers.
     *
     * Headers (in order):
     * - Content-Type: text/event-stream
     * - Cache-Control: no-cache
     * - Connection: keep-alive
     * - X-Accel-Buffering: no  (prevent nginx buffering)
     * - Content-Encoding: none (prevent gzip blocking)
     */
    public static function sendHeaders(): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('Content-Encoding: none');
    }

    /**
     * Clear all PHP output buffering layers.
     *
     * Critical for QSCMF/ThinkPHP where middleware may have started buffers.
     * MUST be called AFTER sendHeaders() — otherwise headers get cleared too.
     */
    public static function clearOutputBuffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    /**
     * @param bool $autoStart When true (default), automatically send headers,
     *                        clear buffers, and set execution guards.
     *                        When false, caller manages these separately.
     */
    public function __construct(
        private bool $autoStart = true,
    ) {
        if ($this->autoStart) {
            self::sendHeaders();
            self::clearOutputBuffers();
            self::applyExecutionGuards();
        }
    }

    /**
     * Emit a parsed SSE event to the output stream.
     *
     * Uses $event->raw for passthrough fidelity when available,
     * otherwise serializes via $event->frame().
     *
     * IMPORTANT: SseReader strips the trailing "\n\n" delimiter when extracting
     * a block from the buffer, so $raw never contains it. SseWriter MUST re-append
     * "\n\n" after $raw so the downstream client can correctly identify event
     * boundaries (SSE protocol requires "\n\n" between events).
     */
    public function sendEvent(SseEvent $event): void
    {
        $output = ($event->raw !== '')
            ? $event->raw . (str_ends_with($event->raw, "\n\n") ? '' : "\n\n")
            : $event->frame();
        echo $output;
        $this->flush();
    }

    /**
     * Emit a framed SSE error event.
     *
     * Wire format (aligns with the downstream chat2viz contract —
     * see sse-streaming-endpoint/spec.md and sse-progressive-frontend/spec.md):
     *   event: error
     *   data: {"type":"<error_code>","info":"<human readable>"}
     *
     * - `type` carries the concrete error code (e.g. upstream_disconnected),
     *   NOT the literal "error". The frontend Index.tsx error handler keys off
     *   this field and the chat2viz contract mandates `type: "<error_code>"`.
     * - `info` carries the human-readable message. No nested `error` block is
     *   emitted — the contract shape is exactly {type, info}, and duplicating
     *   the message in a nested block would be redundant wire weight.
     */
    public function sendError(string $code, string $message): void
    {
        $payload = json_encode([
            'type' => $code,
            'info' => $message,
        ], JSON_UNESCAPED_UNICODE);
        echo "event: error\ndata: {$payload}\n\n";
        $this->flush();
    }

    /**
     * Set PHP execution guards for SSE streaming.
     */
    public static function applyExecutionGuards(): void
    {
        ignore_user_abort(false);
        set_time_limit(0);
    }

    private function flush(): void
    {
        // After clearOutputBuffers(), all PHP buffering layers are gone.
        // Only system-level flush is needed to push data to the web server.
        flush();
    }
}
