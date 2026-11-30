<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Switchyard\Kit\Correlation\CausedListProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The sends page filtered on one cause: the "See them all" of switchyard-kit's "Started" block when a Fluxx step or a
 * Headway execution made many identical calls.
 *
 * @internal
 */
final readonly class SignalboxCausedList implements CausedListProviderInterface
{
    public function __construct(
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function causedListUrl(string $cause): string
    {
        return $this->urls->generate('signalbox_sends', ['cause' => $cause]);
    }
}
