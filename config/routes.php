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
// Every route carries the suite's zone and the product's name (switchyard docs/design/suite.md).
return static function (RoutingConfigurator $routes): void {
    $routes->import(DashboardController::class, 'attribute')->prefix('/switchyard/signalbox')->defaults(['_zone' => 'Switchyard', '_subzone' => 'Signalbox']);
    $routes->import(OutboundController::class, 'attribute')->prefix('/switchyard/signalbox')->defaults(['_zone' => 'Switchyard', '_subzone' => 'Signalbox']);
    $routes->import('.', 'switchyard_ui')->prefix('/switchyard/signalbox')->defaults(['_zone' => 'Switchyard', '_subzone' => 'Signalbox']);
};
