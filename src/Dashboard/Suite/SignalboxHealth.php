<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Signalbox\Health\HealthCheck as SignalboxCheck;
use Signalbox\Health\HealthChecks;
use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\HealthStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
final readonly class SignalboxHealth implements HealthCheckProviderInterface
{
    public function __construct(
        private HealthChecks $checks,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function checks(): iterable
    {
        foreach ($this->checks->all() as $check) {
            $label = $this->translator->trans('health.'.$check->label.'.label', [], 'signalbox');
            yield new HealthCheck(
                $check->id,
                null !== $check->partner ? $check->partner.' · '.$label : $label,
                match ($check->status) {
                    SignalboxCheck::CRITICAL => HealthStatus::Critical,
                    SignalboxCheck::WARNING => HealthStatus::Warning,
                    SignalboxCheck::INFO => HealthStatus::Info,
                    default => HealthStatus::Ok,
                },
                $this->translator->trans($check->detail, $check->parameters, 'signalbox'),
                // A partner's check leads to its page; the others have no screen of their own.
                null !== $check->partner ? $this->urls->generate('signalbox_partner', ['name' => $check->partner]) : null,
            );
        }
    }
}
