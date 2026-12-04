<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Signalbox\Dashboard\CauseExtension;
use Signalbox\Dashboard\SendGroup;
use Signalbox\Dashboard\SendGroupItem;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Switchyard\Kit\Reference\ReferencePreloaderInterface;

final class CauseExtensionTest extends TestCase
{
    public function testTheCausesOfAListAreAnnouncedTogetherWhateverItsRows(): void
    {
        $resolver = new class implements ObjectReferenceResolverInterface, ReferencePreloaderInterface {
            /** @var list<list<string>> */
            public array $preloaded = [];

            public function preload(array $references): void
            {
                $this->preloaded[] = array_map(strval(...), $references);
            }

            public function resolve(ObjectReference $reference): ?ResolvedReference
            {
                return null;
            }
        };
        $causes = new CauseExtension([$resolver]);
        $at = new \DateTimeImmutable();
        $group = new SendGroup('fluxx:run:1', $at, work: 'fluxx:run:1');
        $group->items[] = new SendGroupItem('fluxx:run:1', 'fluxx:step:1/push', 'crm', 'POST', '/contacts', $at);

        $causes->preload([$group]);
        $causes->preload(['id' => 'p1', 'causes' => [['cause' => 'fluxx:run:2'], ['cause' => null]], 'sends' => [['cause' => 'headway:execution:7']]]);

        self::assertSame([['fluxx:run:1', 'fluxx:step:1/push'], ['fluxx:run:2', 'headway:execution:7']], $resolver->preloaded);
    }
}
