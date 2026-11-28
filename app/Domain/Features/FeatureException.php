<?php

namespace App\Domain\Features;

/** A feature call that failed, with the HTTP status and error code the API answers it with. */
final class FeatureException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 502, public readonly string $error = 'driver_error', public readonly array $body = [])
    {
        parent::__construct($message);
    }
}
