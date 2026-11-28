<?php

declare(strict_types=1);

namespace Signalbox\Context;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Tags what the application sends inside a block of code, so the sends can be found later by them:
 *
 *     $sendContext->tagged(['order' => '10482'], fn () => $this->carrier->ship($order));
 *
 * One request can also be tagged with the `signalbox_tags` option of a partner client.
 */
final class SendContext implements ResetInterface
{
    private const int MAX_VALUE = 120;

    /** @var list<array<string, string>> */
    private array $stack = [];

    /**
     * @template T
     *
     * @param array<string, scalar|\Stringable> $tags
     * @param callable(): T                     $work
     *
     * @return T
     */
    public function tagged(array $tags, callable $work): mixed
    {
        $this->stack[] = self::normalize($tags);

        try {
            return $work();
        } finally {
            array_pop($this->stack);
        }
    }

    /**
     * The tags in force now, inner blocks winning over outer ones.
     *
     * @return array<string, string>
     */
    public function current(): array
    {
        return array_merge([], ...$this->stack);
    }

    public function reset(): void
    {
        $this->stack = [];
    }

    /**
     * @param array<mixed> $tags
     *
     * @return array<string, string>
     */
    public static function normalize(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $key => $value) {
            if (!\is_string($key) || '' === $key || (!\is_scalar($value) && !$value instanceof \Stringable)) {
                continue;
            }
            $value = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $normalized[mb_substr($key, 0, 64)] = mb_substr($value, 0, self::MAX_VALUE);
        }

        return $normalized;
    }
}
