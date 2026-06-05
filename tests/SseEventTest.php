<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SseEvent;

class SseEventTest extends TestCase
{
    // --- fromRaw: single event + data ---

    public function testFromRawSingleEventData(): void
    {
        $block = "event: message_start\ndata: {\"message_id\":\"abc\"}";
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertSame('message_start', $event->type);
        $this->assertSame(['message_id' => 'abc'], $event->data);
        $this->assertNull($event->id);
        $this->assertFalse($event->isComment());
    }

    // --- fromRaw: no event line defaults to "message" ---

    public function testFromRawDefaultType(): void
    {
        $block = 'data: {"text":"hello"}';
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertSame('message', $event->type);
    }

    // --- fromRaw: id line ---

    public function testFromRawWithId(): void
    {
        $block = "id: 42\nevent: ping\ndata: {}";
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertSame('42', $event->id);
        $this->assertSame('ping', $event->type);
    }

    // --- fromRaw: comment block returns event with isComment=true ---

    public function testFromRawCommentBlock(): void
    {
        $block = ': this is a comment';
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertTrue($event->isComment());
        $this->assertSame('', $event->type);
        $this->assertSame([], $event->data);
    }

    // --- fromRaw: multi-line comment ---

    public function testFromRawMultiLineComment(): void
    {
        $block = ": line1\n: line2";
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertTrue($event->isComment());
    }

    // --- fromRaw: empty block returns null ---

    public function testFromRawEmptyBlock(): void
    {
        $this->assertNull(SseEvent::fromRaw(''));
        $this->assertNull(SseEvent::fromRaw('   '));
    }

    // --- fromRaw: multi data lines (SSE standard) ---

    public function testFromRawMultiDataLines(): void
    {
        $block = "event: delta\ndata: {\"part1\":true}\ndata: {\"part2\":true}";
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertSame('delta', $event->type);
        // Two data lines concatenated with \n, then JSON decode
        // The concatenation is: {"part1":true}\n{"part2":true}
        // json_decode of that is null, so it falls back to ['text' => ...]
    }

    // --- fromRaw: invalid JSON falls back to text ---

    public function testFromRawInvalidJsonFallsBack(): void
    {
        $block = 'data: not json at all';
        $event = SseEvent::fromRaw($block);

        $this->assertNotNull($event);
        $this->assertSame('message', $event->type);
        $this->assertSame(['text' => 'not json at all'], $event->data);
    }

    // --- fromRaw: preserves raw block ---

    public function testFromRawPreservesRawBlock(): void
    {
        $block = "event: test\ndata: {\"k\":\"v\"}";
        $event = SseEvent::fromRaw($block);

        $this->assertSame($block, $event->raw);
    }

    // --- frame: serialization ---

    public function testFrameBasic(): void
    {
        $event = new SseEvent(
            type: 'chart_ready',
            data: ['g2_spec' => '{}'],
            raw: '',
        );

        $frame = $event->frame();
        $this->assertStringContainsString('event: chart_ready', $frame);
        $this->assertStringContainsString('data: ', $frame);
        $this->assertStringEndsWith("\n\n", $frame);
    }

    // --- frame: with id ---

    public function testFrameWithId(): void
    {
        $event = new SseEvent(
            type: 'message',
            data: ['text' => 'hi'],
            raw: '',
            id: '99',
        );

        $frame = $event->frame();
        $this->assertStringContainsString("id: 99\n", $frame);
        $this->assertMatchesRegularExpression('/id: 99\nevent: message\ndata: .+\n\n/', $frame);
    }

    // --- isComment ---

    public function testIsCommentOnNormalEvent(): void
    {
        $event = new SseEvent(type: 'message', data: [], raw: '');
        $this->assertFalse($event->isComment());
    }

    public function testIsCommentOnCommentEvent(): void
    {
        $event = new SseEvent(type: '', data: [], raw: ': comment');
        $this->assertTrue($event->isComment());
    }
}
