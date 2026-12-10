<?php

declare(strict_types=1);

namespace Signalbox;

use League\Flysystem\FilesystemOperator;
use Signalbox\Command\MaintainCommand;
use Signalbox\Command\SetupCommand;
use Signalbox\Command\SignalboxRecurringTasks;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Dashboard\Access;
use Signalbox\Dashboard\AccessVoter;
use Signalbox\Dashboard\ApiNames;
use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\Callers;
use Signalbox\Dashboard\CauseExtension;
use Signalbox\Dashboard\DashboardController;
use Signalbox\Dashboard\Home\HomeStatus;
use Signalbox\Dashboard\Outbound;
use Signalbox\Dashboard\OutboundController;
use Signalbox\Dashboard\SendGroups;
use Signalbox\Dashboard\Suite\SignalboxActivity;
use Signalbox\Dashboard\Suite\SignalboxCausedList;
use Signalbox\Dashboard\Suite\SignalboxCausedSends;
use Signalbox\Dashboard\Suite\SignalboxCausedWork;
use Signalbox\Dashboard\Suite\SignalboxDigestSections;
use Signalbox\Dashboard\Suite\SignalboxHealth;
use Signalbox\Dashboard\Suite\SignalboxHealthDetails;
use Signalbox\Dashboard\Suite\SignalboxLinks;
use Signalbox\Dashboard\Suite\SignalboxNavigation;
use Signalbox\Dashboard\Suite\SignalboxPartnerSection;
use Signalbox\Dashboard\Suite\SignalboxProduct;
use Signalbox\Dashboard\Suite\SignalboxReferences;
use Signalbox\Dashboard\Suite\SignalboxSearch;
use Signalbox\Dashboard\Suite\SignalboxSummary;
use Signalbox\File\PartnerFilesystem;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerHttpClient;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Limit\ClientLimits;
use Signalbox\Limit\Limit;
use Signalbox\Log\BlockedAddresses;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Files;
use Signalbox\Log\FlushSendLog;
use Signalbox\Log\Maintenance;
use Signalbox\Log\Messages;
use Signalbox\Log\Outcomes;
use Signalbox\Log\ProblemOpened;
use Signalbox\Log\Problems;
use Signalbox\Log\Redactor;
use Signalbox\Log\SendLogInterface;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Log\Tables;
use Signalbox\Mcp\ListPartnersTool;
use Signalbox\Mcp\ListSendsTool;
use Signalbox\Message\MailListener;
use Signalbox\Message\NotifierListener;
use Signalbox\Outcome\OutcomeListener;
use Signalbox\Signal\SignalboxAlertTypes;
use Signalbox\Signal\SignalboxStates;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Digest\DigestSectionProviderInterface;
use Switchyard\Contracts\Link\LinkProviderInterface;
use Switchyard\Contracts\Partner\PartnerKey;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Product\ProductInterface;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Mailer\Event\MessageEvent as MailerMessageEvent;
use Symfony\Component\Notifier\Event\MessageEvent as NotifierMessageEvent;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * @phpstan-type PartnerConfig array{base_uri: string, timeout: float|null, headers: array<string, string>, request_id_header: string|null, health_path: string|null, partner_key: string|null, target?: string|null, paths?: list<string>, expected_statuses?: list<int>, limits: list<string>, auth: array<string, mixed>, errors: array{message: list<string>, code: list<string>}, log: array{bodies: string, redact: list<string>}}
 */
final class SignalboxBundle extends AbstractBundle
{
    private const string DASHBOARD = 'signalbox.dashboard';
    private const string SECURITY = 'signalbox.security';

    protected string $extensionAlias = 'signalbox';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('connection')
                    ->info('Doctrine DBAL connection name ("default"…) or service id that holds the Signalbox tables.')
                    ->defaultValue('default')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('table_prefix')
                    ->info('Prefix of the Signalbox tables.')
                    ->defaultValue('signalbox_')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('token_cache')
                    ->info('Cache pool holding the partners\' tokens. Shared by every worker and server (Redis, database), or each one asks its own tokens.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('rate_limit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('cache_pool')
                            ->info('Cache pool counting the calls of the clients\' limits and holding what partners asked. Shared by every server (Redis, database), or each one counts on its own.')
                            ->defaultValue('cache.app')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('lock_factory')
                    ->info('Lock factory that makes one process at a time renew a partner\'s token.')
                    ->defaultValue('lock.factory')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('token_cache_shared')
                    ->info('Whether the token cache is shared by every server; null guesses from the pool\'s class.')
                    ->defaultNull()
                ->end()
                ->arrayNode('problems')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('resolve_after')->defaultValue(1800)->min(60)->info('Seconds without a failure after which a problem is resolved.')->end()
                    ->end()
                ->end()
                ->arrayNode('messages')
                    ->info('Mails through Symfony Mailer, SMS and chat through Symfony Notifier.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->booleanNode('bodies')->defaultFalse()->info('Keep each mail\'s body, to show it as rendered.')->end()
                        ->integerNode('body_days')->defaultValue(7)->min(1)->info('Days a kept body stays.')->end()
                        ->enumNode('mask_recipients')->values(['viewers', 'nobody', 'everyone'])->defaultValue('viewers')->info('Who sees recipients masked on the screens.')->end()
                    ->end()
                ->end()
                ->arrayNode('retention')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('successes')->defaultValue(24)->min(1)->info('Hours successful sends are kept.')->end()
                        ->integerNode('failures')->defaultValue(30)->min(1)->info('Days failed sends and resolved problems are kept.')->end()
                    ->end()
                ->end()
                ->arrayNode('files')
                    ->info('Partners the application drops files at: a Flysystem storage each (their SFTP, their bucket).')
                    ->useAttributeAsKey('name')
                    ->validate()
                        ->ifTrue(static fn (array $files): bool => [] !== array_filter(array_keys($files), static fn (int|string $name): bool => 1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', (string) $name)))
                        ->thenInvalid('File partner names are lower case letters, digits and underscores, starting with a letter.')
                    ->end()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('storage')->isRequired()->cannotBeEmpty()->info('Service id of the partner\'s Flysystem storage (a FilesystemOperator).')->end()
                            ->booleanNode('keep')->defaultFalse()->info('Keep a copy of each file written (2 MB at most) for keep_days.')->end()
                            ->integerNode('keep_days')->defaultValue(7)->min(1)->end()
                            ->scalarNode('expires_at')->defaultNull()->info('Date its SSH key, password or access key expires, for the health checks.')->end()
                            ->scalarNode('answer_within')
                                ->defaultNull()
                                ->info('How long the partner takes to answer a dropped file ("15 minutes"), when it does: its acknowledgement, received by Tollbooth and handed back as outcomes. A drop with no answer by then is late.')
                                ->validate()->ifTrue(static fn (mixed $delay): bool => !\is_string($delay) || 1 !== preg_match('/^\d+ (second|minute|hour|day)s?$/', $delay))->thenInvalid('%s is not a delay, such as "15 minutes" or "2 hours".')->end()
                            ->end()
                            ->scalarNode('partner_key')->defaultNull()->info('The suite\'s key for this partner, when it differs from the name.')
                                ->validate()->ifTrue(static fn (mixed $key): bool => !\is_string($key) || !PartnerKey::isValid($key))->thenInvalid('A partner key is a lower case slug: letters, digits, "_" and "-", starting with a letter.')->end()
                            ->end()
                        ->end()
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
                            ->scalarNode('health_path')->defaultNull()->info('A path "Test the connection" calls with GET, after renewing the token.')->end()
                            ->scalarNode('target')
                                ->defaultNull()
                                ->info('Where the calls go when it is not a partner, as a link end of the suite\'s yard plan: another product\'s API such as "tollbooth:api:wholesale", or a host system "system:erp".')
                                ->validate()->ifTrue(static fn (mixed $end): bool => !\is_string($end) || 1 !== preg_match('/^([a-z][a-z0-9_]*:[a-z][a-z0-9_]*:.+|(partner|system|product):[a-z][a-z0-9_-]*)$/', $end))->thenInvalid('%s is not a link end: "product:type:id", "system:key" or "partner:key".')->end()
                            ->end()
                            ->arrayNode('paths')
                                ->info('The endpoints the client calls, as templates relative to base_uri ("PUT /stock/{sku}", "/contacts/{id}"): a call is grouped under its endpoint, whatever its identifiers, and its problems with it.')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->arrayNode('expected_statuses')
                                ->info('Error statuses that are normal answers of this partner (404 when it does not know an object): logged as answered, not as failures, and no problem is opened. Reading the response still throws.')
                                ->integerPrototype()
                                    ->validate()->ifTrue(static fn (int $status): bool => $status < 400 || $status > 499 || \in_array($status, [401, 429], true))->thenInvalid('%s cannot be expected: only the 4xx statuses can, except 401 (credentials) and 429 (quota).')->end()
                                ->end()
                            ->end()
                            ->arrayNode('limits')
                                ->info('The partner\'s quotas, respected before each call: "60/minute", "10000/day". A call over one is held, not sent, and says when it can go.')
                                ->scalarPrototype()->end()
                            ->end()
                            ->scalarNode('partner_key')->defaultNull()->info('The suite\'s key for this partner, when it differs from the name: its section on the partner page.')
                                ->validate()->ifTrue(static fn (mixed $key): bool => !\is_string($key) || !PartnerKey::isValid($key))->thenInvalid('A partner key is a lower case slug: letters, digits, "_" and "-", starting with a letter.')->end()
                            ->end()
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
     * @param array{connection: string, table_prefix: string, token_cache: string, rate_limit: array{cache_pool: string}, lock_factory: string, token_cache_shared: bool|null, problems: array{resolve_after: int}, messages: array{enabled: bool, bodies: bool, body_days: int, mask_recipients: string}, files: array<string, array{storage: string, keep: bool, keep_days: int, expires_at: string|null, answer_within: string|null, partner_key: string|null}>, retention: array{successes: int, failures: int}, partners: array<string, PartnerConfig>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $connection = service(str_contains($config['connection'], '.') ? $config['connection'] : 'doctrine.dbal.'.$config['connection'].'_connection');

        $services->set(Tables::class)->args([$config['table_prefix']]);
        $services->set(Problems::class)->args([$connection]);
        $services->set(ProblemOpened::class)->args([service('event_dispatcher')->nullOnInvalid()]);
        $services->set(DbalSendLog::class)->args([$connection, service(Problems::class), service(ProblemOpened::class)]);
        $services->set(SignalboxRecurringTasks::class)->tag('switchyard.recurring_task_provider');
        $services->set(Messages::class)->args([$connection, service(Problems::class), service(ProblemOpened::class)]);
        $services->set(Files::class)->args([$connection]);
        foreach ($config['files'] as $name => $file) {
            $id = 'signalbox.files.'.$name;
            $services->set($id, PartnerFilesystem::class)
                ->args([service($file['storage']), $name, service(SendLogInterface::class), service(Files::class), inline_service(Redactor::class), service(SendContext::class), service(CurrentCause::class), $file['keep'], $file['keep_days']])
                ->public();
            if (interface_exists(FilesystemOperator::class)) {
                $builder->registerAliasForArgument($id, FilesystemOperator::class, $name.'.files');
            }
        }
        $services->set(BlockedAddresses::class)->args([$connection]);
        $clientKeys = array_combine(array_keys($config['partners']), array_map(static fn (string $name, array $partner): string => $partner['partner_key'] ?? $name, array_keys($config['partners']), $config['partners']));
        $fileKeys = array_combine(array_keys($config['files']), array_map(static fn (string $name, array $file): string => $file['partner_key'] ?? $name, array_keys($config['files']), $config['files']));
        $services->set(Outcomes::class)->args([$connection, service(Problems::class), service(ProblemOpened::class), service(Messages::class), service(BlockedAddresses::class), $clientKeys, $fileKeys]);
        $services->set(OutcomeListener::class)->args([service(Outcomes::class)])->tag('kernel.event_subscriber');
        $container->parameters()->set('signalbox.mask_recipients', $config['messages']['mask_recipients']);
        if ($config['messages']['enabled'] && class_exists(MailerMessageEvent::class)) {
            $services->set(MailListener::class)
                ->args([service(SendLogInterface::class), service(Messages::class), service(BlockedAddresses::class), service(SendContext::class), service(CurrentCause::class), $config['messages']['bodies'], $config['messages']['body_days']])
                ->tag('kernel.event_subscriber');
        }
        if ($config['messages']['enabled'] && class_exists(NotifierMessageEvent::class)) {
            $services->set(NotifierListener::class)
                ->args([service(SendLogInterface::class), service(Messages::class), service(BlockedAddresses::class), service(SendContext::class), service(CurrentCause::class)])
                ->tag('kernel.event_subscriber');
        }
        $services->set(Maintenance::class)->args([$connection, service(Problems::class), $config['problems']['resolve_after'], $config['retention']['successes'], $config['retention']['failures']]);
        $services->set(MaintainCommand::class)->args([service(Maintenance::class)])->autoconfigure();
        $services->alias(SendLogInterface::class, DbalSendLog::class);
        $services->set(FlushSendLog::class)->args([service(SendLogInterface::class)])->tag('kernel.event_subscriber');
        $services->set(SignalboxSchema::class)->args([$connection, service(Tables::class)])->tag('switchyard.schema');
        $services->set(SetupCommand::class)->args([service(SignalboxSchema::class)])->autoconfigure();

        $services->set(SendContext::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(CurrentCause::class)->args([tagged_iterator('switchyard.cause_provider')]);

        // The clients' limits: one Symfony rate limiter per window, named after the client and tagged so that
        // other products list it (Fluxx's runtime) and only check it: Signalbox counts the call when it sends.
        $specs = [];
        $limiters = [];
        foreach ($config['partners'] as $name => $partner) {
            try {
                $limits = Limit::parseAll($partner['limits']);
            } catch (\InvalidArgumentException $e) {
                throw new InvalidConfigurationException(\sprintf('signalbox.partners.%s.limits: %s', $name, $e->getMessage()), 0, $e);
            }
            if ([] === $limits) {
                continue;
            }
            $specs[$name] = $partner['limits'];
            foreach ($limits as $limit) {
                $limiterName = \sprintf('signalbox.%s.%s', $name, $limit->name);
                $services->set($limiterName, RateLimiterFactory::class)
                    ->args([['id' => $limiterName, ...$limit->rateLimiterConfig()], service('signalbox.rate_limit.storage'), service($config['lock_factory'])->nullOnInvalid()])
                    ->tag('rate_limiter', ['name' => $limiterName, 'owner' => 'signalbox']);
                $limiters[$name][$limit->name] = service($limiterName);
            }
        }
        if ([] !== $limiters) {
            $services->set('signalbox.rate_limit.storage', CacheStorage::class)->args([service($config['rate_limit']['cache_pool'])]);
        }
        $services->set(ClientLimits::class)->args([$specs, $limiters, service($config['rate_limit']['cache_pool']), service('clock')->nullOnInvalid()]);

        $services->set(PartnerClientFactory::class)->args([
            service('http_client'),
            service(SendLogInterface::class),
            service($config['token_cache']),
            service($config['lock_factory']),
            service(SendContext::class),
            service(CurrentCause::class),
            service(ClientLimits::class),
        ]);

        $clients = [];
        $settings = [];
        foreach ($config['partners'] as $name => $partner) {
            $provider = 'provider' === $partner['auth']['type'] && \is_string($partner['auth']['service'] ?? null) ? service($partner['auth']['service']) : null;
            $id = 'signalbox.partner.'.$name;
            $services->set($id, PartnerHttpClient::class)
                ->factory([service(PartnerClientFactory::class), 'create'])
                ->args([$name, $partner, $provider])
                ->public();
            $builder->registerAliasForArgument($id, HttpClientInterface::class, $name.'.client');
            $clients[$name] = service($id);
            // What the screens may show: never a secret.
            $settings[$name] = [
                'base_uri' => $partner['base_uri'],
                'timeout' => $partner['timeout'],
                'auth_type' => $partner['auth']['type'],
                'expires_at' => \is_string($partner['auth']['expires_at'] ?? null) ? $partner['auth']['expires_at'] : null,
                'bodies' => $partner['log']['bodies'],
                'request_id_header' => $partner['request_id_header'],
                'health_path' => $partner['health_path'],
                'message_paths' => $partner['errors']['message'],
                'code_paths' => $partner['errors']['code'],
                'renew_before' => \is_int($partner['auth']['renew_before'] ?? null) ? $partner['auth']['renew_before'] : 60,
            ];
        }

        $services->set(PartnerRegistry::class)->args([$settings, service_locator($clients), service(PartnerClientFactory::class)]);
        $services->set(HealthChecks::class)->args([$connection, service(PartnerRegistry::class), $config['token_cache_shared'], service($config['token_cache']), 0.05, 0.2, array_map(static fn (array $file): ?string => $file['expires_at'], $config['files']), [] !== $limiters ? service($config['rate_limit']['cache_pool']) : null])->tag('kernel.reset', ['method' => 'reset']);
        $services->set(SignalboxAlertTypes::class)->args([service(PartnerRegistry::class)])->tag('switchyard.alert_type_provider');
        $services->set(SignalboxStates::class)->args([service(HealthChecks::class)])->tag('switchyard.signal_state_provider');

        if (interface_exists(LinkProviderInterface::class)) {
            $linkClients = [];
            foreach ($config['partners'] as $name => $partner) {
                $linkClients[$name] = ['partner' => $partner['partner_key'] ?? $name, 'target' => $partner['target'] ?? null];
            }
            $services->set(SignalboxLinks::class)
                ->args([
                    $linkClients,
                    $fileKeys,
                    $connection,
                    service('logger')->nullOnInvalid(),
                ])
                ->tag('switchyard.link_provider')
                ->tag('switchyard.link_activity_provider');
        }

        // The sends another product's object caused, for that object's page.
        if (interface_exists(CausedObjectsProviderInterface::class)) {
            $services->set(SignalboxCausedSends::class)->args([$connection])->tag('switchyard.caused_objects_provider');
            self::withTables($services, [SignalboxCausedSends::class]);
        }

        self::withTables($services, [Problems::class, DbalSendLog::class, Messages::class, Files::class, BlockedAddresses::class, Outcomes::class, Maintenance::class, HealthChecks::class]);
        if (interface_exists(LinkProviderInterface::class)) {
            self::withTables($services, [SignalboxLinks::class]);
        }

        if (!$builder->getParameter(self::DASHBOARD)) {
            return;
        }

        $services->set(Access::class)->args([service('security.authorization_checker')->nullOnInvalid(), service('security.token_storage')->nullOnInvalid()]);
        // What each client calls, named for people: the suite's partner, another product's API, a host system.
        $apiClients = [];
        foreach ($config['partners'] as $name => $partner) {
            $apiClients[$name] = ['partner' => $partner['partner_key'] ?? $name, 'target' => $partner['target'] ?? null];
        }
        $services->set(ApiNames::class)->args([$apiClients, service('switchyard_kit.partners')->nullOnInvalid()]);
        $services->set(SendGroups::class)->args([service(Board::class), $connection]);
        $services->set(Board::class)->args([$connection, service(PartnerRegistry::class), $config['problems']['resolve_after'], service(Messages::class), service(Files::class), service(Outcomes::class), service(ApiNames::class)])->tag('kernel.reset', ['method' => 'reset']);
        $services->set(CauseExtension::class)->args([tagged_iterator('switchyard.reference_resolver')])->tag('twig.extension');
        $services->set(HomeStatus::class)->args([service(Board::class), service(PartnerRegistry::class), service(HealthChecks::class), service('translator'), service('router')]);
        $services->set(DashboardController::class)
            ->args([service(Board::class), service(PartnerRegistry::class), service(HealthChecks::class), service(Access::class), service('twig'), service('router'), service(FormGuard::class), service(HomeStatus::class), service(BlockedAddresses::class), $config['messages']['mask_recipients'], service(ClientLimits::class), service(SendGroups::class), service(CauseExtension::class)])
            ->public()
            ->tag('controller.service_arguments');
        // Agents read the partners and the sends through the suite's MCP server (switchyard-kit 1.10): the tools link
        // to these screens.
        if (interface_exists(AgentToolInterface::class)) {
            $services->set(ListPartnersTool::class)->args([service(Board::class), service(ClientLimits::class), service('router'), service('clock')->nullOnInvalid()])->tag('switchyard.agent_tool');
            $services->set(ListSendsTool::class)->args([service(Board::class), service('router')])->tag('switchyard.agent_tool');
        }
        // The outbound screens: the file channels and their drops, the counterpart of Tollbooth's inbound sources.
        $services->set(Outbound::class)->args([$connection, $config['files'], service('switchyard_kit.partners')->nullOnInvalid()]);
        // Who sends through Signalbox: each send's cause, brought back to its workflow or job by the products' resolvers.
        $services->set(Callers::class)->args([$connection, tagged_iterator('switchyard.link_cause_resolver')]);
        $services->set(OutboundController::class)
            ->args([service(Outbound::class), service(Access::class), service('twig'), service(Callers::class)])
            ->public()
            ->tag('controller.service_arguments');

        $services->set(SignalboxProduct::class)->tag('switchyard.product');
        // Blocked addresses only concern mails and SMS: without Mailer or Notifier to watch, the screen hides.
        $messageChannels = $config['messages']['enabled'] && (class_exists(MailerMessageEvent::class) || class_exists(NotifierMessageEvent::class));
        $services->set(SignalboxNavigation::class)->args([$connection, service(Outbound::class), $messageChannels])->arg('$board', service(Board::class))->tag('switchyard.navigation');
        $services->set(SignalboxHealth::class)->args([service(HealthChecks::class), service('translator'), service('router')])->tag('switchyard.health');
        // Signalbox's block of the suite's general page, where its health page went.
        if (interface_exists(ProductHealthDetailsProviderInterface::class)) {
            $services->set(SignalboxHealthDetails::class)->args([service(PartnerRegistry::class), service('translator'), $config['files']])->tag('switchyard.health_details');
        }
        $services->set(SignalboxSummary::class)->args([service(Board::class), service('translator'), service('router')])->tag('switchyard.summary');
        // Signalbox's section of the suite's digests (Flagman), with switchyard-contracts 1.8.
        if (interface_exists(DigestSectionProviderInterface::class)) {
            $services->set(SignalboxDigestSections::class)->args([$connection, service(HealthChecks::class), service('translator'), service('router')])->tag('switchyard.digest_section_provider');
            self::withTables($services, [SignalboxDigestSections::class]);
        }
        $services->set(SignalboxSearch::class)->args([$connection, service(PartnerRegistry::class), service('translator'), service('router')])->tag('switchyard.search');
        $services->set(SignalboxActivity::class)->args([$connection, service('translator'), service('router')])->tag('switchyard.activity');
        $services->set(SignalboxReferences::class)->args([service('router'), array_keys($config['partners']), array_keys($config['files']), $connection, service('translator')])->arg('$names', service(ApiNames::class))->tag('switchyard.reference_resolver')->tag('kernel.reset', ['method' => 'reset']);
        // What another product's unit of work caused here: facts for the suite's activity, a section for its page.
        $services->set(SignalboxCausedWork::class)
            ->args([$connection, service(Access::class), service(CauseExtension::class), service('router'), service('translator')])
            ->tag('switchyard.caused_facts_provider')
            ->tag('switchyard.object_section_provider');
        $services->set(SignalboxCausedList::class)->args([service('router')])->tag('switchyard.caused_list_provider');
        $services->set(SignalboxPartnerSection::class)->args([
            service(Board::class),
            service('router'),
            service('translator'),
            $clientKeys,
            $fileKeys,
            array_map(static fn (array $file): ?string => $file['expires_at'], $config['files']),
        ])->tag('switchyard.partner_section_provider')->tag('kernel.reset', ['method' => 'reset']);
        self::withTables($services, [Board::class, Outbound::class, Callers::class, SignalboxNavigation::class, SignalboxSearch::class, SignalboxActivity::class, SignalboxReferences::class, SignalboxCausedWork::class]);

        if ($builder->getParameter(self::SECURITY)) {
            $services->set(AccessVoter::class)->args([service('security.access.decision_manager')])->tag('security.voter');
        }
    }

    /**
     * The table names after `table_prefix`, for the services that read or write the tables.
     *
     * @param list<class-string> $ids
     */
    private static function withTables(ServicesConfigurator $services, array $ids): void
    {
        foreach ($ids as $id) {
            $services->get($id)->arg('$tables', service(Tables::class));
        }
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $dashboard = $builder->hasExtension('twig') && $builder->hasExtension('switchyard_ui') && interface_exists(ProductInterface::class);
        $builder->setParameter(self::DASHBOARD, $dashboard);
        $builder->setParameter(self::SECURITY, class_exists(Voter::class) && $builder->hasExtension('security'));

        if (!$dashboard) {
            return;
        }

        $builder->prependExtensionConfig('twig', ['paths' => [__DIR__.'/Resources/views' => 'Signalbox']]);
        $builder->prependExtensionConfig('framework', ['translator' => ['paths' => [__DIR__.'/Resources/translations']]]);
        $builder->prependExtensionConfig('switchyard_ui', [
            'route_prefixes' => ['signalbox_'],
            'asset_packages' => ['signalbox' => __DIR__.'/Resources/public'],
        ]);
    }
}
