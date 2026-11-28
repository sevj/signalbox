<?php

declare(strict_types=1);

namespace Signalbox\Context;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;

/**
 * What is causing the current send, asked to the Switchyard products that know it: the API call
 * Tollbooth is serving, the Fluxx step or Headway job running. The first answer wins.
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
        foreach ($this->providers as $provider) {
            if (!$provider instanceof CurrentCauseProviderInterface) {
                continue;
            }

            try {
                $cause = $provider->currentCause();
            } catch (\Throwable) {
                continue;
            }

            if (null !== $cause) {
                return mb_substr((string) $cause, 0, 255);
            }
        }

        return null;
    }
}
