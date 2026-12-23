<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Common\Sentry;

use App\Common\Sentry\SentryEventSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\UserDataBag;

class SentryEventSanitizerTest extends TestCase
{
    private const string SECRET = 'test-secret';

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $expected
     */
    #[DataProvider('requestProvider')]
    public function testRequestIsSanitized(array $request, array $expected): void
    {
        $event = Event::createEvent();
        $event->setRequest($request);

        $result = new SentryEventSanitizer(self::SECRET)($event);

        $this->assertSame($expected, $result->getRequest());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function requestProvider(): iterable
    {
        yield 'cookies are dropped entirely' => [
            [
                'url' => 'https://rating.example.org/my/contacts',
                'cookies' => ['PHPSESSID' => 'abc', 'REMEMBERME' => 'secret'],
            ],
            [
                'url' => 'https://rating.example.org/my/contacts',
            ],
        ];

        yield 'query string is dropped' => [
            [
                'url' => 'https://rating.example.org/search',
                'query_string' => 'token=abc123&page=2',
            ],
            [
                'url' => 'https://rating.example.org/search',
            ],
        ];

        yield 'auth headers are masked, others kept' => [
            [
                'headers' => [
                    'Authorization' => ['Bearer secret-token'],
                    'Cookie' => ['PHPSESSID=abc'],
                    'X-CSRF-Token' => ['csrf-value'],
                    'Content-Type' => ['application/json'],
                ],
            ],
            [
                'headers' => [
                    'Authorization' => '[Filtered]',
                    'Cookie' => '[Filtered]',
                    'X-CSRF-Token' => '[Filtered]',
                    'Content-Type' => ['application/json'],
                ],
            ],
        ];

        yield 'header matching is case-insensitive' => [
            [
                'headers' => [
                    'authorization' => ['Bearer x'],
                    'COOKIE' => ['a=b'],
                ],
            ],
            [
                'headers' => [
                    'authorization' => '[Filtered]',
                    'COOKIE' => '[Filtered]',
                ],
            ],
        ];

        yield 'sensitive body fields are masked, others kept' => [
            [
                'data' => [
                    'password' => 'hunter2',
                    'access_token' => 'tok-123',
                    'email' => 'user@example.org',
                    'phone' => '+380991234567',
                    'telegram' => '@user',
                    'facebook' => 'fb.com/user',
                    'displayName' => 'Іван',
                ],
            ],
            [
                'data' => [
                    'password' => '[Filtered]',
                    'access_token' => '[Filtered]',
                    'email' => '[Filtered]',
                    'phone' => '[Filtered]',
                    'telegram' => '[Filtered]',
                    'facebook' => '[Filtered]',
                    'displayName' => 'Іван',
                ],
            ],
        ];

        yield 'nested body fields are masked recursively' => [
            [
                'data' => [
                    'contact' => [
                        'phone' => '+380991234567',
                        'city' => 'Kyiv',
                    ],
                    'meta' => ['note' => 'plain'],
                ],
            ],
            [
                'data' => [
                    'contact' => [
                        'phone' => '[Filtered]',
                        'city' => 'Kyiv',
                    ],
                    'meta' => ['note' => 'plain'],
                ],
            ],
        ];

        yield 'body field matching is case-insensitive and substring-based' => [
            [
                'data' => [
                    'userPassword' => 'x',
                    'API_KEY' => 'y',
                    'title' => 'kept',
                ],
            ],
            [
                'data' => [
                    'userPassword' => '[Filtered]',
                    'API_KEY' => '[Filtered]',
                    'title' => 'kept',
                ],
            ],
        ];

        yield 'non-array body is left untouched' => [
            [
                'data' => 'raw body string',
            ],
            [
                'data' => 'raw body string',
            ],
        ];

        yield 'request without sensitive parts is unchanged' => [
            [
                'url' => 'https://rating.example.org/',
                'method' => 'GET',
            ],
            [
                'url' => 'https://rating.example.org/',
                'method' => 'GET',
            ],
        ];
    }

    public function testEmptyRequestIsNotTouched(): void
    {
        $event = Event::createEvent();

        $result = new SentryEventSanitizer(self::SECRET)($event);

        $this->assertSame([], $result->getRequest());
    }

    /**
     * @param array{id: string|null, email: string|null, username: string|null, ip: string|null, metadata: array<string, mixed>}|null $expected
     */
    #[DataProvider('userProvider')]
    public function testUserIsSanitized(?UserDataBag $user, ?array $expected): void
    {
        $event = Event::createEvent();
        $event->setUser($user);

        $result = new SentryEventSanitizer(self::SECRET)($event)->getUser();

        if ($expected === null) {
            $this->assertNull($result);

            return;
        }

        $this->assertNotNull($result);
        $this->assertSame(
            $expected,
            [
                'id' => $result->getId(),
                'email' => $result->getEmail(),
                'username' => $result->getUsername(),
                'ip' => $result->getIpAddress(),
                'metadata' => $result->getMetadata(),
            ],
        );
    }

    /**
     * Hash values are HMAC-SHA256 of the identifier with the test secret, first 16 hex chars.
     *
     * @return iterable<string, array{UserDataBag|null, array<string, mixed>|null}>
     */
    public static function userProvider(): iterable
    {
        yield 'e-mail id is hashed, contact fields are dropped, IP is kept' => [
            new UserDataBag('user@example.org', 'user@example.org', '203.0.113.7', 'user@example.org'),
            [
                'id' => 'a37c7fac128d3900',
                'email' => null,
                'username' => null,
                'ip' => '203.0.113.7',
                'metadata' => [],
            ],
        ];

        yield 'the same e-mail always gives the same hash' => [
            new UserDataBag('user@example.org'),
            [
                'id' => 'a37c7fac128d3900',
                'email' => null,
                'username' => null,
                'ip' => null,
                'metadata' => [],
            ],
        ];

        yield 'another e-mail gives another hash' => [
            new UserDataBag('admin@example.org'),
            [
                'id' => '4d74f77b70510aae',
                'email' => null,
                'username' => null,
                'ip' => null,
                'metadata' => [],
            ],
        ];

        yield 'anonymous user keeps the IP and has no id' => [
            UserDataBag::createFromUserIpAddress('203.0.113.7'),
            [
                'id' => null,
                'email' => null,
                'username' => null,
                'ip' => '203.0.113.7',
                'metadata' => [],
            ],
        ];

        $withImpersonator = new UserDataBag('user@example.org');
        $withImpersonator->setMetadata('impersonator_username', 'admin@example.org');

        yield 'impersonator username is hashed' => [
            $withImpersonator,
            [
                'id' => 'a37c7fac128d3900',
                'email' => null,
                'username' => null,
                'ip' => null,
                'metadata' => ['impersonator_username' => '4d74f77b70510aae'],
            ],
        ];

        yield 'event without a user is left untouched' => [
            null,
            null,
        ];
    }
}
