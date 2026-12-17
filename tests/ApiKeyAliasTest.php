<?php
/*
 * Created on   : Thu Dec 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ApiKeyAliasTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Contracts\Abstracts\NamedEntity;
use Tests\Contracts\Test;
use Tests\TestEntities\StringChecker;

class ApiKeyAliasTest extends Test {
    private const PAYLOAD = ['$ref' => 'groups/7', 'name' => 'Team', 'costs (net)' => 12.5];

    public function test_aliased_keys_are_read_into_their_property(): void {
        $entity = new AliasedEntity(self::PAYLOAD);

        $this->assertSame('groups/7', $entity->getRef());
        $this->assertSame(12.5, $entity->getCostsNet());
    }

    public function test_aliased_keys_are_read_from_a_decoded_object(): void {
        $entity = new AliasedEntity(json_decode('{"$ref":"groups/7","costs (net)":3}'));

        $this->assertSame('groups/7', $entity->getRef());
        $this->assertSame(3.0, $entity->getCostsNet());
    }

    public function test_to_array_writes_the_payload_key_back_in_property_order(): void {
        $this->assertSame(self::PAYLOAD, (new AliasedEntity(self::PAYLOAD))->toArray());
    }

    public function test_entities_without_aliases_are_unchanged(): void {
        $this->assertSame([], StringChecker::apiKeyAliases());

        $checker = new StringChecker(['stringVar1' => 'a', 'stringVar5' => 'b', '$ref' => 'dropped']);

        $this->assertSame(['stringVar1' => 'a', 'stringVar5' => 'b'], $checker->toArray());
    }
}

class AliasedEntity extends NamedEntity {
    protected ?string $ref = null;
    protected ?string $name = null;
    protected ?float $costs_net = null;

    public static function apiKeyAliases(): array {
        return ['$ref' => 'ref', 'costs (net)' => 'costs_net'];
    }

    public function getRef(): ?string {
        return $this->ref;
    }

    public function getCostsNet(): ?float {
        return $this->costs_net;
    }
}
