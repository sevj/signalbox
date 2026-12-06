<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\Outbound;
use Signalbox\Log\Tables;
use Switchyard\Kit\Navigation\NavigationProviderInterface;
use Switchyard\Kit\Navigation\NavItem;
use Switchyard\Kit\Navigation\NavSection;
use Switchyard\Kit\Navigation\Tone;

/**
 * @internal
 */
final readonly class SignalboxNavigation implements NavigationProviderInterface
{
    /**
     * @param Outbound|null $outbound        the file channels (signalbox.files): the outbound screen shows when there is one, with its late answers
     * @param bool          $messageChannels whether Signalbox watches mails or SMS: the blocked addresses only show then, or when some are blocked
     */
    public function __construct(
        private Connection $connection,
        private ?Outbound $outbound = null,
        private bool $messageChannels = true,
        private readonly Tables $tables = new Tables(),
        private ?Board $board = null,
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function sections(): array
    {
        try {
            if (null !== $this->board) {
                $open = $this->board->openProblemCount();
            } else {
                $open = $this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->problem.' WHERE open_key IS NOT NULL');
                $open = is_numeric($open) ? (int) $open : 0;
            }
            $blocked = $this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->blocked);
            $blocked = is_numeric($blocked) ? (int) $blocked : 0;
            $late = $this->outbound?->late(new \DateTimeImmutable()) ?? 0;
        } catch (\Throwable) {
            $open = 0;
            $blocked = 0;
            $late = 0;
        }

        return [
            new NavSection([
                new NavItem('nav.home', 'signalbox_home', icon: 'grid', domain: 'signalbox'),
                new NavItem('nav.partners', 'signalbox_partners', icon: 'swap', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_partner')),
                ...(null === $this->outbound || [] === $this->outbound->names() ? [] : [new NavItem('nav.outbound', 'signalbox_outbound', icon: 'external', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_outbound'), counter: $late > 0 ? $late : null, counterTone: Tone::Bad)]),
                new NavItem('nav.callers', 'signalbox_callers', icon: 'users', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_callers')),
                new NavItem('nav.problems', 'signalbox_problems', icon: 'alert', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_problem'), counter: $open > 0 ? $open : null, counterTone: Tone::Bad),
                new NavItem('nav.sends', 'signalbox_sends', icon: 'list', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_send')),
                ...(!$this->messageChannels && 0 === $blocked ? [] : [new NavItem('nav.blocked', 'signalbox_blocked', icon: 'lock', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_blocked'), counter: $blocked > 0 ? $blocked : null)]),
            ]),
        ];
    }
}
