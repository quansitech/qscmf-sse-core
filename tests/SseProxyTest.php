<?php

declare(strict_types=1);

namespace Qscmf\SseCore\Tests;

use GuzzleHttp\Psr7;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Qscmf\SseCore\SsePassthrough;
use Qscmf\SseCore\SseProxy;
use Qscmf\SseCore\SseReader;
use Qscmf\SseCore\SseWriter;

/**
 * Integration tests for SseProxy::passthrough() and the SseReader + SsePassthrough
 * + SseWriter component wiring.
 *
 * SseProxy::passthrough() calls clearOutputBuffers() which destroys PHPUnit's own
 * output buffering. Tests that capture output via ob_start MUST run in a separate
 * process (RunInSeparateProcess) so PHPUnit's master process state is preserved.
 *
 * Component-level tests (no SseProxy call) skip autoStart in SseWriter to avoid
 * the same OB conflict, and can run in-process safely.
 */
class SseProxyTest extends TestCase
{
    // ---------------------------------------------------------------
    // Component-level tests: SseReader + SsePassthrough + SseWriter.
    // These do NOT invoke SseProxy::passthrough(), so OB stack stays intact.
    // ---------------------------------------------------------------

    // --- Components forward a complete stream end-to-end ---

    public function testComponentsForwardCompleteStream(): void
    {
        $sse = "event: delta\ndata: {\"x\":1}\n\nevent: done\ndata: {\"end\":true}\n\n";
        $response = new Psr7\Response(
            status: 200,
            headers: ['Content-Type' => 'text/event-stream'],
            body: Utils::streamFor($sse),
        );

        // autoStart: false skips sendHeaders/clearOutputBuffers/applyExecutionGuards
        $writer = new SseWriter(autoStart: false);
        $reader = new SseReader($response->getBody());

        ob_start();
        $reader->consume(new SsePassthrough($writer));
        $output = ob_get_clean();

        $this->assertStringContainsString('event: delta', $output);
        $this->assertStringContainsString('"x":1', $output);
        $this->assertStringContainsString('event: done', $output);
        $this->assertStringContainsString('"end":true', $output);
    }

    // --- Components preserve raw block (no re-serialization) ---

    public function testComponentsPreserveRawFormat(): void
    {
        $rawBlock = "event: delta\ndata: {\"preserved\":true}\n\n";
        $response = new Psr7\Response(status: 200, body: Utils::streamFor($rawBlock));

        $writer = new SseWriter(autoStart: false);
        $reader = new SseReader($response->getBody());

        ob_start();
        $reader->consume(new SsePassthrough($writer));
        $output = ob_get_clean();

        // Byte-for-byte identical to input — SseWriter used $raw, not frame()
        $this->assertSame($rawBlock, $output);
    }

    // --- Components forward comment/heartbeat events (SsePassthrough behavior) ---

    public function testComponentsForwardComments(): void
    {
        $sse = ": heartbeat\n\n";
        $response = new Psr7\Response(status: 200, body: Utils::streamFor($sse));

        $writer = new SseWriter(autoStart: false);
        $reader = new SseReader($response->getBody());

        ob_start();
        $reader->consume(new SsePassthrough($writer));
        $output = ob_get_clean();

        $this->assertStringContainsString(': heartbeat', $output);
    }

    // --- Components emit error frame on upstream disconnect ---

    public function testComponentsEmitErrorOnDisconnect(): void
    {
        $sse = "event: incomplete\ndata: {";
        $response = new Psr7\Response(status: 200, body: Utils::streamFor($sse));

        $writer = new SseWriter(autoStart: false);
        $reader = new SseReader($response->getBody());

        ob_start();
        $reader->consume(new SsePassthrough($writer));
        $output = ob_get_clean();

        $this->assertStringContainsString('event: error', $output);
        $this->assertStringContainsString('upstream_disconnected', $output);
    }

    // ---------------------------------------------------------------
    // End-to-end SseProxy::passthrough() smoke tests.
    //
    // SseProxy::passthrough() calls clearOutputBuffers() which destroys ALL
    // output buffering layers — including PHPUnit's own. This makes OB-based
    // output capture unreliable. Strategy: assert only that the call completes
    // without throwing, and restore OB stack to PHPUnit's expected level so
    // PHPUnit doesn't flag the test as "risky" due to OB level mismatch.
    // Output content correctness is verified by the component tests above.
    // ---------------------------------------------------------------

    private function restoreObLevel(int $initialLevel): void
    {
        // SseProxy::clearOutputBuffers() has cleared all OB layers below us.
        // Re-create OB layers to match the initial level PHPUnit expects.
        while (ob_get_level() < $initialLevel) {
            ob_start();
        }
        while (ob_get_level() > $initialLevel) {
            ob_end_clean();
        }
    }

    // --- SseProxy::passthrough() completes without throwing on a normal stream ---

    /**
     * @runInSeparateProcess
     */
    public function testPassthroughCompletesWithoutThrowing(): void
    {
        $initialLevel = ob_get_level();
        $sse = "event: delta\ndata: {\"x\":1}\n\n";
        $response = new Psr7\Response(status: 200, body: Utils::streamFor($sse));

        SseProxy::passthrough($response);

        $this->restoreObLevel($initialLevel);
        $this->assertTrue(true);
    }

    // --- SseProxy::passthrough() handles empty stream without throwing ---

    /**
     * @runInSeparateProcess
     */
    public function testPassthroughEmptyStream(): void
    {
        $initialLevel = ob_get_level();
        $response = new Psr7\Response(status: 200, body: Utils::streamFor(''));

        SseProxy::passthrough($response);

        $this->restoreObLevel($initialLevel);
        $this->assertTrue(true);
    }
}
