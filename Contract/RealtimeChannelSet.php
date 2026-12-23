<?php

declare(strict_types=1);

namespace Vortos\Sse\Contract;

/**
 * The channels one subscription is for: at least one, each named exactly, no more than one
 * credential can carry.
 *
 * The bound is the credential's size. It travels as a cookie, and browsers drop a cookie over about
 * 4 KB without saying so, which would present as a subscription that silently receives nothing.
 * Sixteen channels of the lengths this package's callers use stays well inside that.
 */
final class RealtimeChannelSet
{
    public const MAX_CHANNELS = 16;

    /**
     * @param  array<array-key, mixed> $channels
     * @return list<string> the channels, de-duplicated, in the order first given
     *
     * @throws \InvalidArgumentException
     */
    public static function of(array $channels): array
    {
        $set = [];
        foreach ($channels as $channel) {
            if (!is_string($channel) || trim($channel) === '' || $channel !== trim($channel)) {
                throw new \InvalidArgumentException('A realtime channel must be a non-empty name with no surrounding space.');
            }

            if (str_contains($channel, '*')) {
                throw new \InvalidArgumentException(sprintf(
                    'Refusing to subscribe to "%s": a wildcard would receive every channel that matches it, '
                    . 'across tenants. Name the exact channel.',
                    $channel,
                ));
            }

            $set[$channel] = true;
        }

        if ($set === []) {
            throw new \InvalidArgumentException('A subscription must name at least one channel.');
        }

        if (count($set) > self::MAX_CHANNELS) {
            throw new \InvalidArgumentException(sprintf(
                'A subscription can carry at most %d channels; %d were asked for.',
                self::MAX_CHANNELS,
                count($set),
            ));
        }

        return array_keys($set);
    }
}
