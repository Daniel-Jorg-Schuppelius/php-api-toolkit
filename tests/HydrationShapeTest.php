<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : HydrationShapeTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use APIToolkit\Contracts\Abstracts\{NamedEntity, NamedValues};
use APIToolkit\Entities\Common\Address;
use APIToolkit\Entities\{GUID, ID};
use CommonToolkit\Enums\{CountryCode, CurrencyCode};
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Contracts\Test;
use UnexpectedValueException;

/** Paket-Vollscan 2026-12-25, api-02 und api-14: Fremdantworten wählen keine Klasse und brechen keinen Lauf mit einem TypeError ab. */
class HydrationShapeTest extends Test {
    public function test_payload_cannot_choose_the_class_to_instantiate(): void {
        ShapeGadget::$created = 0;

        $page = new ShapePage(['valueClassName' => ShapeGadget::class, 'entityName' => 'Injected', 'content' => [['id' => 1]]]);

        $this->assertSame(0, ShapeGadget::$created);
        $this->assertSame(ShapePage::class, $page->getEntityName());
        $this->assertInstanceOf(ShapeItems::class, $page->getContent());
    }

    public function test_redeclared_internal_property_is_no_data_either(): void {
        ShapeGadget::$created = 0;

        new class(['valueClassName' => ShapeGadget::class, 'content' => []]) extends ShapePage {
            protected string $valueClassName = ShapeItems::class;
        };

        $this->assertSame(0, ShapeGadget::$created);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function wrongShapes(): array {
        return [
            'text as int' => [['count' => 'abc']],
            'list as int' => [['count' => [1]]],
            'list as string' => [['name' => ['a', 'b']]],
            'text as list' => [['tags' => 'x']],
            'text as union' => [['mixedNumber' => 'x']],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('wrongShapes')]
    public function test_required_property_reports_a_wrong_shape_as_exception(array $payload): void {
        $this->expectException(UnexpectedValueException::class);
        new ShapeRequired($payload);
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('wrongShapes')]
    public function test_nullable_property_becomes_null(array $payload): void {
        $entity = new ShapeNullable($payload);

        $this->assertNull($entity->value((string) array_key_first($payload)));
    }

    public function test_fitting_values_are_still_converted(): void {
        $entity = new ShapeNullable(['count' => '12', 'name' => 3.5, 'tags' => ['a'], 'mixedNumber' => 1.5]);

        $this->assertSame([12, '3.5', ['a'], 1.5], [$entity->value('count'), $entity->value('name'), $entity->value('tags'), $entity->value('mixedNumber')]);
    }

    /** An entity without data must not send an enum case, an ID or a GUID nobody chose. */
    public function test_entity_without_data_invents_no_values(): void {
        $entity = new ShapeEmpty;

        $this->assertNull($entity->value('currency'));
        $this->assertNull($entity->value('id'));
        $this->assertNull($entity->value('guid'));
        $this->assertNull($entity->value('date'));
        $this->assertInstanceOf(ShapeItem::class, $entity->value('item'), 'nested entities stay ready to be filled');
        $this->assertStringNotContainsString('AED', $entity->toJson());
    }

    public function test_address_without_data_is_a_german_one_and_answers_every_question(): void {
        $address = new Address;

        $this->assertSame(CountryCode::Germany, $address->getCountryCode());
        $this->assertFalse($address->isValidZip());
        $this->assertFalse($address->isValid());
        $this->assertNull($address->getFormattedZip());
        $this->assertNull($address->getGermanState());
        $this->assertSame('', $address->getFullAddress());
    }

    public function test_address_without_zip_answers_every_question(): void {
        $address = new Address(['city' => 'Wien', 'countryCode' => 'AT']);

        $this->assertSame(CountryCode::Austria, $address->getCountryCode());
        $this->assertFalse($address->isValid());
        $this->assertStringContainsString('Wien', $address->getFullAddress());
    }
}

class ShapeEmpty extends NamedEntity {
    protected ?CurrencyCode $currency = null;
    protected ?ID $id = null;
    protected ?GUID $guid = null;
    protected ?DateTime $date = null;
    protected ?ShapeItem $item = null;

    public function value(string $property): mixed {
        return get_object_vars($this)[$property];
    }
}

class ShapeGadget {
    public static int $created = 0;

    public function __construct(public readonly mixed $payload) {
        self::$created++;
    }
}

class ShapeItem extends NamedEntity {
    protected ?int $id = null;
}

/** @extends NamedValues<ShapeItem> */
class ShapeItems extends NamedValues {
    protected string $valueClassName = ShapeItem::class;
}

class ShapePage extends NamedEntity {
    /** @var NamedValues<ShapeItem>|null */
    protected ?NamedValues $content = null;

    /** @param array<string, mixed>|object|null $data */
    public function __construct(array|object|null $data = null, ?LoggerInterface $logger = null) {
        $this->valueClassName = ShapeItems::class;
        parent::__construct($data, $logger);
    }

    /** @return NamedValues<ShapeItem>|null */
    public function getContent(): ?NamedValues {
        return $this->content;
    }
}

class ShapeRequired extends NamedEntity {
    protected int $count;
    protected string $name;
    /** @var array<int, string> */
    protected array $tags;
    protected int|float $mixedNumber;
}

class ShapeNullable extends NamedEntity {
    protected ?int $count = null;
    protected ?string $name = null;
    /** @var array<int, string>|null */
    protected ?array $tags = null;
    protected int|float|null $mixedNumber = null;

    public function value(string $property): mixed {
        return get_object_vars($this)[$property];
    }
}
