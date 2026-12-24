<?php

declare(strict_types=1);

namespace UrbanPower\Core;

use InvalidArgumentException;

/**
 * Lightweight request validator producing Express/Zod-compatible issue payloads:
 * { "error": "...", "issues": [{ "field": "...", "message": "..." }] }
 */
final class Validator
{
    private array $issues = [];
    private array $validated = [];

    public static function validate(array $data, array $rules): array
    {
        $instance = new self();
        return $instance->run($data, $rules);
    }

    private function run(array $data, array $rules): array
    {
        foreach ($rules as $field => $ruleSpec) {
            $ruleList = is_string($ruleSpec) ? explode('|', $ruleSpec) : $ruleSpec;
            $hasValue = array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '';
            $value = $data[$field] ?? null;

            $isRequired = in_array('required', $ruleList, true);
            $isNullable = in_array('nullable', $ruleList, true);

            if (!$hasValue) {
                if ($isRequired) {
                    $this->addIssue($field, "{$field} is required");
                } elseif ($isNullable || array_key_exists($field, $data)) {
                    $this->validated[$field] = $data[$field] ?? null;
                }
                continue;
            }

            foreach ($ruleList as $rule) {
                if ($rule === 'required' || $rule === 'nullable' || $rule === 'optional') {
                    continue;
                }
                $this->applyRule($field, $value, $rule);
            }

            if (!array_key_exists($field, $this->validated)) {
                $this->validated[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($this->issues !== []) {
            throw new ValidationException($this->issues);
        }

        return $this->validated;
    }

    private function applyRule(string $field, mixed $value, string $rule): void
    {
        [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);

        switch ($name) {
            case 'string':
                if (!is_string($value)) {
                    $this->addIssue($field, "{$field} must be a string");
                }
                break;

            case 'email':
                if (!is_string($value) || filter_var(trim($value), FILTER_VALIDATE_EMAIL) === false) {
                    $this->addIssue($field, 'Valid email is required');
                }
                break;

            case 'phone_in':
                $str = is_string($value) ? trim($value) : '';
                if (!preg_match('/^[6-9]\d{9}$/', $str)) {
                    $this->addIssue($field, 'Enter a valid 10-digit Indian mobile number');
                }
                break;

            case 'pincode_in':
                $str = is_string($value) ? trim($value) : '';
                if (!preg_match('/^\d{6}$/', $str)) {
                    $this->addIssue($field, 'Enter a valid 6-digit pincode');
                }
                break;

            case 'int':
                if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                    $this->addIssue($field, "{$field} must be an integer");
                } else {
                    $this->validated[$field] = (int) $value;
                }
                break;

            case 'numeric':
                if (!is_numeric($value)) {
                    $this->addIssue($field, "{$field} must be numeric");
                } else {
                    $this->validated[$field] = (float) $value;
                }
                break;

            case 'boolean':
                if (!is_bool($value)) {
                    $this->addIssue($field, "{$field} must be a boolean");
                }
                break;

            case 'array':
                if (!is_array($value)) {
                    $this->addIssue($field, "{$field} must be an array");
                }
                break;

            case 'min':
                $min = (int) $param;
                if (is_string($value) && mb_strlen(trim($value)) < $min) {
                    $this->addIssue($field, "{$field} must be at least {$min} characters");
                } elseif (is_numeric($value) && (float) $value < $min) {
                    $this->addIssue($field, "{$field} must be at least {$min}");
                }
                break;

            case 'max':
                $max = (int) $param;
                if (is_string($value) && mb_strlen(trim($value)) > $max) {
                    $this->addIssue($field, "{$field} must be at most {$max} characters");
                } elseif (is_numeric($value) && (float) $value > $max) {
                    $this->addIssue($field, "{$field} must be at most {$max}");
                }
                break;

            case 'in':
                $allowed = array_map('trim', explode(',', (string) $param));
                if (!in_array((string) $value, $allowed, true)) {
                    $this->addIssue($field, "{$field} must be one of: " . implode(', ', $allowed));
                }
                break;

            default:
                throw new InvalidArgumentException("Unknown validation rule: {$name}");
        }
    }

    private function addIssue(string $field, string $message): void
    {
        $this->issues[] = ['field' => $field, 'message' => $message];
    }
}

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
