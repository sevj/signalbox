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
    public const string MARK = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><rect x="10.8" y="8" width="2.4" height="13" style="fill: var(--sy-text)"></rect><rect x="7" y="20" width="10" height="2.2" style="fill: var(--sy-text)"></rect><path d="M11.4 8.4 L20.4 3 L21.9 5.6 L12.9 11 Z" style="fill: var(--sy-accent)"></path><circle cx="12" cy="9.2" r="2.3" style="fill: var(--sy-text)"></circle></svg>';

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
