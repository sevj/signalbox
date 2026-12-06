<?php

declare(strict_types=1);

namespace Signalbox\Tests\Functional;

use Doctrine\DBAL\Connection;
use Signalbox\Dashboard\Board;
use Signalbox\Error\Category;
use Signalbox\Error\PartnerCallFailed;
use Signalbox\Limit\ClientLimits;
use Signalbox\Log\SendLogInterface;
use Signalbox\Log\SignalboxSchema;
use Signalbox\Mcp\ListPartnersTool;
use Signalbox\Mcp\ListSendsTool;
use Signalbox\Tests\Fixtures\CausedProviders;
use Signalbox\Tests\Fixtures\CausedWorkProviders;
use Signalbox\Tests\Fixtures\PartnerResponses;
use Signalbox\Tests\Fixtures\RunningStep;
use Signalbox\Tests\Fixtures\TestKernel;
use Switchyard\Contracts\Correlation\CausedFactsProviderInterface;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Correlation\ObjectSectionProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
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

        $sends = $this->page('/switchyard/signalbox/sends?group=none');
        self::assertStringContainsString('/contacts/4711', $sends);
        self::assertStringNotContainsString('secret-key', $sends);
    }

    public function testAUnitOfWorkIsToldInFactsAndInASectionOfItsPage(): void
    {
        $running = self::getContainer()->get(RunningStep::class);
        \assert($running instanceof RunningStep);
        $run = new ObjectReference('fluxx', 'run', '412');
        $running->work = $run;
        $running->cause = new ObjectReference('fluxx', 'step', '412/contacts_read');
        $this->client()->request('GET', 'contacts/4711')->getContent();
        $this->client()->request('GET', 'contacts/4712')->getContent();
        $running->cause = $running->work = null;
        $this->flush();

        $providers = self::getContainer()->get(CausedWorkProviders::class);
        \assert($providers instanceof CausedWorkProviders);
        $facts = [...$providers->facts][0] ?? self::fail('no facts provider');
        \assert($facts instanceof CausedFactsProviderInterface);
        $sections = [...$providers->sections][0] ?? self::fail('no section provider');
        \assert($sections instanceof ObjectSectionProviderInterface);

        $told = $facts->factsFor($run);
        self::assertSame(['loopline 2 sends'], array_map(static fn ($fact): string => $fact->text, $told));
        self::assertSame('/switchyard/signalbox/sends?work=fluxx:run:412&group=cause&partner=loopline', $told[0]->url);
        self::assertSame([], $facts->factsFor(new ObjectReference('fluxx', 'run', '413')), 'nothing for a run that sent nothing');

        $section = $sections->section($run) ?? self::fail('no section for the run');
        self::assertSame(['Partner calls', 2, Tone::Neutral], [$section->title, $section->count, $section->tone]);
        self::assertSame('loopline', $section->cards[0]->title);
        self::assertSame(['2', '0', '0'], array_map(static fn ($fact): string => $fact->value, \array_slice($section->cards[0]->facts, 0, 3)));
        self::assertSame(2, array_sum(($section->cards[0]->series ?? self::fail('no series'))->values));
        $table = $section->table ?? self::fail('no table');
        self::assertCount(1, $table->rows);
        self::assertSame(['loopline', '2'], [$table->rows[0]->cells[1]->text, $table->rows[0]->cells[2]->text]);
        self::assertSame('All 2 sends in Signalbox', $section->urlLabel);
        self::assertNull($sections->section(new ObjectReference('fluxx', 'run', '413')));
    }

    public function testTheSendsAreGroupedByTheirUnitOfWorkThenByRequest(): void
    {
        $running = self::getContainer()->get(RunningStep::class);
        \assert($running instanceof RunningStep);
        $running->work = new ObjectReference('fluxx', 'run', '412');
        $running->cause = new ObjectReference('fluxx', 'step', '412/contacts_read');
        $this->client()->request('GET', 'contacts/4711')->getContent();
        $this->client()->request('GET', 'contacts/4712')->getContent();
        $running->cause = new ObjectReference('fluxx', 'step', '412/contacts_write');
        $this->client()->request('POST', 'contacts')->getContent();
        $running->cause = $running->work = null;
        $this->client()->request('GET', 'contacts/1')->getContent();
        $this->flush();

        $connection = self::getContainer()->get('signalbox_test.connection');
        \assert($connection instanceof Connection);
        self::assertSame(['fluxx:step:412/contacts_read', 'fluxx:run:412'], $connection->fetchNumeric('SELECT cause, work FROM signalbox_send ORDER BY sent_at, id'));

        $byCause = $this->page('/switchyard/signalbox/sends');
        self::assertSame(2, substr_count($byCause, '<details class="sb-group'), 'one group for the run, one for the sends without a cause');
        self::assertStringContainsString('data-refresh-keep="cause:fluxx:run:412"', $byCause);
        self::assertStringContainsString('<b class="n">3 sends</b>', $byCause);
        self::assertStringContainsString('<span class="sb-req"><b>GET</b> /contacts/{id}</span>', $byCause);
        self::assertStringContainsString('200 × 2', $byCause);
        self::assertStringContainsString('no cause recorded', $byCause);

        $byRequest = $this->page('/switchyard/signalbox/sends?group=endpoint');
        self::assertStringContainsString('data-refresh-keep="endpoint:loopline GET /contacts/{id}"', $byRequest);
        self::assertStringContainsString('data-refresh-keep="endpoint:loopline POST /contacts"', $byRequest);

        $list = $this->page('/switchyard/signalbox/sends?work=fluxx:run:412&endpoint=/contacts/{id}&method=GET');
        self::assertSame(2, substr_count($list, 'class="sy-tr" role="row" href='), 'the link of a request lands on its sends, as a list');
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

        $home = $this->page('/switchyard/signalbox/');
        self::assertSame(3, substr_count($home, 'data-refresh-region="home-'), 'The live indicator stays out of what it refreshes.');
        self::assertStringContainsString('<div class="sy-pulse">', $home);
        self::assertMatchesRegularExpression('#<a class="sy-feed-row" href="/switchyard/signalbox/sends/[^"]+"><span class="sy-dot ok" aria-hidden="true"></span><span><b>loopline</b><span class="what">GET /contacts/\{id\} · 200</span>#', $home);
        self::assertStringNotContainsString('sy-kpi', $home, 'No figures grid on the home page.');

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

    public function testTheSendsAStepCausedAreListedForItsPage(): void
    {
        $step = new ObjectReference('fluxx', 'step', '42/notify');
        $running = self::getContainer()->get(RunningStep::class);
        \assert($running instanceof RunningStep);
        $running->cause = $step;
        $this->client()->request('POST', 'contacts')->getContent();
        $running->cause = null;
        $this->client()->request('GET', 'contacts/4711')->getContent();
        $this->flush();

        $providers = self::getContainer()->get(CausedProviders::class);
        \assert($providers instanceof CausedProviders);
        $caused = [];
        foreach ($providers->providers as $provider) {
            self::assertInstanceOf(CausedObjectsProviderInterface::class, $provider);
            $caused = [...$caused, ...$provider->causedBy($step)];
        }

        self::assertCount(1, $caused, 'only the call made while the step ran');
        self::assertSame(['signalbox', 'send'], [$caused[0]->product, $caused[0]->type]);
        self::assertStringContainsString('/contacts', $this->page('/switchyard/signalbox/sends/'.$caused[0]->id), 'the reference opens its send');
    }

    public function testAnAgentGoesFromAPartnerToItsProblemAndToTheSendsAStepCaused(): void
    {
        if (!interface_exists(AgentToolInterface::class)) {
            self::markTestSkipped('The agent tools need switchyard-kit 1.10.');
        }
        $running = self::getContainer()->get(RunningStep::class);
        \assert($running instanceof RunningStep);
        $running->cause = new ObjectReference('fluxx', 'step', '42/notify');
        $this->client()->request('GET', 'contacts/4711', ['query' => ['token' => 'never-shown']])->getContent();
        $this->responses()->next[] = new MockResponse('[{"message":"Email: invalid email address","errorCode":"INVALID_EMAIL_ADDRESS"}]', ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']]);
        try {
            $this->client()->request('POST', 'contacts', ['json' => ['Email' => 'priya.nair@example']])->getContent();
        } catch (PartnerCallFailed) {
        }
        $running->cause = null;
        $this->flush();
        $board = self::getContainer()->get(Board::class);
        $limits = self::getContainer()->get(ClientLimits::class);
        $router = self::getContainer()->get('router');
        \assert($board instanceof Board && $limits instanceof ClientLimits && $router instanceof UrlGeneratorInterface);
        $context = AgentToolContext::for(baseUrl: 'https://app.example.com');

        $partners = new ListPartnersTool($board, $limits, $router);
        $listed = $partners->call(AgentToolArguments::of(['partner' => 'signalbox:partner:loopline'], $partners->definition()->input), $context)->text;
        self::assertStringContainsString('| [loopline](https://app.example.com/switchyard/signalbox/partners/loopline) | crm.example.test | ok | 2 / 1 | 50 % | rejected 400 |', $listed);
        self::assertMatchesRegularExpression('/\| \[signalbox:problem:[0-9a-f-]+\]\([^)]+\) \| loopline \| rejected \| POST \/contacts \| 1 \| [^|]*Email: invalid email address/', $listed);

        $sends = new ListSendsTool($board, $router);
        $listed = $sends->call(AgentToolArguments::of(['cause' => 'fluxx:step:42/notify'], $sends->definition()->input), $context)->text;
        self::assertStringContainsString('2 sends, newest first.', $listed);
        self::assertStringContainsString('| loopline | GET /contacts/4711 | 200 |', $listed);
        self::assertStringContainsString('| loopline | POST /contacts | 400 | rejected INVALID_EMAIL_ADDRESS |', $listed);
        self::assertStringNotContainsString('never-shown', $listed);
        self::assertStringNotContainsString('priya.nair', $listed);
        self::assertStringContainsString('1 sends', $sends->call(AgentToolArguments::of(['result' => 'failed', 'limit' => 1], $sends->definition()->input), $context)->text);

        $this->expectException(AgentToolFailure::class);
        $partners->call(AgentToolArguments::of(['partner' => 'nowhere'], $partners->definition()->input), $context);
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
