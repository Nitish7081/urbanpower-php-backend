<?php

declare(strict_types=1);

namespace UrbanPower\Core;

final class ValidationException extends \RuntimeException
{
    public function __construct(private readonly array $issues)
    {
        parent::__construct($issues[0]['message'] ?? 'Validation failed', 400);
    }

    public function issues(): array
    {
        return $this->issues;
    }
}
