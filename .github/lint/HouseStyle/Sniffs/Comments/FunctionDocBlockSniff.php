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
 * 🔎 House-style check: every named function has a doc block (#336)
 * ============================================================================
 *
 * D-053 says there is a comment above every function. This check reports each
 * named function and method that does not have a slash-star-star block comment
 * directly before it (no blank line between). Modifiers (public, static and so on) and attributes
 * between the block and the word "function" are skipped. Closures are not
 * checked, because they have no name.
 *
 * Reported as HouseStyle.Comments.FunctionDocBlock.Missing.
 *
 * 📖 https://github.com/PHPCSStandards/PHP_CodeSniffer/wiki/Advanced-Usage#creating-a-custom-sniff
 *
 * @package    Go2My.Link
 * @since      #336, D-053
 * ============================================================================
 */

declare(strict_types=1);

namespace HouseStyle\Sniffs\Comments;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

class FunctionDocBlockSniff implements Sniff
{
    /**
     * The kinds of token this check wants to look at.
     *
     * @return array<int, int|string>
     */
    public function register()
    {
        return array(T_FUNCTION); // Named functions, methods and closures (closures are skipped later).
    }

    /**
     * Report one function that has no doc block directly before it.
     *
     * @param  File $phpcsFile The file being checked.
     * @param  int  $stackPtr  Where the function keyword is in the file.
     * @return void
     */
    public function process(File $phpcsFile, $stackPtr)
    {
        $name = $phpcsFile->getDeclarationName($stackPtr); // Null for a closure.

        if ($name === null || $name === '') // A closure.
        {
            return; // Not checked.
        }

        $tokens   = $phpcsFile->getTokens(); // Every token in the file.
        $skipped  = array(T_WHITESPACE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY); // Words and space that may sit between the block and the function.
        $position = $stackPtr - 1; // Start just before the keyword.
        $top      = $stackPtr; // The first real token of the function's heading (a modifier, an attribute or the keyword).

        while ($position >= 0) // Walk backwards.
        {
            $code = $tokens[$position]['code']; // What this token is.

            if (in_array($code, $skipped, true) === true) // A modifier or space.
            {
                if ($code !== T_WHITESPACE) // A modifier, not space.
                {
                    $top = $position; // The heading starts here.
                }

                $position = $position - 1; // Skip it.
            }
            elseif ($code === T_ATTRIBUTE_END) // The end of an attribute.
            {
                $top      = $tokens[$position]['attribute_opener']; // The heading starts at the attribute.
                $position = $top - 1; // Jump to before its start.
            }
            else // Something else.
            {
                break; // Stop here.
            }
        }

        $hasBlock = false; // Whether a doc block sits directly above.

        if ($position >= 0 && $tokens[$position]['code'] === T_DOC_COMMENT_CLOSE_TAG) // A doc block ends before the heading.
        {
            if ($tokens[$top]['line'] - $tokens[$position]['line'] <= 1) // With no blank line between (so a file header is not mistaken for it).
            {
                $hasBlock = true; // Found.
            }
        }

        if (!$hasBlock) // No doc block there.
        {
            $phpcsFile->addError('The function "' . $name . '" has no doc block (a slash-star-star comment) directly above it.', $stackPtr, 'Missing'); // Report it.
        }
    }
}
