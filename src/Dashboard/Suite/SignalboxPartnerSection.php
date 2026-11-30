<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\SuiteHealth;
use Switchyard\Contracts\Partner\PartnerFact;
use Switchyard\Contracts\Partner\PartnerIssue;
use Switchyard\Contracts\Partner\PartnerSection;
use Switchyard\Contracts\Partner\PartnerSectionProviderInterface;
use Switchyard\Contracts\Partner\PartnerTone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Signalbox's "Outbound calls" section on the suite's partner page: for each partner client and file
 * partner behind the key, its calls or drops, its credentials and its open problems. A few queries per
 * name, no call to the partner.
 *
 * @internal
 */
final readonly class SignalboxPartnerSection implements PartnerSectionProviderInterface
{
    private const int ISSUES = 5;

    /**
     * @param array<string, string>      $clients partner client name => partner key
     * @param array<string, string>      $files   file partner name => partner key
     * @param array<string, string|null> $expires file partner name => date its credentials expire
     */
    public function __construct(
        private Board $board,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private array $clients = [],
        private array $files = [],
        private array $expires = [],
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function partnerKeys(): iterable
    {
        return array_values(array_unique([...array_values($this->clients), ...array_values($this->files)]));
    }

    public function section(string $partnerKey): ?PartnerSection
    {
        $clients = array_keys(array_filter($this->clients, static fn (string $key): bool => $key === $partnerKey));
        $files = array_keys(array_filter($this->files, static fn (string $key): bool => $key === $partnerKey));
        if ([] === $clients && [] === $files) {
            return null;
        }

        $now = new \DateTimeImmutable();
        $several = \count($clients) + \count($files) > 1;
        $facts = [];
        $issues = [];
        $tones = [];
        $trend = null;

        foreach ($clients as $name) {
            $row = $this->board->row($name, $now);
            $label = static fn (string $text): string => $several ? $name.' · '.$text : $text;
            $calls = self::int($row['calls'] ?? 0);
            $failures = self::int($row['failures'] ?? 0);
            $rate = \is_float($row['rate'] ?? null) ? $row['rate'] : null;
            $auth = \is_array($row['auth'] ?? null) ? $row['auth'] : [];
            $state = \is_string($auth['state'] ?? null) ? $auth['state'] : 'unknown';

            $facts[] = new PartnerFact($label($this->trans('partner_section.calls')), 0 === $calls
                ? $this->trans('partner_section.no_calls')
                : $this->trans('partner_section.calls_value', ['%calls%' => $calls, '%failures%' => $failures, '%rate%' => number_format(100 * ($rate ?? 0.0), 1)]),
                $this->urls->generate('signalbox_sends', ['partner' => $name]));
            $facts[] = new PartnerFact($label($this->trans('partner_section.credentials')), $this->trans('auth.state.'.$state));

            $tones[] = match (true) {
                0 === $calls => PartnerTone::Neutral,
                null !== $rate && $rate >= 0.2 => PartnerTone::Critical,
                null !== $rate && $rate >= 0.05 => PartnerTone::Warning,
                default => PartnerTone::Ok,
            };
            $authTone = match ($auth['tone'] ?? null) {
                'bad' => PartnerTone::Critical,
                'warning' => PartnerTone::Warning,
                default => null,
            };
            if (null !== $authTone) {
                $tones[] = $authTone;
                $issues[] = new PartnerIssue($name.' · '.$this->trans('partner_section.auth.'.$state, ['%date%' => self::date($auth['expires_at'] ?? null)]), $authTone, $this->urls->generate('signalbox_partner', ['name' => $name]));
            }

            foreach ($this->board->problems(['partner' => $name, 'state' => 'open'], $now) as $problem) {
                $issues[] = $this->issue($problem, $tones);
            }

            if (\is_array($row['sparkline'] ?? null)) {
                foreach (array_values($row['sparkline']) as $i => $count) {
                    $trend[$i] = ($trend[$i] ?? 0) + self::int($count);
                }
            }
        }

        foreach ($files as $name) {
            $figures = $this->board->files($name, $now);
            $label = static fn (string $text): string => $several ? $name.' · '.$text : $text;
            $facts[] = new PartnerFact($label($this->trans('partner_section.files')), $this->trans('partner_section.files_value', ['%operations%' => $figures['operations'], '%failures%' => $figures['failures']]), $this->urls->generate('signalbox_sends', ['partner' => $name, 'channel' => 'file']));
            $facts[] = new PartnerFact($label($this->trans('partner_section.last_drop')), null === $figures['last'] ? $this->trans('partner_section.never') : $figures['last']->format('Y-m-d H:i'));

            $tones[] = 0 === $figures['operations'] ? PartnerTone::Neutral : (0 === $figures['failures'] ? PartnerTone::Ok : PartnerTone::Warning);
            $expiry = $this->expiry($this->expires[$name] ?? null, $now);
            if (null !== $expiry) {
                $tones[] = $expiry[0];
                $issues[] = new PartnerIssue($name.' · '.$expiry[1], $expiry[0], SuiteHealth::url($this->urls));
            }
            foreach ($this->board->problems(['partner' => $name, 'state' => 'open'], $now) as $problem) {
                $issues[] = $this->issue($problem, $tones);
            }
        }

        usort($issues, static fn (PartnerIssue $a, PartnerIssue $b): int => $b->tone->rank() <=> $a->tone->rank());

        return new PartnerSection(
            $this->trans('partner_section.title'),
            PartnerTone::worst($tones),
            \array_slice($facts, 0, 6),
            \array_slice($issues, 0, self::ISSUES),
            1 === \count($clients) && [] === $files ? $this->urls->generate('signalbox_partner', ['name' => $clients[0]]) : $this->urls->generate('signalbox_sends', ['partner' => $clients[0] ?? $files[0]]),
            null !== $trend ? array_values($trend) : null,
        );
    }

    /**
     * @param array<string, mixed> $problem
     * @param list<PartnerTone>    $tones
     */
    private function issue(array $problem, array &$tones): PartnerIssue
    {
        $tone = 'auth' === ($problem['category'] ?? null) ? PartnerTone::Critical : PartnerTone::Warning;
        $tones[] = $tone;
        $where = trim((\is_string($problem['method'] ?? null) ? $problem['method'] : '').' '.(\is_string($problem['endpoint'] ?? null) ? $problem['endpoint'] : ''));
        $message = \is_string($problem['message'] ?? null) ? $problem['message'] : $this->trans('category.'.(\is_string($problem['category'] ?? null) ? $problem['category'] : 'unexpected_response'));

        return new PartnerIssue(
            $this->trans('partner_section.problem', ['%partner%' => \is_string($problem['partner'] ?? null) ? $problem['partner'] : '', '%where%' => $where, '%message%' => mb_strimwidth($message, 0, 120, '…'), '%count%' => self::int($problem['occurrences'] ?? 1)]),
            $tone,
            $this->urls->generate('signalbox_problem', ['id' => \is_string($problem['id'] ?? null) ? $problem['id'] : '']),
            ($problem['first_seen'] ?? null) instanceof \DateTimeImmutable ? $problem['first_seen'] : null,
        );
    }

    /**
     * @return array{PartnerTone, string}|null
     */
    private function expiry(?string $expiresAt, \DateTimeImmutable $now): ?array
    {
        if (null === $expiresAt) {
            return null;
        }
        $expires = new \DateTimeImmutable($expiresAt);
        $days = (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400);

        return match (true) {
            $days < 0 => [PartnerTone::Critical, $this->trans('partner_section.auth.expired', ['%date%' => $expires->format('Y-m-d')])],
            $days < 30 => [$days < 7 ? PartnerTone::Critical : PartnerTone::Warning, $this->trans('partner_section.auth.expiring', ['%date%' => $expires->format('Y-m-d')])],
            default => null,
        };
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'signalbox');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function date(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : '';
    }
}
