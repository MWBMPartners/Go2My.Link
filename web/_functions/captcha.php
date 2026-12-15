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
 * 🤖 Go2My.Link — The "are you human" check (CAPTCHA) (#334)
 * ============================================================================
 *
 * The one place that reads the CAPTCHA keys, asks the provider whether an
 * answer is right, and lets the browser load the provider's box. Every form
 * that shows a CAPTCHA uses this file. page_init.php loads it for every
 * component.
 *
 * Two providers are supported: Cloudflare Turnstile and Google reCAPTCHA v2.
 * The setting captcha.provider ('turnstile' or 'recaptcha') says which one a
 * global administrator chose (#374, D-107). It is used while both of its keys
 * are filled in. When nothing is chosen, the value is not one of those two, or
 * the chosen provider's keys are incomplete, Turnstile is used if both of its
 * keys are filled in, otherwise reCAPTCHA. So a choice alone never switches the
 * check off or refuses a form while another provider has both keys.
 *
 * WHEN A FORM IS REFUSED (docs/decisions/D-042-fix-captcha-before-launch.md)
 *
 *   - no keys at all                     no CAPTCHA, the form is accepted
 *   - keys filled in, right answer       accepted
 *   - keys filled in, no answer or wrong refused
 *   - an answer over 2048 characters     refused without asking the provider
 *   - the provider rejects OUR secret    refused as "cannot check" and logged
 *     key                                as an error: not the visitor's fault
 *   - keys filled in, provider cannot    refused ("try again in a few
 *     be reached or answers nonsense     minutes"). Letting the form through
 *                                        would let anyone skip the check while
 *                                        the provider is unreachable.
 *   - a key filled in but no complete    refused, and written to the error
 *     pair (site key AND secret key)     log: the check cannot be made
 *   - this file did not load             each form refuses (they all check
 *                                        that the function exists first)
 *   - the settings could not be read     refused ("try again in a few
 *                                        minutes"), never taken as "no keys";
 *                                        sign-in still works until its
 *                                        failed-try limit asks for the check
 *                                        (#377)
 *
 * THE BROWSER SECURITY POLICY
 * The Content-Security-Policy header tells the browser which addresses a page
 * may load scripts and frames from. web/Go2My.Link/public_html/.htaccess sends
 * the everyday policy, which does not name any CAPTCHA provider. A page that
 * is about to show the box calls g2ml_captchaPrepareWidget(), which sends the
 * same policy plus the configured provider's addresses; the .htaccess line
 * then leaves PHP's header alone, so the browser gets exactly one policy.
 *
 * 📖 Reference: https://developers.cloudflare.com/turnstile/get-started/server-side-validation/
 * 📖 Reference: https://developers.cloudflare.com/turnstile/reference/content-security-policy/
 * 📖 Reference: https://developers.google.com/recaptcha/docs/verify
 * 📖 Reference: https://developers.google.com/recaptcha/docs/faq (Content Security Policy)
 *
 * Dependencies: settings.php (getSetting), security.php (g2ml_getClientIP)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch (#334)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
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

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

/**
 * PURE — work out what the four key settings and the chosen provider add up to.
 *
 * @param  string $chosenProvider  The captcha.provider setting; anything but
 *                                 'turnstile' or 'recaptcha' counts as no choice.
 * @return array{state: string, provider: string, siteKey: string, secretKey: string}
 *   state: 'off' (no key at all), 'ready' (a provider has both keys) or
 *   'misconfigured' (some key is filled in but no provider has both).
 */
function g2ml_captchaConfigFrom(
    string $turnstileSiteKey,
    string $turnstileSecretKey,
    string $recaptchaSiteKey,
    string $recaptchaSecretKey,
    string $chosenProvider = ''
): array {
    $pairs = [
        'turnstile' => [trim($turnstileSiteKey), trim($turnstileSecretKey)],
        'recaptcha' => [trim($recaptchaSiteKey), trim($recaptchaSecretKey)],
    ];
    $anyKey = false;
    $chosen = trim($chosenProvider); // The administrator's choice, if any (D-107).

    // The chosen provider is looked at first. An unknown value matches neither,
    // so the order stays Turnstile first.
    if ($chosen === 'recaptcha') // Only this choice changes the order.
    {
        $pairs = ['recaptcha' => $pairs['recaptcha'], 'turnstile' => $pairs['turnstile']]; // Google's first.
    }

    // Go through the providers in order and use the first one that has both of its keys.
    foreach ($pairs as $provider => $pair)
    {
        if ($pair[0] !== '' && $pair[1] !== '')
        {
            return [
                'state'     => 'ready',
                'provider'  => $provider,
                'siteKey'   => $pair[0],
                'secretKey' => $pair[1],
            ];
        }

        // A provider with only one key filled in is a half-finished setup; remember that.
        if ($pair[0] !== '' || $pair[1] !== '')
        {
            $anyKey = true;
        }
    }

    // Start from "no key at all".
    $state = 'off';

    // Some key was filled in but no provider had both: the setup is incomplete.
    if ($anyKey)
    {
        $state = 'misconfigured';
    }

    return ['state' => $state, 'provider' => '', 'siteKey' => '', 'secretKey' => ''];
}

/**
 * The administrator's choice of provider, as stored (D-107).
 *
 * @return string  The captcha.provider setting, trimmed; '' when never set. It
 *                 may hold anything typed into the database: only 'turnstile'
 *                 and 'recaptcha' count as a choice.
 */
function g2ml_captchaChosenProvider(): string
{
    return trim((string) getSetting('captcha.provider', '')); // The stored choice.
}

/**
 * PURE — the answer when the settings could not be read (#377).
 *
 * Before #377 a settings fault made every key read as empty, so the check
 * counted as switched off and every form went through without it. Now the
 * state is 'unknown': nobody can tell whether a key is set, so the check
 * counts as switched on and cannot be made. A form that always asks for the
 * check (sign-up, contact, forgotten password, a new confirmation link, the
 * home page link form) is refused with "try again in a few minutes". Sign-in
 * asks for the check only after repeated failed tries, so a person who types
 * the right password still gets in; only someone who has already failed a few
 * times waits. That is the choice made so that a settings fault never locks
 * everyone out of signing in.
 *
 * @param  bool  $settingsRead  Whether the settings were read (g2ml_settingsLoaded()).
 * @param  array{state: string, provider: string, siteKey: string, secretKey: string} $config
 *                              What the keys add up to, from g2ml_captchaConfigFrom().
 * @return array{state: string, provider: string, siteKey: string, secretKey: string}
 */
function g2ml_captchaConfigWhenRead(bool $settingsRead, #[\SensitiveParameter] array $config): array
{
    // Read: the keys decide.
    if ($settingsRead)
    {
        return $config; // As worked out.
    }

    // Not read: nothing is known, and no key is handed out.
    return ['state' => 'unknown', 'provider' => '', 'siteKey' => '', 'secretKey' => ''];
}

/**
 * Whether the settings have been read on this request (settings.php →
 * g2ml_settingsReadNow(), which tries once more when the first read failed).
 * A copy of this file loaded without settings.php (a test that stands in its
 * own getSetting()) counts as read.
 *
 * @return bool
 */
function g2ml_captchaSettingsRead(): bool
{
    // Without settings.php there is nothing to ask.
    if (!function_exists('g2ml_settingsReadNow'))
    {
        return true; // The stand-in getSetting() answers.
    }

    // Read, or read now on a second try.
    return g2ml_settingsReadNow();
}

/**
 * The CAPTCHA settings of this installation.
 *
 * @return array{state: string, provider: string, siteKey: string, secretKey: string}
 *   state 'unknown' when the settings could not be read (#377)
 */
function g2ml_captchaConfig(): array
{
    // Read first, so a second try can still fill the values below.
    $settingsRead = g2ml_captchaSettingsRead();

    // What the keys add up to (all empty when they could not be read).
    $config = g2ml_captchaConfigFrom(
        (string) getSetting('captcha.turnstile_site_key', ''),
        (string) getSetting('captcha.turnstile_secret_key', ''),
        (string) getSetting('captcha.recaptcha_site_key', ''),
        (string) getSetting('captcha.recaptcha_secret_key', ''),
        g2ml_captchaChosenProvider() // The chosen provider (D-107).
    );

    // Unread settings are never taken as "no keys" (#377).
    return g2ml_captchaConfigWhenRead($settingsRead, $config);
}

/**
 * Send the question to the provider.
 *
 * A test may put a function in $GLOBALS['g2ml_captcha_transport'] to stand in
 * for the provider, so that no test makes a real network call. Nothing a
 * visitor sends can set it.
 *
 * @param  string $url   The provider's checking address
 * @param  string $body  The form-encoded question
 * @return string|false  The provider's reply, or false when there was none
 */
function g2ml_captchaHttpPost(string $url, string $body): string|false
{
    if (isset($GLOBALS['g2ml_captcha_transport']) && is_callable($GLOBALS['g2ml_captcha_transport']))
    {
        return call_user_func($GLOBALS['g2ml_captcha_transport'], $url, $body);
    }

    // 📖 Reference: https://www.php.net/manual/en/function.stream-context-create.php
    $context = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => 'Content-Type: application/x-www-form-urlencoded' . "\r\n"
                       . 'Content-Length: ' . strlen($body) . "\r\n",
            'content' => $body,
            'timeout' => 10,
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);

    return @file_get_contents($url, false, $context);
}

/**
 * PURE — the provider's answer from the submitted fields. '' when it is not
 * there or is not a single piece of text (a list, for example).
 *
 * @param array<mixed> $post  The submitted fields
 */
function g2ml_captchaAnswerFrom(array $post, string $provider): string
{
    $fields = [
        'turnstile' => 'cf-turnstile-response',
        'recaptcha' => 'g-recaptcha-response',
    ];

    // Use the field only when it exists for this provider and holds a single piece of text.
    if (isset($fields[$provider], $post[$fields[$provider]]) && is_string($post[$fields[$provider]]))
    {
        return $post[$fields[$provider]];
    }

    return '';
}

/**
 * Ask the provider whether one answer is right.
 *
 * @param  string $provider   'turnstile' or 'recaptcha'
 * @param  string $answer     The token the box put into the form
 * @param  string $secretKey  The provider's secret key
 * @return string  'passed', 'missing', 'failed' or 'unavailable'
 */
#[\NoDiscard('the form must be refused unless this says passed')]
function g2ml_captchaVerifyAnswer(string $provider, string $answer, string $secretKey): string
{
    $addresses = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
    ];

    // An unknown provider, or an empty secret key, means the check cannot be made.
    if (!isset($addresses[$provider]) || $secretKey === '')
    {
        return 'unavailable';
    }

    // The visitor sent no answer at all.
    if ($answer === '')
    {
        return 'missing';
    }

    // Turnstile's documented longest answer is 2048 characters. Anything longer
    // is not passed on.
    if (strlen($answer) > 2048)
    {
        return 'failed';
    }

    // Send the secret key, the answer and the visitor's address to the provider.
    $reply = g2ml_captchaHttpPost($addresses[$provider], http_build_query([
        'secret'   => $secretKey,
        'response' => $answer,
        'remoteip' => g2ml_getClientIP(),
    ]));

    // No reply at all (no network, or the provider is down): log it and say it is unavailable.
    if ($reply === false)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: CAPTCHA provider could not be reached: ' . $provider);

        // Report that the check could not be made.
        return 'unavailable';
    }

    // Read the provider's reply as JSON.
    $data = json_decode($reply, true);

    // A reply that is not JSON, or has no true or false "success" value, cannot be trusted.
    if (!is_array($data) || !isset($data['success']) || !is_bool($data['success']))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: CAPTCHA provider gave an unreadable reply: ' . $provider);

        // Report that the check could not be made.
        return 'unavailable';
    }

    // The provider says the answer is right.
    if ($data['success'] === true)
    {
        return 'passed';
    }

    // The provider's own reason. It holds neither the key nor the visitor's
    // answer.
    $reasons = [];

    // Take the provider's list of reasons when it sent one; otherwise there are none.
    if (isset($data['error-codes']) && is_array($data['error-codes']))
    {
        $reasons = $data['error-codes'];
    }

    // The provider refused our own secret key: that is our fault, not the visitor's, so log it as an error.
    if (in_array('missing-input-secret', $reasons, true) || in_array('invalid-input-secret', $reasons, true))
    {
        $title  = 'CAPTCHA secret key refused by the provider';
        $detail = $provider . ' did not accept the configured secret key. Every form with a CAPTCHA is being refused.';

        // Use the error log when it is loaded; otherwise write to the server's log.
        if (function_exists('g2ml_logError'))
        {
            g2ml_logError('error', null, $title, $detail);
        }
        else
        {
            g2ml_serverLog('[Go2My.Link] ERROR: ' . $title . ': ' . $detail);
        }

        // Report that the check could not be made.
        return 'unavailable';
    }

    // Log the provider's reasons for refusing the answer.
    if (count($reasons) > 0)
    {
        g2ml_serverLog('[Go2My.Link] CAPTCHA refused by ' . $provider . ': ' . json_encode($reasons));
    }

    return 'failed';
}

/**
 * Check the CAPTCHA on a submitted form.
 *
 * The form may go ahead ONLY on 'passed' or 'not_configured'.
 *
 * @param  array<mixed> $post  The submitted fields (normally $_POST)
 * @return string  'passed', 'not_configured', 'missing', 'failed' or 'unavailable'
 */
#[\NoDiscard('the form must be refused unless this says passed or not_configured')]
function g2ml_captchaCheck(array $post): string
{
    $config = g2ml_captchaConfig();

    // No keys at all: the check is switched off, so forms may go ahead.
    if ($config['state'] === 'off')
    {
        return 'not_configured';
    }

    // The settings could not be read, so whether a key is set is not known (#377).
    if ($config['state'] === 'unknown')
    {
        g2ml_serverLog('[Go2My.Link] ERROR: the settings could not be read, so the CAPTCHA cannot be checked. Forms that need it are being refused until the database answers again (#377).');

        return 'unavailable'; // Refused: try again in a few minutes.
    }

    // Some keys are filled in but no provider has both: refuse the form.
    if ($config['state'] !== 'ready')
    {
        g2ml_serverLog('[Go2My.Link] ERROR: CAPTCHA keys are incomplete (a provider needs both its site key and its secret key). Forms are being refused.');

        // Report that the check could not be made.
        return 'unavailable';
    }

    // Find the answer in the submitted fields.
    $answer = g2ml_captchaAnswerFrom($post, $config['provider']);

    return g2ml_captchaVerifyAnswer($config['provider'], $answer, $config['secretKey']);
}

/**
 * PURE — the main site's everyday Content-Security-Policy.
 *
 * This MUST stay the same as the Content-Security-Policy line in
 * web/Go2My.Link/public_html/.htaccess; tests/unit/captcha_test.php fails when
 * they differ. Change both together.
 *
 * @return array<string, string>  Directive name => allowed sources
 */
function g2ml_captchaBasePolicy(): array
{
    return [
        'default-src'     => "'self'",
        'script-src'      => "'self' 'unsafe-inline' cdn.jsdelivr.net cdnjs.cloudflare.com",
        'style-src'       => "'self' 'unsafe-inline' cdn.jsdelivr.net cdnjs.cloudflare.com",
        'font-src'        => "'self' cdnjs.cloudflare.com data:",
        'img-src'         => "'self' data: https:",
        'connect-src'     => "'self'",
        'frame-ancestors' => "'self'",
        'base-uri'        => "'self'",
        'form-action'     => "'self' https://admin.go2my.link",
    ];
}

/**
 * PURE — the addresses a provider's box needs, per directive.
 *
 * Turnstile loads one script and shows one frame from its own host; the calls
 * it makes happen inside that frame. reCAPTCHA loads scripts from Google's two
 * hosts, shows frames from two, and Google's instructions also allow it to
 * call back to www.google.com/recaptcha/. A trailing "/" means "anything
 * below this folder".
 *
 * @return array<string, array<int, string>>  Empty for an unknown provider
 */
function g2ml_captchaProviderSources(string $provider): array
{
    if ($provider === 'turnstile')
    {
        return [
            'script-src' => ['https://challenges.cloudflare.com'],
            'frame-src'  => ['https://challenges.cloudflare.com'],
        ];
    }

    // Google's box needs scripts and frames from its own hosts and a call back to it.
    if ($provider === 'recaptcha')
    {
        return [
            'script-src'  => ['https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/'],
            'frame-src'   => ['https://www.google.com/recaptcha/', 'https://recaptcha.google.com/recaptcha/'],
            'connect-src' => ['https://www.google.com/recaptcha/'],
        ];
    }

    return [];
}

/**
 * PURE — the policy for a main-site page that shows the provider's box.
 */
function g2ml_captchaContentSecurityPolicy(string $provider): string
{
    $policy = g2ml_captchaBasePolicy();

    foreach (g2ml_captchaProviderSources($provider) as $directive => $sources)
    {
        if (!isset($policy[$directive]))
        {
            // Without a directive of its own a frame follows default-src,
            // which allows our own pages; keep that.
            $policy[$directive] = "'self'";
        }

        // Add the provider's addresses after the existing ones for that directive.
        $policy[$directive] .= ' ' . implode(' ', $sources);
    }

    // Build the header text from the directive names and their sources.
    $parts = [];

    // Write each directive as its name followed by its sources.
    foreach ($policy as $directive => $sources)
    {
        $parts[] = $directive . ' ' . $sources;
    }

    return implode('; ', $parts);
}

/**
 * Get ready to show the box on a MAIN-SITE page: send the policy that lets the
 * browser load it, and say which box to print.
 *
 * Call it only on a page that really will show the box, and before the page
 * has been sent (main-site pages are held back until their header is printed,
 * so a page file may call it).
 *
 * @return array{type: string, siteKey: string}  type is 'turnstile',
 *   'recaptcha' or 'none' (no keys, or keys incomplete)
 */
function g2ml_captchaPrepareWidget(): array
{
    $config = g2ml_captchaConfig();

    // Without a working setup there is no box to show.
    if ($config['state'] !== 'ready')
    {
        return ['type' => 'none', 'siteKey' => ''];
    }

    // Once the page has been sent a header can no longer be set, so log that instead.
    if (headers_sent())
    {
        g2ml_serverLog('[Go2My.Link] ERROR: too late to send the CAPTCHA security policy; the box may be blocked.');
    }
    else
    {
        header('Content-Security-Policy: ' . g2ml_captchaContentSecurityPolicy($config['provider']));
    }

    return ['type' => $config['provider'], 'siteKey' => $config['siteKey']];
}
