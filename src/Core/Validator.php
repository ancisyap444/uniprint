<?php
declare(strict_types=1);

namespace UniPrint\Core;

/**
 * Validates input against simple rules and returns the cleaned values.
 * On failure it throws a 422 error listing every invalid field, e.g.
 *   { "error": { "code": "validation_failed", "fields": { "email": "Enter a valid email address." } } }
 *
 * Rules: required, string, email, int, numeric, bool, min:N, max:N, in:a,b,c, regex:/.../
 * For strings min/max = length; for numbers min/max = value.
 */
final class Validator
{
    public static function check(array $data, array $rules): array
    {
        $errors = [];
        $clean = [];

        foreach ($rules as $field => $ruleString) {
            $list = explode('|', $ruleString);
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $isEmpty = $value === null || $value === '';
            $label = ucfirst(str_replace('_', ' ', $field));

            if ($isEmpty) {
                if (in_array('required', $list, true)) {
                    $errors[$field] = "$label is required.";
                }
                continue;   // optional and empty: skip the other rules
            }

            $isNumber = in_array('int', $list, true) || in_array('numeric', $list, true);

            foreach ($list as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = match ($name) {
                    'required' => null,
                    'string'   => is_string($value) ? null : "$label must be text.",
                    'email'    => filter_var($value, FILTER_VALIDATE_EMAIL) ? null : 'Enter a valid email address.',
                    'int'      => filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "$label must be a whole number.",
                    'numeric'  => is_numeric($value) ? null : "$label must be a number.",
                    'bool'     => in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? null : "$label must be true or false.",
                    'min'      => $isNumber
                        ? ((float) $value >= (float) $arg ? null : "$label must be at least $arg.")
                        : (mb_strlen((string) $value) >= (int) $arg ? null : "$label must be at least $arg characters."),
                    'max'      => $isNumber
                        ? ((float) $value <= (float) $arg ? null : "$label must be at most $arg.")
                        : (mb_strlen((string) $value) <= (int) $arg ? null : "$label must be at most $arg characters."),
                    'in'       => in_array((string) $value, explode(',', (string) $arg), true) ? null : "$label must be one of: " . str_replace(',', ', ', (string) $arg) . '.',
                    'regex'    => preg_match((string) $arg, (string) $value) ? null : "$label has an invalid format.",
                    default    => null,
                };
                if ($error !== null) {
                    $errors[$field] = $error;
                    break;
                }
            }

            if (!isset($errors[$field])) {
                if (in_array('int', $list, true)) {
                    $value = (int) $value;
                } elseif (in_array('numeric', $list, true)) {
                    $value = (float) $value;
                } elseif (in_array('bool', $list, true)) {
                    $value = in_array($value, [true, 1, '1', 'true'], true);
                }
                $clean[$field] = $value;
            }
        }

        if ($errors) {
            throw ApiException::validation($errors);
        }
        return $clean;
    }
}
