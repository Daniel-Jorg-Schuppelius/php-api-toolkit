<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EndpointPathSegmentTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Contracts\Abstracts\API\EndpointAbstract;
use APIToolkit\Contracts\Interfaces\NamedEntityInterface;
use APIToolkit\Entities\ID;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\Test;

/**
 * Eine fremde ID darf im Pfad nur ein Segment sein — nie ein anderer Pfad und
 * keine angehängte Query (Paket-Vollscan 2026-12-25, orgamax-04).
 */
class EndpointPathSegmentTest extends Test {
    private static function segment(string|int $value): string {
        $endpoint = new class extends EndpointAbstract {
            public function __construct() {}

            public function get(?ID $id = null): ?NamedEntityInterface {
                return null;
            }

            public static function encode(string|int $value): string {
                return self::pathSegment($value);
            }
        };

        return $endpoint::encode($value);
    }

    public function test_plain_ids_stay_readable(): void {
        $this->assertSame('4711', self::segment(4711));
        $this->assertSame('e9066f04-8cc7-4616-93f8-ac9ecc8479c8', self::segment('e9066f04-8cc7-4616-93f8-ac9ecc8479c8'));
        $this->assertSame('RE-2026_1.A~b', self::segment(' RE-2026_1.A~b '));
    }

    public function test_path_query_and_fragment_characters_are_encoded(): void {
        $this->assertSame('5%2F..%2F..%2Fusers', self::segment('5/../../users'));
        $this->assertSame('5%3Fforce%3D1%23x', self::segment('5?force=1#x'));
        $this->assertSame('%252e%252e', self::segment('%2e%2e'));
    }

    /** @return array<string, array{string}> */
    public static function unusableValues(): array {
        return ['empty' => [''], 'blank' => ['  '], 'dot' => ['.'], 'dot dot' => ['..']];
    }

    #[DataProvider('unusableValues')]
    public function test_unusable_values_are_rejected(string $value): void {
        $this->expectException(InvalidArgumentException::class);
        self::segment($value);
    }
}
