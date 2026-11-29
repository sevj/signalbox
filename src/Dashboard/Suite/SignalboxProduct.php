<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Composer\InstalledVersions;
use Switchyard\Kit\Product\ProductInterface;

/**
 * @internal
 */
final readonly class SignalboxProduct implements ProductInterface
{
    public const string MARK = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><rect x="10.75" y="9" width="2.5" height="13" style="fill: var(--sy-text)"></rect><rect x="6" y="2" width="12" height="8" rx="4" style="fill: none; stroke: var(--sy-text); stroke-width: 1.8"></rect><circle cx="10" cy="6" r="1.6" style="fill: var(--sy-accent)"></circle><circle cx="14" cy="6" r="1.6" style="fill: var(--sy-faint)"></circle></svg>';

    public function id(): string
    {
        return 'signalbox';
    }

    public function name(): string
    {
        return 'Signalbox';
    }

    public function version(): string
    {
        return InstalledVersions::isInstalled('sevj/signalbox') ? (InstalledVersions::getPrettyVersion('sevj/signalbox') ?? 'dev') : 'dev';
    }

    public function homeRoute(): string
    {
        return 'signalbox_partners';
    }

    public function mark(): string
    {
        return self::MARK;
    }

    public function tagline(): ?string
    {
        return null;
    }
}
