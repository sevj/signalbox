<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

/**
 * The services tagged switchyard.caused_objects_provider, as the suite's "caused" block reads them.
 */
final readonly class CausedProviders
{
    /**
     * @param iterable<object> $providers
     */
    public function __construct(public iterable $providers)
    {
    }
}
