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
 * 🔎 House-style check: every group of code lines has a comment (#336, D-156)
 * ============================================================================
 *
 * D-156 says old code gets one real comment on each group of lines, not one on
 * every line. A group is a run of lines with something on them, with a blank
 * line before and after. Only statement lines count: lines inside a function
 * body or at the top level of a file. The lines that declare a class's own
 * properties, constants and method headings are left alone.
 *
 * A group passes when any line of it has a comment, or when a comment sits on
 * the line directly above it (which, because a group has no blank lines in it,
 * makes that comment part of the group). The doc block above a function counts
 * as the comment for the first group of its body when nothing separates them.
 * Each group with no comment is one finding, reported on its first statement
 * line.
 *
 * Not counted, because a comment there would say nothing (B01):
 *   - a group made only of declare, namespace, use, require, require_once,
 *     include or include_once statements;
 *   - a lone return statement directly before the closing brace of a function;
 *   - lines made only of closers, such as }  or  }); .
 * Lines inside inline HTML that are empty count as blank lines.
 *
 * Reported as HouseStyle.Comments.GroupComment.Missing.
 *
 * 📖 https://github.com/PHPCSStandards/PHP_CodeSniffer/wiki/Advanced-Usage#creating-a-custom-sniff
 *
 * @package    Go2My.Link
 * @since      #336, D-156
 * ============================================================================
 */

declare(strict_types=1);

namespace HouseStyle\Sniffs\Comments;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

class GroupCommentSniff implements Sniff
{
    /**
     * The kinds of token this check wants to look at.
     *
     * @return array<int, int|string>
     */
    public function register()
    {
        return array(T_OPEN_TAG); // Only the opening tag; the first one starts the whole-file check.
    }

    /**
     * Check every group of lines in the file.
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
            return; // The whole file is done once, from the first tag.
        }

        $tokens      = $phpcsFile->getTokens(); // Every token in the file.
        $neutral     = array(T_WHITESPACE, T_DOC_COMMENT_WHITESPACE); // Tokens that make a line blank.
        $markers     = array(T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML); // Lines that are not statements and not comments.
        $closers     = array(T_CLOSE_CURLY_BRACKET, T_CLOSE_PARENTHESIS, T_CLOSE_SQUARE_BRACKET, T_CLOSE_SHORT_ARRAY, T_SEMICOLON, T_COMMA); // Tokens that alone do not need a comment.
        $classLike   = array(T_CLASS, T_ANON_CLASS, T_INTERFACE, T_TRAIT, T_ENUM); // Scopes whose own members are not statements.
        $exemptWords = array(T_DECLARE, T_NAMESPACE, T_USE, T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE); // Statements that need no comment.
        $commentCode = array(T_COMMENT, T_DOC_COMMENT_OPEN_TAG, T_DOC_COMMENT_CLOSE_TAG, T_DOC_COMMENT_STAR, T_DOC_COMMENT_STRING, T_DOC_COMMENT_TAG); // Comment tokens.
        $filled      = array(); // Line => true when anything is on it.
        $commented   = array(); // Line => true when a comment is on it.
        $statement   = array(); // Line => token position of the first statement token on it.
        $exemptLine  = array(); // Line => true when its statement is one that needs no comment.
        $lastLine    = 1; // The last line seen.
        $inExempt    = false; // Whether we are inside a declare, use, require or similar statement.
        $atStart     = true; // Whether the next real token begins a statement.

        foreach ($tokens as $index => $token) // One token at a time.
        {
            if (in_array($token['code'], $neutral, true) === true) // Space only.
            {
                continue; // Does not fill a line.
            }

            $startLine = $token['line']; // Where it starts.
            $begins    = $atStart; // Whether this token begins a statement.

            if (!in_array($token['code'], array(T_COMMENT, T_DOC_COMMENT_OPEN_TAG, T_DOC_COMMENT_CLOSE_TAG, T_DOC_COMMENT_STAR, T_DOC_COMMENT_STRING, T_DOC_COMMENT_TAG, T_INLINE_HTML), true)) // A real token (comments do not change it).
            {
                $atStart = in_array($token['code'], array(T_SEMICOLON, T_OPEN_CURLY_BRACKET, T_CLOSE_CURLY_BRACKET, T_OPEN_TAG, T_CLOSE_TAG), true); // Only after these does a new statement begin.
            }

            $isComment = in_array($token['code'], $commentCode, true); // Whether it is a comment.
            $isMarker  = in_array($token['code'], $markers, true); // Whether it is a tag or plain HTML.
            $isMember  = false; // Whether it is a class member heading.
            $isCloser  = in_array($token['code'], $closers, true); // Whether it is only a closer.

            if (!$isComment && !$isMarker) // Real code.
            {
                $conditions = array_keys($token['conditions']); // The scopes it sits in, outermost first.

                if (count($conditions) > 0) // Inside something.
                {
                    $innermost = $tokens[$conditions[count($conditions) - 1]]['code']; // The nearest scope's kind.

                    if (in_array($innermost, $classLike, true) === true) // Directly in a class body.
                    {
                        $isMember = true; // A member, not a statement.
                    }
                }

                if (!$inExempt && $begins && in_array($token['code'], $exemptWords, true) === true) // A declare, use or require that begins a statement.
                {
                    $previous = $phpcsFile->findPrevious(T_WHITESPACE, $index - 1, null, true); // The token before.

                    if ($token['code'] !== T_USE || $previous === false || $tokens[$previous]['code'] !== T_CLOSE_PARENTHESIS) // Not the "use" of a closure.
                    {
                        $inExempt = true; // From here to the semicolon.
                    }
                }
            }

            if ($token['code'] === T_INLINE_HTML) // Plain HTML: only its non-empty lines are filled.
            {
                $parts = explode("\n", $token['content']); // Its lines.

                foreach ($parts as $offset => $part) // One line at a time.
                {
                    if (trim($part) !== '') // Something on it.
                    {
                        $filled[$startLine + $offset] = true; // Not blank.

                        if ($startLine + $offset > $lastLine) // Further down than before.
                        {
                            $lastLine = $startLine + $offset; // Keep the last line.
                        }
                    }
                }

                continue; // Done with this token.
            }

            $content = rtrim($token['content'], "\r\n"); // Without its closing line break.
            $endLine = $startLine + substr_count($content, "\n"); // Where it ends.

            for ($line = $startLine; $line <= $endLine; $line = $line + 1) // Every line the token touches.
            {
                $filled[$line] = true; // Not blank.

                if ($isComment) // A comment.
                {
                    $commented[$line] = true; // Remember it.
                }
                elseif (!$isMarker && !$isMember && !$isCloser) // Something that is a statement.
                {
                    if (!isset($statement[$line])) // The first one on this line.
                    {
                        $statement[$line] = $index; // Remember where.
                    }

                    if ($inExempt) // Part of a declare, use or require statement.
                    {
                        $exemptLine[$line] = true; // Remember.
                    }
                }
            }

            if (!$isComment && !$isMarker && $token['code'] === T_SEMICOLON) // A statement ends.
            {
                $inExempt = false; // Back to normal.
            }

            if ($endLine > $lastLine) // Further down than before.
            {
                $lastLine = $endLine; // Keep the last line.
            }
        }

        $groupStatement = null; // First statement token of the current group.
        $groupCommented = false; // Whether the current group has a comment.
        $groupAllExempt = true; // Whether every statement line is a declare, use or require.
        $groupLastLine  = 0; // The last statement line of the group.

        for ($line = 1; $line <= $lastLine + 1; $line = $line + 1) // Every line, plus one blank at the end to close the last group.
        {
            if (isset($filled[$line])) // A line with something on it.
            {
                if (isset($commented[$line])) // It has a comment.
                {
                    $groupCommented = true; // The group is covered.
                }

                if (isset($statement[$line])) // It has a statement.
                {
                    if ($groupStatement === null) // The first statement line of the group.
                    {
                        $groupStatement = $statement[$line]; // Remember it.
                    }

                    if (!isset($exemptLine[$line])) // Not a declare, use or require.
                    {
                        $groupAllExempt = false; // The group is not exempt.
                    }

                    $groupLastLine = $line; // The latest statement line.
                }
            }
            else // A blank line ends the group.
            {
                if ($groupStatement !== null && $groupCommented === false && $groupAllExempt === false && $this->isLoneFinalReturn($phpcsFile, $groupStatement, $groupLastLine) === false) // Statements, no comment, no exemption.
                {
                    $phpcsFile->addError('This group of lines has no comment. Put a comment on one of its lines or on the line directly above it (D-156).', $groupStatement, 'Missing'); // Report it.
                }

                $groupStatement = null; // Start a new group.
                $groupCommented = false; // With no comment yet.
                $groupAllExempt = true; // And nothing against the exemption yet.
            }
        }
    }

    /**
     * Whether a group is one return statement directly before a function's closing brace.
     *
     * @param  File $phpcsFile The file being checked.
     * @param  int  $first     The group's first statement token.
     * @param  int  $lastLine  The group's last statement line.
     * @return bool
     */
    private function isLoneFinalReturn(File $phpcsFile, int $first, int $lastLine): bool
    {
        $tokens = $phpcsFile->getTokens(); // Every token in the file.

        if ($tokens[$first]['code'] !== T_RETURN) // Not a return.
        {
            return false; // Not exempt.
        }

        $end = $phpcsFile->findEndOfStatement($first); // The return's own semicolon.

        if ($tokens[$end]['line'] < $lastLine) // Something else follows in the same group.
        {
            return false; // Not exempt.
        }

        $next = $phpcsFile->findNext(array(T_WHITESPACE, T_COMMENT), $end + 1, null, true); // What follows.

        if ($next === false || $tokens[$next]['code'] !== T_CLOSE_CURLY_BRACKET || !isset($tokens[$next]['scope_condition'])) // Not a closing brace of a scope.
        {
            return false; // Not exempt.
        }

        $owner = $tokens[$tokens[$next]['scope_condition']]['code']; // What the brace closes.

        return $owner === T_FUNCTION || $owner === T_CLOSURE; // Only a function counts.
    }
}
