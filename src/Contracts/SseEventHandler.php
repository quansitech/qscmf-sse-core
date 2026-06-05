<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Contracts;

use Qscmf\SseCore\SseError;
use Qscmf\SseCore\SseEvent;

/**
 * Hook interface consumed by SseReader::consume().
 *
 * Business layer implements this to decide what to do with each parsed SSE event.
 * Implementations MUST NOT throw from onEvent/onError/onComplete —
 * exceptions would break the reader's consume loop.
 */
interface SseEventHandler
{
    /**
     * Called for every parsed SSE event (including comments/heartbeats).
     */
    public function onEvent(SseEvent $event): void;

    /**
     * Called when the stream encounters an error.
     */
    public function onError(SseError $error): void;

    /**
     * Called once when the stream ends (normal EOF or after error).
     * No more events will arrive after this.
     */
    public function onComplete(): void;
}
