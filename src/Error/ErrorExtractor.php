<?php

declare(strict_types=1);

namespace Signalbox\Error;

/**
 * Finds the partner's own message and code in an error response, with the paths configured for the
 * partner (first path found wins), then common places, then the text of the body.
 *
 * @internal
 */
final readonly class ErrorExtractor
{
    private const array MESSAGE_PATHS = ['error_description', 'error.message', 'errors.0.message', 'errors.0.detail', 'detail', 'message', 'title', 'error'];
    private const array CODE_PATHS = ['error.code', 'errors.0.errorCode', 'errors.0.code', 'code', 'error'];
    private const int MAX = 500;

    /**
     * @param list<string> $messagePaths
     * @param list<string> $codePaths
     */
    public function __construct(
        private array $messagePaths = [],
        private array $codePaths = [],
    ) {
    }

    /**
     * @return array{message: ?string, code: ?string}
     */
    public function extract(string $body, ?string $contentType = null): array
    {
        $body = trim($body);
        if ('' === $body) {
            return ['message' => null, 'code' => null];
        }

        $data = json_decode($body, true);
        if (\is_array($data)) {
            // A list of errors at the root ([{"message": …}]) reads like "errors".
            if (array_is_list($data)) {
                $data = ['errors' => $data];
            }

            $message = $this->first($data, [...$this->messagePaths, ...self::MESSAGE_PATHS]);
            $code = $this->first($data, [...$this->codePaths, ...self::CODE_PATHS]);

            return ['message' => $message, 'code' => $code === $message ? null : $code];
        }

        if (str_contains((string) $contentType, 'html') || str_starts_with($body, '<')) {
            if (preg_match('~<title[^>]*>(.*?)</title>~is', $body, $m)) {
                return ['message' => $this->clip(html_entity_decode(trim($m[1]))), 'code' => null];
            }

            $body = strip_tags($body);
        }

        return ['message' => $this->clip((string) preg_replace('/\s+/', ' ', $body)), 'code' => null];
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $paths
     */
    private function first(array $data, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = $data;
            foreach (explode('.', $path) as $key) {
                if (!\is_array($value) || !\array_key_exists($key, $value)) {
                    continue 2;
                }
                $value = $value[$key];
            }

            if (\is_string($value) && '' !== trim($value)) {
                return $this->clip(trim($value));
            }
            if (\is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    private function clip(string $text): string
    {
        return mb_strlen($text) > self::MAX ? mb_substr($text, 0, self::MAX).'…' : $text;
    }
}
