<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where Signalbox's health is: its block of the Switchyard suite's general page.
 *
 * @internal
 */
final class SuiteHealth
{
    public const string FRAGMENT = 'signalbox';

    /**
     * "/switchyard#signalbox", from the suite's route when it is loaded.
     */
    public static function url(UrlGeneratorInterface $urls): string
    {
        try {
            return $urls->generate('switchyard_home', ['_fragment' => self::FRAGMENT]);
        } catch (\Throwable) {
            return '/switchyard#'.self::FRAGMENT;
        }
    }
}
