<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Signalbox's objects for the other products: a partner, a problem, a send, and the ends of its links, a client
 * ("signalbox:client:<name>") and a file channel ("signalbox:channel:<name>"), which come from the configuration.
 *
 * @internal
 */
final readonly class SignalboxReferences implements ObjectReferenceResolverInterface
{
    /**
     * @param list<string> $clients the client names
     * @param list<string> $files   the file channel names
     */
    public function __construct(
        private UrlGeneratorInterface $urls,
        private array $clients = [],
        private array $files = [],
    ) {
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
            'client' => \in_array($reference->id, $this->clients, true)
                ? new ResolvedReference($reference, $this->urls->generate('signalbox_partner', ['name' => $reference->id]), 'Signalbox · '.$reference->id)
                : null,
            'channel' => \in_array($reference->id, $this->files, true)
                ? new ResolvedReference($reference, $this->urls->generate('signalbox_sends', ['channel' => 'file', 'partner' => $reference->id]), 'Signalbox · files '.$reference->id)
                : null,
            default => null,
        };
    }
}
