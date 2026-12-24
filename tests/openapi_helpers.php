<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 📜 Go2My.Link — reading and checking the API description, for the tests (#429)
 * ============================================================================
 *
 * The tests compare web/Go2My.Link/public_html/api/openapi.yaml with the code.
 * PHP has no YAML reader of its own and the project uses no Composer packages,
 * so this file holds a small reader for the parts of YAML the description uses,
 * and a small checker for the parts of JSON Schema it uses.
 *
 * Both refuse what they do not understand. That way a new kind of YAML or a new
 * schema rule cannot slip in and be silently left unchecked.
 *
 * The checker is stricter than OpenAPI in one way on purpose: a reply may not
 * carry a field its schema does not describe.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #429
 *
 * 📖 References:
 *     - https://yaml.org/spec/1.2.2/
 *     - https://spec.openapis.org/oas/v3.1.0#schema-object
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Where the API description is.
 *
 * @return string
 */
function g2mlOas_path(): string
{
    return dirname(__DIR__) . '/web/Go2My.Link/public_html/api/openapi.yaml'; // The one copy.
}

/**
 * The API description as PHP arrays, read once.
 *
 * @return array<string, mixed>
 */
function g2mlOas_spec(): array
{
    static $spec = null; // Read once.

    if ($spec === null) // Not read yet.
    {
        $spec = g2mlOas_parse((string) file_get_contents(g2mlOas_path())); // Read and turn into arrays.
    }

    return $spec; // The whole description.
}

/**
 * Turn the YAML text into PHP values.
 *
 * @param  string $text  The YAML.
 * @return array<string, mixed>
 */
function g2mlOas_parse(string $text): array
{
    $lines = explode("\n", str_replace("\r\n", "\n", $text)); // One entry per line.
    $at    = 0; // The line being read.
    $value = g2mlOas_block($lines, $at, 0); // The top level.

    g2mlOas_skip($lines, $at); // Blank lines and comments left at the end.

    if ($at < count($lines) || !is_array($value)) // Something was not understood.
    {
        throw new RuntimeException('openapi.yaml: could not read line ' . ($at + 1)); // Say where.
    }

    return $value; // The description.
}

/**
 * Move past blank lines and whole-line comments.
 *
 * @param array<int, string> $lines
 * @param int                $at
 */
function g2mlOas_skip(array $lines, int &$at): void
{
    while ($at < count($lines) && preg_match('/^\s*(#.*)?$/', $lines[$at]) === 1) // Nothing on this line.
    {
        $at++; // Next line.
    }

    if ($at < count($lines)) // The next real line.
    {
        g2mlOas_refuseTab($lines, $at); // It must be indented with spaces.
    }
}

/**
 * Stop if a tab is used to indent a line, which YAML does not allow.
 *
 * @param array<int, string> $lines
 * @param int                $at     The line to look at.
 */
function g2mlOas_refuseTab(array $lines, int $at): void
{
    if (substr($lines[$at], g2mlOas_indent($lines[$at]), 1) === "\t") // A tab after the leading spaces.
    {
        throw new RuntimeException('openapi.yaml: a tab in the indent, line ' . ($at + 1)); // Refuse it.
    }
}

/**
 * How many spaces a line starts with.
 *
 * @param  string $line
 * @return int
 */
function g2mlOas_indent(string $line): int
{
    return strlen($line) - strlen(ltrim($line, ' ')); // Spaces only; YAML forbids tabs here.
}

/**
 * Read one map or list that starts at or beyond the given indent.
 *
 * @param  array<int, string> $lines
 * @param  int                $at
 * @param  int                $minimum  The least indent the block may have.
 * @return mixed                        An array, or null when there is no block.
 */
function g2mlOas_block(array &$lines, int &$at, int $minimum): mixed
{
    g2mlOas_skip($lines, $at); // To the first real line.

    if ($at >= count($lines) || g2mlOas_indent($lines[$at]) < $minimum) // No deeper block.
    {
        return null; // An empty value.
    }

    $indent = g2mlOas_indent($lines[$at]); // The block's own indent.
    $isList = preg_match('/^\s*-(\s|$)/', $lines[$at]) === 1; // A list starts with a dash.
    $result = []; // What is built.

    while (true) // Each entry of the block.
    {
        g2mlOas_skip($lines, $at); // Past gaps.

        if ($at >= count($lines) || g2mlOas_indent($lines[$at]) !== $indent) // The block has ended.
        {
            break; // Done.
        }

        $line = substr($lines[$at], $indent); // The text without its indent.

        if ($isList) // A list entry.
        {
            if ($line !== '-' && !str_starts_with($line, '- ')) // Not another entry.
            {
                break; // The list has ended.
            }

            $rest = ltrim(substr($line, 1)); // What follows the dash.

            if (preg_match('/^("[^"]*"|\'[^\']*\'|[^\s:"\'\[{][^:]*):(\s|$)/', $rest) === 1) // "- key: value" starts a map.
            {
                $lines[$at] = str_repeat(' ', $indent + 2) . $rest; // Read it as a map two spaces in.
                $result[]   = g2mlOas_block($lines, $at, $indent + 2); // The whole map.
                continue; // Next entry.
            }

            $at++; // The entry's line is used up.

            if ($rest === '') // The value is on the following lines.
            {
                $result[] = g2mlOas_block($lines, $at, $indent + 1); // Read it.
            }
            else // The value is on this line.
            {
                $result[] = g2mlOas_value($rest, $lines, $at, $indent); // Read it.
            }

            continue; // Next entry.
        }

        if (preg_match('/^("[^"]*"|\'[^\']*\'|[^"\':][^:]*(?::(?!\s|$)[^:]*)*):(?:\s+(.*))?$/', $line, $parts) !== 1) // "key: value".
        {
            throw new RuntimeException('openapi.yaml: not understood at line ' . ($at + 1) . ': ' . $line); // Say where.
        }

        if (rtrim($parts[1]) !== $parts[1]) // A space or tab before the colon would end up in the key.
        {
            throw new RuntimeException('openapi.yaml: a space before the colon, line ' . ($at + 1) . ': ' . $line); // Refuse it.
        }

        $quoted = str_starts_with($parts[1], '"') || str_starts_with($parts[1], "'"); // A key in quote marks.

        if (!$quoted && (str_contains($parts[1], "'") || str_contains($parts[1], '"'))) // A quote mark inside an unquoted key.
        {
            throw new RuntimeException('openapi.yaml: a stray quote mark in the key, line ' . ($at + 1) . ': ' . $line); // Refuse it.
        }

        if (str_contains('{[', $parts[1][0])) // A one-line map or list where a key is expected.
        {
            throw new RuntimeException('openapi.yaml: not understood at line ' . ($at + 1) . ': ' . $line); // Refuse it.
        }

        $key  = trim($parts[1], '"\''); // The key without quotes.
        $rest = ''; // No value on this line.

        if (isset($parts[2])) // There is one.
        {
            $rest = trim($parts[2]); // The value text.
        }

        if (array_key_exists($key, $result)) // A key given twice hides the first.
        {
            throw new RuntimeException('openapi.yaml: "' . $key . '" twice, line ' . ($at + 1)); // Refuse it.
        }

        $at++; // The key's line is used up.

        if ($rest === '') // The value is a block below.
        {
            $result[$key] = g2mlOas_block($lines, $at, $indent + 1); // Read it.
        }
        else // The value starts on this line.
        {
            $result[$key] = g2mlOas_value($rest, $lines, $at, $indent); // Read it.
        }
    }

    return $result; // The map or list.
}

/**
 * Read a value that starts on its key's line.
 *
 * @param  string             $text    The rest of the line.
 * @param  array<int, string> $lines
 * @param  int                $at      The line after it.
 * @param  int                $indent  The key's indent.
 * @return mixed
 */
function g2mlOas_value(string $text, array &$lines, int &$at, int $indent): mixed
{
    if ($text === '|' || $text === '|-' || $text === '>' || $text === '>-') // Text on the lines below.
    {
        $body  = []; // Its lines.
        $inner = null; // Its indent, taken from the first line.

        while ($at < count($lines)) // Deeper or blank lines.
        {
            $spaces = g2mlOas_indent($lines[$at]); // How far in it is.

            if ($inner === null || $spaces < $inner) // Not yet past the block's indent, where a tab is only text.
            {
                g2mlOas_refuseTab($lines, $at); // Even on an otherwise empty line.
            }

            if (trim($lines[$at]) !== '') // A blank line is always part of the text.
            {
                if ($spaces <= $indent) // The block has ended.
                {
                    break; // Done.
                }

                if ($inner === null) // The first real line.
                {
                    $inner = $spaces; // Sets the indent.
                }

                if ($spaces < $inner) // Less indented than the block, but deeper than its key.
                {
                    throw new RuntimeException('openapi.yaml: a text block line is indented too little, line ' . ($at + 1)); // Refuse it.
                }
            }

            $body[] = substr($lines[$at], (int) $inner); // Without the indent.
            $at++; // Next line.
        }

        $joined = rtrim(implode("\n", $body), "\n"); // Without trailing blank lines.

        if ($text[0] === '>') // Folded: single line breaks become spaces.
        {
            $joined = (string) preg_replace('/(?<!\n)\n(?!\n)/', ' ', $joined); // Fold them.
        }

        if (str_ends_with($text, '-')) // No final line break.
        {
            return $joined; // As is.
        }

        return $joined . "\n"; // One final line break.
    }

    // A plain or quoted value may carry on over deeper lines.
    while ($at < count($lines) && trim($lines[$at]) !== '' && g2mlOas_indent($lines[$at]) > $indent) // Carry on over the deeper lines.
    {
        g2mlOas_refuseTab($lines, $at); // A carried-on line is indented with spaces too.
        $text .= ' ' . trim($lines[$at]); // Joined with a space.
        $at++; // Next line.
    }

    return g2mlOas_scalar($text); // Turn it into a PHP value.
}

/**
 * Turn one YAML scalar or one-line list into a PHP value.
 *
 * @param  string $text
 * @return mixed
 */
function g2mlOas_scalar(string $text): mixed
{
    if ($text[0] === '"') // Double quotes: the same escapes as JSON.
    {
        $decoded = json_decode($text); // Undo the escapes; fails if anything follows the closing quote.

        if (!is_string($decoded)) // Not one whole quoted text.
        {
            throw new RuntimeException('openapi.yaml: bad quoted text (a trailing comment?): ' . $text); // Refuse it.
        }

        return $decoded; // The text.
    }

    if ($text[0] === "'") // Single quotes: '' means one quote.
    {
        if (preg_match("/^'(?:[^']|'')*'$/", $text) !== 1) // Something follows the closing quote.
        {
            throw new RuntimeException('openapi.yaml: bad quoted text (a trailing comment?): ' . $text); // Refuse it.
        }

        return str_replace("''", "'", substr($text, 1, -1)); // The text.
    }

    if ($text[0] === '[' && str_ends_with($text, ']')) // A list on one line.
    {
        $items = []; // Its entries.
        preg_match_all('/\s*("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^,]+)\s*(?:,|$)/', substr($text, 1, -1), $found); // Split at commas outside quotes.

        foreach ($found[1] as $item) // Each entry.
        {
            $items[] = g2mlOas_scalar(trim($item)); // Its value.
        }

        return $items; // The list.
    }

    if ($text === '{}') // An empty map.
    {
        return []; // Empty.
    }

    if ($text === '-' || str_starts_with($text, '- ')) // A list cannot start on its key's line.
    {
        throw new RuntimeException('openapi.yaml: not understood: ' . $text); // Refuse it.
    }

    // A real YAML reader refuses these in unquoted text, or reads them as a comment.
    if (str_contains($text, ': ') || str_ends_with($text, ':') || str_contains($text, ' #') || str_contains('{[]}&*#!|>%@`,', $text[0])) // Unsafe unquoted text.
    {
        throw new RuntimeException('openapi.yaml: not understood: ' . $text); // Refuse it.
    }

    if ($text === 'null' || $text === '~') // Nothing.
    {
        return null; // Null.
    }

    if ($text === 'true' || $text === 'false') // Yes or no.
    {
        return $text === 'true'; // Boolean.
    }

    if (preg_match('/^-?[0-9]+$/', $text) === 1) // A whole number.
    {
        return (int) $text; // Integer.
    }

    return $text; // Plain text.
}

/**
 * Follow "$ref" until a real entry is reached.
 *
 * @param  array<string, mixed> $node
 * @return array<string, mixed>
 */
function g2mlOas_resolve(array $node): array
{
    while (isset($node['$ref'])) // A pointer to somewhere else in the file.
    {
        g2mlOas_onlyNotesBeside($node, '$ref'); // A rule written next to it would be lost.

        $target = g2mlOas_spec(); // Start at the top.

        foreach (explode('/', substr((string) $node['$ref'], 2)) as $step) // Each part of "#/a/b".
        {
            if (!isset($target[$step])) // Points nowhere.
            {
                throw new RuntimeException('openapi.yaml: broken $ref ' . $node['$ref']); // Say which.
            }

            $target = $target[$step]; // One level down.
        }

        $node = $target; // What it pointed at.
    }

    return $node; // The entry.
}

/**
 * Stop if anything but a note sits beside $ref, allOf or oneOf, because it
 * would be silently ignored.
 *
 * @param array<string, mixed> $node
 * @param string               $keyword  The rule being followed.
 */
function g2mlOas_onlyNotesBeside(array $node, string $keyword): void
{
    foreach (array_keys($node) as $other) // Every key of the entry.
    {
        if (!in_array($other, [$keyword, 'description', 'example'], true)) // A rule that would be dropped.
        {
            throw new RuntimeException('openapi.yaml: "' . $other . '" beside "' . $keyword . '" would be ignored'); // Refuse.
        }
    }
}

/**
 * Follow "$ref" and join "allOf", remembering where each rule is written.
 *
 * @param  array<string, mixed> $schema
 * @param  string               $path    Where the schema is in the file.
 * @return array{schema: array<string, mixed>, path: string, fields: array<string, string>}
 *         The plain schema, where it is, and for each property the place it is written.
 */
function g2mlOas_flatten(array $schema, string $path): array
{
    if (isset($schema['$ref'])) // A pointer: the rules are at the other end.
    {
        $path   = (string) $schema['$ref']; // Where they are.
        $schema = g2mlOas_resolve($schema); // Go there.
    }

    $fields = []; // Property name => where it is written.

    if (!isset($schema['allOf'])) // Nothing to join.
    {
        if (isset($schema['properties'])) // It has fields.
        {
            foreach (array_keys($schema['properties']) as $name) // Each one.
            {
                $fields[$name] = $path . '.' . $name; // Written here.
            }
        }

        return ['schema' => $schema, 'path' => $path, 'fields' => $fields]; // As it is.
    }

    g2mlOas_onlyNotesBeside($schema, 'allOf'); // Nothing may be lost.

    $joined = ['type' => 'object', 'properties' => [], 'required' => []]; // What the parts add up to.

    foreach ($schema['allOf'] as $index => $part) // Each part.
    {
        $flat = g2mlOas_flatten($part, $path . '/allOf/' . $index); // Which may itself be joined or a pointer.

        foreach ($flat['schema'] as $keyword => $value) // Each rule of the part.
        {
            if ($keyword === 'properties') // Fields add up.
            {
                $joined['properties'] = array_merge($joined['properties'], $value); // Together.
            }
            elseif ($keyword === 'required') // So do the needed ones.
            {
                $joined['required'] = array_merge($joined['required'], $value); // Together.
            }
            elseif ($keyword !== 'type' && $keyword !== 'description') // A rule that would be lost.
            {
                throw new RuntimeException('openapi.yaml: cannot join "' . $keyword . '" inside allOf'); // Refuse.
            }
        }

        $fields = array_merge($fields, $flat['fields']); // Keep where each came from.
    }

    return ['schema' => $joined, 'path' => $path, 'fields' => $fields]; // One schema.
}

/**
 * Every field a schema describes, however deep, named by where it is written.
 *
 * @param  array<string, mixed> $schema
 * @param  string               $path    Where the schema is in the file.
 * @return array<string, bool>           Field name => true.
 */
function g2mlOas_fields(array $schema, string $path): array
{
    $flat  = g2mlOas_flatten($schema, $path); // One plain schema.
    $found = []; // What is described.

    if (isset($flat['schema']['oneOf'])) // Several shapes.
    {
        foreach ($flat['schema']['oneOf'] as $index => $choice) // Each shape.
        {
            $found += g2mlOas_fields($choice, $flat['path'] . '/oneOf/' . $index); // Its fields.
        }
    }

    if (isset($flat['schema']['items'])) // A list.
    {
        $found += g2mlOas_fields($flat['schema']['items'], $flat['path'] . '/items'); // Its entries' fields.
    }

    foreach ($flat['fields'] as $name => $where) // Each field here.
    {
        $found[$where] = true; // This one.
        $found        += g2mlOas_fields($flat['schema']['properties'][$name], $where); // And those inside it.
    }

    return $found; // All of them.
}

/**
 * The name JSON Schema gives a decoded JSON value's type.
 *
 * @param  mixed $value  From json_decode() without turning objects into arrays.
 * @return string
 */
function g2mlOas_typeOf(mixed $value): string
{
    if ($value === null) // Null.
    {
        return 'null'; // Its name.
    }

    if (is_bool($value)) // True or false.
    {
        return 'boolean'; // Its name.
    }

    if (is_int($value)) // A whole number.
    {
        return 'integer'; // Its name.
    }

    if (is_float($value)) // Any other number.
    {
        return 'number'; // Its name.
    }

    if (is_string($value)) // Text.
    {
        return 'string'; // Its name.
    }

    if (is_array($value)) // A JSON list.
    {
        return 'array'; // Its name.
    }

    return 'object'; // A JSON object.
}

/**
 * Check a value against a schema of the description.
 *
 * @param  mixed                $value   Decoded JSON (objects stay objects).
 * @param  array<string, mixed> $schema
 * @param  string               $at      Where in the reply, for the message.
 * @param  array<string, bool>  $seen    Filled with every described field met, named by where it is written.
 * @param  string               $path    Where the schema is in the file.
 * @return array<int, string>            What is wrong; empty when nothing is.
 */
function g2mlOas_check(mixed $value, array $schema, string $at, array &$seen = [], string $path = ''): array
{
    $flat   = g2mlOas_flatten($schema, $path); // One plain schema.
    $schema = $flat['schema']; // Its rules.
    $path   = $flat['path']; // Where they are.

    if (isset($schema['oneOf'])) // Exactly one of several shapes.
    {
        $passed = 0; // How many fit.
        $why    = []; // Why the others did not.

        g2mlOas_onlyNotesBeside($schema, 'oneOf'); // Nothing may be lost.

        foreach ($schema['oneOf'] as $index => $choice) // Each shape.
        {
            $met    = []; // Fields met while trying this shape.
            $errors = g2mlOas_check($value, $choice, $at, $met, $path . '/oneOf/' . $index); // Try it.

            if (count($errors) === 0) // It fits.
            {
                $passed++; // Count it.
                $seen += $met; // Only a shape that fits counts as sent.
            }

            $why = array_merge($why, $errors); // Keep the reasons.
        }

        if ($passed === 1) // As the rule asks.
        {
            return []; // Fine.
        }

        return array_merge([$at . ': fits ' . $passed . ' of the oneOf shapes, not exactly one'], $why); // Wrong.
    }

    $known = ['type', 'properties', 'required', 'items', 'enum', 'const', 'pattern', 'format', 'minimum', 'maximum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'description', 'example', 'default']; // The rules understood here.

    foreach (array_keys($schema) as $keyword) // Each rule given.
    {
        if (!in_array($keyword, $known, true)) // One that would be skipped.
        {
            throw new RuntimeException('openapi.yaml: the checker does not understand "' . $keyword . '" at ' . $at); // Refuse.
        }
    }

    $type = g2mlOas_typeOf($value); // What was sent.

    if (isset($schema['type']) && !in_array($type, (array) $schema['type'], true)) // Not an allowed type.
    {
        return [$at . ': is ' . $type . ', described as ' . implode(' or ', (array) $schema['type'])]; // Say both.
    }

    $errors = []; // What is wrong.

    if (array_key_exists('const', $schema) && $value !== $schema['const']) // Must be one fixed value.
    {
        $errors[] = $at . ': is not the described constant'; // It is not.
    }

    if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) // Must be one of a list.
    {
        $errors[] = $at . ': ' . var_export($value, true) . ' is not in the described list'; // It is not.
    }

    if ($type === 'string') // Rules for text.
    {
        if (isset($schema['pattern']) && preg_match('~' . str_replace('~', '\\~', (string) $schema['pattern']) . '~u', $value) !== 1) // A shape.
        {
            $errors[] = $at . ': "' . $value . '" does not match ' . $schema['pattern']; // Wrong shape.
        }

        if (isset($schema['format']) && !g2mlOas_formatFits((string) $schema['format'], $value)) // A named format.
        {
            $errors[] = $at . ': "' . $value . '" is not a ' . $schema['format']; // Wrong format.
        }

        if (isset($schema['minLength']) && mb_strlen($value, 'UTF-8') < $schema['minLength']) // Too short.
        {
            $errors[] = $at . ': shorter than described'; // Say so.
        }

        if (isset($schema['maxLength']) && mb_strlen($value, 'UTF-8') > $schema['maxLength']) // Too long.
        {
            $errors[] = $at . ': longer than described'; // Say so.
        }
    }

    if ($type === 'integer') // Rules for whole numbers.
    {
        if (isset($schema['minimum']) && $value < $schema['minimum']) // Too small.
        {
            $errors[] = $at . ': ' . $value . ' is below the described minimum'; // Say so.
        }

        if (isset($schema['maximum']) && $value > $schema['maximum']) // Too big.
        {
            $errors[] = $at . ': ' . $value . ' is above the described maximum'; // Say so.
        }
    }

    if ($type === 'array') // Rules for lists.
    {
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) // Too few.
        {
            $errors[] = $at . ': fewer entries than described'; // Say so.
        }

        if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) // Too many.
        {
            $errors[] = $at . ': more entries than described'; // Say so.
        }

        if (isset($schema['items'])) // Each entry has its own schema.
        {
            foreach ($value as $index => $item) // Each entry.
            {
                $errors = array_merge($errors, g2mlOas_check($item, $schema['items'], $at . '[' . $index . ']', $seen, $path . '/items')); // Check it.
            }
        }
    }

    if ($type === 'object' && isset($schema['properties'])) // Rules for objects with described fields.
    {
        $sent = (array) $value; // Its fields.

        if (isset($schema['required'])) // Some must be there.
        {
            foreach ($schema['required'] as $name) // Each one.
            {
                if (!array_key_exists($name, $sent)) // Missing.
                {
                    $errors[] = $at . '.' . $name . ': described as always there, but missing'; // Say so.
                }
            }
        }

        foreach ($sent as $name => $field) // Each field sent.
        {
            if (!array_key_exists($name, $schema['properties'])) // Not described.
            {
                $errors[] = $at . '.' . $name . ': sent but not described'; // Say so.
                continue; // Nothing to check it against.
            }

            $seen[$flat['fields'][$name]] = true; // Note that it was sent.
            $errors = array_merge($errors, g2mlOas_check($field, $schema['properties'][$name], $at . '.' . $name, $seen, $flat['fields'][$name])); // Check it.
        }
    }

    return $errors; // Everything found.
}

/**
 * Whether text fits a named format.
 *
 * @param  string $format
 * @param  string $value
 * @return bool
 */
function g2mlOas_formatFits(string $format, string $value): bool
{
    switch ($format) // The formats the description uses.
    {
        case 'date-time': // RFC 3339: "T" between date and time, and a zone.
            return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1; // RFC 3339 shape.
        case 'uri': // Has a scheme.
            return preg_match('/^[a-z][a-z0-9+.-]*:\S+$/i', $value) === 1; // A scheme, a colon, then no spaces.
        case 'email': // Has one "@".
            return preg_match('/^[^@\s]+@[^@\s]+$/', $value) === 1; // Something on each side of one "@".
        default: // A format nothing here checks.
            throw new RuntimeException('openapi.yaml: the checker does not understand the format ' . $format); // Stop: nothing here can check it.
    }
}

/**
 * Every operation of the description, as "METHOD path" => operation. The
 * parameters shared by a path are added to each of its operations.
 *
 * @return array<string, array<string, mixed>>
 */
function g2mlOas_operations(): array
{
    $operations = []; // What is found.

    foreach (g2mlOas_spec()['paths'] as $path => $item) // Each path.
    {
        foreach (['get', 'post', 'put', 'delete', 'patch'] as $method) // Each method it may have.
        {
            if (!isset($item[$method])) // Not on this path.
            {
                continue; // Next.
            }

            $operation  = $item[$method]; // The operation.
            $parameters = []; // Its parameters, by name.

            foreach (['shared' => $item, 'own' => $operation] as $holder) // The path's, then its own.
            {
                if (!isset($holder['parameters'])) // None here.
                {
                    continue; // Next.
                }

                foreach ($holder['parameters'] as $parameter) // Each one.
                {
                    $parameter = g2mlOas_resolve($parameter); // Follow a pointer.
                    $parameters[$parameter['name']] = $parameter; // By name.
                }
            }

            $operation['parameters'] = $parameters; // All of them.
            $operations[strtoupper($method) . ' ' . ltrim((string) $path, '/')] = $operation; // "GET urls".
        }
    }

    return $operations; // All operations.
}
