<?php

declare(strict_types=1);

namespace Vortos\Sse\Contract;

/**
 * How a change nudge reaches a connected browser.
 *
 * ## Why this seam exists
 *
 * The original design had exactly one answer: hold a PHP request open and poll Redis inside it
 * ({@see \Vortos\Sse\Http\SseStream}). That works, and it is wrong at any scale, because a PHP worker
 * thread is a request-processing resource and an idle connection is not a request. With a fixed
 * worker pool, N open browser tabs remove N threads from circulation for as long as they stay open —
 * so the (N+1)th visitor does not get slower service, they queue behind a sleeping thread. The
 * failure is a cliff, not a curve, and it arrives at a user count equal to the worker count.
 *
 * The fix is not to tune the loop. It is to stop terminating long-lived connections in PHP at all:
 * publish the nudge to a hub that holds connections as goroutines, and let PHP go back to answering
 * requests. This interface is the seam that makes that swap invisible to application code — an app
 * publishes, and asks how a client should subscribe. It never learns which transport answered.
 *
 * ## Fail-safe contract
 *
 * Implementations MUST be fail-safe on publish, for the same reason
 * {@see RealtimeSignalInterface} is: a nudge is an optimisation over the client's refetch, never a
 * correctness dependency. An unreachable hub must degrade to "the client finds out on its next
 * refetch", never to a failed write of the thing being announced. Publishing happens on the request
 * path of whatever just changed, so a hung hub must not become a hung checkout.
 *
 * Subscription is different and deliberately so: minting a subscriber credential is a security
 * operation, and a transport that cannot mint one correctly must throw rather than hand out a token
 * with the wrong scope.
 */
interface RealtimeTransportInterface
{
    /**
     * Announce that a channel changed. Best-effort and non-throwing on delivery.
     *
     * The payload is a nudge, not the data: it exists so a client can tell *what kind* of change
     * happened without a round trip, and clients must still refetch to get authoritative state. Keep
     * it small and free of anything the recipient is not already entitled to read — with a hub
     * transport this crosses a process boundary and is retained in memory there.
     *
     * The frame a client receives is the payload plus `channel` (the channel it was published on), so a
     * client subscribed to several channels on one connection can tell them apart. `channel` is
     * therefore reserved: a payload that sets it is a programming error and is refused.
     *
     * @param array<string, mixed> $payload
     *
     * @throws \InvalidArgumentException when the payload sets the reserved `channel` key
     */
    public function publish(string $channel, array $payload): void;

    /**
     * How a client should subscribe to this channel, or null when this transport has no external hub
     * and the caller should fall back to serving a stream itself.
     *
     * Returning null is the explicit, supported degraded path — it is what keeps local development and
     * a hub-less deployment working — but it hands the connection back to the PHP worker pool, so it
     * is a fallback and never a destination.
     *
     * @throws \RuntimeException when a hub is configured but a correctly scoped credential cannot be
     *                           minted; never silently returns an over-scoped or unsigned token
     */
    public function subscription(string $channel): ?HubSubscription;

    /**
     * How a client should subscribe to several channels on one connection, or null when this transport
     * has no external hub (the caller serves one stream for all of them itself; see SseStream::watchAll).
     *
     * One credential names every channel. A browser holds one subscriber credential at a time (the hub
     * reads it from one cookie), so a page that needs two channels and asks for them one by one ends up
     * with only the last: each credential replaces the one before it. Asking for the set at once is the
     * only way one page can listen to more than one thing.
     *
     * The caller decides which channels the user may read; this only mints for the set it is given.
     *
     * @param list<string> $channels at least one; duplicates are ignored
     *
     * @throws \InvalidArgumentException for an empty set, an empty or wildcard channel, or more channels
     *                                   than one credential carries
     * @throws \RuntimeException         as for subscription()
     */
    public function subscriptionFor(array $channels): ?HubSubscription;

    /**
     * A Set-Cookie that deletes the subscriber credential from this browser, for sign-out; null when
     * this transport issues no credential.
     *
     * The hub validates a credential only by its signature and expiry, so it cannot be revoked
     * server-side. Clearing it at sign-out removes it from the browser that signed out; its short
     * lifetime bounds a copy taken elsewhere.
     */
    public function credentialClearance(): ?\Symfony\Component\HttpFoundation\Cookie;
}
