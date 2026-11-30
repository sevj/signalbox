<?php

declare(strict_types=1);

use Signalbox\Dashboard\DashboardController;
use Signalbox\Dashboard\OutboundController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * The back office, under the suite's prefix. Import it from the application:
 *
 *     # config/routes/signalbox.yaml
 *     signalbox:
 *         resource: '@SignalboxBundle/config/routes.php'
 */
return static function (RoutingConfigurator $routes): void {
    $routes->import(DashboardController::class, 'attribute')->prefix('/switchyard/signalbox');
    $routes->import(OutboundController::class, 'attribute')->prefix('/switchyard/signalbox');
    $routes->import('.', 'switchyard_ui')->prefix('/switchyard/signalbox');
};
