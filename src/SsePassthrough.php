<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

use Qscmf\SseCore\Contracts\SseEventHandler;

/**
 * Transparent forwarding handler — forwards all events to an SseWriter.
 *
 * Includes comment/heartbeat events so keep-alive signals reach the browser.
 */
class SsePassthrough implements SseEventHandler
{
    public function __construct(
        private SseWriter $writer,
    ) {}

    public function onEvent(SseEvent $event): void
    {
        $this->writer->sendEvent($event);
    }

    public function onError(SseError $error): void
    {
        $this->writer->sendError($error->code, $error->message);
    }

    public function onComplete(): void
    {
        // No-op: passthrough does not emit a completion event to the browser.
    }
}
