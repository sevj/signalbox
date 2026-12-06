<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Home;

use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\SuiteHealth;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\Send;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Switchyard\Ui\Chart\DayPulse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads Signalbox's day for its home page: the open problems with the partners and the critical checks (an access
 * that expired, a token that no longer renews); the sends of the day grouped by hour in one query; the sends still
 * waiting for the partner's answer, then the latest, in two.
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

    public function current(?\DateTimeImmutable $now = null): HomeStatusView
    {
        $now ??= new \DateTimeImmutable();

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

        $day = $this->board->day(DayPulse::startOfDay($now));

        return HomeStatusView::of(
            $problems,
            DayPulse::fromUtcHours($now, $day['hours']),
            $day['awaiting'],
            [] !== $this->partners->names(),
            array_map(fn (array $send): HomeRowView => $this->row($send, $now), $this->board->goingOn(DayPulse::startOfDay($now), HomeStatusView::LINES)),
        );
    }

    /**
     * @param array<string, mixed> $send a row of the send log, as the board reads it
     */
    private function row(array $send, \DateTimeImmutable $now): HomeRowView
    {
        $channel = self::str($send['channel']);
        $status = \is_int($send['status']) ? (string) $send['status'] : null;
        $what = array_filter([
            'http' === $channel ? trim(self::str($send['method']).' '.self::str($send['endpoint'])) : $this->translator->trans('channel.'.$channel, [], 'signalbox').' · '.self::str($send['endpoint']),
            Send::HELD === $send['code'] ? $this->translator->trans('home.now.held', [], 'signalbox') : $status,
            OutcomeStatus::Progress->value === $send['outcome'] ? $this->translator->trans('outcome.summary.progress', [], 'signalbox') : null,
        ], static fn (?string $part): bool => null !== $part && '' !== $part);

        return new HomeRowView(
            self::str($send['partner']),
            implode(' · ', $what),
            $send['sent_at'] instanceof \DateTimeImmutable ? $send['sent_at']->setTimezone($now->getTimezone()) : $now,
            $this->urls->generate('signalbox_send', ['id' => self::str($send['id'])]),
            self::tone($send),
        );
    }

    /**
     * The tones of the sends screen's status badges; an answer still in progress is a send going on.
     *
     * @param array<string, mixed> $send
     */
    private static function tone(array $send): string
    {
        return match (true) {
            OutcomeStatus::Progress->value === $send['outcome'] => 'running',
            null === $send['category'] => 'ok',
            Send::HELD === $send['code'] => 'off',
            'rejected' === $send['category'] => 'info',
            !\is_int($send['status']) || $send['status'] >= 500 || 'auth' === $send['category'] => 'bad',
            default => 'warning',
        };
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
