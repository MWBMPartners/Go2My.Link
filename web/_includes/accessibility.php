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
 * ♿ Go2My.Link — Accessibility Helpers (WCAG 2.1 AA)
 * ============================================================================
 *
 * Helper functions for generating accessible HTML patterns.
 * All UI components from Phase 2 onwards use these helpers.
 *
 * Covers:
 *   - Screen reader only text (visually hidden)
 *   - ARIA live regions for dynamic content
 *   - Focus management
 *   - Skip navigation links
 *   - Accessible form helpers
 *
 * Dependencies: None (standalone helper functions)
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - WCAG 2.1 AA: https://www.w3.org/TR/WCAG21/
 *     - ARIA:        https://www.w3.org/TR/wai-aria-1.2/
 *     - Bootstrap 5: https://getbootstrap.com/docs/5.3/getting-started/accessibility/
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
else // Not reported.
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
// 👁️ Screen Reader Only (Visually Hidden)
// ============================================================================

/**
 * Wrap text in a screen-reader-only span.
 *
 * Uses Bootstrap's .visually-hidden class (sr-only equivalent).
 * Text is hidden visually but announced by screen readers.
 *
 * @param  string $text  The text to make screen-reader only
 * @return string        HTML span element with visually-hidden class
 *
 * 📖 Reference: https://getbootstrap.com/docs/5.3/helpers/visually-hidden/
 *
 * Usage example:
 *   echo '<button>' . srOnly('Delete') . '<i class="fas fa-trash"></i></button>';
 */
function srOnly(string $text): string
{
    return '<span class="visually-hidden">'
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        . '</span>';
}

/**
 * Generate a visually-hidden heading for screen reader navigation.
 *
 * Useful for adding invisible headings to sections that have visual
 * differentiation but no explicit heading.
 *
 * @param  string $text   The heading text
 * @param  int    $level  Heading level (1-6, default 2)
 * @return string         HTML heading element with visually-hidden class
 */
function srHeading(string $text, int $level = 2): string
{
    $level = max(1, min(6, $level));

    return '<h' . $level . ' class="visually-hidden">'
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        . '</h' . $level . '>';
}

/**
 * The words "(opens in a new tab)" for screen-reader users, as a visually
 * hidden span.
 *
 * A link with target="_blank" opens a new tab. Sighted users can often tell
 * from the page; a screen-reader user cannot, and is surprised when the Back
 * button then does nothing (#287). Put this inside the link, straight after
 * the link text, so the words become part of the link's name.
 *
 * The text is translated (key common.opens_new_tab). On a database that has
 * not had that seed loaded yet, __() hands back the key itself, so the English
 * is used instead, the same way skipToContent() does it.
 *
 * A link whose text is filled in later by JavaScript cannot hold the span
 * inside it (the script would overwrite it). For that case pass an id, print
 * the span beside the link, and point the link's aria-describedby at the id.
 *
 * @param  string $id  Optional id for the span (default: none)
 * @return string      HTML span element with visually-hidden class
 *
 * Usage example:
 *   echo '<a href="..." target="_blank" rel="noopener noreferrer">Docs' . newTabNotice() . '</a>';
 */
function newTabNotice(string $id = ''): string
{
    if (function_exists('__')) {
        $notice = __('common.opens_new_tab');
    } else {
        $notice = '(opens in a new tab)';
    }

    // A missing translation comes back as its key, so use the English words instead.
    if ($notice === 'common.opens_new_tab') {
        $notice = '(opens in a new tab)';
    }

    // The optional id attribute for the notice, empty when no id was asked for.
    $idAttribute = '';
    if ($id !== '') {
        $idAttribute = ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"';
    }

    return '<span' . $idAttribute . ' class="visually-hidden"> '
        . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8')
        . '</span>';
}

/**
 * Add the "(opens in a new tab)" words to every target="_blank" link inside a
 * piece of ready-made HTML, such as a translated sentence that contains a link.
 *
 * Only links written with target="_blank" (double quotes) are changed; every
 * other part of the HTML is returned exactly as it was. The text is trusted
 * HTML from the translation table, the same as when it is printed directly.
 *
 * @param  string $html  HTML that may contain target="_blank" links
 * @return string        The same HTML with the notice added inside each such link
 */
function newTabNoticeInLinks(string $html): string
{
    $notice = newTabNotice();

    // Add the notice inside each new-tab link.
    $result = preg_replace_callback(
        '~(<a\b[^>]*\btarget="_blank"[^>]*>)(.*?)(</a>)~is',
        function (array $matches) use ($notice): string {
            return $matches[1] . $matches[2] . $notice . $matches[3];
        },
        $html
    );

    // If the pattern failed, hand back the HTML unchanged.
    if ($result === null) {
        return $html;
    }

    return $result;
}

// ============================================================================
// 📢 ARIA Live Regions
// ============================================================================

/**
 * Generate an ARIA live region container for dynamic content updates.
 *
 * Screen readers will announce changes to the content of this container.
 *
 * @param  string $id        Unique ID for the container
 * @param  string $content   Initial content (can be empty)
 * @param  string $politeness 'polite' (waits for idle) or 'assertive' (interrupts)
 * @param  string $role      ARIA role ('status', 'alert', 'log', 'timer')
 * @return string            HTML div element configured as a live region
 *
 * 📖 Reference: https://www.w3.org/TR/wai-aria-1.2/#aria-live
 *
 * Usage example:
 *   echo ariaLiveRegion('status-message', '', 'polite', 'status');
 *   // Later, update via JavaScript: document.getElementById('status-message').textContent = 'Saved!';
 */
function ariaLiveRegion(string $id, string $content = '', string $politeness = 'polite', string $role = 'status'): string
{
    $safeContent = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
    if (in_array($politeness, ['polite', 'assertive', 'off'], true)) {
        $safePoliteness = $politeness;
    } else {
        $safePoliteness = 'polite';
    }
    $safeRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');

    return '<div id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"'
        . ' aria-live="' . $safePoliteness . '"'
        . ' role="' . $safeRole . '"'
        . ' class="visually-hidden">'
        . $safeContent
        . '</div>';
}

// ============================================================================
// 🎯 Skip Navigation
// ============================================================================

/**
 * Generate a "Skip to main content" link.
 *
 * This is the first focusable element on the page, allowing keyboard users
 * to skip the navigation and jump directly to the main content area.
 *
 * @param  string $targetID  The ID of the main content container (default: 'main-content')
 * @param  string $text      The link text (default: translated 'Skip to main content')
 * @return string            HTML anchor element
 *
 * 📖 Reference: https://www.w3.org/TR/WCAG21/#bypass-blocks
 */
function skipToContent(string $targetID = 'main-content', ?string $text = null): string
{
    if ($text !== null) {
        $linkText = $text;
    } elseif (function_exists('__')) {
        $linkText = __('a11y.skip_to_content');
    } else {
        $linkText = 'Skip to main content';
    }

    // If translation returns the key (not found), use English default
    if ($linkText === 'a11y.skip_to_content')
    {
        $linkText = 'Skip to main content';
    }

    return '<a href="#' . htmlspecialchars($targetID, ENT_QUOTES, 'UTF-8') . '"'
        . ' class="visually-hidden-focusable skip-to-content">'
        . htmlspecialchars($linkText, ENT_QUOTES, 'UTF-8')
        . '</a>';
}

// ============================================================================
// 📝 Accessible Form Helpers
// ============================================================================

/**
 * Generate a form field with proper label association and error state.
 *
 * Returns a Bootstrap-styled form group with label, input, and optional
 * help text and error message.
 *
 * @param  array $options  Configuration array with keys:
 *   - id:          (string, required) Input ID and label for attribute
 *   - name:        (string, required) Input name attribute
 *   - label:       (string, required) Label text
 *   - type:        (string) Input type (default: 'text')
 *   - value:       (string) Current value
 *   - placeholder: (string) Placeholder text
 *   - required:    (bool) Whether the field is required
 *   - helpText:    (string) Descriptive help text
 *   - error:       (string) Error message to display
 *   - autocomplete:(string) Autocomplete attribute value
 *   - class:       (string) Additional CSS classes
 * @return string  HTML form group
 *
 * 📖 Reference: https://www.w3.org/TR/WCAG21/#labels-or-instructions
 */
function formField(array $options): string
{
    // Read the input id, with a default when the caller gave none.
    if (isset($options['id'])) // The caller gave a value.
    {
        $id = $options['id']; // Use it.
    }
    else // Not given, or given as null.
    {
        $id = 'field-' . uniqid(); // Use the default.
    }

    // Read the input name, with a default when the caller gave none.
    if (isset($options['name'])) // The caller gave a value.
    {
        $name = $options['name']; // Use it.
    }
    else // Not given, or given as null.
    {
        $name = $id; // Use the default.
    }

    // Read the label text, with a default when the caller gave none.
    if (isset($options['label'])) // The caller gave a value.
    {
        $label = $options['label']; // Use it.
    }
    else // Not given, or given as null.
    {
        $label = ''; // Use the default.
    }

    // Read the input type, with a default when the caller gave none.
    if (isset($options['type'])) // The caller gave a value.
    {
        $type = $options['type']; // Use it.
    }
    else // Not given, or given as null.
    {
        $type = 'text'; // Use the default.
    }

    // Read the current value, with a default when the caller gave none.
    if (isset($options['value'])) // The caller gave a value.
    {
        $value = $options['value']; // Use it.
    }
    else // Not given, or given as null.
    {
        $value = ''; // Use the default.
    }

    // Read the placeholder text, with a default when the caller gave none.
    if (isset($options['placeholder'])) // The caller gave a value.
    {
        $placeholder = $options['placeholder']; // Use it.
    }
    else // Not given, or given as null.
    {
        $placeholder = ''; // Use the default.
    }

    // Read whether the field is required, with a default when the caller gave none.
    if (isset($options['required'])) // The caller gave a value.
    {
        $required = $options['required']; // Use it.
    }
    else // Not given, or given as null.
    {
        $required = false; // Use the default.
    }

    // Read the help text, with a default when the caller gave none.
    if (isset($options['helpText'])) // The caller gave a value.
    {
        $helpText = $options['helpText']; // Use it.
    }
    else // Not given, or given as null.
    {
        $helpText = ''; // Use the default.
    }

    // Read the error message, with a default when the caller gave none.
    if (isset($options['error'])) // The caller gave a value.
    {
        $error = $options['error']; // Use it.
    }
    else // Not given, or given as null.
    {
        $error = ''; // Use the default.
    }

    // Read the autocomplete value, with a default when the caller gave none.
    if (isset($options['autocomplete'])) // The caller gave a value.
    {
        $autocomplete = $options['autocomplete']; // Use it.
    }
    else // Not given, or given as null.
    {
        $autocomplete = ''; // Use the default.
    }

    // Read the extra CSS classes, with a default when the caller gave none.
    if (isset($options['class'])) // The caller gave a value.
    {
        $extraClass = $options['class']; // Use it.
    }
    else // Not given, or given as null.
    {
        $extraClass = ''; // Use the default.
    }

    // Make the values safe to print inside HTML attributes and text.
    $safeId          = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
    $safeName        = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeLabel       = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    $safeValue       = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $safePlaceholder = htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8');

    // Open the wrapper for the label, input and messages.
    $html = '<div class="mb-3">';

    // Label (always visible, always associated via for/id)
    $html .= '<label for="' . $safeId . '" class="form-label">';
    $html .= $safeLabel;

    // Mark a required field with a star for sighted users and the word "required" for screen readers.
    if ($required)
    {
        $html .= ' <span class="text-danger" aria-hidden="true">*</span>';
        $html .= srOnly('(required)');
    }

    // Close the label.
    $html .= '</label>';

    // Input/textarea field
    $inputClass = 'form-control ' . trim($extraClass);

    // An invalid field gets the invalid style.
    if ($error !== '')
    {
        $inputClass .= ' is-invalid';
    }

    // Build shared attributes
    $sharedAttrs = ' class="' . trim($inputClass) . '"'
        . ' id="' . $safeId . '"'
        . ' name="' . $safeName . '"';

    // Print the placeholder only when one was given.
    if ($safePlaceholder !== '')
    {
        $sharedAttrs .= ' placeholder="' . $safePlaceholder . '"';
    }

    // Tell the browser and assistive technology that the field is required.
    if ($required)
    {
        $sharedAttrs .= ' required aria-required="true"';
    }

    // An optional limit on how many characters can be typed (#352):
    // https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Attributes/maxlength
    if (isset($options['maxlength'])) // A limit was given.
    {
        $sharedAttrs .= ' maxlength="' . (int) $options['maxlength'] . '"'; // A whole number only.
    }

    // Print the autocomplete hint only when one was given.
    if ($autocomplete !== '')
    {
        $sharedAttrs .= ' autocomplete="' . htmlspecialchars($autocomplete, ENT_QUOTES, 'UTF-8') . '"';
    }

    // Link input to help text and error message via aria-describedby
    $describedBy = [];

    // The help text is described to assistive technology by its id.
    if ($helpText !== '')
    {
        $describedBy[] = $safeId . '-help';
    }

    // The error message is described too, and the field is marked invalid.
    if ($error !== '')
    {
        $describedBy[] = $safeId . '-error';
        $sharedAttrs .= ' aria-invalid="true"';

        // Move the keyboard to the problem. Where several fields have errors
        // the browser focuses the first one on the page (#293).
        $sharedAttrs .= ' autofocus';
    }

    // Point the field at the messages that describe it.
    if (!empty($describedBy))
    {
        $sharedAttrs .= ' aria-describedby="' . implode(' ', $describedBy) . '"';
    }

    // Render textarea or input based on type
    if ($type === 'textarea')
    {
        // The number of rows, 3 when none was given.
        if (isset($options['rows'])) // The caller gave a row count.
        {
            $rows = (int) $options['rows']; // Make it a whole number.
        }
        else // Not given, or given as null.
        {
            $rows = 3; // The default row count.
        }

        // The textarea, with its rows and its value inside.
        $html .= '<textarea' . $sharedAttrs . ' rows="' . $rows . '">';
        $html .= $safeValue;
        $html .= '</textarea>';
    }
    else
    {
        $html .= '<input type="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '"';
        $html .= $sharedAttrs;
        $html .= ' value="' . $safeValue . '">';
    }

    // Error message
    if ($error !== '')
    {
        $html .= '<div id="' . $safeId . '-error" class="invalid-feedback" role="alert">';
        $html .= htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
        $html .= '</div>';
    }

    // Help text
    if ($helpText !== '')
    {
        $html .= '<div id="' . $safeId . '-help" class="form-text">';
        $html .= htmlspecialchars($helpText, ENT_QUOTES, 'UTF-8');
        $html .= '</div>';
    }

    // Close the wrapper.
    $html .= '</div>';

    return $html;
}

/**
 * Generate an accessible alert/notification.
 *
 * @param  string $message  The alert message
 * @param  string $type     Bootstrap alert type: success, danger, warning, info
 * @param  bool   $dismissible  Whether the alert can be dismissed
 * @return string           HTML alert element with proper ARIA attributes
 *
 * 📖 Reference: https://www.w3.org/TR/wai-aria-1.2/#alert
 */
function accessibleAlert(string $message, string $type = 'info', bool $dismissible = true): string
{
    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    if (in_array($type, ['success', 'danger', 'warning', 'info', 'primary', 'secondary'], true)) {
        $safeType = $type;
    } else {
        $safeType = 'info';
    }

    // Start with the alert's base class.
    $classes = 'alert alert-' . $safeType;

    // A dismissible alert also gets the classes that let it fade and close.
    if ($dismissible)
    {
        $classes .= ' alert-dismissible fade show';
    }

    // Open the alert and put the message inside it.
    $html = '<div class="' . $classes . '" role="alert">';
    $html .= $safeMessage;

    // A dismissible alert gets a close button with a label.
    if ($dismissible)
    {
        if (function_exists('_e')) {
            $closeLabel = _e('a11y.close_alert');
        } else {
            $closeLabel = 'Close';
        }
        $html .= '<button type="button" class="btn-close" data-bs-dismiss="alert"';
        $html .= ' aria-label="' . $closeLabel . '"></button>';
    }

    // Close the alert.
    $html .= '</div>';

    return $html;
}
