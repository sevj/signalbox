<?php

declare(strict_types=1);

namespace Signalbox\Tests\Functional;

use Doctrine\DBAL\Connection;
use Signalbox\Error\Category;
use Signalbox\Error\PartnerCallFailed;
use Signalbox\Log\SendLogInterface;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Tests\Fixtures\PartnerResponses;
use Signalbox\Tests\Fixtures\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PartnerCallsTest extends WebTestCase
{
    private KernelBrowser $browser;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        @mkdir(\dirname(TestKernel::database()), 0o777, true);
        @unlink(TestKernel::database());
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $schema = self::getContainer()->get(SignalboxSchema::class);
        \assert($schema instanceof SignalboxSchema);
        $schema->apply();
    }

    public function testACallGoesOutWithItsCredentialsAndIsLoggedUnderItsEndpoint(): void
    {
        $this->client()->request('GET', 'contacts/4711')->getContent();
        $this->flush();

        $request = $this->responses()->requests[0] ?? self::fail('nothing was sent');
        self::assertSame(['GET', 'https://crm.example.test/contacts/4711'], [$request['method'], $request['url']]);
        self::assertContains('X-Api-Key: secret-key', $request['headers']);

        $connection = self::getContainer()->get('signalbox_test.connection');
        \assert($connection instanceof Connection);
        self::assertSame(['loopline', 'http', 'GET', '/contacts/{id}', 200], $connection->fetchNumeric('SELECT partner, channel, method, endpoint, status FROM signalbox_send'), 'the call is grouped under its declared endpoint');

        $sends = $this->page('/switchyard/signalbox/sends');
        self::assertStringContainsString('/contacts/4711', $sends);
        self::assertStringNotContainsString('secret-key', $sends);
    }

    public function testARefusalIsThrownInThePartnersWordsAndOpensAProblem(): void
    {
        $this->responses()->next[] = new MockResponse('[{"message":"Email: invalid email address","errorCode":"INVALID_EMAIL_ADDRESS"}]', ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']]);

        try {
            $this->client()->request('POST', 'contacts', ['json' => ['Email' => 'priya.nair@example']])->getContent();
            self::fail('A 400 is thrown.');
        } catch (PartnerCallFailed $failure) {
            self::assertSame(Category::Rejected, $failure->category);
            self::assertStringContainsString('Email: invalid email address', $failure->getMessage());
        }
        $this->flush();

        $problems = $this->page('/switchyard/signalbox/problems');
        self::assertStringContainsString('INVALID_EMAIL_ADDRESS', $problems);
        self::assertStringContainsString('loopline', $problems);
    }

    public function testEveryScreenRenders(): void
    {
        $this->client()->request('GET', 'contacts/1')->getContent();
        $this->flush();

        foreach (['/switchyard/signalbox/', '/switchyard/signalbox/partners', '/switchyard/signalbox/partners/loopline', '/switchyard/signalbox/problems', '/switchyard/signalbox/sends', '/switchyard/signalbox/callers', '/switchyard/signalbox/blocked'] as $url) {
            $this->page($url);
        }

        $this->browser->request('GET', '/switchyard/signalbox/health');
        self::assertResponseRedirects(null, 301, 'the health page moved to the suite\'s general page');

        $this->browser->request('GET', '/switchyard/signalbox/partners/nobody');
        self::assertResponseStatusCodeSame(404);
    }

    private function page(string $url): string
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $this->browser->getResponse()->getContent();
    }

    private function client(): HttpClientInterface
    {
        $client = self::getContainer()->get('signalbox.partner.loopline');
        \assert($client instanceof HttpClientInterface);

        return $client;
    }

    private function responses(): PartnerResponses
    {
        $responses = self::getContainer()->get(PartnerResponses::class);
        \assert($responses instanceof PartnerResponses);

        return $responses;
    }

    private function flush(): void
    {
        $log = self::getContainer()->get(SendLogInterface::class);
        \assert($log instanceof SendLogInterface);
        $log->flush();
    }
}
