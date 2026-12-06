<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Suite\SignalboxLinks;
use Signalbox\Dashboard\Suite\SignalboxReferences;
use Signalbox\Error\Category;
use Signalbox\Log\DbalSendLog;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\SignalboxSchema;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Link\LinkActivity;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SignalboxLinksTest extends TestCase
{
    private Connection $connection;
    private DbalSendLog $log;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        new SignalboxSchema($this->connection)->apply();
        $this->log = new DbalSendLog($this->connection, new Problems($this->connection));
    }

    public function testEachClientAndFileChannelSendsToItsPartnerOrItsTarget(): void
    {
        self::assertSame([
            'signalbox:client:crm_api|sends|partner:crm',
            'signalbox:client:portal|sends|tollbooth:api:wholesale',
            'signalbox:channel:carrier|sends|partner:carrier',
        ], array_map(static fn (Link $link): string => $link->key(), iterator_to_array($this->links()->links(), false)));
    }

    public function testTheSendsTellWhatFlowedAndTheirCausesWhatCalledTheClient(): void
    {
        $this->send('crm_api', 'http', 'fluxx:step:run1/push');
        $this->send('crm_api', 'http', 'fluxx:step:run1/push', Category::Rejected, '-1 minute');
        $this->send('crm_api', 'http', 'signalbox:token:crm_api', null, '-10 seconds');
        $this->send('carrier', 'file', null);
        $this->send('main', 'mail', 'fluxx:step:run2/notify');
        $this->log->flush();

        $activity = [];
        foreach ($this->links()->activity(new \DateTimeImmutable('-1 hour')) as $seen) {
            $activity[$seen->link->key()] = $seen;
        }

        ksort($activity);
        self::assertSame(['fluxx:step:run1/push|calls|signalbox:client:crm_api', 'signalbox:channel:carrier|sends|partner:carrier', 'signalbox:client:crm_api|sends|partner:crm'], array_keys($activity));
        self::assertSame([2, 1, true], self::summary($activity['fluxx:step:run1/push|calls|signalbox:client:crm_api']));
        self::assertSame([3, 1, false], self::summary($activity['signalbox:client:crm_api|sends|partner:crm']), 'the token renewal after the refusal went through');
        self::assertSame([1, 0, false], self::summary($activity['signalbox:channel:carrier|sends|partner:carrier']));
    }

    public function testSendsCountOnTheDeclaredEndTheirCauseBelongsTo(): void
    {
        $this->send('crm_api', 'http', 'fluxx:step:run1/push', origin: 'fluxx:workflow:stock_export');
        $this->send('crm_api', 'http', 'fluxx:step:run2/push', Category::Rejected, '-1 minute', 'fluxx:workflow:stock_export');
        $this->send('crm_api', 'http', 'fluxx:step:run3/push');
        $this->log->flush();

        $activity = [];
        foreach ($this->links()->activity(new \DateTimeImmutable('-1 hour')) as $seen) {
            $activity[$seen->link->key()] = $seen;
        }

        self::assertSame([2, 1, true], self::summary($activity['fluxx:workflow:stock_export|calls|signalbox:client:crm_api'] ?? self::fail('one row for the workflow')));
        self::assertArrayHasKey('fluxx:step:run3/push|calls|signalbox:client:crm_api', $activity, 'a send recorded without its origin keeps its cause');
        self::assertArrayNotHasKey('fluxx:step:run1/push|calls|signalbox:client:crm_api', $activity);
    }

    public function testClientsAndChannelsResolveFromTheConfiguration(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => '/'.$route.'?'.http_build_query($parameters));
        $references = new SignalboxReferences($urls, ['crm_api'], ['carrier']);

        self::assertSame('/signalbox_partner?name=crm_api', $references->resolve(ObjectReference::fromString('signalbox:client:crm_api'))?->url);
        self::assertSame('/signalbox_sends?channel=file&partner=carrier', $references->resolve(ObjectReference::fromString('signalbox:channel:carrier'))?->url);
        self::assertNull($references->resolve(ObjectReference::fromString('signalbox:client:renamed')));
    }

    /**
     * @return array{int, int, bool}
     */
    private static function summary(LinkActivity $activity): array
    {
        return [$activity->count, $activity->failed, $activity->lastFailed()];
    }

    private function links(): SignalboxLinks
    {
        return new SignalboxLinks(
            ['crm_api' => ['partner' => 'crm', 'target' => null], 'portal' => ['partner' => 'portal', 'target' => 'tollbooth:api:wholesale']],
            ['carrier' => 'carrier'],
            $this->connection,
        );
    }

    private function send(string $partner, string $channel, ?string $cause, ?Category $category = null, string $when = '-5 minutes', ?string $origin = null): void
    {
        $this->log->record(new Send(
            id: bin2hex(random_bytes(8)),
            partner: $partner,
            channel: $channel,
            method: 'POST',
            url: 'https://partner.example/x',
            endpoint: '/x',
            status: null === $category ? 200 : 400,
            category: $category,
            errorCode: null,
            errorMessage: null,
            durationMs: 50,
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable($when),
            cause: $cause,
            origin: $origin,
        ));
    }
}
