<?php

declare(strict_types=1);

namespace Vortos\Sse\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vortos\Sse\Contract\RealtimeSignalInterface;
use Vortos\Sse\Http\SseStream;

final class SseStreamTest extends TestCase
{
    public function testFormatEventProducesAValidSseFrame(): void
    {
        $frame = SseStream::formatEvent('ping', ['unreadCount' => 3]);

        self::assertSame("event: ping\ndata: {\"unreadCount\":3}\n\n", $frame);
    }

    public function testWatchReturnsAStreamedEventStreamResponse(): void
    {
        $stream   = new SseStream($this->stubSignal());
        $response = $stream->watch('user:1', static fn (): array => ['unreadCount' => 0], lifetimeSeconds: 0, tickSeconds: 0);

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame('text/event-stream', $response->headers->get('Content-Type'));
        self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
        self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    }

    /** The time limit belongs to the process, which goes on to other work once a stream is over. */
    public function testAStreamPutsTheProcessTimeLimitBackEvenWhenItFails(): void
    {
        $before = ini_get('max_execution_time');
        $response = (new SseStream($this->stubSignal()))->watch(
            'user:1',
            static fn (): array => throw new \RuntimeException('no payload, limit ' . ini_get('max_execution_time')),
            lifetimeSeconds: 7,
            tickSeconds: 0,
        );

        try {
            $response->sendContent();
            self::fail('The payload failure should reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('no payload, limit 12', $e->getMessage(), 'the stream had its own limit while it ran');
        }

        self::assertSame($before, ini_get('max_execution_time'));
    }

    private function stubSignal(): RealtimeSignalInterface
    {
        return new class implements RealtimeSignalInterface {
            public function signal(string $channel): void {}

            public function version(string $channel): int
            {
                return 0;
            }
        };
    }

    /**
     * On connect every channel gets a ping, each naming its channel, so every listener refetches.
     *
     * Run in a child process and read from its real output: the stream ends every output buffer so
     * frames reach the browser at once, which is exactly what an in-process capture cannot see past.
     */
    public function testWatchAllPingsEachChannelOnConnectNamingIt(): void
    {
        $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
        $script = <<<'PHP'
            <?php
            require $argv[1];
            $signal = new class implements \Vortos\Sse\Contract\RealtimeSignalInterface {
                public function signal(string $channel): void {}
                public function version(string $channel): int { return 0; }
            };
            (new \Vortos\Sse\Http\SseStream($signal))->watchAll([
                'notif:user:1' => static fn (): array => ['authzVersion' => 4],
                'weighin:abc'  => static fn (): array => ['type' => 'sheet'],
            ], lifetimeSeconds: 0, tickSeconds: 0)->sendContent();
            PHP;

        $file = tempnam(sys_get_temp_dir(), 'sse');
        file_put_contents($file, $script);

        try {
            $body = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($autoload) . ' 2>&1');
        } finally {
            unlink($file);
        }

        $this->assertStringContainsString("event: ping\ndata: {\"channel\":\"notif:user:1\",\"authzVersion\":4}\n\n", $body);
        $this->assertStringContainsString("event: ping\ndata: {\"channel\":\"weighin:abc\",\"type\":\"sheet\"}\n\n", $body);
        $this->assertSame(2, substr_count($body, 'event: ping'));
    }

    public function testWatchAllSendsTheOpeningFrameFirst(): void
    {
        $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
        $script = <<<'PHP'
            <?php
            require $argv[1];
            $signal = new class implements \Vortos\Sse\Contract\RealtimeSignalInterface {
                public function signal(string $channel): void {}
                public function version(string $channel): int { return 0; }
            };
            (new \Vortos\Sse\Http\SseStream($signal))->watchAll([
                'notif:user:1' => static fn (): array => ['authzVersion' => 4],
                'weighin:abc'  => static fn (): array => ['type' => 'sheet'],
            ], lifetimeSeconds: 0, tickSeconds: 0, opening: ['channels' => ['weigh-in:x' => 'weighin:abc']])->sendContent();
            PHP;

        $file = tempnam(sys_get_temp_dir(), 'sse');
        file_put_contents($file, $script);

        try {
            $body = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($autoload) . ' 2>&1');
        } finally {
            unlink($file);
        }

        $this->assertStringStartsWith("event: opening\ndata: {\"channels\":{\"weigh-in:x\":\"weighin:abc\"}}\n\n", $body);
        $this->assertSame(2, substr_count($body, 'event: ping'));
    }

    public function testWatchAllRefusesAPayloadThatClaimsTheChannel(): void
    {
        $stream = new SseStream($this->stubSignal());
        $response = $stream->watchAll(['a:1' => static fn (): array => ['channel' => 'b:2']], lifetimeSeconds: 0, tickSeconds: 0);

        $this->expectException(\InvalidArgumentException::class);
        ob_start();
        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }
    }

    public function testWatchAllNeedsAChannel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SseStream($this->stubSignal()))->watchAll([]);
    }
}
