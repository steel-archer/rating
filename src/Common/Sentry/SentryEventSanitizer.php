<?php

declare(strict_types=1);

namespace App\Common\Sentry;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use function in_array;
use function is_array;
use function is_string;

/**
 * Scrubs sensitive data from every event before it leaves for Sentry.
 *
 * Wired as the `before_send` callback in config/packages/sentry.yaml.
 * The SDK collects request headers and bodies as configured by
 * `data_collection`, and the user identifier (the e-mail), so this callback
 * masks the parts that must never reach a third-party service: session/auth
 * cookies, credential headers, personal contact fields submitted in request
 * bodies and the user's e-mail. The client IP address is kept on purpose.
 */
final class SentryEventSanitizer
{
    private const string MASK = '[Filtered]';

    /**
     * Length of the hex digest that replaces user identifiers.
     */
    private const int PSEUDONYM_LENGTH = 16;

    /**
     * Request/POST keys whose values are secrets or personal data. Matched
     * case-insensitively against a substring of the key, so "access_token"
     * is covered by "token" and "user_password" by "password".
     */
    private const array SENSITIVE_KEYS = [
        'password',
        'token',
        'secret',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'phone',
        'email',
        'telegram',
        'facebook',
    ];

    /**
     * Request headers dropped entirely regardless of their value.
     */
    private const array SENSITIVE_HEADERS = [
        'authorization',
        'cookie',
        'set-cookie',
        'x-csrf-token',
        'x-xsrf-token',
    ];

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public function __invoke(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();

        if ($request !== []) {
            $event->setRequest($this->sanitizeRequest($request));
        }

        $user = $event->getUser();

        if ($user !== null) {
            $event->setUser($this->sanitizeUser($user));
        }

        return $event;
    }

    /**
     * Replaces the user identifier (the e-mail) with a keyed hash, so that
     * "users impacted" stays meaningful, and drops direct contact fields.
     * The IP address is left untouched.
     */
    private function sanitizeUser(UserDataBag $user): UserDataBag
    {
        $userId = $user->getId();

        if ($userId !== null && $userId !== '') {
            $user->setId($this->pseudonymize((string) $userId));
        }

        $user->setEmail(null);
        $user->setUsername(null);

        $impersonator = $user->getMetadata()['impersonator_username'] ?? null;

        if (is_string($impersonator) && $impersonator !== '') {
            $user->setMetadata('impersonator_username', $this->pseudonymize($impersonator));
        }

        return $user;
    }

    private function pseudonymize(string $value): string
    {
        return substr(hash_hmac('sha256', $value, $this->secret), 0, self::PSEUDONYM_LENGTH);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function sanitizeRequest(array $request): array
    {
        // Cookies always carry the session id and remember-me token: drop them.
        // The query string may embed tokens; it is rarely useful for triage.
        unset($request['cookies'], $request['query_string']);

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = $this->sanitizeHeaders($request['headers']);
        }

        if (isset($request['data'])) {
            $request['data'] = $this->sanitizeValue($request['data']);
        }

        return $request;
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @return array<array-key, mixed>
     */
    private function sanitizeHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::SENSITIVE_HEADERS, true)) {
                $headers[$name] = self::MASK;
            }
        }

        return $headers;
    }

    /**
     * Recursively masks values whose key looks sensitive.
     */
    private function sanitizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $value[$key] = self::MASK;

                continue;
            }

            $value[$key] = $this->sanitizeValue($item);
        }

        return $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        return array_any(self::SENSITIVE_KEYS, fn($needle) => str_contains($normalized, $needle));

    }
}
