<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\Contracts\SseEventHandler;
use Qscmf\SseCore\SseError;
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseReader;

class SseReaderTest extends TestCase
{
    /**
     * Create a recording state object for assertions.
     */
    private function recordingState(): object
    {
        return new class {
            /** @var SseEvent[] */
            public array $events = [];
            public ?SseError $error = null;
            public bool $completed = false;
        };
    }

    /**
     * Create a handler that records all calls into the given state.
     */
    private function recordingHandler(object $state): SseEventHandler
    {
        return new class($state) implements SseEventHandler {
            private object $state;

            public function __construct(object $state)
            {
                $this->state = $state;
            }

            public function onEvent(SseEvent $event): void
            {
                $this->state->events[] = $event;
            }

            public function onError(SseError $error): void
            {
                $this->state->error = $error;
            }

            public function onComplete(): void
            {
                $this->state->completed = true;
            }
        };
    }

    // --- Single event ---

    public function testSingleEvent(): void
    {
        $stream = Utils::streamFor("event: delta\ndata: {\"text\":\"hi\"}\n\n");
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(1, $state->events);
        $this->assertSame('delta', $state->events[0]->type);
        $this->assertSame(['text' => 'hi'], $state->events[0]->data);
        $this->assertNull($state->error);
        $this->assertTrue($state->completed);
    }

    // --- Multiple events in one chunk ---

    public function testMultipleEventsInOneChunk(): void
    {
        $sse = "event: a\ndata: {\"x\":1}\n\nevent: b\ndata: {\"y\":2}\n\n";
        $stream = Utils::streamFor($sse);
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(2, $state->events);
        $this->assertSame('a', $state->events[0]->type);
        $this->assertSame('b', $state->events[1]->type);
    }

    // --- Event split across chunks ---

    public function testEventSplitAcrossChunks(): void
    {
        $sse = "event: delta\ndata: {\"big\":\"payload\"}\n\n";
        $stream = Utils::streamFor($sse);
        $reader = new SseReader($stream, 10); // Very small chunks
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(1, $state->events);
        $this->assertSame('delta', $state->events[0]->type);
        $this->assertSame(['big' => 'payload'], $state->events[0]->data);
    }

    // --- Empty stream ---

    public function testEmptyStream(): void
    {
        $stream = Utils::streamFor('');
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(0, $state->events);
        $this->assertNull($state->error);
        $this->assertTrue($state->completed);
    }

    // --- Comment-only stream ---

    public function testCommentStream(): void
    {
        $sse = ": heartbeat\n\n: another\n\n";
        $stream = Utils::streamFor($sse);
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(2, $state->events);
        $this->assertTrue($state->events[0]->isComment());
        $this->assertTrue($state->events[1]->isComment());
    }

    // --- Chunk size clamping ---

    public function testChunkSizeClampedToMin(): void
    {
        $stream = Utils::streamFor("event: t\ndata: {}\n\n");
        $reader = new SseReader($stream, 50); // Below min of 256
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(1, $state->events);
    }

    // --- Upstream disconnect with residual data ---

    public function testUpstreamDisconnectWithResidualData(): void
    {
        // Stream that ends mid-event (no trailing \n\n)
        $sse = "event: incomplete\ndata: {";
        $stream = Utils::streamFor($sse);
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(0, $state->events);
        $this->assertNotNull($state->error);
        $this->assertSame('upstream_disconnected', $state->error->code);
        $this->assertTrue($state->completed);
    }

    // --- Mixed events and comments ---

    public function testMixedEventsAndComments(): void
    {
        $sse = ": keep-alive\n\nevent: delta\ndata: {\"c\":1}\n\n: ping\n\n";
        $stream = Utils::streamFor($sse);
        $reader = new SseReader($stream);
        $state = $this->recordingState();

        $reader->consume($this->recordingHandler($state));

        $this->assertCount(3, $state->events);
        $this->assertTrue($state->events[0]->isComment());
        $this->assertSame('delta', $state->events[1]->type);
        $this->assertTrue($state->events[2]->isComment());
    }
}
