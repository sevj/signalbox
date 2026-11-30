<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\Tables;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Search\SearchProviderInterface;
use Switchyard\Kit\Search\SearchQuery;
use Switchyard\Kit\Search\SearchResult;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ctrl K: partners by name, open problems by code or message, and sends by request id or tag value
 * ("10482" finds the calls tagged with that order).
 *
 * @internal
 */
final readonly class SignalboxSearch implements SearchProviderInterface
{
    public function __construct(
        private Connection $connection,
        private PartnerRegistry $partners,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function search(SearchQuery $query): iterable
    {
        $text = mb_strtolower(trim($query->text));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $text).'%';
        $found = 0;

        foreach ($this->partners->names() as $name) {
            if (str_contains($name, $text) && $found++ < $query->limit) {
                yield new SearchResult($this->label('search.partner'), $name, $this->urls->generate('signalbox_partner', ['name' => $name]), parse_url($this->partners->settings($name)['base_uri'], \PHP_URL_HOST) ?: null);
            }
        }

        if ($query->expired()) {
            return;
        }

        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, partner, status, error_code, last_message, endpoint FROM '.$this->tables->problem.' WHERE open_key IS NOT NULL AND (LOWER(error_code) LIKE ? OR LOWER(last_message) LIKE ? OR LOWER(endpoint) LIKE ?) ORDER BY last_seen DESC',
            [$like, $like, $like],
        ) as $problem) {
            if ($found++ >= $query->limit) {
                return;
            }
            yield new SearchResult($this->label('search.problem'), \sprintf('%s · %s %s', self::s($problem['partner']), self::s($problem['status']), self::s($problem['error_code'])), $this->urls->generate('signalbox_problem', ['id' => $problem['id']]), \is_string($problem['last_message']) ? mb_substr($problem['last_message'], 0, 90) : null, Tone::Bad);
        }

        if (mb_strlen($text) < 4) {
            return;
        }

        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, partner, method, url, status, category, sent_at FROM '.$this->tables->send.' WHERE request_id = ? OR LOWER('.Tables::text($this->connection->getDatabasePlatform(), 'tags').') LIKE ? ORDER BY sent_at DESC, id DESC',
            [$text, $like],
        ) as $send) {
            if ($found++ >= $query->limit) {
                return;
            }
            yield new SearchResult($this->label('search.send'), \sprintf('%s %s %s', self::s($send['partner']), self::s($send['method']), parse_url(\is_string($send['url']) ? $send['url'] : '', \PHP_URL_PATH) ?: ''), $this->urls->generate('signalbox_send', ['id' => $send['id']]), \sprintf('%s · %s', self::s($send['status'] ?? '—'), self::s($send['sent_at'])), null === $send['category'] ? Tone::Ok : Tone::Bad);
        }
    }

    private function label(string $key): string
    {
        return $this->translator->trans($key, [], 'signalbox');
    }

    private static function s(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
