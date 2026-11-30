<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Board;
use Signalbox\Dashboard\Suite\SignalboxPartnerSection;
use Signalbox\Error\Category;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Partner\PartnerTone;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Translation\IdentityTranslator;

final class SignalboxPartnerSectionTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SignalboxSchema($this->connection))->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testAPartnerClientShowsItsCallsCredentialsAndOpenProblems(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->send('crm_api', 'http', 'GET', '/contacts/{id}');
        }
        for ($i = 0; $i < 3; ++$i) {
            $this->send('crm_api', 'http', 'POST', '/contacts', Category::Rejected, 'Email: invalid email address');
        }
        $this->log->flush();

        $section = $this->section()->section('crm');

        self::assertNotNull($section);
        self::assertSame(PartnerTone::Critical, $section->tone, '3 failures out of 10 calls');
        self::assertSame('partner_section.calls', $section->facts[0]->label);
        self::assertSame('/signalbox_sends?partner=crm_api', $section->facts[0]->url);
        self::assertCount(1, $section->issues, 'one open problem, the three refusals grouped');
        self::assertNotNull($section->issues[0]->since);
        self::assertSame('/signalbox_partner?name=crm_api', $section->url);
        self::assertNotNull($section->trend);
        self::assertSame(10, array_sum($section->trend));
    }

    public function testAFilePartnerShowsItsDropsAndExpiringCredentials(): void
    {
        $this->send('carrier', 'file', 'WRITE', '/outbox/orders-{n}-{n}.csv');
        $this->log->flush();

        $section = $this->section(expires: (new \DateTimeImmutable('+10 days'))->format('Y-m-d'))->section('carrier');

        self::assertNotNull($section);
        self::assertSame(PartnerTone::Warning, $section->tone, 'credentials expire within 30 days');
        self::assertSame('partner_section.last_drop', $section->facts[1]->label);
        self::assertNotSame('partner_section.never', $section->facts[1]->value);
        self::assertNull($section->trend);
    }

    public function testOnlyItsOwnKeysAreKnown(): void
    {
        $section = $this->section();

        self::assertSame(['crm', 'carrier'], [...$section->partnerKeys()]);
        self::assertNull($section->section('supplier'));
        self::assertSame(PartnerTone::Neutral, $section->section('crm')?->tone, 'no call yet');
    }

    private function section(?string $expires = null): SignalboxPartnerSection
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'api_key', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];
        $factory = (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor();
        $board = new Board($this->connection, new PartnerRegistry(['crm_api' => $settings], new ServiceLocator([]), $factory));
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

        return new SignalboxPartnerSection($board, $urls, new IdentityTranslator(), ['crm_api' => 'crm'], ['carrier' => 'carrier'], ['carrier' => $expires]);
    }

    private function send(string $partner, string $channel, string $method, string $endpoint, ?Category $category = null, ?string $message = null): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: $partner,
            channel: $channel,
            method: $method,
            url: 'https://crm.example'.$endpoint,
            endpoint: $endpoint,
            status: null === $category ? 200 : 400,
            category: $category,
            errorCode: null,
            errorMessage: $message,
            durationMs: 120,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable('-5 minutes'),
        ));
    }
}
