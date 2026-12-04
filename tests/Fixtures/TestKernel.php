<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Signalbox\SignalboxBundle;
use Switchyard\Kit\SwitchyardKitBundle;
use Switchyard\Ui\SwitchyardUiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Signalbox in a host with no security: every screen is open. Loopline is a partner with an API key whose
 * answers come from PartnerResponses.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;
    use RestoresExceptionHandler;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SwitchyardUiBundle();
        yield new SwitchyardKitBundle();
        yield new SignalboxBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/signalbox-tests/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/signalbox-tests/log';
    }

    public static function database(): string
    {
        return sys_get_temp_dir().'/signalbox-tests/signalbox.sqlite';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            'default_locale' => 'en',
            'lock' => 'flock',
            'cache' => ['app' => 'cache.adapter.array'],
            'http_client' => ['mock_response_factory' => PartnerResponses::class],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        $container->extension('switchyard', ['updates' => ['enabled' => false]]);
        $container->extension('signalbox', [
            'connection' => 'signalbox_test.connection',
            'partners' => [
                'loopline' => [
                    'base_uri' => 'https://crm.example.test/',
                    'paths' => ['POST /contacts', 'GET /contacts/{id}'],
                    'auth' => ['type' => 'api_key', 'name' => 'X-Api-Key', 'value' => 'secret-key'],
                ],
            ],
        ]);

        $container->services()
            ->set('signalbox_test.connection', Connection::class)
            ->factory([DriverManager::class, 'getConnection'])
            ->args([['driver' => 'pdo_sqlite', 'path' => self::database()]])
            ->public();
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(PartnerResponses::class)->public();
        $container->services()->set(RunningStep::class)->public()->tag('switchyard.cause_provider');
        $container->services()->set(CausedProviders::class)->args([tagged_iterator('switchyard.caused_objects_provider')])->public();
        $container->services()->set(CausedWorkProviders::class)->args([tagged_iterator('switchyard.caused_facts_provider'), tagged_iterator('switchyard.object_section_provider')])->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(\dirname(__DIR__, 2).'/config/routes.php');
        $routes->import('.', 'switchyard');
    }
}
