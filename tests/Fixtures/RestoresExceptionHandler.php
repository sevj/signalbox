<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

/**
 * A debug kernel installs Symfony's error handler when it boots; older Symfony releases leave it in place
 * at shutdown, which PHPUnit reports as risky. Put back whatever handler was there before the boot.
 */
trait RestoresExceptionHandler
{
    private mixed $exceptionHandlerBeforeBoot = null;

    private bool $restoresExceptionHandler = false;

    public function boot(): void
    {
        if (!$this->booted) {
            $this->exceptionHandlerBeforeBoot = self::currentExceptionHandler();
            $this->restoresExceptionHandler = true;
        }

        parent::boot();
    }

    public function shutdown(): void
    {
        parent::shutdown();

        if (!$this->restoresExceptionHandler) {
            return;
        }

        $this->restoresExceptionHandler = false;
        for ($i = 0; $i < 5 && self::currentExceptionHandler() !== $this->exceptionHandlerBeforeBoot; ++$i) {
            restore_exception_handler();
        }
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }
}
