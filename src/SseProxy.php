<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

use Psr\Http\Message\ResponseInterface;

/**
 * One-call SSE passthrough convenience class.
 *
 * Combines: send headers → clear buffers → create writer (no auto-start) →
 * read upstream stream → forward via SsePassthrough → complete.
 *
 * Status code checking is the caller's responsibility BEFORE calling passthrough().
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
}
