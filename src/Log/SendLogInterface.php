<?php

declare(strict_types=1);

namespace Signalbox\Log;

/**
 * Where sends are recorded. Writes may be buffered: flush() writes what is pending.
 */
interface SendLogInterface
{
    public function record(Send $send): void;

    public function flush(): void;
}
