<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SseEvent;
use Qscmf\SseCore\SseWriter;

class SseWriterTest extends TestCase
{
    // --- sendEvent with raw field ---

    public function testSendEventUsesRawWhenAvailable(): void
    {
        $writer = new SseWriter(autoStart: false);
        $event = new SseEvent(
            type: 'test',
            data: ['msg' => 'hello'],
            raw: "event: test\ndata: original\n\n",
        );

        ob_start();
        $writer->sendEvent($event);
        $output = ob_get_clean();

        $this->assertStringContainsString('event: test', $output);
        $this->assertStringContainsString('data: original', $output);
    }

    // --- sendEvent without raw falls back to frame() ---

    public function testSendEventFallsBackToFrame(): void
    {
        $writer = new SseWriter(autoStart: false);
        $event = new SseEvent(
            type: 'delta',
            data: ['chunk' => 'abc'],
            raw: '',
        );

        ob_start();
        $writer->sendEvent($event);
        $output = ob_get_clean();

        $this->assertStringContainsString('event: delta', $output);
        $this->assertStringContainsString('"chunk":"abc"', $output);
    }

    // --- sendError ---

    public function testSendErrorOutput(): void
    {
        $writer = new SseWriter(autoStart: false);

        ob_start();
        $writer->sendError('E001', 'something broke');
        $output = ob_get_clean();

        $this->assertStringContainsString('event: error', $output);
        $this->assertStringContainsString('"code":"E001"', $output);
        $this->assertStringContainsString('"message":"something broke"', $output);
        $this->assertStringEndsWith("\n\n", $output);
    }

    // --- sendHeaders runs without error in CLI ---

    /**
     * Suppress warnings: PHPUnit 9's Printer sends output before the test,
     * so header() emits "headers already sent". This only happens in the test
     * runner — in real web SAPI, headers are not yet sent when sendHeaders() runs.
     */
    public function testSendHeadersRunsInCli(): void
    {
        @SseWriter::sendHeaders();
        $this->assertTrue(true);
    }
}
