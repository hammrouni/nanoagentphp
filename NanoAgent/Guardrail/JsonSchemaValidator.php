<?php

declare(strict_types=1);

namespace NanoAgent\Guardrail;

/**
 * Zero-dependency JSON-Schema validator for tool arguments.
 *
 * Validates an already JSON-decoded arguments array against a tool schema
 * using only PHP built-ins. Supports the common tool-schema subset:
 * type, properties, required, additionalProperties, items, enum, const,
 * minimum, maximum, minLength, maxLength, minItems, maxItems, and pattern.
 *
 * Returns the first violation with a dotted field path (e.g. "address.zip")
 * suitable for naming the offending field.
 */
final class JsonSchemaValidator
{
    /**
     * Validate decoded arguments against a schema.
     *
     * @param string $tool The name of the tool being called (used in results).
     * @param array $arguments The JSON-decoded tool arguments.
     * @param array $schema The tool JSON Schema (describes an object).
     * @return GuardResult|null A violation, or null when the arguments are valid.
     */
    public function validate(string $tool, array $arguments, array $schema): ?GuardResult
    {
        return $this->checkValue($arguments, $schema, '', $tool);
    }

    /**
     * Check a single value against a (sub)schema, walking into nested
     * objects and arrays. Returns the first violation found.
     *
     * @param mixed $value
     * @param array $schema
     * @param string $path Dotted field path to $value ('' at the root).
     * @param string $tool Tool name (used in results).
     * @return GuardResult|null
     */
    private function checkValue(mixed $value, array $schema, string $path, string $tool): ?GuardResult
    {
        // const
        if (array_key_exists('const', $schema)) {
            if ($value !== $schema['const']) {
                return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                    'value is not the required constant');
            }
        }

        // enum
        if (array_key_exists('enum', $schema) && is_array($schema['enum'])) {
            if (!in_array($value, $schema['enum'], true)) {
                return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                    'value is not one of the allowed enum values');
            }
        }

        // type
        if (array_key_exists('type', $schema)) {
            $type = $schema['type'];
            if (!$this->matchesType($value, $type)) {
                return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                    'expected type ' . $type);
            }
        }

        // If the value is null and type allows null, stop here.
        if ($value === null) {
            return null;
        }

        $declaredType = $schema['type'] ?? null;

        // String constraints
        if (is_string($value) && ($declaredType === null || $declaredType === 'string')) {
            $result = $this->checkString($value, $schema, $path, $tool);
            if ($result !== null) {
                return $result;
            }
        }

        // Number/integer constraints
        if ((is_int($value) || is_float($value)) && ($declaredType === null || in_array($declaredType, ['number', 'integer'], true))) {
            $result = $this->checkNumber($value, $schema, $path, $tool);
            if ($result !== null) {
                return $result;
            }
        }

        // Array constraints
        if (is_array($value) && $this->isList($value) && ($declaredType === null || $declaredType === 'array')) {
            $result = $this->checkArray($value, $schema, $path, $tool);
            if ($result !== null) {
                return $result;
            }
        }

        // Object constraints
        if (is_array($value) && (!$this->isList($value) || $declaredType === 'object') && ($declaredType === null || $declaredType === 'object')) {
            $result = $this->checkObject($value, $schema, $path, $tool);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    private function checkString(string $value, array $schema, string $path, string $tool): ?GuardResult
    {
        if (array_key_exists('minLength', $schema) && mb_strlen($value) < (int) $schema['minLength']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'string is shorter than minLength ' . $schema['minLength']);
        }
        if (array_key_exists('maxLength', $schema) && mb_strlen($value) > (int) $schema['maxLength']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'string is longer than maxLength ' . $schema['maxLength']);
        }
        if (array_key_exists('pattern', $schema) && is_string($schema['pattern'])) {
            // JSON Schema patterns are bare ECMA-262 style regexes ("^[a-z]+$"), not
            // PHP regexes with delimiters. \x01 can't appear in a sane pattern, so it
            // is a safe delimiter that leaves "/" and "\/" in the pattern untouched.
            $matched = @preg_match("\x01" . $schema['pattern'] . "\x01u", $value);
            if ($matched === false) {
                // Broken pattern or invalid UTF-8: fail closed rather than let the call through.
                return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                    'string could not be checked against pattern ' . $schema['pattern']);
            }
            if ($matched === 0) {
                return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                    'string does not match pattern ' . $schema['pattern']);
            }
        }
        return null;
    }

    private function checkNumber(int|float $value, array $schema, string $path, string $tool): ?GuardResult
    {
        if (array_key_exists('minimum', $schema) && $value < (float) $schema['minimum']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'value is below minimum ' . $schema['minimum']);
        }
        if (array_key_exists('maximum', $schema) && $value > (float) $schema['maximum']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'value is above maximum ' . $schema['maximum']);
        }
        return null;
    }

    /**
     * @param list<mixed> $value
     */
    private function checkArray(array $value, array $schema, string $path, string $tool): ?GuardResult
    {
        if (array_key_exists('minItems', $schema) && count($value) < (int) $schema['minItems']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'array has fewer than minItems ' . $schema['minItems']);
        }
        if (array_key_exists('maxItems', $schema) && count($value) > (int) $schema['maxItems']) {
            return GuardResult::invalid($tool, $path === '' ? 'root' : $path,
                'array has more than maxItems ' . $schema['maxItems']);
        }
        if (array_key_exists('items', $schema) && is_array($schema['items'])) {
            foreach ($value as $index => $item) {
                $result = $this->checkValue($item, $schema['items'], $path === '' ? (string) $index : $path . '[' . $index . ']', $tool);
                if ($result !== null) {
                    return $result;
                }
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function checkObject(array $value, array $schema, string $path, string $tool): ?GuardResult
    {
        $properties = $schema['properties'] ?? [];
        $required = $schema['required'] ?? [];

        // Required properties (missing keys)
        if (is_array($required)) {
            foreach ($required as $field) {
                if (!array_key_exists($field, $value)) {
                    $fieldPath = $path === '' ? $field : $path . '.' . $field;
                    return GuardResult::invalid($tool, $fieldPath,
                        'missing required property ' . $field);
                }
            }
        }

        // Declared properties
        if (is_array($properties)) {
            foreach ($properties as $field => $subSchema) {
                if (!array_key_exists($field, $value)) {
                    continue;
                }
                if (!is_array($subSchema)) {
                    continue;
                }
                $fieldPath = $path === '' ? $field : $path . '.' . $field;
                $result = $this->checkValue($value[$field], $subSchema, $fieldPath, $tool);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        // Additional properties
        if (array_key_exists('additionalProperties', $schema)) {
            $additional = $schema['additionalProperties'];
            $declared = array_keys($properties);
            foreach ($value as $field => $val) {
                if (in_array($field, $declared, true)) {
                    continue;
                }
                if ($additional === false) {
                    $fieldPath = $path === '' ? $field : $path . '.' . $field;
                    return GuardResult::invalid($tool, $fieldPath,
                        'additional property ' . $field . ' is not allowed');
                }
                if (is_array($additional)) {
                    $fieldPath = $path === '' ? $field : $path . '.' . $field;
                    $result = $this->checkValue($val, $additional, $fieldPath, $tool);
                    if ($result !== null) {
                        return $result;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Determine whether an array value is a JSON list (sequential integer
     * keys from 0) rather than a hash/object.
     */
    private function isList(array $value): bool
    {
        if ($value === []) {
            return true;
        }
        $keys = array_keys($value);
        return $keys === range(0, count($value) - 1);
    }

    /**
     * @param mixed $value
     * @param string|array $type
     */
    private function matchesType(mixed $value, $type): bool
    {
        $types = is_array($type) ? $type : [$type];
        foreach ($types as $t) {
            switch ($t) {
                case 'string':
                    if (is_string($value)) return true;
                    break;
                case 'integer':
                    if (is_int($value)) return true;
                    break;
                case 'number':
                    if (is_int($value) || is_float($value)) return true;
                    break;
                case 'boolean':
                    if (is_bool($value)) return true;
                    break;
                case 'array':
                    if (is_array($value)) return true;
                    break;
                case 'object':
                    if (is_array($value)) return true;
                    break;
                case 'null':
                    if ($value === null) return true;
                    break;
            }
        }
        return false;
    }
}
