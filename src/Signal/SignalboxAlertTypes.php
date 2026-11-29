<?php

declare(strict_types=1);

namespace Signalbox\Signal;

use Signalbox\Error\Category;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Switchyard\Contracts\Signal\AlertAttribute;
use Switchyard\Contracts\Signal\AlertType;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Switchyard\Contracts\Signal\Measure;
use Switchyard\Contracts\Signal\Severity;
use Switchyard\Contracts\Signal\SignalKind;

/**
 * What Signalbox can alert on: a problem opening, a partner's failure rate, a partner's credentials.
 *
 * @internal
 */
final readonly class SignalboxAlertTypes implements AlertTypeProviderInterface
{
    public const string FAILURE_RATE = 'signalbox.partner.failure_rate';
    public const string CREDENTIALS = 'signalbox.partner.credentials';

    public function __construct(private PartnerRegistry $partners)
    {
    }

    public function alertTypes(): array
    {
        $partner = new AlertAttribute('partner', 'alert.attribute.partner', $this->partners->names());
        $category = new AlertAttribute('category', 'alert.attribute.category', array_map(static fn (Category $c): string => $c->value, Category::cases()));

        return [
            new AlertType(DbalSendLog::PROBLEM_OPENED, SignalKind::Event, 'alert.problem_opened', 'signalbox', [$partner, $category], suggestedSeverity: Severity::Warning),
            new AlertType(self::FAILURE_RATE, SignalKind::State, 'alert.failure_rate', 'signalbox', [$partner], new Measure('%', true, 20.0), Severity::Warning),
            new AlertType(self::CREDENTIALS, SignalKind::State, 'alert.credentials', 'signalbox', [$partner], suggestedSeverity: Severity::Critical),
        ];
    }
}
