<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Dashboard\ApiNames;
use Signalbox\Error\Category;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Signalbox's objects for the other products: a partner, a problem, a send, and the ends of its links, a client
 * ("signalbox:client:<name>") and a file channel ("signalbox:channel:<name>"), which come from the configuration.
 *
 * A send is named from its row of the send log, read by its key ("loopline · PUT /stock/{sku} · 200"): what the
 * sends list already shows, the endpoint as Signalbox keeps it (redacted), never a recipient, a subject or a body.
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
        private ?Connection $connection = null,
        private ?TranslatorInterface $translator = null,
        private Tables $tables = new Tables(),
        private ?ApiNames $names = null,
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
            'send' => new ResolvedReference($reference, $this->urls->generate('signalbox_send', ['id' => $reference->id]), $this->sendLabel($reference->id) ?? 'send '.substr($reference->id, -8)),
            'client' => \in_array($reference->id, $this->clients, true)
                ? new ResolvedReference($reference, $this->urls->generate('signalbox_partner', ['name' => $reference->id]), 'Signalbox · '.$reference->id)
                : null,
            'channel' => \in_array($reference->id, $this->files, true)
                ? new ResolvedReference($reference, $this->urls->generate('signalbox_sends', ['channel' => 'file', 'partner' => $reference->id]), 'Signalbox · files '.$reference->id)
                : null,
            default => null,
        };
    }

    /**
     * Null when the send is gone (purged by the retention) or the log cannot be read: the short id stands in.
     */
    private function sendLabel(string $id): ?string
    {
        if (null === $this->connection) {
            return null;
        }

        try {
            $row = $this->connection->fetchAssociative(
                \sprintf('SELECT partner, channel, method, endpoint, status, category, error_code FROM %s WHERE id = ?', $this->tables->send),
                [$id],
            );
        } catch (\Throwable) {
            return null;
        }
        if (false === $row) {
            return null;
        }

        $channel = self::text($row['channel']);
        $endpoint = mb_strimwidth(self::text($row['endpoint']), 0, 80, '…');
        // The partner by its name ("Wholesale portal"), as on Signalbox's own screens, its key without a name.
        $parts = [$this->names?->of(self::text($row['partner']))['title'] ?? self::text($row['partner'])];
        $parts[] = match ($channel) {
            'http', 'file' => self::text($row['method']).' '.$endpoint,
            // A mail's endpoint is its template, or "mail" without one; a message's is its channel.
            default => $this->trans('channel.'.$channel).($endpoint !== $channel ? ' · '.$endpoint : ''),
        };

        $category = Category::tryFrom(self::text($row['category']));
        if (Category::Quota === $category && Send::HELD === $row['error_code']) {
            $parts[] = $this->trans('send.label.held');
        } elseif (is_numeric($row['status'])) {
            $parts[] = (string) $row['status'];
        } elseif (null !== $category) {
            $parts[] = $this->trans('category.'.$category->value);
        }

        return implode(' · ', $parts);
    }

    private function trans(string $key): string
    {
        return null === $this->translator ? $key : $this->translator->trans($key, [], 'signalbox');
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
