<?php
/*
 * Created on   : Thu Dec 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RawContactValueTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Entities\Contact\EmailAddress;
use APIToolkit\Entities\Information\Link;
use Tests\Contracts\Test;

/**
 * Values go back to the source system as they came; only comparisons normalize.
 */
class RawContactValueTest extends Test {
    public function test_email_keeps_its_case_and_drops_surrounding_whitespace(): void {
        $email = new EmailAddress('  Max.Muster@Example.COM ');

        $this->assertSame('Max.Muster@Example.COM', $email->getValue());
        $this->assertSame(['emailAddress' => 'Max.Muster@Example.COM'], $email->toArray());
        $this->assertSame('max.muster@example.com', $email->normalize());
    }

    public function test_emails_compare_without_case(): void {
        $this->assertTrue((new EmailAddress('Max@Example.com'))->equals(new EmailAddress('max@example.COM')));
        $this->assertFalse((new EmailAddress('max@example.com'))->equals(new EmailAddress('moritz@example.com')));
        $this->assertTrue((new EmailAddress(null))->equals(new EmailAddress(null)));
        $this->assertFalse((new EmailAddress('max@example.com'))->equals(new EmailAddress(null)));
    }

    public function test_email_checks_work_on_the_raw_value_and_without_one(): void {
        $email = new EmailAddress('Someone@GMAIL.com');

        $this->assertTrue($email->isValid());
        $this->assertTrue($email->isFreeProvider());
        $this->assertSame('GMAIL.com', $email->getDomain());

        $empty = new EmailAddress(null);
        $this->assertNull($empty->normalize());
        $this->assertNull($empty->getDomain());
        $this->assertNull($empty->getLocalPart());
        $this->assertFalse($empty->isDisposable());
        $this->assertFalse($empty->isFreeProvider());
    }

    public function test_link_keeps_its_spelling(): void {
        $link = new Link('HTTPS://Example.com:443');

        $this->assertSame('HTTPS://Example.com:443', $link->getValue());
        $this->assertSame(['link' => 'HTTPS://Example.com:443'], $link->toArray());
        $this->assertSame('https://example.com/', $link->normalize());
    }

    public function test_links_compare_normalized(): void {
        $this->assertTrue((new Link('HTTPS://Example.com:443'))->equals(new Link('https://example.com/')));
        $this->assertFalse((new Link('https://example.com/a'))->equals(new Link('https://example.com/b')));
        $this->assertSame('relative/path', (new Link('relative/path'))->normalize());
        $this->assertNull((new Link(null))->normalize());
    }
}
