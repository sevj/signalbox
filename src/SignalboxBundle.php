<?php

declare(strict_types=1);

namespace Signalbox;

use Signalbox\Command\MaintainCommand;
use Signalbox\Command\SetupCommand;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerHttpClient;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\FlushSendLog;
use Signalbox\Log\Maintenance;
use Signalbox\Log\Problems;
use Signalbox\Log\Schema;
use Signalbox\Log\SendLogInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * @phpstan-type PartnerConfig array{base_uri: string, timeout: float|null, headers: array<string, string>, request_id_header: string|null, auth: array<string, mixed>, errors: array{message: list<string>, code: list<string>}, log: array{bodies: string, redact: list<string>}}
 */
final class SignalboxBundle extends AbstractBundle
{
    protected string $extensionAlias = 'signalbox';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('connection')
                    ->info('Doctrine DBAL connection name ("default"…) or service id that holds the Signalbox tables.')
                    ->defaultValue('default')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('token_cache')
                    ->info('Cache pool holding the partners\' tokens. Shared by every worker and server (Redis, database), or each one asks its own tokens.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('lock_factory')
                    ->info('Lock factory that makes one process at a time renew a partner\'s token.')
                    ->defaultValue('lock.factory')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('problems')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('resolve_after')->defaultValue(1800)->min(60)->info('Seconds without a failure after which a problem is resolved.')->end()
                    ->end()
                ->end()
                ->arrayNode('retention')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('successes')->defaultValue(24)->min(1)->info('Hours successful sends are kept.')->end()
                        ->integerNode('failures')->defaultValue(30)->min(1)->info('Days failed sends and resolved problems are kept.')->end()
                    ->end()
                ->end()
                ->arrayNode('partners')
                    ->useAttributeAsKey('name')
                    ->validate()
                        ->ifTrue(static fn (array $partners): bool => [] !== array_filter(array_keys($partners), static fn (int|string $name): bool => 1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', (string) $name)))
                        ->thenInvalid('Partner names are lower case letters, digits and underscores, starting with a letter.')
                    ->end()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('base_uri')->isRequired()->cannotBeEmpty()->end()
                            ->floatNode('timeout')->defaultNull()->end()
                            ->arrayNode('headers')->useAttributeAsKey('name')->scalarPrototype()->end()->end()
                            ->scalarNode('request_id_header')->defaultValue('X-Request-Id')->end()
                            ->arrayNode('auth')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('type')->values(['none', 'api_key', 'bearer', 'basic', 'client_credentials', 'provider'])->defaultValue('none')->end()
                                    ->scalarNode('name')->defaultValue('X-Api-Key')->end()
                                    ->scalarNode('value')->defaultNull()->end()
                                    ->enumNode('in')->values(['header', 'query'])->defaultValue('header')->end()
                                    ->scalarNode('token')->defaultNull()->end()
                                    ->scalarNode('username')->defaultNull()->end()
                                    ->scalarNode('password')->defaultNull()->end()
                                    ->scalarNode('token_url')->defaultNull()->end()
                                    ->scalarNode('client_id')->defaultNull()->end()
                                    ->scalarNode('client_secret')->defaultNull()->end()
                                    ->arrayNode('scopes')->scalarPrototype()->end()->end()
                                    ->enumNode('client_auth')->values(['body', 'basic'])->defaultValue('body')->end()
                                    ->arrayNode('extra')->useAttributeAsKey('name')->scalarPrototype()->end()->end()
                                    ->scalarNode('token_path')->defaultValue('access_token')->end()
                                    ->integerNode('default_ttl')->defaultValue(3600)->min(1)->end()
                                    ->integerNode('renew_before')->defaultValue(60)->min(0)->end()
                                    ->integerNode('failure_ttl')->defaultValue(10)->min(0)->info('Seconds calls fail at once after the token endpoint failed and no token works; 0 asks again on every call.')->end()
                                    ->scalarNode('service')->defaultNull()->info('Service id of a TokenProviderInterface, for the "provider" type.')->end()
                                    ->scalarNode('expires_at')->defaultNull()->info('Date static credentials expire, for the health checks.')->end()
                                ->end()
                            ->end()
                            ->arrayNode('errors')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->arrayNode('message')->scalarPrototype()->end()->end()
                                    ->arrayNode('code')->scalarPrototype()->end()->end()
                                ->end()
                            ->end()
                            ->arrayNode('log')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('bodies')
                                        ->beforeNormalization()->ifTrue(static fn (mixed $v): bool => \is_bool($v))->then(static fn (bool $v): string => $v ? 'all' : 'none')->end()
                                        ->values(['none', 'failures', 'all'])
                                        ->defaultValue('none')
                                    ->end()
                                    ->arrayNode('redact')->scalarPrototype()->end()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{connection: string, token_cache: string, lock_factory: string, problems: array{resolve_after: int}, retention: array{successes: int, failures: int}, partners: array<string, PartnerConfig>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $connection = service(str_contains($config['connection'], '.') ? $config['connection'] : 'doctrine.dbal.'.$config['connection'].'_connection');

        $services->set(Problems::class)->args([$connection]);
        $services->set(DbalSendLog::class)->args([$connection, service(Problems::class)]);
        $services->set(Maintenance::class)->args([$connection, service(Problems::class), $config['problems']['resolve_after'], $config['retention']['successes'], $config['retention']['failures']]);
        $services->set(MaintainCommand::class)->args([service(Maintenance::class)])->autoconfigure();
        $services->alias(SendLogInterface::class, DbalSendLog::class);
        $services->set(FlushSendLog::class)->args([service(SendLogInterface::class)])->tag('kernel.event_subscriber');
        $services->set(Schema::class)->args([$connection]);
        $services->set(SetupCommand::class)->args([service(Schema::class)])->autoconfigure();

        $services->set(SendContext::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(CurrentCause::class)->args([tagged_iterator('switchyard.cause_provider')]);

        $services->set(PartnerClientFactory::class)->args([
            service('http_client'),
            service(SendLogInterface::class),
            service($config['token_cache']),
            service($config['lock_factory']),
            service(SendContext::class),
            service(CurrentCause::class),
        ]);

        foreach ($config['partners'] as $name => $partner) {
            $provider = 'provider' === $partner['auth']['type'] && \is_string($partner['auth']['service'] ?? null) ? service($partner['auth']['service']) : null;
            $id = 'signalbox.partner.'.$name;
            $services->set($id, PartnerHttpClient::class)
                ->factory([service(PartnerClientFactory::class), 'create'])
                ->args([$name, $partner, $provider])
                ->public();
            $builder->registerAliasForArgument($id, HttpClientInterface::class, $name.'.client');
        }
    }
}
