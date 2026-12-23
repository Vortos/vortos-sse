<?php

declare(strict_types=1);

namespace Vortos\Sse\Http;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Vortos\Sse\Contract\RealtimeChannelSet;
use Vortos\Sse\Contract\RealtimeFrame;
use Vortos\Sse\Contract\RealtimeSignalInterface;

/**
 * Builds a bounded Server-Sent Events response that watches one or more realtime
 * channels and emits a `ping` (a caller-provided payload, plus the channel) whenever
 * a channel's version changes, with heartbeats in between.
 *
 * The connection is deliberately short-lived so no worker/thread is held
 * indefinitely — the browser's EventSource reconnects automatically. The ping is
 * a "refetch now" nudge, not the data itself, keeping it multi-tab safe.
 *
 * ## Degraded path — do not reach for this first
 *
 * Bounding the lifetime limits how long a thread is held; it does not stop the thread from being held.
 * A client that reconnects promptly is connected for very nearly all of the time, so each open browser
 * tab occupies roughly one worker thread continuously. With a fixed worker pool that caps concurrent
 * clients at the worker count, and the cap behaves as a cliff rather than a slope: past it, unrelated
 * requests queue behind a thread sitting in `sleep()`.
 *
 * Prefer {@see \Vortos\Sse\Driver\MercureTransport}, where an idle connection is a goroutine in the hub
 * instead of a thread in the application. This helper remains for local development, tests, and
 * deployments with no hub configured, and is selected automatically by
 * {@see \Vortos\Sse\Driver\InProcessStreamTransport}. Background:
 * docs/plans/realtime-transport-mercure.md.
 */
final class SseStream
{
    /** The event name of the optional first frame {@see watchAll()} sends. */
    public const OPENING_EVENT = 'opening';

    public function __construct(
        private readonly RealtimeSignalInterface $signal,
    ) {}

    /**
     * One channel. Shorthand for watchAll() with a single entry.
     *
     * @param callable():array<string,mixed> $payloadProvider  builds the data emitted on each ping
     * @param int                            $lifetimeSeconds  how long to hold the connection open
     * @param int                            $tickSeconds      how often to check the channel's version
     */
    public function watch(
        string $channel,
        callable $payloadProvider,
        int $lifetimeSeconds = 30,
        int $tickSeconds = 3,
    ): StreamedResponse {
        return $this->watchAll([$channel => $payloadProvider], $lifetimeSeconds, $tickSeconds);
    }

    /**
     * Several channels on one stream: the degraded path for a page that listens to more than one.
     *
     * On connect it sends one ping per channel (state is unknown, so every listener refetches), then a
     * ping for each channel whose version moved since the last tick. Every ping carries `channel`, as
     * the hub transport's frames do, so the client handles one shape either way.
     *
     * @param array<string, callable():array<string,mixed>> $providers channel => builds that channel's ping
     * @param array<string, mixed>|null $opening sent once, first, as an `opening` event: whatever the
     *        hub path would have answered before the browser connected
     */
    public function watchAll(
        array $providers,
        int $lifetimeSeconds = 30,
        int $tickSeconds = 3,
        ?array $opening = null,
    ): StreamedResponse {
        $channels = RealtimeChannelSet::of(array_keys($providers));
        $signal   = $this->signal;

        $response = new StreamedResponse(static function () use ($signal, $channels, $providers, $lifetimeSeconds, $tickSeconds, $opening): void {
            // Both are settings of the whole process, and a worker outlives this stream: put them back
            // however it ends, or the limit cuts off whatever the process does next.
            $timeLimit   = (int) ini_get('max_execution_time');
            $ignoreAbort = ignore_user_abort(false);
            @set_time_limit($lifetimeSeconds + 5);

            try {
                self::stream($signal, $channels, $providers, $lifetimeSeconds, $tickSeconds, $opening);
            } finally {
                @set_time_limit($timeLimit);
                ignore_user_abort((bool) $ignoreAbort);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('Connection', 'keep-alive');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /**
     * @param list<string> $channels
     * @param array<string, callable():array<string,mixed>> $providers
     * @param array<string, mixed>|null $opening
     */
    private static function stream(
        RealtimeSignalInterface $signal,
        array $channels,
        array $providers,
        int $lifetimeSeconds,
        int $tickSeconds,
        ?array $opening,
    ): void {
        // What the hub path answers as JSON before the browser connects (which channel is which,
        // say), sent first so a client reads one shape whichever path it got.
        if ($opening !== null) {
            echo self::formatEvent(self::OPENING_EVENT, $opening);
        }

        $versions = [];
        foreach ($channels as $channel) {
            $versions[$channel] = $signal->version($channel);
            echo self::formatEvent('ping', RealtimeFrame::of($channel, ($providers[$channel])()));
        }
        self::flush();

        $deadline = time() + $lifetimeSeconds;
        while (time() < $deadline) {
            if (connection_aborted()) {
                return;
            }

            $sent = false;
            foreach ($channels as $channel) {
                $version = $signal->version($channel);
                if ($version !== $versions[$channel]) {
                    $versions[$channel] = $version;
                    echo self::formatEvent('ping', RealtimeFrame::of($channel, ($providers[$channel])()));
                    $sent = true;
                }
            }

            if (!$sent) {
                echo ": heartbeat\n\n";
            }
            self::flush();

            if ($tickSeconds <= 0) {
                break;
            }
            sleep($tickSeconds);
        }
    }

    /** @param array<array-key, mixed> $data */
    public static function formatEvent(string $event, array $data): string
    {
        return 'event: ' . $event . "\n"
            . 'data: ' . json_encode($data, JSON_THROW_ON_ERROR) . "\n\n";
    }

    private static function flush(): void
    {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }
}
