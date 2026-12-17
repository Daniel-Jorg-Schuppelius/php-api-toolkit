<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : EmailAddress.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\Entities\Contact;

use APIToolkit\Contracts\Abstracts\NamedValue;
use APIToolkit\Contracts\Interfaces\NamedEntityInterface;
use CommonToolkit\Helper\Data\EmailHelper;
use Psr\Log\LoggerInterface;

/**
 * Keeps the address as delivered (only surrounding whitespace is removed):
 * lower-casing it changed the address in the source system on write-back.
 * Comparisons go through normalize() and equals().
 */
class EmailAddress extends NamedValue {
    public function __construct(mixed $data = null, ?LoggerInterface $logger = null) {
        $this->entityName = 'emailAddress';
        if (is_string($data)) {
            $data = trim($data);
        }
        parent::__construct($data, $logger);
    }

    /** Trimmed and lower-cased, for comparing and looking up addresses. */
    public function normalize(): ?string {
        return is_string($this->value) ? EmailHelper::normalize($this->value) : null;
    }

    public function equals(NamedEntityInterface $other): bool {
        if ($other instanceof self && get_class($this) === get_class($other) && is_string($this->value) && is_string($other->value)) {
            return EmailHelper::equals($this->value, $other->value);
        }

        return parent::equals($other);
    }

    public function isValid(): bool {
        return EmailHelper::isEmail($this->value);
    }

    public function isValidStrict(bool $checkDns = false): bool {
        return EmailHelper::validateEmail($this->value, $checkDns);
    }

    public function getDomain(): ?string {
        return is_string($this->value) ? EmailHelper::extractDomain($this->value) : null;
    }

    public function getLocalPart(): ?string {
        return is_string($this->value) ? EmailHelper::extractLocalPart($this->value) : null;
    }

    public function isDisposable(): bool {
        return is_string($this->value) && EmailHelper::isDisposableEmail($this->value);
    }

    public function isFreeProvider(): bool {
        return is_string($this->value) && EmailHelper::isFreeEmailProvider($this->value);
    }
}
