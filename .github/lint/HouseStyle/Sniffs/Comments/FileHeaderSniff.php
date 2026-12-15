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
 * 🔎 House-style check: every PHP file starts with a copyright header (#336)
 * ============================================================================
 *
 * D-053 says every file has a copyright header. This check looks at the first
 * comment block of a PHP file (the first comment after the opening tag, or after
 * any number of declare statements such as declare(strict_types=1)) and
 * reports the file when that block does not contain the word "Copyright", or
 * when the file has no comment at the top at all. A file with no PHP in it is
 * not looked at.
 *
 * Reported as HouseStyle.Comments.FileHeader.Missing, and counted per file by
 * scripts/ci-house-style.php against .github/lint/house-style-baseline.json.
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

class FileHeaderSniff implements Sniff
{
    /**
     * The kinds of token this check wants to look at.
     *
     * @return array<int, int|string>
     */
    public function register()
    {
        return array(T_OPEN_TAG); // Only the opening tag; the first one decides.
    }

    /**
     * Report the file when its first comment block has no copyright word.
     *
     * @param  File $phpcsFile The file being checked.
     * @param  int  $stackPtr  Where the opening tag is in the file.
     * @return void
     */
    public function process(File $phpcsFile, $stackPtr)
    {
        $first = $phpcsFile->findNext(T_OPEN_TAG, 0); // The first opening tag in the file.

        if ($first !== $stackPtr) // Not the first one.
        {
            return; // Later opening tags are not the top of the file.
        }

        $tokens   = $phpcsFile->getTokens(); // Every token in the file.
        $ignored  = array(T_WHITESPACE); // Tokens that are not content.
        $position = $phpcsFile->findNext($ignored, $stackPtr + 1, null, true); // The first real token after the tag.
        $text     = ''; // The text of the first comment block.

        while ($position !== false && $tokens[$position]['code'] === T_DECLARE) // A declare line may come before the header.
        {
            $semicolon = $phpcsFile->findNext(T_SEMICOLON, $position + 1); // Where that statement ends.

            if ($semicolon === false) // Never ends.
            {
                break; // Give up.
            }

            $position = $phpcsFile->findNext($ignored, $semicolon + 1, null, true); // The next real token.
        }

        if ($position !== false && $tokens[$position]['code'] === T_DOC_COMMENT_OPEN_TAG) // A slash-star-star block.
        {
            $end  = $tokens[$position]['comment_closer']; // Where the block ends.
            $text = $phpcsFile->getTokensAsString($position, $end - $position + 1); // Its text.
        }
        elseif ($position !== false && $tokens[$position]['code'] === T_COMMENT) // A slash-star or double-slash comment.
        {
            $text = $tokens[$position]['content']; // Start with this line.
            $next = $position + 1; // The next token.

            while (isset($tokens[$next]) === true && in_array($tokens[$next]['code'], array(T_COMMENT, T_WHITESPACE), true) === true) // More lines of the same run.
            {
                $text = $text . $tokens[$next]['content']; // Add them.
                $next = $next + 1; // Move on.
            }
        }

        if (strpos($text, 'Copyright') === false) // The word is missing.
        {
            $phpcsFile->addError('The first comment block of the file must contain the word "Copyright" (the standard header).', $stackPtr, 'Missing'); // Report it.
        }
    }
}
