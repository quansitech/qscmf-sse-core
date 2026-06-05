<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

use Qscmf\SseCore\Contracts\SseEventHandler;

/**
 * Built-in per-type event router.
 *
 * Map semantics: one callable per event type (last registration wins).
 * Comment/heartbeat events are silently skipped.
 * Unmatched events go to the default handler if set, otherwise silently dropped.
 */
class SseEventMap implements SseEventHandler
{
    /** @var array<string, callable(SseEvent): void> */
    private array $handlers = [];

    /** @var callable(SseError): void|null */
    private $errorHandler = null;

    /** @var callable(): void|null */
    private $completeHandler = null;

    /** @var callable(SseEvent): void|null */
    private $defaultHandler = null;

    /**
     * Register a handler for a specific event type.
     * Last registration wins (Map semantics).
     */
    public function on(string $type, callable $handler): self
    {
        $this->handlers[$type] = $handler;
        return $this;
    }

    /**
     * Register an error handler callable.
     *
     * Named handleError (not onError) to avoid signature collision with the
     * SseEventHandler interface's onError(SseError) method which this class
     * also implements.
     */
    public function handleError(callable $handler): self
    {
        $this->errorHandler = $handler;
        return $this;
    }

    /**
     * Register a completion handler callable.
     *
     * Named handleComplete (not onComplete) to avoid signature collision with
     * the SseEventHandler interface's onComplete() method.
     */
    public function handleComplete(callable $handler): self
    {
        $this->completeHandler = $handler;
        return $this;
    }

    /**
     * Set a catch-all handler for unmatched event types.
     * Pass null to disable.
     */
    public function setDefault(?callable $handler): self
    {
        $this->defaultHandler = $handler;
        return $this;
    }

    public function onEvent(SseEvent $event): void
    {
        if ($event->isComment()) {
            return;
        }

        if (isset($this->handlers[$event->type])) {
            ($this->handlers[$event->type])($event);
            return;
        }

        if ($this->defaultHandler !== null) {
            ($this->defaultHandler)($event);
        }
    }

    public function onError(SseError $error): void
    {
        if ($this->errorHandler !== null) {
            ($this->errorHandler)($error);
        }
    }

    public function onComplete(): void
    {
        if ($this->completeHandler !== null) {
            ($this->completeHandler)();
        }
    }
}
