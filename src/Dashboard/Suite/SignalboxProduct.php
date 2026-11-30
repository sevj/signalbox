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
    public const string MARK = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 11V6H3v14h8v-3" style="fill: none; stroke: var(--sy-text); stroke-width: 2"></path><rect x="11" y="7.5" width="10.5" height="3" style="fill: var(--sy-accent)"></rect><path d="M17.5 7.5h1.8v3h-1.8z" style="fill: var(--sy-side)"></path><circle cx="11" cy="9" r="2.3" style="fill: var(--sy-text)"></circle><path d="M7 14h10" style="fill: none; stroke: var(--sy-accent); stroke-width: 2.4"></path><path d="M16.5 11.4l4.6 2.6-4.6 2.6z" style="fill: var(--sy-accent)"></path></svg>';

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
        return 'signalbox_home';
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
