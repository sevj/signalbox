<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Log\MessageTable;
use Signalbox\Log\ProblemTable;
use Switchyard\Kit\Navigation\NavigationProviderInterface;
use Switchyard\Kit\Navigation\NavItem;
use Switchyard\Kit\Navigation\NavSection;
use Switchyard\Kit\Navigation\Tone;

/**
 * @internal
 */
final readonly class SignalboxNavigation implements NavigationProviderInterface
{
    public function __construct(
        private Connection $connection,
        private HealthChecks $health,
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function sections(): array
    {
        try {
            $open = $this->connection->fetchOne('SELECT COUNT(*) FROM '.ProblemTable::NAME.' WHERE open_key IS NOT NULL');
            $open = is_numeric($open) ? (int) $open : 0;
            $blocked = $this->connection->fetchOne('SELECT COUNT(*) FROM '.MessageTable::BLOCKED);
            $blocked = is_numeric($blocked) ? (int) $blocked : 0;
            $checks = array_filter($this->health->all(), static fn (HealthCheck $check): bool => $check->severity() >= 2);
        } catch (\Throwable) {
            $open = 0;
            $blocked = 0;
            $checks = [];
        }
        $critical = [] !== array_filter($checks, static fn (HealthCheck $check): bool => HealthCheck::CRITICAL === $check->status);

        return [
            new NavSection([
                new NavItem('nav.home', 'signalbox_home', icon: 'grid', domain: 'signalbox'),
                new NavItem('nav.partners', 'signalbox_partners', icon: 'swap', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_partner')),
                new NavItem('nav.problems', 'signalbox_problems', icon: 'alert', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_problem'), counter: $open > 0 ? $open : null, counterTone: Tone::Bad),
                new NavItem('nav.sends', 'signalbox_sends', icon: 'list', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_send')),
                new NavItem('nav.blocked', 'signalbox_blocked', icon: 'lock', domain: 'signalbox', active: static fn (string $route): bool => str_starts_with($route, 'signalbox_blocked'), counter: $blocked > 0 ? $blocked : null),
            ]),
            new NavSection([
                new NavItem('nav.health', 'signalbox_health', icon: 'pulse', domain: 'signalbox', counter: [] !== $checks ? \count($checks) : null, counterTone: $critical ? Tone::Bad : Tone::Warning),
            ]),
        ];
    }
}
