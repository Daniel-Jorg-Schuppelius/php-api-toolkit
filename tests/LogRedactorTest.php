<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LogRedactorTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\API\LogRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\Test;

class LogRedactorTest extends Test {
    /** @return array<string, array{string, bool}> */
    public static function headerNames(): array {
        return [
            'dhl' => ['dhl-api-key', true],
            'google' => ['x-goog-api-key', true],
            'glpi' => ['App-Token', true],
            'shopify' => ['X-Shopify-Access-Token', true],
            'gitlab' => ['PRIVATE-TOKEN', true],
            'signature' => ['X-Signature', true],
            'token budget' => ['X-RateLimit-Remaining-Tokens', false],
            'accept' => ['Accept', false],
            'trace id' => ['X-Request-Id', false],
        ];
    }

    #[DataProvider('headerNames')]
    public function test_headers_are_recognized_by_pattern(string $name, bool $sensitive): void {
        $this->assertSame($sensitive, (new LogRedactor)->isSensitiveHeader($name));
    }

    /** @return array<string, array{string, bool}> */
    public static function paramNames(): array {
        return [
            'snake' => ['access_token', true],
            'camel' => ['accessToken', true],
            'kebab' => ['access-token', true],
            'reseller login' => ['s_pw', true],
            'api key' => ['apiKey', true],
            'nested name' => ['db.password', true],
            'token budget' => ['max_tokens', false],
            'word ending in pass' => ['compass', false],
            'plain' => ['page', false],
        ];
    }

    #[DataProvider('paramNames')]
    public function test_params_are_recognized_by_pattern(string $name, bool $sensitive): void {
        $this->assertSame($sensitive, (new LogRedactor)->isSensitiveParam($name));
    }

    public function test_listed_names_extend_the_pattern_and_plain_headers_restrict_it(): void {
        $redactor = new LogRedactor(['X-Tenant'], ['pin'], ['Idempotency-Key']);

        $this->assertSame(
            ['x-tenant' => '[redacted]', 'Idempotency-Key' => 'abc', 'Accept' => 'text/plain'],
            $redactor->headers(['x-tenant' => 'geheim', 'Idempotency-Key' => 'abc', 'Accept' => 'text/plain'])
        );
        $this->assertSame(['PIN' => '[redacted]', 'list' => [['pin' => '[redacted]']]], $redactor->params(['PIN' => '1234', 'list' => [['pin' => '9']]]));
    }

    public function test_text_keeps_everything_but_the_secrets(): void {
        $text = 'cURL error 28: timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://user:pass@api.example.com/v1/x?include=a&include=b&api_key=GEHEIM&auth%5Btoken%5D=AUCH#t';

        $this->assertSame(
            'cURL error 28: timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.example.com/v1/x?include=a&include=b&api_key=%5Bredacted%5D&auth%5Btoken%5D=%5Bredacted%5D#t',
            (new LogRedactor)->text($text)
        );
    }

    public function test_uri_accepts_a_proxy_without_scheme(): void {
        $this->assertSame('proxy.local:8080', (new LogRedactor)->uri('user:pass@proxy.local:8080'));
        $this->assertSame('/files/a@b?page=2', (new LogRedactor)->uri('/files/a@b?page=2'));
    }
}
