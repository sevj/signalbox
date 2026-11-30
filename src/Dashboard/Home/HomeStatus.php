<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Home;

use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\SuiteHealth;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerRegistry;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads what Signalbox's home page says: the open problems with the partners and the critical checks (an access
 * that expired, a token that no longer renews); else the last send that went through.
 *
 * A problem is open until its partner answers again: a resolved one is on the problems screen only.
 *
 * @internal
 */
final readonly class HomeStatus
{
    private const int DETAIL_WIDTH = 120;

    public function __construct(
        private Board $board,
        private PartnerRegistry $partners,
        private HealthChecks $health,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function current(): HomeStatusView
    {
        $now = new \DateTimeImmutable();

        $problems = [];
        foreach ($this->board->problems(['state' => 'open'], $now) as $row) {
            $where = trim(implode(' ', array_filter([\is_string($row['method']) ? $row['method'] : null, \is_string($row['endpoint']) ? $row['endpoint'] : null])));
            // Without a message from the partner, its HTTP status still says what failed.
            $message = match (true) {
                \is_string($row['message']) && '' !== $row['message'] => $row['message'],
                \is_int($row['status']) => 'HTTP '.$row['status'],
                default => null,
            };
            $problems[] = new HomeProblemView(
                self::str($row['partner']),
                $this->short(implode(' · ', array_filter([$where, $message]))),
                $row['first_seen'] instanceof \DateTimeImmutable ? $row['first_seen'] : $now,
                $this->urls->generate('signalbox_problem', ['id' => self::str($row['id'])]),
                $this->urls->generate('signalbox_problems', ['state' => 'open']),
            );
        }
        foreach ($this->health->all() as $check) {
            if (HealthCheck::CRITICAL !== $check->status) {
                continue;
            }
            $label = ucfirst($this->translator->trans('health.'.$check->label.'.label', [], 'signalbox'));
            $problems[] = new HomeProblemView(
                null === $check->partner ? $label : $check->partner.' · '.$label,
                $this->short($this->translator->trans($check->detail, $check->parameters, 'signalbox')),
                $now,
                null === $check->partner ? SuiteHealth::url($this->urls) : $this->urls->generate('signalbox_partner', ['name' => $check->partner]),
                SuiteHealth::url($this->urls),
            );
        }

        $last = null;
        if ([] === $problems) {
            $send = $this->board->sends(['result' => 'succeeded'], 1)[0] ?? null;
            if (null !== $send && $send['sent_at'] instanceof \DateTimeImmutable) {
                $last = ['id' => self::str($send['id']), 'partner' => self::str($send['partner']), 'at' => $send['sent_at']];
            }
        }

        return HomeStatusView::of($problems, $last, [] !== $this->partners->names());
    }

    private static function str(mixed $value): string
    {
        return \is_string($value) || \is_int($value) ? (string) $value : '';
    }

    private function short(string $text): ?string
    {
        return '' === $text ? null : mb_strimwidth($text, 0, self::DETAIL_WIDTH, '…');
    }
}
