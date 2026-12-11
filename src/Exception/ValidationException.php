<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Exception;

use RuntimeException;
use Throwable;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;

/**
 * Thrown by the hydrator when a row or document cannot be mapped onto an
 * immutable DTO: a required field is missing, a value has the wrong type, or a
 * target Property Hook rejects the value during construction.
 *
 * It implements the framework's {@see ValidationExceptionInterface} marker so a
 * poisoned record surfaces as an RFC 7807 `422` through the same renderer that
 * handles inbound `#[Dto]` validation — corrupt persisted data is treated with
 * the same rigour as corrupt request input.
 *
 * Its code is 422, the status the renderer answers, as utils'
 * `Waffle\Commons\Utils\Exception\ValidationException` passes. data keeps its own
 * class: a stored record that fails hydration is a `RuntimeException`, not a
 * caller error (D-101, decided 2026-12-05). Catch the interface, never this class.
 */
class ValidationException extends RuntimeException implements ValidationExceptionInterface
{
    public function __construct(
        string $message,
        private readonly ?string $field = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 422, $previous);
    }

    #[\Override]
    public function getField(): ?string
    {
        return $this->field;
    }
}
