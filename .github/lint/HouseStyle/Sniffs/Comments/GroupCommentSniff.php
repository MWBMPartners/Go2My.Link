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
 * makes that comment part of the group). Each group with no comment is one
 * finding, reported on its first statement line.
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
        $classLike   = array(T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM); // Scopes whose own members are not statements.
        $commentCode = array(T_COMMENT, T_DOC_COMMENT_OPEN_TAG, T_DOC_COMMENT_CLOSE_TAG, T_DOC_COMMENT_STAR, T_DOC_COMMENT_STRING, T_DOC_COMMENT_TAG); // Comment tokens.
        $filled      = array(); // Line => true when anything is on it.
        $commented   = array(); // Line => true when a comment is on it.
        $statement   = array(); // Line => token position of the first statement token on it.
        $lastLine    = 1; // The last line seen.

        foreach ($tokens as $index => $token) // One token at a time.
        {
            if (in_array($token['code'], $neutral, true) === true) // Space only.
            {
                continue; // Does not fill a line.
            }

            $content   = rtrim($token['content'], "\r\n"); // Without its closing line break.
            $startLine = $token['line']; // Where it starts.
            $endLine   = $startLine + substr_count($content, "\n"); // Where it ends.
            $isComment = in_array($token['code'], $commentCode, true); // Whether it is a comment.
            $isMarker  = in_array($token['code'], $markers, true); // Whether it is a tag or plain HTML.
            $isMember  = false; // Whether it is a class member heading.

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
            }

            for ($line = $startLine; $line <= $endLine; $line = $line + 1) // Every line the token touches.
            {
                $filled[$line] = true; // Not blank.

                if ($isComment) // A comment.
                {
                    $commented[$line] = true; // Remember it.
                }
                elseif (!$isMarker && !$isMember && !isset($statement[$line])) // The first statement token on this line.
                {
                    $statement[$line] = $index; // Remember where.
                }
            }

            if ($endLine > $lastLine) // Further down than before.
            {
                $lastLine = $endLine; // Keep the last line.
            }
        }

        $groupStatement = null; // First statement token of the current group.
        $groupCommented = false; // Whether the current group has a comment.

        for ($line = 1; $line <= $lastLine + 1; $line = $line + 1) // Every line, plus one blank at the end to close the last group.
        {
            if (isset($filled[$line])) // A line with something on it.
            {
                if (isset($commented[$line])) // It has a comment.
                {
                    $groupCommented = true; // The group is covered.
                }

                if ($groupStatement === null && isset($statement[$line])) // The first statement line of the group.
                {
                    $groupStatement = $statement[$line]; // Remember it.
                }
            }
            else // A blank line ends the group.
            {
                if ($groupStatement !== null && $groupCommented === false) // Statements and no comment.
                {
                    $phpcsFile->addError('This group of lines has no comment. Put a comment on one of its lines or on the line directly above it (D-156).', $groupStatement, 'Missing'); // Report it.
                }

                $groupStatement = null; // Start a new group.
                $groupCommented = false; // With no comment yet.
            }
        }
    }
}
