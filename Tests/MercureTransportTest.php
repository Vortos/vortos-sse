<?php

declare(strict_types=1);

namespace Vortos\Sse\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Vortos\Sse\Driver\MercureTransport;
use Vortos\Sse\Hub\HubPublisherInterface;
use Vortos\Sse\Hub\MercureTokenMinter;

/**
 * @see MercureTransport
 */
final class MercureTransportTest extends TestCase
{
    private const SECRET = 'a-secret-of-at-least-thirty-two-characters';
    private const PUBLIC_HUB = 'https://api.example.com/.well-known/mercure';

    private static function transport(HubPublisherInterface $publisher): MercureTransport
    {
        return new MercureTransport(
            publisher: $publisher,
            minter: new MercureTokenMinter(self::SECRET),
            logger: new NullLogger(),
            publicHubUrl: self::PUBLIC_HUB,
        );
    }

    private static function recordingPublisher(): HubPublisherInterface
    {
        return new class implements HubPublisherInterface {
            /** @var list<array{topic: string, data: array<string, mixed>, token: string}> */
            public array $published = [];

            public function publish(string $topic, array $data, string $bearerToken): void
            {
                $this->published[] = ['topic' => $topic, 'data' => $data, 'token' => $bearerToken];
            }
        };
    }

    private static function failingPublisher(): HubPublisherInterface
    {
        return new class implements HubPublisherInterface {
            public int $attempts = 0;

            public function publish(string $topic, array $data, string $bearerToken): void
            {
                ++$this->attempts;
                throw new \RuntimeException('hub unreachable');
            }
        };
    }

    public function test_publishes_the_channel_as_the_topic(): void
    {
        $publisher = self::recordingPublisher();
        self::transport($publisher)->publish('notif:user:alice', ['unreadCount' => 3]);

        $this->assertCount(1, $publisher->published);
        $this->assertSame('notif:user:alice', $publisher->published[0]['topic']);
        $this->assertSame(['channel' => 'notif:user:alice', 'unreadCount' => 3], $publisher->published[0]['data']);
    }

    /** A page listening to several channels on one connection tells frames apart by this. */
    public function test_every_frame_names_its_channel_and_a_payload_may_not_claim_it(): void
    {
        $publisher = self::recordingPublisher();
        $transport = self::transport($publisher);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $transport->publish('notif:user:alice', ['channel' => 'notif:user:bob']);
        } finally {
            $this->assertSame([], $publisher->published, 'a refused payload is never sent');
        }
    }

    /**
     * The defect this exists for: the hub reads one cookie, so a page that asked for two channels one
     * at a time held a credential for only the last. One credential now names them all.
     */
    public function test_one_credential_names_every_channel_and_the_url_asks_for_each(): void
    {
        $subscription = self::transport(self::recordingPublisher())->subscriptionFor(['notif:user:alice', 'weighin:abc', 'notif:user:alice']);

        $this->assertSame(self::PUBLIC_HUB . '?topic=notif%3Auser%3Aalice&topic=weighin%3Aabc', $subscription->url);

        $claims = self::claims($subscription->credential->getValue() ?? '');
        $this->assertSame(['notif:user:alice', 'weighin:abc'], $claims['mercure']['subscribe']);
    }

    public function test_a_subscription_for_too_many_channels_is_refused(): void
    {
        $channels = array_map(static fn (int $i): string => 'c:' . $i, range(1, \Vortos\Sse\Contract\RealtimeChannelSet::MAX_CHANNELS + 1));

        $this->expectException(\InvalidArgumentException::class);
        self::transport(self::recordingPublisher())->subscriptionFor($channels);
    }

    public function test_a_subscription_for_no_channel_or_a_wildcard_is_refused(): void
    {
        foreach ([[], ['*'], ['notif:*'], [''], [' padded ']] as $channels) {
            try {
                self::transport(self::recordingPublisher())->subscriptionFor($channels);
                $this->fail('accepted ' . json_encode($channels));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_one_channel_is_the_same_subscription_as_a_set_of_one(): void
    {
        $transport = self::transport(self::recordingPublisher());

        $this->assertSame($transport->subscriptionFor(['notif:user:alice'])->url, $transport->subscription('notif:user:alice')->url);
    }

    /** @return array<string, mixed> */
    private static function claims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);

        return json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * The whole fail-safe contract in one test. The publish sits on the request path of the thing being
     * announced, so a dead hub must never turn a successful notification write into a failed one.
     */
    public function test_a_failing_hub_does_not_throw(): void
    {
        $publisher = self::failingPublisher();

        self::transport($publisher)->publish('notif:user:alice', ['unreadCount' => 1]);

        $this->assertSame(1, $publisher->attempts, 'the publish should still have been attempted');
    }

    public function test_repeated_failures_keep_being_swallowed(): void
    {
        $publisher = self::failingPublisher();
        $transport = self::transport($publisher);

        for ($i = 0; $i < 5; ++$i) {
            $transport->publish('notif:user:alice', []);
        }

        $this->assertSame(5, $publisher->attempts);
    }

    public function test_subscription_url_carries_the_topic(): void
    {
        $subscription = self::transport(self::recordingPublisher())->subscription('notif:user:alice');

        $this->assertNotNull($subscription);
        $this->assertSame(self::PUBLIC_HUB . '?topic=notif%3Auser%3Aalice', $subscription->url);
    }

    public function test_credential_cookie_is_hardened(): void
    {
        $subscription = self::transport(self::recordingPublisher())->subscription('notif:user:alice');

        $this->assertNotNull($subscription);
        $cookie = $subscription->credential;

        // HttpOnly so an XSS cannot read a live subscribe capability out of the page.
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        // Lax, not None: the SPA and API are the same site, so Lax still reaches the hub.
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        // Scoped to the hub path so it is not attached to every other API request.
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
    }

    /**
     * The hub cannot revoke a credential, so its life is how long a copy outlives the session that
     * minted it. Short by default; the client renews it before expiry.
     */
    public function test_the_credential_is_short_lived_by_default(): void
    {
        $subscription = self::transport(self::recordingPublisher())->subscription('notif:user:alice');

        $this->assertSame(300, $subscription->expiresInSeconds);
        $this->assertEqualsWithDelta(time() + 300, $subscription->credential->getExpiresTime(), 2);

        $payload = json_decode((string) base64_decode(strtr(explode('.', $subscription->credential->getValue())[1], '-_', '+/')), true);
        $this->assertEqualsWithDelta(time() + 300, $payload['exp'], 2);
    }

    public function test_a_credential_life_too_short_to_renew_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MercureTransport(
            publisher: self::recordingPublisher(),
            minter: new MercureTokenMinter(self::SECRET),
            logger: new NullLogger(),
            publicHubUrl: self::PUBLIC_HUB,
            subscriberTtlSeconds: 30,
        );
    }

    /** Sign-out deletes the browser's copy: same name, path and flags, already expired, empty. */
    public function test_the_clearance_deletes_the_same_cookie(): void
    {
        $transport = self::transport(self::recordingPublisher());
        $issued    = $transport->subscription('notif:user:alice')->credential;
        $clearance = $transport->credentialClearance();

        $this->assertSame($issued->getName(), $clearance->getName());
        $this->assertSame($issued->getPath(), $clearance->getPath());
        $this->assertSame($issued->getDomain(), $clearance->getDomain());
        $this->assertSame($issued->isSecure(), $clearance->isSecure());
        $this->assertSame($issued->getSameSite(), $clearance->getSameSite());
        $this->assertTrue($clearance->isCleared());
        $this->assertSame('', (string) $clearance->getValue());
    }

    /**
     * The credential must travel as a Set-Cookie and never in the body — serialising it would hand it
     * to page scripts and make HttpOnly pointless.
     */
    public function test_client_payload_excludes_the_credential(): void
    {
        $subscription = self::transport(self::recordingPublisher())->subscription('notif:user:alice');

        $this->assertNotNull($subscription);
        $encoded = json_encode($subscription->toArray(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($subscription->credential->getValue(), $encoded);
        $this->assertSame('hub', $subscription->toArray()['mode']);
    }

    /**
     * A scoping or signing failure must surface rather than silently degrade: falling back to
     * in-process streaming on a credential error would hide a misconfiguration and quietly move load
     * back onto the worker pool this transport exists to protect.
     */
    public function test_subscription_rejects_a_wildcard_channel_rather_than_degrading(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::transport(self::recordingPublisher())->subscription('*');
    }
}
