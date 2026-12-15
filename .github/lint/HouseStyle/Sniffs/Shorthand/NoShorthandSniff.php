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
 * 🔎 House-style check: shorthand PHP that the project does not allow (#341)
 * ============================================================================
 *
 * D-053 says new and changed code uses no shorthand. This check (a "sniff" in
 * PHP_CodeSniffer's words) reports the shorthand that PHP_CodeSniffer's own
 * ready-made checks do not cover:
 *   - the null-coalescing operator  ??  and  ??=
 *   - the  match  expression
 *   - the alternative syntax  endif  endforeach  endwhile  endfor  endswitch
 *   - the short echo tag  <?=
 *
 * Ternaries, ifs without braces and short open tags are reported by other
 * checks named in .github/lint/house-style.xml.
 *
 * Each problem is reported under a short code, which scripts/ci-house-style.php
 * counts per file and compares with .github/lint/house-style-baseline.json.
 *
 * 📖 https://github.com/PHPCSStandards/PHP_CodeSniffer/wiki/Advanced-Usage#creating-a-custom-sniff
 *
 * @package    Go2My.Link
 * @since      #341, D-053
 * ============================================================================
 */

declare(strict_types=1);

namespace HouseStyle\Sniffs\Shorthand;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

class NoShorthandSniff implements Sniff
{
    /**
     * The kinds of token this check wants to look at.
     *
     * @return array<int, int|string>
     */
    public function register()
    {
        return array(
            T_COALESCE,            // The  ??  operator.
            T_COALESCE_EQUAL,      // The  ??=  operator.
            T_MATCH,               // The  match  expression.
            T_ENDIF,               // Alternative syntax: endif.
            T_ENDFOREACH,          // Alternative syntax: endforeach.
            T_ENDWHILE,            // Alternative syntax: endwhile.
            T_ENDFOR,              // Alternative syntax: endfor.
            T_ENDSWITCH,           // Alternative syntax: endswitch.
            T_OPEN_TAG_WITH_ECHO,  // The short echo tag.
        );
    }

    /**
     * Report one token if it is shorthand.
     *
     * @param  File $phpcsFile The file being checked.
     * @param  int  $stackPtr  Where the token is in the file.
     * @return void
     */
    public function process(File $phpcsFile, $stackPtr)
    {
        $tokens = $phpcsFile->getTokens(); // Every token in the file.
        $code   = $tokens[$stackPtr]['code']; // What kind of token this one is.

        if ($code === T_COALESCE) // The  ??  operator.
        {
            $phpcsFile->addError('The ?? operator is not allowed. Use isset() with a full if/else.', $stackPtr, 'Coalesce'); // Report it.
            return; // Done with this token.
        }

        if ($code === T_COALESCE_EQUAL) // The  ??=  operator.
        {
            $phpcsFile->addError('The ??= operator is not allowed. Use isset() with a full if.', $stackPtr, 'CoalesceEqual'); // Report it.
            return; // Done with this token.
        }

        if ($code === T_MATCH) // The  match  expression.
        {
            $phpcsFile->addError('The match expression is not allowed. Use switch or if/elseif.', $stackPtr, 'Match'); // Report it.
            return; // Done with this token.
        }

        if ($code === T_OPEN_TAG_WITH_ECHO) // The short echo tag.
        {
            $phpcsFile->addError('The short echo tag is not allowed. Use a full php tag and echo.', $stackPtr, 'ShortEcho'); // Report it.
            return; // Done with this token.
        }

        $phpcsFile->addError('The alternative syntax (' . $tokens[$stackPtr]['content'] . ') is not allowed. Use braces.', $stackPtr, 'AlternativeSyntax'); // The only kinds left are the end-words.
    }
}
