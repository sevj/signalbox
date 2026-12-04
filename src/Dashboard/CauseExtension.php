<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Kit\Reference\ReferencePreload;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `signalbox_cause(cause)`: what caused a send, as shown on screen: the product, a label and a link
 * when the product that owns the cause can resolve it.
 *
 * @internal
 */
final class CauseExtension extends AbstractExtension
{
    /** @var array<string, array{product: string, label: string, url: ?string, token: bool, state: array{label: string, tone: string}|null}> */
    private array $resolved = [];

    /**
     * @param iterable<object> $resolvers services tagged switchyard.reference_resolver
     */
    public function __construct(private readonly iterable $resolvers = [])
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('signalbox_cause', $this->cause(...))];
    }

    /**
     * Has the products read together the causes a list is about to show, whatever level of the rows they are at.
     *
     * @param array<array-key, mixed> $rows sends, problems or groups of sends
     */
    public function preload(array $rows): void
    {
        $causes = [];
        foreach ($rows as $row) {
            if ($row instanceof SendGroup) {
                $causes[] = $row->work;
                foreach ($row->items as $item) {
                    array_push($causes, $item->work, $item->cause);
                }
            }
        }
        array_walk_recursive($rows, static function (mixed $value, int|string $key) use (&$causes): void {
            if (\is_string($value) && \in_array($key, ['cause', 'work', 'top_cause'], true)) {
                $causes[] = $value;
            }
        });
        ReferencePreload::into($this->resolvers, $causes);
    }

    /**
     * @return array{product: string, label: string, url: ?string, token: bool, state: array{label: string, tone: string}|null}|null
     */
    public function cause(?string $cause): ?array
    {
        if (null === $cause || '' === $cause) {
            return null;
        }

        return $this->resolved[$cause] ??= $this->resolve($cause);
    }

    /**
     * @return array{product: string, label: string, url: ?string, token: bool, state: array{label: string, tone: string}|null}
     */
    private function resolve(string $cause): array
    {
        try {
            $reference = ObjectReference::fromString($cause);
        } catch (\InvalidArgumentException) {
            return ['product' => '', 'label' => $cause, 'url' => null, 'token' => false, 'state' => null];
        }

        if ('signalbox' === $reference->product && 'token' === $reference->type) {
            return ['product' => 'signalbox', 'label' => $reference->id, 'url' => null, 'token' => true, 'state' => null];
        }

        foreach ($this->resolvers as $resolver) {
            if (!$resolver instanceof ObjectReferenceResolverInterface) {
                continue;
            }
            try {
                $resolved = $resolver->resolve($reference);
            } catch (\Throwable) {
                continue;
            }
            if (null !== $resolved) {
                // Resolvers often start their label with the product's name, which the mark already shows.
                $label = preg_replace('/^'.preg_quote($reference->product, '/').'\s*·\s*/i', '', $resolved->label) ?? $resolved->label;

                return ['product' => $reference->product, 'label' => '' !== $label ? $label : $resolved->label, 'url' => $resolved->url, 'token' => false, 'state' => null !== $resolved->state ? ['label' => $resolved->state->label, 'tone' => $resolved->state->tone->value] : null];
            }
        }

        return ['product' => $reference->product, 'label' => $reference->type.' '.$reference->id, 'url' => null, 'token' => false, 'state' => null];
    }
}
