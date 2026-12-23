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
 * 🧰 A small style sheet reader for the display tests (#354)
 * ============================================================================
 *
 * It holds no tests of its own; display_test.php and display_colours_test.php
 * load it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #354
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

/**
 * Every rule of a style sheet, in order.
 *
 * @param  string $css  The sheet's text.
 * @return array<int, array{media: array<int, string>, selectors: array<int, string>, declarations: array<string, string>}>
 *         "media" lists the @media or @supports blocks around the rule. A
 *         property written twice keeps its last value, as in a browser.
 */
function g2mlCssReader_rules(string $css): array // Read the rules.
{
    $css    = (string) preg_replace('~/\*.*?\*/~s', '', $css); // Without comments.
    $rules  = array(); // The answer.
    $around = array(); // The open @ blocks.
    $buffer = ''; // Text since the last brace or semicolon.
    $body   = null; // The inside of the open rule, or null.
    $head   = ''; // The open rule's selectors.
    $quote  = ''; // The quote mark we are inside, or ''.
    $length = strlen($css); // How much to read.

    for ($index = 0; $index < $length; $index++) // One character at a time.
    {
        $character = $css[$index]; // The next character.

        if ($quote !== '') // Inside a quoted value nothing has a meaning.
        {
            if ($character === $quote) // The closing mark.
            {
                $quote = ''; // Outside quotes again.
            }

            $buffer .= $character; // Keep the character.
            continue; // Next one.
        }

        if ($character === '"' || $character === "'") // A quoted value starts.
        {
            $quote   = $character; // Which mark closes it.
            $buffer .= $character; // Keep it.
            continue; // Next one.
        }

        if ($character === '{') // A block opens.
        {
            $words  = trim((string) preg_replace('~\s+~', ' ', $buffer)); // The words before it.
            $buffer = ''; // Start afresh.

            if (str_starts_with($words, '@')) // An @ block.
            {
                $around[] = $words; // A block holding rules.
            }
            else // Otherwise.
            {
                $head = $words; // A rule.
                $body = array(); // No declarations yet.
            }

            continue; // Next one.
        }

        if ($character === ';' || $character === '}') // Something ends.
        {
            if ($body !== null) // Inside a rule: one declaration has ended.
            {
                $halves = explode(':', $buffer, 2); // Property and value.

                if (count($halves) === 2) // A real declaration.
                {
                    $body[trim($halves[0])] = trim((string) preg_replace('~\s+~', ' ', $halves[1])); // Kept without extra spaces.
                }
            }

            $buffer = ''; // Start afresh.

            if ($character === '}') // A block closes.
            {
                if ($body !== null) // The rule ends.
                {
                    $rules[] = array('media' => $around, 'selectors' => array_map('trim', explode(',', $head)), 'declarations' => $body); // Keep the rule.
                    $body    = null; // No open rule.
                }
                else // Otherwise.
                {
                    array_pop($around); // An @ block ends.
                }
            }

            continue; // Next one.
        }

        $buffer .= $character; // Ordinary text.
    }

    return $rules; // All the rules.
}
