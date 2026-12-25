<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : NamedEntity.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\Contracts\Abstracts;

use APIToolkit\Contracts\Interfaces\{NamedEntityInterface, NamedValueInterface};
use APIToolkit\Entities\ID;
use BackedEnum;
use DateTime;
use DateTimeImmutable;
use ERRORToolkit\Traits\ErrorLog;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Reflection;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use stdClass;
use Stringable;
use Throwable;
use TypeError;
use UnexpectedValueException;

abstract class NamedEntity implements NamedEntityInterface {
    use ErrorLog;

    protected string $entityName = '';
    protected string $valueClassName = '';

    /**
     * @param array<string, mixed>|object|null $data
     */
    public function __construct(array|object|null $data = null, ?LoggerInterface $logger = null) {
        $this->entityName = static::class;
        $this->initializeLogger($logger);

        if (!is_null($data)) {
            $this->setData($data);
        } else {
            $this->initialize();
        }
    }

    public function getEntityName(): string {
        return $this->entityName;
    }

    /**
     * Payload keys that are no PHP identifier ("$ref", SCIM URNs, "costs (net)") and
     * the property each one is read into. toArray() writes the property back under
     * the payload key; without an alias such keys were dropped.
     *
     * @return array<string, string> Payload key => property name
     */
    public static function apiKeyAliases(): array {
        return [];
    }

    /**
     * @param array<string, mixed>|object $data
     */
    public function setData(array|object $data): NamedEntityInterface {
        if (is_object($data)) {
            $data = (array) $data;
        }

        foreach (static::apiKeyAliases() as $apiKey => $property) {
            if (array_key_exists($apiKey, $data)) {
                $data[$property] = $data[$apiKey];
                unset($data[$apiKey]);
            }
        }

        $reflectionClass = new ReflectionClass($this);

        foreach ($data as $key => $val) {
            // entityName and valueClassName steer the hydration itself (valueClassName is instantiated). They are
            // no data, even when a subclass redeclares them — a payload must never choose the class to create.
            if (is_numeric($key) || property_exists(self::class, $key) || !$reflectionClass->hasProperty($key)) {
                $this->logDebug("The property $key does not exist in " . static::class);
                continue;
            }

            $property = $reflectionClass->getProperty($key);
            $type = $property->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $this->handleComplexType($key, $val, $type);
            } elseif ($type instanceof ReflectionNamedType) {
                $this->handleBasicType($key, $val, $type);
            } else {
                $this->assignRaw($key, $val, $type);
            }
        }

        return $this;
    }

    /**
     * Assign a value no conversion applies to. A payload of the wrong shape
     * is an error in the data and gets reported as one — a TypeError would
     * pass every catch (Exception) and end a whole sync run.
     */
    private function assignRaw(string $key, mixed $val, ?ReflectionType $type): void {
        try {
            $this->{$key} = $val;
        } catch (TypeError) {
            $this->rejectValue($key, $type, "Invalid value for $key: expected $type, got " . get_debug_type($val) . '.');
        }
    }

    /** A value that does not fit: null when the property allows it, an error otherwise. */
    private function rejectValue(string $key, ?ReflectionType $type, string $message): void {
        if ($type !== null && !$type->allowsNull()) {
            self::logErrorAndThrow(UnexpectedValueException::class, $message);
        }

        self::logError($message);
        $this->{$key} = null;
    }

    protected function handleBasicType(string $key, mixed $val, ReflectionNamedType $type): void {
        $typeName = $type->getName();

        $filterMap = [
            'bool' => FILTER_VALIDATE_BOOLEAN,
            'float' => FILTER_VALIDATE_FLOAT,
            'int' => FILTER_VALIDATE_INT,
        ];

        if ($typeName === 'float' && (is_float($val) || is_int($val))) {
            // filter_var() goes through a string and keeps only `precision` (14) digits.
            $this->{$key} = (float) $val;
        } elseif (array_key_exists($typeName, $filterMap) && !is_null($val)) {
            if ($typeName === 'float' && is_string($val)) {
                $val = self::normalizeDecimalString($val);
            }

            $filtered = filter_var($val, $filterMap[$typeName], FILTER_NULL_ON_FAILURE);

            if (is_null($filtered)) {
                $this->rejectValue($key, $type, "Invalid $typeName value for $key.");
            } else {
                $this->{$key} = $filtered;
            }
        } elseif ($typeName === 'string' && !is_string($val) && !is_null($val)) {
            if (!is_scalar($val) && !$val instanceof Stringable) {
                $this->rejectValue($key, $type, "Invalid string value for $key: " . get_debug_type($val) . '.');

                return;
            }

            if (is_bool($val)) {
                $this->{$key} = $val ? 'true' : 'false';
            } else {
                $this->{$key} = (string) $val;
            }

            $this->logDebug(
                "The property $key is expected to be a string, but the value of type "
                    . gettype($val) . " was given. Converting to string."
            );
        } else {
            if (is_null($val) && !$type->allowsNull()) {
                self::logErrorAndThrow(
                    UnexpectedValueException::class,
                    "Property $key cannot be null."
                );
            }

            $this->assignRaw($key, $val, $type); // Fallback für nicht unterstützte Typen oder null
        }
    }

    /**
     * Normalize a decimal written in European notation to the format
     * filter_var() understands.
     *
     * Only a comma makes the notation unambiguous ("1.234,56" → 1234.56,
     * "12,5" → 12.5). Without one, the string is passed through untouched:
     * "1.234" is a decimal point in every JSON API that is not explicitly
     * German, and guessing a thousands separator there was off by a factor
     * of 1000.
     */
    protected static function normalizeDecimalString(string $value): string {
        if (!str_contains($value, ',')) {
            return $value;
        }

        if (preg_match('/^-?\d{1,3}(\.\d{3})*(,\d+)?$/', $value) || preg_match('/^-?\d+,\d+$/', $value)) {
            return str_replace(',', '.', str_replace('.', '', $value));
        }

        return $value;
    }

    protected function handleComplexType(string $key, mixed $val, ReflectionNamedType $type): void {
        $className = $type->getName();

        if (is_subclass_of($className, BackedEnum::class)) {
            try {
                $this->{$key} = $className::from($val);
            } catch (Throwable $e) {
                // A value the enum does not know (typically a case the API
                // added later) must not leave the property uninitialized —
                // that surfaces as a fatal "must not be accessed before
                // initialization" somewhere far away from the cause.
                self::logException($e, context: ['property' => $key, 'class' => $className]);

                if (!$type->allowsNull()) {
                    throw new UnexpectedValueException("Unknown value for enum $className in property $key: " . var_export($val, true));
                }

                $this->{$key} = null;
            }
        } elseif ($key == "content" && !empty($this->valueClassName) && is_subclass_of($className, NamedEntityInterface::class)) {
            $this->{$key} = new $this->valueClassName($val, self::$logger);
        } else {
            try {
                if (is_null($val) && !$type->allowsNull()) {
                    self::logErrorAndThrow(
                        UnexpectedValueException::class,
                        "Property $key cannot be null."
                    );
                } elseif (is_null($val)) {
                    $this->{$key} = null;
                } elseif (is_subclass_of($className, NamedEntityInterface::class)) {
                    $this->{$key} = new $className($val, self::$logger);
                } else {
                    $this->{$key} = new $className($val);
                }
            } catch (Throwable $e) {
                self::logException($e, context: ['property' => $key, 'class' => $className]);
                throw new UnexpectedValueException("Failed to instantiate $className: " . $e->getMessage());
            }
        }
    }

    /**
     * Prepare an entity created without data. Nested entities and collections
     * become empty objects. A nullable enum, ID or date stays null: any value
     * put there would be an invented one, and toArray() would send it.
     */
    protected function initialize(): void {
        foreach ($this->getEntityProperties() as $name => $property) {
            if ($property['type'] instanceof ReflectionNamedType && !$property['type']->isBuiltin()) {
                $carriesValue = is_subclass_of($property['valueClass'], BackedEnum::class) || is_subclass_of($property['valueClass'], NamedValueInterface::class);

                if ($carriesValue && $property['allowsNull']) {
                    $this->{$name} = null;
                } elseif (is_subclass_of($property['valueClass'], BackedEnum::class)) {
                    $cases = $property['valueClass']::cases();
                    if ($cases !== []) {
                        $this->{$name} = $property['valueClass']::from($cases[0]->value);
                    }
                } elseif (is_subclass_of($property['valueClass'], NamedEntityInterface::class)) {
                    $this->{$name} = new $property['valueClass'](null, self::$logger);
                } elseif ($property['allowsNull']) {
                    $this->{$name} = null;
                } else {
                    try {
                        $this->{$name} = new $property['valueClass'];
                    } catch (Throwable $e) {
                        self::logException($e, context: ['property' => $name, 'class' => $property['valueClass']]);
                    }
                }
            }
        }
    }

    /**
     * @return array<string, array{
     *     class: class-string,
     *     type: \ReflectionType|null,
     *     value: mixed,
     *     valueClass: string,
     *     visibility: array<string>,
     *     allowsNull: bool,
     *     isInitialized: bool
     * }>
     */
    protected function getEntityProperties(bool $noNullValues = false): array {
        $result = [];
        $reflectionClass = new ReflectionClass($this);

        foreach ($reflectionClass->getProperties() as $property) {
            $propertyName = $property->getName();
            $propertyValue = $this->{$propertyName} ?? null;
            $propertyType = $property->getType();

            // Include property only if it's not inherited from NamedEntity
            if ($property->getDeclaringClass()->getName() !== NamedEntity::class) {
                if ($noNullValues && is_null($propertyValue)) {
                    continue;
                }

                $result[$propertyName] = [
                    'class' => $reflectionClass->getName(),
                    'type' => $propertyType,
                    'value' => $propertyValue,
                    'valueClass' => $propertyType instanceof ReflectionNamedType ? $propertyType->getName() : 'mixed',
                    'visibility' => Reflection::getModifierNames($property->getModifiers()),
                    'allowsNull' => $propertyType?->allowsNull() ?? true,
                    'isInitialized' => $property->isInitialized($this),
                ];
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getArray(bool $asStringValues = false, bool $dateAsStringValues = true, string $dateFormat = DateTime::RFC3339_EXTENDED): array {
        $result = [];
        $apiKeys = array_flip(static::apiKeyAliases());

        foreach ($this->getEntityProperties(true) as $key => $property) {
            $result[$apiKeys[$key] ?? $key] = $this->makeArray($key, $property, $asStringValues, $dateAsStringValues, $dateFormat)[$key];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $property
     * @return array<string, mixed>
     */
    protected function makeArray(string $key, array $property, bool $asStringValues, bool $dateAsStringValues, string $dateFormat): array {
        $result = [];

        if ($property["value"] instanceof NamedEntityInterface) {
            $valueArray = $property["value"]->toArray();

            if ($property["value"] instanceof ID && !$property["value"]->isWrapped() && count($valueArray) === 1) {
                // The entity name of an ID rarely matches the field it sits in
                // ("employee_id" holding a GUID named "guid"); nesting it produced
                // {"employee_id": {"guid": "…"}} in payloads.
                $result[$key] = reset($valueArray);
            } elseif ($property["value"] instanceof NamedValue && isset($valueArray[$key])) {
                $result[$key] = $valueArray[$key];
            } elseif ($property["value"] instanceof NamedValue && empty($valueArray)) {
                $result[$key] = new stdClass;
            } else {
                $result[$key] = $valueArray;
            }
        } elseif ($property["value"] instanceof BackedEnum) {
            $result[$key] = $asStringValues ? (string) $property["value"]->value : $property["value"]->value;
        } elseif ($property["value"] instanceof DateTime || $property["value"] instanceof \DateTimeImmutable) {
            $result[$key] = $dateAsStringValues ? $property["value"]->format($dateFormat) : $property["value"];
        } else {
            $result[$key] = $asStringValues && is_scalar($property["value"]) ? (string) $property["value"] : $property["value"];
        }

        return $result;
    }

    /**
     * Get all validation errors for this entity.
     *
     * @return array<string, string> Property name => Error message
     */
    public function getValidationErrors(): array {
        $errors = [];

        foreach ($this->getEntityProperties() as $name => $property) {
            if ($property['type'] instanceof ReflectionNamedType && !$property['allowsNull']) {
                if (!$property['isInitialized']) {
                    $errors[$name] = "Property '{$name}' is not initialized";
                } elseif ($property["value"] instanceof NamedEntityInterface && !$property["value"]->isValid()) {
                    $nestedErrors = $property["value"]->getValidationErrors();
                    if (!empty($nestedErrors)) {
                        foreach ($nestedErrors as $nestedKey => $nestedError) {
                            $errors["{$name}.{$nestedKey}"] = $nestedError;
                        }
                    } else {
                        $errors[$name] = "Property '{$name}' is invalid";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Assert that the entity is valid, throwing an exception if not.
     *
     * @throws InvalidArgumentException
     */
    public function assertValid(): void {
        $errors = $this->getValidationErrors();
        if (!empty($errors)) {
            $messages = array_map(
                fn ($key, $msg) => "{$key}: {$msg}",
                array_keys($errors),
                array_values($errors)
            );
            self::logErrorAndThrow(
                InvalidArgumentException::class,
                "Validation failed: " . implode('; ', $messages)
            );
        }
    }

    public function isValid(): bool {
        return empty($this->getValidationErrors());
    }

    public function equals(NamedEntityInterface $other): bool {
        if (get_class($this) !== get_class($other)) {
            return false;
        }

        foreach ($this->getEntityProperties() as $key => $property) {
            $thisValue = $property['value'];
            $otherValue = $other->{$key} ?? null;

            if ($thisValue instanceof NamedEntityInterface) {
                if (!$otherValue instanceof NamedEntityInterface || !$thisValue->equals($otherValue)) {
                    return false;
                }
            } elseif ($thisValue instanceof BackedEnum) {
                if (!$otherValue instanceof BackedEnum || $thisValue->value !== $otherValue->value) {
                    return false;
                }
            } elseif ($thisValue instanceof DateTime || $thisValue instanceof DateTimeImmutable) {
                if (!($otherValue instanceof DateTime || $otherValue instanceof DateTimeImmutable) || $thisValue->getTimestamp() !== $otherValue->getTimestamp()) {
                    return false;
                }
            } else {
                if ($thisValue !== $otherValue) {
                    return false;
                }
            }
        }

        return true; // Wenn alle Eigenschaften gleich sind, sind die Objekte gleich
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return $this->getArray();
    }

    public function toJson(int $flags = 0): string {
        return json_encode($this->toArray(), $flags | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int|string, mixed> $data
     */
    public static function fromArray(array $data, ?LoggerInterface $logger = null): static {
        $className = get_called_class();
        return new $className($data, $logger);
    }

    public static function fromJson(string $data, ?LoggerInterface $logger = null): static {
        $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('JSON must decode to an array, got ' . gettype($decoded));
        }

        return self::fromArray($decoded, $logger);
    }
}
