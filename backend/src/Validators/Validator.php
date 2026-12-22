<?php

declare(strict_types=1);

namespace App\Validators;

use App\Config\Env;
use App\Exceptions\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

final class Validator
{
    /**
     * Validate input data against a rule map and return only validated fields.
     *
     * Supported rules (pipe-separated string or array of strings):
     * required, nullable, string, integer, numeric, decimal[:scale], positive,
     * boolean, array, email, min:len, max:len, min_value:n, max_value:n, date, in:a,b,c
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $rules
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $ruleList = is_array($fieldRules) ? $fieldRules : explode('|', $fieldRules);
            $ruleList = array_values(array_filter(array_map('trim', $ruleList), static fn (string $r): bool => $r !== ''));

            $exists = array_key_exists($field, $data);
            $value = $exists ? $data[$field] : null;
            $isRequired = in_array('required', $ruleList, true);
            $isNullable = in_array('nullable', $ruleList, true);

            if (!$exists) {
                if ($isRequired) {
                    $errors[$field][] = "The {$field} field is required.";
                }
                continue;
            }

            $isEmpty = $value === null || (is_string($value) && trim($value) === '');
            if ($isEmpty) {
                if ($isRequired && !$isNullable) {
                    $errors[$field][] = "The {$field} field is required.";
                    continue;
                }
                if ($isNullable) {
                    $validated[$field] = is_string($value) ? null : $value;
                    continue;
                }
                if ($value === null) {
                    $errors[$field][] = "The {$field} field cannot be null.";
                    continue;
                }
            }

            $fieldErrors = [];
            foreach ($ruleList as $rule) {
                if ($rule === 'required' || $rule === 'nullable') {
                    continue;
                }
                $error = self::checkRule($field, $value, $rule);
                if ($error !== null) {
                    $fieldErrors[] = $error;
                }
            }

            if ($fieldErrors !== []) {
                $errors[$field] = $fieldErrors;
            } else {
                $validated[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $validated;
    }

    private static function checkRule(string $field, mixed $value, string $rule): ?string
    {
        [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);

        return match ($name) {
            'string' => self::checkString($field, $value),
            'integer' => self::isValidInteger($value) ? null : "The {$field} field must be an integer.",
            'numeric' => (is_numeric($value) && !is_bool($value) && is_finite((float) $value)) ? null : "The {$field} field must be numeric.",
            'decimal' => self::checkDecimal($field, $value, $param),
            'positive' => (is_numeric($value) && (float) $value > 0) ? null : "The {$field} field must be greater than zero.",
            'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1', true, false], true)
                ? null
                : "The {$field} field must be a boolean.",
            'array' => is_array($value) ? null : "The {$field} field must be an array.",
            'email' => (is_string($value) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false)
                ? null
                : "The {$field} field must be a valid email address.",
            'min' => self::checkMinLength($field, $value, (int) $param),
            'max' => self::checkMaxLength($field, $value, (int) $param),
            'min_value' => (is_numeric($value) && (float) $value >= (float) $param)
                ? null
                : "The {$field} field must be at least {$param}.",
            'max_value' => (is_numeric($value) && (float) $value <= (float) $param)
                ? null
                : "The {$field} field must not exceed {$param}.",
            'date' => self::checkDate($field, $value),
            'not_future' => self::checkNotFuture($field, $value),
            'in' => self::checkEnum($field, $value, $param ?? ''),
            'gstin' => self::checkGstin($field, $value),
            'phone' => self::checkPhone($field, $value),
            'state_code' => self::checkStateCode($field, $value),
            default => null,
        };
    }

    private static function isValidInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return true;
        }
        return false;
    }

    private static function checkDecimal(string $field, mixed $value, ?string $scaleParam): ?string
    {
        if (!is_numeric($value) || is_bool($value)) {
            return "The {$field} field must be a valid decimal number.";
        }

        $str = trim((string) $value);
        if ($scaleParam === null || $scaleParam === '') {
            return preg_match('/^-?\d+(\.\d+)?$/', $str) === 1
                ? null
                : "The {$field} field must be a valid decimal number.";
        }

        $scale = max(0, (int) $scaleParam);
        $pattern = $scale === 0
            ? '/^-?\d+$/'
            : '/^-?\d+(\.\d{1,' . $scale . '})?$/';

        return preg_match($pattern, $str) === 1
            ? null
            : "The {$field} field must have at most {$scale} decimal places.";
    }

    private static function checkMinLength(string $field, mixed $value, int $min): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a string.";
        }
        return mb_strlen(trim($value)) >= $min
            ? null
            : "The {$field} field must be at least {$min} characters.";
    }

    private static function checkMaxLength(string $field, mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a string.";
        }
        return mb_strlen(trim($value)) <= $max
            ? null
            : "The {$field} field must not exceed {$max} characters.";
    }

    private static function checkDate(string $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a valid YYYY-MM-DD date.";
        }
        $trimmed = trim($value);
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $trimmed);
        $errors = DateTimeImmutable::getLastErrors();
        $hasWarnings = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);

        if ($dt === false || $hasWarnings || $dt->format('Y-m-d') !== $trimmed) {
            return "The {$field} field must be a valid YYYY-MM-DD date.";
        }

        return null;
    }

    private static function checkEnum(string $field, mixed $value, string $allowedCsv): ?string
    {
        $allowed = array_map('trim', explode(',', $allowedCsv));
        if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
            return "The {$field} field must be one of: " . implode(', ', $allowed) . '.';
        }
        return null;
    }

    private static function checkGstin(string $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a valid 15-character GSTIN.";
        }
        $gstin = strtoupper(trim($value));
        if (preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $gstin) !== 1) {
            return "The {$field} field must be a valid 15-character Indian GSTIN.";
        }
        return null;
    }

    private static function checkPhone(string $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a valid phone number.";
        }
        $phone = trim($value);
        if (preg_match('/^[0-9+\-\s()]{7,25}$/', $phone) !== 1) {
            return "The {$field} field must be a valid phone number (7-25 characters).";
        }
        return null;
    }

    private static function checkString(string $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a string.";
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            return "The {$field} field contains invalid control characters.";
        }
        return null;
    }

    private static function checkNotFuture(string $field, mixed $value): ?string
    {
        if (self::checkDate($field, $value) !== null) {
            return null;
        }
        $tz = new DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata'));
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
        if (trim((string) $value) > $today) {
            return "The {$field} field cannot be a future date.";
        }
        return null;
    }

    private static function checkStateCode(string $field, mixed $value): ?string
    {
        if (!is_string($value)) {
            return "The {$field} field must be a 2-digit state code.";
        }
        $code = trim($value);
        if (preg_match('/^[0-9]{2}$/', $code) !== 1) {
            return "The {$field} field must be a 2-digit numeric state code.";
        }
        return null;
    }
}
