<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\Suite\SignalboxHealthDetails;
use Signalbox\Http\PartnerClientFactory;
use Signalbox\Http\PartnerRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Translation\IdentityTranslator;

final class SignalboxHealthDetailsTest extends TestCase
{
    public function testTheHeadCountsTheClientsAndTheFilePartners(): void
    {
        $settings = ['base_uri' => 'https://crm.example', 'timeout' => null, 'auth_type' => 'api_key', 'expires_at' => null, 'bodies' => 'none', 'request_id_header' => null, 'health_path' => null, 'message_paths' => [], 'code_paths' => [], 'renew_before' => 60];
        $factory = (new \ReflectionClass(PartnerClientFactory::class))->newInstanceWithoutConstructor();
        $details = new SignalboxHealthDetails(new PartnerRegistry(['crm_api' => $settings, 'erp_api' => $settings], new ServiceLocator([]), $factory), new IdentityTranslator(), ['carrier' => []]);

        self::assertSame('signalbox', $details->product());
        self::assertSame(['health.headline.partners'], $details->headline(), 'one line in the head, translated with the count of 3');
        self::assertSame([], $details->facts());
        self::assertSame([], $details->probes(), 'Signalbox has no HTTP probe');
    }
}
