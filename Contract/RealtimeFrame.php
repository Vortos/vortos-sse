<?php

declare(strict_types=1);

namespace Vortos\Sse\Contract;

/**
 * The data of one realtime frame: the published payload, plus the channel it was published on.
 *
 * Every transport builds frames here, so a client sees one shape whichever transport an environment
 * runs, and a client listening to several channels on one connection can always tell which one a
 * frame is for.
 */
final class RealtimeFrame
{
    /** Set by the transport on every frame; a payload may not set it itself. */
    public const CHANNEL_KEY = 'channel';

    /**
     * @param  array<string, mixed> $payload
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when the payload sets the reserved key
     */
    public static function of(string $channel, array $payload): array
    {
        if (array_key_exists(self::CHANNEL_KEY, $payload)) {
            throw new \InvalidArgumentException(sprintf(
                'A realtime payload may not set "%s": the transport sets it to the channel the frame was '
                . 'published on. Name the field something else.',
                self::CHANNEL_KEY,
            ));
        }

        return [self::CHANNEL_KEY => $channel] + $payload;
    }
}
