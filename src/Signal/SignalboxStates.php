<?php

declare(strict_types=1);

namespace Signalbox\Signal;

use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalState;
use Switchyard\Contracts\Signal\SignalStateProviderInterface;

/**
 * The conditions an alerting product watches, read from the health checks: each partner's failure rate
 * (when it made enough calls to judge), and its credentials when they are in trouble.
 *
 * @internal
 */
final readonly class SignalboxStates implements SignalStateProviderInterface
{
    private const array CREDENTIALS = [
        'health.credentials.refused' => 'The partner refuses the credentials',
        'health.credentials.renewal_failed' => 'Renewing the token fails',
        'health.credentials.expiring' => 'The credentials expire soon',
        'health.credentials.expired' => 'The credentials expired',
    ];

    public function __construct(private HealthChecks $health)
    {
    }

    public function states(): iterable
    {
        foreach ($this->health->all() as $check) {
            if (null === $check->partner) {
                continue;
            }
            $subject = new ObjectReference('signalbox', 'partner', $check->partner);

            if ('failures' === $check->label && 'health.failures.few' !== $check->detail) {
                $rate = (float) ($check->parameters['%rate%'] ?? 0);
                yield new SignalState(SignalboxAlertTypes::FAILURE_RATE, $subject, \sprintf('%s: %s %% of calls failed over 15 minutes', $check->partner, $check->parameters['%rate%'] ?? '0'), ['partner' => $check->partner], $rate);
            }

            if ('credentials' === $check->label && $check->severity() >= 2) {
                $message = self::CREDENTIALS[$check->detail] ?? 'The credentials are in trouble';
                $error = $check->parameters['%error%'] ?? null;
                yield new SignalState(SignalboxAlertTypes::CREDENTIALS, $subject, $check->partner.': '.$message.(null !== $error ? ': '.$error : ''), ['partner' => $check->partner, 'severity' => HealthCheck::CRITICAL === $check->status ? 'critical' : 'warning']);
            }
        }
    }
}
