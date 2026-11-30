<?php

declare(strict_types=1);

namespace Signalbox\Tests\Unit\Error;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Signalbox\Error\ErrorExtractor;

final class ErrorExtractorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, ?string, ?string}>
     */
    public static function bodies(): iterable
    {
        yield 'OAuth: the description is the message, the error the code' => ['{"error":"invalid_token","error_description":"Session expired or invalid"}', null, 'Session expired or invalid', 'invalid_token'];
        yield 'a list of errors at the root, Salesforce style' => ['[{"message":"Email: invalid email address","errorCode":"INVALID_EMAIL_ADDRESS","fields":["Email"]}]', null, 'Email: invalid email address', 'INVALID_EMAIL_ADDRESS'];
        yield 'an error object' => ['{"error":{"code":"rate_limited","message":"Too many requests"}}', null, 'Too many requests', 'rate_limited'];
        yield 'problem details' => ['{"type":"about:blank","title":"Unprocessable","detail":"\"anna.k@@example.com\" in row 57 is not an email address","status":422}', 'application/problem+json', '"anna.k@@example.com" in row 57 is not an email address', null];
        yield 'a numeric code' => ['{"code":4011,"message":"Unknown API key"}', null, 'Unknown API key', '4011'];
        yield 'a bare error string is a message, not also a code' => ['{"error":"busy"}', null, 'busy', null];
        yield 'an HTML page gives its title' => ['<!doctype html><html><head><title>503 Service Temporarily Unavailable</title></head><body><h1>Service Temporarily Unavailable</h1></body></html>', 'text/html', '503 Service Temporarily Unavailable', null];
        yield 'an HTML page without a title gives its text' => ["<html><body><h1>Bad gateway</h1>\n\n<p>nginx</p></body></html>", 'text/html; charset=utf-8', 'Bad gateway nginx', null];
        yield 'plain text' => ["Internal   error\n  try later", 'text/plain', 'Internal error try later', null];
        yield 'nothing' => ['   ', null, null, null];
    }

    #[DataProvider('bodies')]
    public function testItFindsThePartnersOwnMessageAndCode(string $body, ?string $contentType, ?string $message, ?string $code): void
    {
        self::assertSame(['message' => $message, 'code' => $code], (new ErrorExtractor())->extract($body, $contentType));
    }

    public function testThePathsConfiguredForAPartnerComeFirst(): void
    {
        $extractor = new ErrorExtractor(['fault.text'], ['fault.reason']);

        self::assertSame(
            ['message' => 'Parcel over 30 kg', 'code' => 'WEIGHT'],
            $extractor->extract('{"message":"Request failed","code":"E1","fault":{"text":"Parcel over 30 kg","reason":"WEIGHT"}}'),
        );
        self::assertSame(['message' => 'Request failed', 'code' => 'E1'], $extractor->extract('{"message":"Request failed","code":"E1"}'), 'a path not found falls back to the common places');
    }

    public function testALongMessageIsCut(): void
    {
        $message = (new ErrorExtractor())->extract(str_repeat('x', 900))['message'];

        self::assertSame(501, mb_strlen((string) $message));
        self::assertStringEndsWith('…', (string) $message);
    }
}
