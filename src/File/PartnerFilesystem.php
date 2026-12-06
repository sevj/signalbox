<?php

declare(strict_types=1);

namespace Signalbox\File;

use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Error\Category;
use Signalbox\Log\Files;
use Signalbox\Log\Redactor;
use Signalbox\Log\Send;
use Signalbox\Log\SendLogInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A partner's storage (its SFTP, its bucket) as the application writes to it: the same Flysystem
 * operator, with every write, move, copy and deletion logged as a send of the "file" channel. A failure
 * is logged with the partner's message and classified, then the original exception is thrown again, so
 * the application's catch blocks keep working. Reads are not logged: what comes in is Tollbooth's.
 */
final readonly class PartnerFilesystem implements FilesystemOperator
{
    public function __construct(
        private FilesystemOperator $storage,
        private string $partner,
        private SendLogInterface $log,
        private Files $files,
        private Redactor $redactor = new Redactor(),
        private ?SendContext $context = null,
        private ?CurrentCause $cause = null,
        private bool $keep = false,
        private int $keepDays = 7,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->logged('WRITE', $location, null, \strlen($contents), hash('sha256', $contents), $contents, fn () => $this->storage->write($location, $contents, $config));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function writeStream(string $location, $contents, array $config = []): void
    {
        $size = null;
        $sha = null;
        if (\is_resource($contents) && stream_get_meta_data($contents)['seekable']) {
            $start = ftell($contents);
            $context = hash_init('sha256');
            $size = hash_update_stream($context, $contents);
            $sha = hash_final($context);
            fseek($contents, false === $start ? 0 : $start);
        }

        $this->logged('WRITE', $location, null, $size, $sha, null, fn () => $this->storage->writeStream($location, $contents, $config));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function move(string $source, string $destination, array $config = []): void
    {
        $this->logged('MOVE', $source, $destination, null, null, null, fn () => $this->storage->move($source, $destination, $config));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function copy(string $source, string $destination, array $config = []): void
    {
        $this->logged('COPY', $source, $destination, null, null, null, fn () => $this->storage->copy($source, $destination, $config));
    }

    public function delete(string $location): void
    {
        $this->logged('DELETE', $location, null, null, null, null, fn () => $this->storage->delete($location));
    }

    public function deleteDirectory(string $location): void
    {
        $this->logged('DELETE', $location.'/', null, null, null, null, fn () => $this->storage->deleteDirectory($location));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function createDirectory(string $location, array $config = []): void
    {
        $this->storage->createDirectory($location, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->storage->setVisibility($path, $visibility);
    }

    public function fileExists(string $location): bool
    {
        return $this->storage->fileExists($location);
    }

    public function directoryExists(string $location): bool
    {
        return $this->storage->directoryExists($location);
    }

    public function has(string $location): bool
    {
        return $this->storage->has($location);
    }

    public function read(string $location): string
    {
        return $this->storage->read($location);
    }

    public function readStream(string $location)
    {
        return $this->storage->readStream($location);
    }

    public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
    {
        return $this->storage->listContents($location, $deep);
    }

    public function lastModified(string $path): int
    {
        return $this->storage->lastModified($path);
    }

    public function fileSize(string $path): int
    {
        return $this->storage->fileSize($path);
    }

    public function mimeType(string $path): string
    {
        return $this->storage->mimeType($path);
    }

    public function visibility(string $path): string
    {
        return $this->storage->visibility($path);
    }

    /**
     * @param \Closure(): void $operation
     */
    private function logged(string $method, string $path, ?string $target, ?int $size, ?string $sha, ?string $contents, \Closure $operation): void
    {
        $started = hrtime(true);
        $error = null;

        try {
            $operation();
        } catch (\Throwable $e) {
            $error = $e;
        }

        $id = Uuid::v7()->toRfc4122();
        $message = null !== $error ? self::partnerMessage($error) : null;
        [$cause, $work, $origin] = $this->cause?->now() ?? [null, null, null];
        $this->log->record(new Send(
            id: $id,
            partner: $this->partner,
            channel: 'file',
            method: $method,
            url: 'file:'.$path.(null !== $target ? ' → '.$target : ''),
            endpoint: $this->redactor->file($path),
            status: null,
            category: null !== $error ? self::category($message) : null,
            errorCode: null !== $error ? (new \ReflectionClass($error))->getShortName() : null,
            errorMessage: $message,
            durationMs: (int) round((hrtime(true) - $started) / 1e6),
            attempts: 1,
            requestId: null,
            sentAt: new \DateTimeImmutable(),
            cause: $cause,
            tags: $this->context?->current() ?? [],
            work: $work,
            origin: $origin,
        ));
        $this->log->flush();
        $this->files->record($id, $path, $target, $size, $sha, $this->keep && null === $error ? $contents : null, $this->keep ? new \DateTimeImmutable('+'.$this->keepDays.' days') : null);

        if (null !== $error) {
            throw $error;
        }
    }

    /**
     * The innermost message, which is the storage's own words ("Permission denied", "AccessDenied").
     */
    private static function partnerMessage(\Throwable $error): string
    {
        $messages = [];
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            $text = trim($e->getMessage());
            if ('' !== $text) {
                $messages[] = $text;
            }
        }

        return mb_substr(implode(' — ', array_unique($messages)), 0, 1000);
    }

    /**
     * Files have no status code: the category is read from what the storage said.
     */
    private static function category(string $message): Category
    {
        return match (true) {
            1 === preg_match('/connect|timed? ?out|resolve|unreachable|refused|handshake|network/i', $message) => Category::Network,
            1 === preg_match('/permission|denied|forbidden|unauthori[sz]ed|authenticat|credential|password|403|401/i', $message) => Category::Auth,
            1 === preg_match('/quota|no space|disk full|insufficient storage|slow ?down|throttl|429/i', $message) => Category::Quota,
            1 === preg_match('/5\d\d|internal error|service unavailable/i', $message) => Category::PartnerFailure,
            default => Category::Rejected,
        };
    }
}
