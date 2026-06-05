<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

/**
 * Immutable SSE stream-level error value object.
 *
 * Carries error information from the SSE reader to the handler's onError callback.
 */
readonly class SseError
{
    public function __construct(
        public string $code,
        public string $message,
    ) {}
}
