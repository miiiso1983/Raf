<?php

namespace App\Modules\Shared\Support;

use RuntimeException;

/**
 * Business-rule failure rendered as RFC 9457 problem+json with a stable machine `code`
 * and a localized message from lang/<locale>/errors.php.
 */
class DomainError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $params = [],
        public readonly array $extra = [],
    ) {
        parent::__construct($errorCode);
    }

    public static function make(string $code, int $status = 422, array $params = [], array $extra = []): self
    {
        return new self($code, $status, $params, $extra);
    }
}
