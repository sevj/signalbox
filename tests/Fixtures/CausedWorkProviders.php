<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

/**
 * The services tagged switchyard.caused_facts_provider and switchyard.object_section_provider, as the suite's
 * activity page and an object's page read them.
 */
final readonly class CausedWorkProviders
{
    /**
     * @param iterable<object> $facts
     * @param iterable<object> $sections
     */
    public function __construct(public iterable $facts, public iterable $sections)
    {
    }
}
