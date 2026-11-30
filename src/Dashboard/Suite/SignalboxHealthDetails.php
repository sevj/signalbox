<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Signalbox\Http\PartnerRegistry;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What Signalbox's block of the suite's general page shows next to its checks: how many partners it calls.
 * Signalbox has no HTTP probe.
 *
 * @internal
 */
final readonly class SignalboxHealthDetails implements ProductHealthDetailsProviderInterface
{
    /**
     * @param array<string, mixed> $filePartners the file partners, by name
     */
    public function __construct(
        private PartnerRegistry $partners,
        private TranslatorInterface $translator,
        private array $filePartners = [],
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function headline(): array
    {
        return [$this->translator->trans('health.headline.partners', ['%count%' => \count($this->partners->names()) + \count($this->filePartners)], 'signalbox')];
    }

    public function facts(): array
    {
        return [];
    }

    public function probes(): array
    {
        return [];
    }
}
