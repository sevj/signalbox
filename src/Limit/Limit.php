<?php

declare(strict_types=1);

namespace Signalbox\Limit;

/**
 * One limit of a client: so many calls per window, such as "60/minute" or "100/10 seconds". The syntax is
 * Tollbooth's (copied: Signalbox does not depend on Tollbooth).
 */
final readonly class Limit
{
    private const string PATTERN = '~^\s*(\d+)\s*/\s*(\d+)?\s*(s|sec|seconds?|m|min|minutes?|h|hours?|d|days?)\s*$~i';
    private const array UNITS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];
    private const array NAMES = ['s' => 'second', 'm' => 'minute', 'h' => 'hour', 'd' => 'day'];

    public function __construct(
        public string $name,
        public int $limit,
        public int $window,
        public string $spec,
    ) {
    }

    public static function parse(string $spec): self
    {
        if (1 !== preg_match(self::PATTERN, $spec, $matches) || (int) $matches[1] < 1) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a limit. Write it as "<count>/<interval>", for instance "60/minute", "100/10 seconds" or "10000/day".', $spec));
        }

        $unit = strtolower($matches[3][0]);
        $count = '' === $matches[2] ? 1 : (int) $matches[2];
        if ($count < 1) {
            throw new \InvalidArgumentException(\sprintf('The interval of the limit "%s" must be at least one %s.', $spec, self::NAMES[$unit]));
        }

        return new self(1 === $count ? self::NAMES[$unit] : $count.$unit, (int) $matches[1], $count * self::UNITS[$unit], trim($spec));
    }

    /**
     * @param list<string> $specs
     *
     * @return list<self>
     */
    public static function parseAll(array $specs): array
    {
        $limits = [];
        foreach ($specs as $spec) {
            $limit = self::parse($spec);
            if (isset($limits[$limit->name])) {
                throw new \InvalidArgumentException(\sprintf('Two limits are counted per %s ("%s" and "%s"): keep one.', $limit->name, $limits[$limit->name]->spec, $spec));
            }
            $limits[$limit->name] = $limit;
        }

        return array_values($limits);
    }

    /**
     * The limit as Symfony's fixed window counts it: "60" per "60 seconds".
     *
     * @return array{policy: string, limit: int, interval: string}
     */
    public function rateLimiterConfig(): array
    {
        return ['policy' => 'fixed_window', 'limit' => $this->limit, 'interval' => $this->window.' seconds'];
    }
}
