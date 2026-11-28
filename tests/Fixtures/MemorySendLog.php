<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Signalbox\Log\Send;
use Signalbox\Log\SendLogInterface;

final class MemorySendLog implements SendLogInterface
{
    /** @var list<Send> */
    public array $sends = [];

    public function record(Send $send): void
    {
        $this->sends[] = $send;
    }

    public function flush(): void
    {
    }

    public function last(): Send
    {
        return $this->sends[\count($this->sends) - 1] ?? throw new \LogicException('Nothing was logged.');
    }
}
