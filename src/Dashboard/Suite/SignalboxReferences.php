<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Links to Signalbox's objects from the other products: "signalbox:partner:crm",
 * "signalbox:problem:<id>", "signalbox:send:<id>".
 *
 * @internal
 */
final readonly class SignalboxReferences implements ObjectReferenceResolverInterface
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        if ('signalbox' !== $reference->product) {
            return null;
        }

        return match ($reference->type) {
            'partner' => new ResolvedReference($reference, $this->urls->generate('signalbox_partner', ['name' => $reference->id]), $reference->id),
            'problem' => new ResolvedReference($reference, $this->urls->generate('signalbox_problem', ['id' => $reference->id]), 'problem '.substr($reference->id, -8)),
            'send' => new ResolvedReference($reference, $this->urls->generate('signalbox_send', ['id' => $reference->id]), 'send '.substr($reference->id, -8)),
            default => null,
        };
    }
}
