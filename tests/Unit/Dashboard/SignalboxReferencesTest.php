<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\ApiNames;
use Signalbox\Dashboard\Suite\SignalboxReferences;
use Signalbox\Error\Category;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Partner\PartnerDirectory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class SignalboxReferencesTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        new SignalboxSchema($this->connection)->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testASendIsNamedAfterWhatItWas(): void
    {
        $this->send('01-call', 'loopline', 'http', 'PUT', '/stock/{sku}', 200);
        $this->send('02-failed', 'loopline', 'http', 'POST', '/contacts', 422, Category::Rejected, 'INVALID');
        $this->send('03-held', 'loopline', 'http', 'POST', '/contacts', null, Category::Quota, Send::HELD);
        $this->send('04-down', 'loopline', 'http', 'GET', '/contacts/{id}', null, Category::Network, 'TransportException');
        $this->send('05-mail', 'brevo', 'mail', 'MAIL', 'invoice', null);
        $this->send('06-plain-mail', 'smtp', 'mail', 'MAIL', 'mail', null);
        $this->send('07-sms', 'twilio', 'sms', 'SMS', 'sms', null);
        $this->send('08-file', 'carrier', 'file', 'MOVE', 'outbox/orders-*.csv', null);
        $this->send('09-file-refused', 'carrier', 'file', 'WRITE', 'outbox/orders-*.csv', null, Category::Rejected, 'UnableToWriteFile');
        $this->log->flush();

        self::assertSame([
            'loopline · PUT /stock/{sku} · 200',
            'loopline · POST /contacts · 422',
            'loopline · POST /contacts · retenu',
            'loopline · GET /contacts/{id} · Réseau',
            'brevo · mail · invoice',
            'smtp · mail',
            'twilio · SMS',
            'carrier · MOVE outbox/orders-*.csv',
            'carrier · WRITE outbox/orders-*.csv · Refusé',
        ], array_map(fn (string $id): ?string => $this->references()->resolve(new ObjectReference('signalbox', 'send', $id))?->label, ['01-call', '02-failed', '03-held', '04-down', '05-mail', '06-plain-mail', '07-sms', '08-file', '09-file-refused']));
    }

    public function testAPartnerWithANameIsCalledByIt(): void
    {
        $this->send('01-call', 'loopline', 'http', 'PUT', '/stock/{sku}', 200);
        $this->log->flush();
        $names = new ApiNames(['loopline' => ['partner' => 'loopline', 'target' => null]], new PartnerDirectory(['loopline' => ['name' => 'Loopline CRM', 'owner' => null, 'notes' => null, 'contacts' => [], 'links' => []]]));

        self::assertSame('Loopline CRM · PUT /stock/{sku} · 200', $this->references($names)->resolve(new ObjectReference('signalbox', 'send', '01-call'))?->label);
    }

    public function testAPurgedSendKeepsItsLinkUnderItsShortId(): void
    {
        $resolved = $this->references()->resolve(new ObjectReference('signalbox', 'send', '0193a1b2-0000-7000-8000-00000762d558'));

        self::assertSame(['/signalbox_send?id=0193a1b2-0000-7000-8000-00000762d558', 'send 0762d558'], [$resolved?->url, $resolved?->label]);
    }

    private function references(?ApiNames $names = null): SignalboxReferences
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => '/'.$route.'?'.http_build_query($parameters));
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', \dirname(__DIR__, 3).'/src/Resources/translations/signalbox.fr.yaml', 'fr', 'signalbox');

        return new SignalboxReferences($urls, [], [], $this->connection, $translator, names: $names);
    }

    private function send(string $id, string $partner, string $channel, string $method, string $endpoint, ?int $status, ?Category $category = null, ?string $code = null): void
    {
        $this->log->record(new Send($id, $partner, $channel, $method, $channel.':x', $endpoint, $status, $category, $code, null, 10, 1, null, new \DateTimeImmutable('-1 minute')));
    }
}
