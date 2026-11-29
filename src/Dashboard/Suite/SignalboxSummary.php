<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Signalbox\Dashboard\Board;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Summary\ProductSummary;
use Switchyard\Kit\Summary\ProductSummaryProviderInterface;
use Switchyard\Kit\Summary\SummaryFigure;
use Switchyard\Kit\Summary\SummaryLine;
use Switchyard\Ui\Twig\Format;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Signalbox's card on the suite overview: calls and failures over the last hour, open problems, and
 * the open problems themselves.
 *
 * @internal
 */
final readonly class SignalboxSummary implements ProductSummaryProviderInterface
{
    public function __construct(
        private Board $board,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function summary(): ProductSummary
    {
        $now = new \DateTimeImmutable();
        $partners = $this->board->partners($now);
        $figures = $this->board->figures($partners, $now);
        $t = fn (string $key, array $parameters = []): string => $this->translator->trans($key, $parameters, 'signalbox');

        $lines = [];
        foreach (\array_slice($this->board->problems(['state' => 'open'], $now), 0, 3) as $problem) {
            $lines[] = new SummaryLine(
                \sprintf('%s · %s%s · %s', self::s($problem['partner']), self::s($problem['status'] ?? $t('problems.no_answer')), \is_string($problem['code']) ? ' '.$problem['code'] : '', $t('problem.times', ['%count%' => $problem['occurrences']])),
                \in_array($problem['category'], ['auth', 'partner_failure', 'network'], true) ? Tone::Bad : Tone::Warning,
                $this->urls->generate('signalbox_problem', ['id' => $problem['id']]),
                $problem['last_seen'] instanceof \DateTimeImmutable ? $problem['last_seen'] : null,
            );
        }

        return new ProductSummary([
            new SummaryFigure($t('summary.calls'), Format::number($figures['calls']), null, $this->urls->generate('signalbox_sends', ['period' => '1h'])),
            new SummaryFigure($t('summary.failures'), null === $figures['rate'] ? '—' : Format::percent($figures['rate'], 1), null !== $figures['rate'] && $figures['rate'] >= 0.05 ? Tone::Bad : null, $this->urls->generate('signalbox_sends', ['period' => '1h', 'result' => 'failed'])),
            new SummaryFigure($t('summary.problems'), (string) $figures['problems'], $figures['problems'] > 0 ? Tone::Warning : null, $this->urls->generate('signalbox_problems', ['state' => 'open'])),
        ], $lines);
    }

    private static function s(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
