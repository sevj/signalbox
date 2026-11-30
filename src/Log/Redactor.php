<?php

declare(strict_types=1);

namespace Signalbox\Log;

/**
 * Hides secrets in what is logged: query parameters and body fields whose name matches a pattern
 * (`password`, `*token*`…), and turns a path into its endpoint template (`/contacts/{id}`).
 *
 * @internal
 */
final readonly class Redactor
{
    public const string MASK = '[redacted]';
    public const array DEFAULT_PATTERNS = ['password', 'passwd', '*secret*', '*token*', '*api_key*', '*apikey*', 'signature', 'sig', 'key', 'code'];

    /**
     * @param list<string> $patterns shell patterns matched against names, case-insensitively
     * @param list<string> $paths    the client's declared endpoint templates ("PUT /stock/{sku}", "/contacts/{id}"), relative
     *                               to its base address: a path that ends like one is that endpoint, whatever its identifiers
     */
    public function __construct(private array $patterns = self::DEFAULT_PATTERNS, private array $paths = [])
    {
    }

    public function url(string $url): string
    {
        $query = parse_url($url, \PHP_URL_QUERY);
        if (!\is_string($query) || '' === $query) {
            return $url;
        }

        $parts = [];
        foreach (explode('&', $query) as $pair) {
            [$name] = explode('=', $pair, 2);
            $parts[] = $this->secret(urldecode($name)) ? $name.'='.urlencode(self::MASK) : $pair;
        }

        return str_replace('?'.$query, '?'.implode('&', $parts), $url);
    }

    /**
     * Masks secret fields of a JSON or form body; other text is returned as is.
     */
    public function body(string $body): string
    {
        $data = json_decode($body, true);
        if (\is_array($data)) {
            return json_encode($this->mask($data), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: $body;
        }

        if (1 === preg_match('/^[\w.%\[\]-]+=[^&]*(&[\w.%\[\]-]+=[^&]*)*$/', $body)) {
            return (string) preg_replace_callback('/(^|&)([^=&]+)=([^&]*)/', fn (array $m): string => $m[1].$m[2].'='.($this->secret(urldecode($m[2])) ? urlencode(self::MASK) : $m[3]), $body);
        }

        return $body;
    }

    /**
     * The path with its identifiers replaced, so calls to /contacts/42 and /contacts/43 group together.
     */
    public function endpoint(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        if (!\is_string($path) || '' === $path) {
            return '/';
        }

        foreach ($this->paths as $declared) {
            $template = '/'.ltrim((string) preg_replace('/^[A-Z]+\s+/', '', trim($declared)), '/');
            $pattern = '#^(.*?)'.preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($template, '#')).'/?$#';
            if (1 === preg_match($pattern, $path, $match)) {
                return rtrim($match[1], '/').$template;
            }
        }

        $segments = array_map(static function (string $segment): string {
            return match (true) {
                1 === preg_match('/^\d+$/', $segment) => '{id}',
                1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) => '{uuid}',
                // Letters with at least two digits, long enough to be an identifier (p_012, AB-1042, 003Dn00000abcd),
                // while oauth2, v2 or s3 stay as they are.
                1 === preg_match('/^(?=(?:.*\d){2})(?=.*[a-z])[\w-]{4,}$/i', $segment) => '{id}',
                // A code in parts with a digit, like a SKU (ER-NGHT-1K, SKU_7B): parts, not a word.
                1 === preg_match('/^(?=.*\d)(?=.*[a-z])[a-z0-9]+(?:[-_][a-z0-9]+){2,}$/i', $segment) => '{id}',
                default => $segment,
            };
        }, explode('/', $path));

        return implode('/', $segments);
    }

    /**
     * A file path with its numbers replaced, so the daily drops of one file group together:
     * /outbox/orders-20261129-0030.csv becomes /outbox/orders-{n}-{n}.csv.
     */
    public function file(string $path): string
    {
        return (string) preg_replace('/\d{2,}/', '{n}', '/'.ltrim($path, '/'));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && $this->secret($key) && !\is_array($value)) {
                $data[$key] = self::MASK;
            } elseif (\is_array($value)) {
                $data[$key] = $this->mask($value);
            }
        }

        return $data;
    }

    private function secret(string $name): bool
    {
        foreach ($this->patterns as $pattern) {
            if (fnmatch($pattern, $name, \FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }
}
