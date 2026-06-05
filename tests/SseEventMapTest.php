<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SseError;
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseEventMap;

class SseEventMapTest extends TestCase
{
    // --- Type-specific routing ---

    public function testRoutesToTypeSpecificHandler(): void
    {
        $received = null;
        $map = (new SseEventMap())
            ->on('chart_ready', function (SseEvent $e) use (&$received) {
                $received = $e;
            });

        $event = new SseEvent(type: 'chart_ready', data: ['spec' => '{}'], raw: '...');
        $map->onEvent($event);

        $this->assertSame($event, $received);
    }

    // --- Last registration wins ---

    public function testLastRegistrationWins(): void
    {
        $calls = [];
        $map = (new SseEventMap())
            ->on('delta', function () use (&$calls) { $calls[] = 'first'; })
            ->on('delta', function () use (&$calls) { $calls[] = 'second'; });

        $map->onEvent(new SseEvent(type: 'delta', data: [], raw: ''));

        $this->assertSame(['second'], $calls);
    }

    // --- Default handler for unmatched type ---

    public function testDefaultHandlerForUnmatched(): void
    {
        $received = null;
        $map = (new SseEventMap())
            ->on('delta', function () {})
            ->setDefault(function (SseEvent $e) use (&$received) {
                $received = $e;
            });

        $event = new SseEvent(type: 'unknown_type', data: [], raw: '');
        $map->onEvent($event);

        $this->assertSame($event, $received);
    }

    // --- No handler silently drops ---

    public function testSilentDropWhenNoHandler(): void
    {
        $map = new SseEventMap();
        $event = new SseEvent(type: 'orphan', data: [], raw: '');

        // Should not throw
        $map->onEvent($event);
        $this->assertTrue(true); // Reached without exception
    }

    // --- Comment events are skipped ---

    public function testCommentsAreSkipped(): void
    {
        $called = false;
        $map = (new SseEventMap())
            ->setDefault(function () use (&$called) { $called = true; });

        $comment = new SseEvent(type: '', data: [], raw: ': heartbeat');
        $map->onEvent($comment);

        $this->assertFalse($called);
    }

    // --- onError ---

    public function testOnErrorCallsHandler(): void
    {
        $received = null;
        $map = (new SseEventMap())
            ->handleError(function (SseError $e) use (&$received) {
                $received = $e;
            });

        $error = new SseError('read_error', 'oops');
        $map->onError($error);

        $this->assertSame('read_error', $received->code);
        $this->assertSame('oops', $received->message);
    }

    // --- onComplete ---

    public function testOnCompleteCallsHandler(): void
    {
        $called = false;
        $map = (new SseEventMap())
            ->handleComplete(function () use (&$called) { $called = true; });

        $map->onComplete();
        $this->assertTrue($called);
    }

    // --- Fluent chaining ---

    public function testFluentChaining(): void
    {
        $map = (new SseEventMap())
            ->on('a', function () {})
            ->on('b', function () {})
            ->handleError(function () {})
            ->handleComplete(function () {})
            ->setDefault(function () {});

        $this->assertInstanceOf(SseEventMap::class, $map);
    }

    // --- setDefault(null) disables default ---

    public function testSetDefaultNullDisables(): void
    {
        $called = false;
        $map = (new SseEventMap())
            ->setDefault(function () use (&$called) { $called = true; })
            ->setDefault(null);

        $map->onEvent(new SseEvent(type: 'x', data: [], raw: ''));
        $this->assertFalse($called);
    }
}
