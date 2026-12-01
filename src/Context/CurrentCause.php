<?php

declare(strict_types=1);

namespace Signalbox\Context;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\CurrentWorkProviderInterface;

/**
 * What is causing the current send, asked to the Switchyard products that know it: the API call Tollbooth is
 * serving, the Fluxx step or Headway job running. The first answer wins, and the provider that gave it also
 * names the unit of work the cause belongs to (the run of a Fluxx step), so the sends are grouped by it without
 * reading another product's ids.
 *
 * @internal
 */
final readonly class CurrentCause
{
    /**
     * @param iterable<object> $providers services tagged switchyard.cause_provider
     */
    public function __construct(private iterable $providers = [])
    {
    }

    public function current(): ?string
    {
        return $this->now()[0];
    }

    /**
     * @return array{0: ?string, 1: ?string} the cause and its unit of work, the cause itself when its provider
     *                                       names none
     */
    public function now(): array
    {
        foreach ($this->providers as $provider) {
            if (!$provider instanceof CurrentCauseProviderInterface) {
                continue;
            }

            try {
                $cause = $provider->currentCause();
                if (null === $cause) {
                    continue;
                }
                $work = $provider instanceof CurrentWorkProviderInterface ? $provider->currentWork() : null;
            } catch (\Throwable) {
                continue;
            }

            $cause = mb_substr((string) $cause, 0, 255);

            return [$cause, null === $work ? $cause : mb_substr((string) $work, 0, 255)];
        }

        return [null, null];
    }
}
