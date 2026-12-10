<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Suite\SignalboxDigestSections;
use Signalbox\Error\Category;
use Signalbox\Health\HealthChecks;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Reference\Tone;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Translation\IdentityTranslator;

final class SignalboxDigestSectionsTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testThePeriodCountsTheCallsTheFailuresAndTheProblemsOpened(): void
    {
        $this->send('GET', '/contacts/{id}', at: 'today 09:00');
        $this->send('GET', '/contacts/{id}', at: 'today 10:00');
        $this->send('POST', '/contacts', Category::Rejected, 'Email: invalid email address', at: 'today 10:30');
        $this->send('GET', '/contacts/{id}', Category::Quota, null, Send::HELD, at: 'today 11:00');
        $this->send('GET', '/contacts/{id}', at: 'yesterday 09:00');
        $this->log->flush();

        $section = $this->sections()->digestSection(SignalboxDigestSections::PARTNERS, $this->period(), 'en');

        self::assertNotNull($section);
        self::assertSame('digest.partners', $section->title);
        self::assertSame(1, $section->count);
        self::assertSame(
            ['digest.calls' => '4', 'digest.failed' => '1', 'digest.held' => '1', 'digest.problems_opened' => '1', 'digest.problems_open' => '1'],
            array_combine(array_map(static fn ($fact): string => $fact->label, $section->facts), array_map(static fn ($fact): string => $fact->value, $section->facts)),
        );
        self::assertSame(Tone::Bad, $section->tone, 'a problem still open');
        self::assertNotNull($section->table);
        self::assertSame('crm_api', $section->table->rows[0]->cells[0]->text);
        self::assertSame('/signalbox_partner?name=crm_api', $section->table->rows[0]->cells[0]->url);
        self::assertCount(1, $section->cards);
        self::assertSame('problem.heading.rejected', $section->cards[0]->title);
        self::assertSame('POST /contacts · Email: invalid email address', $section->cards[0]->subtitle);
        self::assertSame('/signalbox_problems?state=open', $section->url);
    }

    public function testAQuietPeriodHasNothingToSay(): void
    {
        $this->send('GET', '/contacts/{id}', at: 'yesterday 09:00');
        $this->log->flush();

        self::assertNull($this->sections()->digestSection(SignalboxDigestSections::PARTNERS, $this->period(), 'en'));
        self::assertNull($this->sections()->digestSection('signalbox.unknown', $this->period(), 'en'));
    }

    private function period(): DigestPeriod
    {
        return new DigestPeriod(new \DateTimeImmutable('today 00:00'), new \DateTimeImmutable('today 12:00'), 'UTC');
    }

    private function sections(bool $partners = true): SignalboxDigestSections
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'api_key', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];
        $factory = (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor();
        $registry = new PartnerRegistry($partners ? ['crm_api' => $settings] : [], new ServiceLocator([]), $factory);
        $urls = new class implements UrlGeneratorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/'.$name.([] !== $parameters ? '?'.http_build_query($parameters) : '');
            }

            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }
        };

        return new SignalboxDigestSections($this->connection, new HealthChecks($this->connection, $registry), new IdentityTranslator(), $urls);
    }

    private function send(string $method, string $endpoint, ?Category $category = null, ?string $message = null, ?string $code = null, string $at = 'today 11:55'): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: 'crm_api',
            channel: 'http',
            method: $method,
            url: 'https://crm.example'.$endpoint,
            endpoint: $endpoint,
            status: match ($category) {
                null => 200,
                Category::PartnerFailure => 502,
                default => 400,
            },
            category: $category,
            errorCode: $code,
            errorMessage: $message,
            durationMs: 120,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable($at),
        ));
    }
}
