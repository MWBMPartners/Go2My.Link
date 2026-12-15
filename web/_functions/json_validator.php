<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🔍 Go2My.Link — JSON Schema Validator
 * ============================================================================
 *
 * Lightweight, pure-PHP JSON Schema validator for draft 2020-12 schemas.
 * No external dependencies (Composer-free for Dreamhost shared hosting).
 *
 * Supports validation of: type, required, properties, additionalProperties,
 * const, enum, pattern, minLength, maxLength, minimum, maximum, format,
 * items, oneOf, and nested object/array validation.
 *
 * Usage:
 *   $result = g2ml_validateJSON($data, G2ML_SCHEMAS . '/api/create-response.schema.json');
 *   if (!$result['valid']) {
 *       foreach ($result['errors'] as $error) { ... }
 *   }
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.6.0
 * @since      Phase 5
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported, for example when run from the command line in some set-ups.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// ============================================================================
// 📁 Schema Directory Constant
// ============================================================================
if (!defined('G2ML_SCHEMAS'))
{
    define('G2ML_SCHEMAS', dirname(__DIR__) . DIRECTORY_SEPARATOR . '_schemas');
}

// ============================================================================
// 🔍 Public API
// ============================================================================

/**
 * Validate data against a JSON Schema file.
 *
 * @param  mixed  $data       The data to validate (decoded JSON)
 * @param  string $schemaPath Absolute path to the .schema.json file
 * @return array{valid: bool, errors: string[]}
 */
function g2ml_validateJSON(mixed $data, string $schemaPath): array
{
    if (!file_exists($schemaPath))
    {
        return [
            'valid'  => false,
            'errors' => ["Schema file not found: {$schemaPath}"],
        ];
    }

    // Read the schema file and decode it into an array.
    $schemaJSON = file_get_contents($schemaPath);
    $schema     = json_decode($schemaJSON, true);

    // A schema that cannot be decoded is reported as an error, not guessed at.
    if ($schema === null && json_last_error() !== JSON_ERROR_NONE)
    {
        return [
            'valid'  => false,
            'errors' => ['Invalid schema JSON: ' . json_last_error_msg()],
        ];
    }

    // Run the validation and collect any messages in $errors.
    $errors = [];
    _g2ml_validateValue($data, $schema, '$', $errors);

    // Valid means no error messages were collected.
    return [
        'valid'  => empty($errors),
        'errors' => $errors,
    ];
}

/**
 * Validate data against an inline schema array (no file).
 *
 * @param  mixed $data   The data to validate
 * @param  array $schema The schema as a PHP array
 * @return array{valid: bool, errors: string[]}
 */
function g2ml_validateJSONInline(mixed $data, array $schema): array
{
    $errors = [];
    _g2ml_validateValue($data, $schema, '$', $errors);

    // Same result shape as the file version: valid flag plus the messages.
    return [
        'valid'  => empty($errors),
        'errors' => $errors,
    ];
}

// ============================================================================
// 🔧 Internal Validation Engine
// ============================================================================

/**
 * Recursively validate a value against a schema node.
 *
 * @param  mixed    $value   The value to validate
 * @param  array    $schema  The schema node
 * @param  string   $path    JSON path for error reporting (e.g., '$.shortURL')
 * @param  string[] &$errors Collected error messages (by reference)
 * @return void
 */
function _g2ml_validateValue(mixed $value, array $schema, string $path, array &$errors): void
{
    // ---- oneOf ----
    if (isset($schema['oneOf']))
    {
        $oneOfMatches = 0;

        // Try every alternative and count how many accept the value.
        foreach ($schema['oneOf'] as $subSchema)
        {
            $subErrors = [];
            _g2ml_validateValue($value, $subSchema, $path, $subErrors);

            // An alternative that produced no errors is a match.
            if (empty($subErrors))
            {
                $oneOfMatches++;
            }
        }

        // Exactly one alternative must match, so none or several are both errors.
        if ($oneOfMatches === 0)
        {
            $errors[] = "{$path}: value does not match any oneOf schemas";
        }
        elseif ($oneOfMatches > 1)
        {
            $errors[] = "{$path}: value matches more than one oneOf schema";
        }

        // Stop here: oneOf replaces all the other checks for this node.
        return;
    }

    // ---- type ----
    if (isset($schema['type']))
    {
        if (!_g2ml_checkType($value, $schema['type']))
        {
            $actual = gettype($value);
            $errors[] = "{$path}: expected type '{$schema['type']}', got '{$actual}'";
            return; // Stop further validation if type is wrong
        }
    }

    // ---- const ----
    if (array_key_exists('const', $schema))
    {
        if ($value !== $schema['const'])
        {
            $expected = var_export($schema['const'], true);
            $errors[] = "{$path}: expected const value {$expected}";
        }
    }

    // ---- enum ----
    if (isset($schema['enum']))
    {
        if (!in_array($value, $schema['enum'], true))
        {
            $allowed = implode(', ', array_map(function ($v) // Turn each allowed value into readable text.
            {
                return var_export($v, true); // Show the value as PHP would write it.
            }, $schema['enum'])); // Join them for the error message.
            $errors[] = "{$path}: value must be one of [{$allowed}]";
        }
    }

    // ---- String validations ----
    if (is_string($value))
    {
        if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength'])
        {
            $errors[] = "{$path}: string length must be >= {$schema['minLength']}";
        }

        // Check the longest allowed length.
        if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength'])
        {
            $errors[] = "{$path}: string length must be <= {$schema['maxLength']}";
        }

        // Check the pattern the text has to match.
        if (isset($schema['pattern']) && !preg_match('/' . $schema['pattern'] . '/', $value))
        {
            $errors[] = "{$path}: string does not match pattern '{$schema['pattern']}'";
        }

        // Check the named format (email, uri and so on).
        if (isset($schema['format']))
        {
            _g2ml_validateFormat($value, $schema['format'], $path, $errors);
        }
    }

    // ---- Numeric validations ----
    if (is_int($value) || is_float($value))
    {
        if (isset($schema['minimum']) && $value < $schema['minimum'])
        {
            $errors[] = "{$path}: value must be >= {$schema['minimum']}";
        }

        // Check the largest allowed number.
        if (isset($schema['maximum']) && $value > $schema['maximum'])
        {
            $errors[] = "{$path}: value must be <= {$schema['maximum']}";
        }
    }

    // ---- Object validations ----
    if (is_array($value) && !array_is_list($value))
    {
        // Required properties
        if (isset($schema['required']))
        {
            foreach ($schema['required'] as $reqProp)
            {
                if (!array_key_exists($reqProp, $value))
                {
                    $errors[] = "{$path}: missing required property '{$reqProp}'";
                }
            }
        }

        // Property-level validation
        if (isset($schema['properties']))
        {
            foreach ($schema['properties'] as $propName => $propSchema)
            {
                if (array_key_exists($propName, $value))
                {
                    _g2ml_validateValue($value[$propName], $propSchema, "{$path}.{$propName}", $errors);
                }
            }
        }

        // Additional properties check
        if (isset($schema['additionalProperties']) && $schema['additionalProperties'] === false)
        {
            if (isset($schema['properties'])) // The schema lists its properties.
            {
                $declaredProperties = $schema['properties']; // Use that list.
            }
            else // No list given.
            {
                $declaredProperties = []; // Then no property is allowed.
            }

            $allowed = array_keys($declaredProperties); // The names that may appear.

            // Find every key in the data that the schema does not list.
            foreach (array_keys($value) as $key)
            {
                if (!in_array($key, $allowed, true))
                {
                    $errors[] = "{$path}: unexpected property '{$key}'";
                }
            }
        }
    }

    // ---- Array validations ----
    if (is_array($value) && array_is_list($value))
    {
        if (isset($schema['items']))
        {
            foreach ($value as $i => $item)
            {
                _g2ml_validateValue($item, $schema['items'], "{$path}[{$i}]", $errors);
            }
        }

        // Check the smallest allowed number of items.
        if (isset($schema['minItems']) && count($value) < $schema['minItems'])
        {
            $errors[] = "{$path}: array must have >= {$schema['minItems']} items";
        }

        // Check the largest allowed number of items.
        if (isset($schema['maxItems']) && count($value) > $schema['maxItems'])
        {
            $errors[] = "{$path}: array must have <= {$schema['maxItems']} items";
        }
    }
}

/**
 * Check if a value matches a JSON Schema type.
 *
 * @param  mixed  $value The value to check
 * @param  string $type  The expected JSON Schema type
 * @return bool
 */
function _g2ml_checkType(mixed $value, string $type): bool
{
    if ($type === 'string') // A text value.
    {
        return is_string($value); // Must be a string.
    }
    elseif ($type === 'integer') // A whole number.
    {
        return is_int($value); // Must be an int.
    }
    elseif ($type === 'number') // Any number.
    {
        return is_int($value) || is_float($value); // Int or float.
    }
    elseif ($type === 'boolean') // True or false.
    {
        return is_bool($value); // Must be a bool.
    }
    elseif ($type === 'array') // A JSON array (a plain list).
    {
        return is_array($value) && array_is_list($value); // Array with list keys.
    }
    elseif ($type === 'object') // A JSON object (named keys).
    {
        return is_array($value) && !array_is_list($value); // Array without list keys.
    }
    elseif ($type === 'null') // Nothing.
    {
        return is_null($value); // Must be null.
    }
    else // An unknown type name.
    {
        return true; // Unknown types pass.
    }
}

/**
 * Validate a string value against a format keyword.
 *
 * @param  string   $value  The string to validate
 * @param  string   $format The format keyword (uri, date-time, email, etc.)
 * @param  string   $path   JSON path for error reporting
 * @param  string[] &$errors Collected errors
 * @return void
 */
function _g2ml_validateFormat(string $value, string $format, string $path, array &$errors): void
{
    if ($format === 'uri') // A web address.
    {
        $valid = filter_var($value, FILTER_VALIDATE_URL) !== false; // PHP's own URL check.
    }
    elseif ($format === 'email') // An email address.
    {
        $valid = filter_var($value, FILTER_VALIDATE_EMAIL) !== false; // PHP's own email check.
    }
    elseif ($format === 'date-time') // A date and time.
    {
        $valid = (bool) strtotime($value); // Valid when PHP can read it as a time.
    }
    elseif ($format === 'date') // A calendar date.
    {
        $valid = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value); // Year-month-day shape.
    }
    elseif ($format === 'ipv4') // An IPv4 address.
    {
        $valid = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false; // PHP's IPv4 check.
    }
    elseif ($format === 'ipv6') // An IPv6 address.
    {
        $valid = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false; // PHP's IPv6 check.
    }
    else // An unknown format.
    {
        $valid = true; // Unknown formats pass (per spec).
    }

    // The text failed its format check, so say which format it should match.
    if (!$valid)
    {
        $errors[] = "{$path}: string does not match format '{$format}'";
    }
}
