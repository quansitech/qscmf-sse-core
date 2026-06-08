<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

use Psr\Http\Message\ResponseInterface;

/**
 * One-call SSE convenience class.
 *
 * Provides:
 * - passthrough(): Transparently pipe an upstream SSE response to the browser.
 * - socket(): Bridge binary socket frames to SSE output.
 */
class SseProxy
{
    /**
     * Transparently pipe an upstream SSE response to the browser.
     *
     * @param ResponseInterface $response Any PSR-7 response with an SSE stream body.
     *                                     Caller MUST verify status code beforehand.
     */
    public static function passthrough(ResponseInterface $response): void
    {
        SseWriter::sendHeaders();
        SseWriter::clearOutputBuffers();
        SseWriter::applyExecutionGuards();

        $writer = new SseWriter(autoStart: false);
        $reader = new SseReader($response->getBody());
        $reader->consume(new SsePassthrough($writer));
    }

    /**
     * Bridge a binary socket transport to SSE output.
     *
     * Sends request frame via transport, iterates response frames,
     * and forwards them as SSE events to the browser.
     *
     * Default frame→SSE mapping:
     *   frame['type'] → event type
     *   frame['data'] → event data (JSON-encoded)
     *   frames with type 'ping' or 'pong' are silently skipped
     *
     * @param SocketTransport $transport   Socket transport instance
     * @param array           $requestFrame Request frame to send
     * @param callable|null   $frameToEvent Optional custom mapper:
     *   function(array $frame): ?SseEvent — return null to skip, SseEvent to emit
     */
    public static function socket(
        SocketTransport $transport,
        array $requestFrame,
        ?callable $frameToEvent = null,
    ): void {
        SseWriter::sendHeaders();
        SseWriter::clearOutputBuffers();
        SseWriter::applyExecutionGuards();

        $writer = new SseWriter(autoStart: false);

        foreach ($transport->transact($requestFrame) as $frame) {
            // Check if client disconnected
            if (connection_aborted()) {
                break;
            }

            if ($frameToEvent !== null) {
                $event = $frameToEvent($frame);
                if ($event === null) {
                    continue;
                }
                $writer->sendEvent($event);
            } else {
                // Default mapping: skip ping/pong, use type/data convention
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
        }
    }
}
