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
 * 🧪 Integration tests — gaps found by the review of #434 and #435
 * ============================================================================
 *
 * Each test makes one read (or one write) fail and checks that the API says
 * "503, try again" instead of guessing, and saves nothing it should not.
 *
 * Two ways are used to make something fail. A whole table is renamed away, or
 * a view stands in for it that leaves one column out. To fail only the second
 * or a later read of the same table, one column of the view goes through a
 * small database function that refuses the calls numbered in two variables of
 * the connection.
 *
 * This file sorts after zz_api_unreadable_434_test.php, whose helpers it
 * borrows.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.1.0 (#434, #435)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Forget every remembered plan, so that the next question reads the database.
 */
function g2mlReview_forgetPlans(): void
{
    g2ml_clearOrgTierCache(); // Both the plan and the feature values.
}

/**
 * Run $callback while a view without one column stands in for a table.
 */
function g2mlReview_withoutColumn(mysqli $db, string $table, string $without, callable $callback): void
{
    g2mlReview_withView($db, $table, function (string $column) use ($without): ?string
    {
        if ($column === $without) // The one to hide.
        {
            return null;
        }

        return '`' . $column . '`'; // Every other column as it is.
    }, $callback);
}

/**
 * Run $callback while a view stands in for a table. $columnSQL gives the SQL
 * for each column, or null to leave it out.
 */
function g2mlReview_withView(mysqli $db, string $table, callable $columnSQL, callable $callback): void
{
    $listed  = mysqli_query($db, 'SHOW COLUMNS FROM `' . $table . '`'); // Every column.
    $columns = array();

    while ($column = mysqli_fetch_assoc($listed))
    {
        $sql = $columnSQL($column['Field']); // What the view selects for it.

        if ($sql !== null) // Kept.
        {
            $columns[] = $sql;
        }
    }

    // Swap the real table out, put the view in its place, and undo both afterwards.
    g2mlUnreadable_while($db, "RENAME TABLE `$table` TO `g2ml_hidden_review`", "RENAME TABLE `g2ml_hidden_review` TO `$table`", function () use ($db, $table, $columns, $callback): void
    {
        g2mlUnreadable_while($db, "CREATE VIEW `$table` AS SELECT " . implode(', ', $columns) . ' FROM `g2ml_hidden_review`', "DROP VIEW `$table`", $callback);
    });
}

/**
 * Run $callback while reading one column of a table fails for the calls
 * numbered $from to $to. The callback is given a function that says how many
 * calls there have been so far.
 */
function g2mlReview_flaky(mysqli $db, string $table, string $flakyColumn, int $from, int $to, callable $callback): void
{
    mysqli_query($db, 'DROP FUNCTION IF EXISTS `g2ml_review_flaky`');
    g2ml_apiurls_test_exec(
        $db,
        'CREATE FUNCTION `g2ml_review_flaky`(v VARCHAR(255)) RETURNS VARCHAR(255) CHARSET utf8mb4 NOT DETERMINISTIC NO SQL '
        . 'BEGIN SET @g2ml_calls = @g2ml_calls + 1; '
        . "IF @g2ml_calls >= @g2ml_from AND @g2ml_calls <= @g2ml_to THEN SIGNAL SQLSTATE '45000'; END IF; "
        . 'RETURN v; END'
    );
    $site = getDB(); // The variables belong to the connection the site code uses.
    mysqli_query($site, 'SET @g2ml_calls = 0, @g2ml_from = ' . $from . ', @g2ml_to = ' . $to);
    $count = function () use ($site): int
    {
        return (int) mysqli_fetch_row(mysqli_query($site, 'SELECT @g2ml_calls'))[0]; // Calls so far.
    };

    try
    {
        g2mlReview_withView($db, $table, function (string $column) use ($flakyColumn): string
        {
            if ($column === $flakyColumn) // Read through the function.
            {
                return '`g2ml_review_flaky`(`' . $column . '`) AS `' . $column . '`';
            }

            // Selected under its own name.
            return '`' . $column . '`';
        }, function () use ($callback, $count): void
        {
            $callback($count);
        });
    }
    finally
    {
        mysqli_query($db, 'DROP FUNCTION IF EXISTS `g2ml_review_flaky`');
    }
}

/**
 * The status a handler refuses with, or 200 when it answers.
 *
 * @return array{status: int, code: string, data: mixed}
 */
function g2mlReview_handle(callable $handler): array
{
    try
    {
        return array('status' => 200, 'code' => '', 'data' => $handler());
    }
    catch (G2mlApiHandlerException $refusal)
    {
        return array('status' => $refusal->getHttpStatusCode(), 'code' => (string) $refusal->getErrorCode(), 'data' => null);
    }
}

/**
 * An organisation of its own on the Free plan, its administrator (an ordinary
 * account, so plans apply), a real key and one link. A new set every call.
 *
 * @return array{org: string, user: int, key: string, keyRow: array<string, mixed>, code: string, urlUID: int}
 */
function g2mlReview_org(mysqli $db): array
{
    static $number = 0; // Keeps names apart within one run.
    $number++;

    $org = 'rev' . substr(hash('sha256', microtime(true) . '-' . $number), 0, 10);
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('" . $org . "', 'Review', 'premium', 1)"); // A plan with API access, to make the key on.
    $user = g2ml_apiurls_test_insert_user($db, $org, $org);
    g2ml_apiurls_test_exec($db, "UPDATE `tblUsers` SET `role` = 'Admin' WHERE `userUID` = " . $user);
    $scopes = array('urls:read', 'urls:write', 'analytics:read');
    $made   = g2ml_apiGenerateKey($user, $org, 'review', $scopes, null);
    // From here on the organisation is on the Free plan: 30 days, no country figures.
    g2ml_apiurls_test_exec($db, "UPDATE `tblOrganisations` SET `tierID` = 'free' WHERE `orgHandle` = '" . $org . "'");
    $code   = 'c' . $org;
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `title`) VALUES ('" . $org . "', '" . $code . "', 'https://example.com/r', " . $user . ", 'Before')");
    $urlUID = (int) mysqli_insert_id($db);
    g2mlReview_forgetPlans();

    return array(
        'org'    => $org,
        'user'   => $user,
        'key'    => (string) $made['plaintextKey'],
        'keyRow' => array('userUID' => $user, 'orgHandle' => $org, 'apiKeyUID' => (int) $made['apiKeyUID'], 'permissions' => $scopes),
        'code'   => $code,
        'urlUID' => $urlUID,
    );
}

/**
 * One value from the database.
 */
function g2mlReview_value(mysqli $db, string $sql): ?string
{
    $row = mysqli_fetch_row(mysqli_query($db, $sql));

    if ($row === null) // No row.
    {
        return null;
    }

    return $row[0];
}

// Test: a guessed plan is neither used for the limits nor remembered
test('#434 review: a plan that cannot be read refuses the rate limit and is not remembered', function () use ($db): void
{
    $made = g2mlReview_org($db);

    // With the plan table gone, the limiter cannot tell the limit.
    g2mlUnreadable_withoutTable($db, 'tblSubscriptionTiers', function () use ($made): void
    {
        $answer = g2ml_apiCheckRateLimit($made['keyRow']);
        assert_true(isset($answer['unreadable']), 'The limiter must say it could not read the plan');
        assert_false($answer['allowed']);
    });

    // In the same request, the next question reads the real plan.
    assert_same('free', g2ml_getOrgTier($made['org'])['tierID']);

    // The key's own per-minute limit is also a limit read.
    g2mlUnreadable_withoutTable($db, 'tblAPIKeys', function () use ($made): void
    {
        assert_true(isset(g2ml_apiCheckRateLimit($made['keyRow'])['unreadable']));
    });

    // A plan with no daily limit of its own behaves as before.
    assert_true(g2ml_apiCheckRateLimit(array('apiKeyUID' => $made['keyRow']['apiKeyUID'], 'orgHandle' => '[default]'))['allowed']);
});

// Test: each of the limiter's counts, and the daily wait, on its own
test('#434 review: the per-minute count, the daily count and the daily wait each give "unreadable"', function () use ($db): void
{
    $made   = g2mlReview_org($db);
    $keyRow = $made['keyRow'];
    $keyRow['rateLimitOverride'] = 100; // A daily limit of its own: no plan is involved.

    // The per-minute count.
    g2mlUnreadable_withoutTable($db, 'tblAPIRequestLog', function () use ($keyRow): void
    {
        assert_true(isset(g2ml_apiCheckRateLimit($keyRow)['unreadable']), 'per-minute count');
    });

    // One counted call inside the minute. Only the first read of the column fails, so the
    // daily count after it still works and the per-minute check alone must notice.
    g2mlLimit435_log($db, $keyRow, 200, 0, 1);
    g2mlReview_flaky($db, 'tblAPIRequestLog', 'createdAt', 1, 1, function () use ($keyRow): void
    {
        assert_true(isset(g2ml_apiCheckRateLimit($keyRow)['unreadable']), 'per-minute count alone');
    });

    // Two counted calls, old enough to be outside the minute.
    g2mlLimit435_log($db, $keyRow, 200, 7200, 2);

    foreach (array(100 => 'daily count', 1 => 'daily wait') as $limit => $label) // Allowed, then refused with one call too many.
    {
        $keyRow['rateLimitOverride'] = $limit;
        $total = 0; // How often the column is read in an ordinary run.

        // A run where nothing fails, to count the reads.
        g2mlReview_flaky($db, 'tblAPIRequestLog', 'createdAt', 0, -1, function (callable $count) use ($keyRow, &$total): void
        {
            assert_false(isset(g2ml_apiCheckRateLimit($keyRow)['unreadable']));
            $total = $count();
        });

        // The last read of the run belongs to the last query.
        g2mlReview_flaky($db, 'tblAPIRequestLog', 'createdAt', $total, $total, function () use ($keyRow, $label): void
        {
            assert_true(isset(g2ml_apiCheckRateLimit($keyRow)['unreadable']), $label);
        });
    }
});

// Test: the front controller passes the limiter's refusal on as 503
test('#434 review: over HTTP, an unreadable plan at the rate limit answers 503 service_unavailable', function () use ($db): void
{
    $made = g2mlReview_org($db);

    // The plan table is gone for this call.
    g2mlUnreadable_withoutTable($db, 'tblSubscriptionTiers', function () use ($made): void
    {
        g2mlUnreadable_assert503(g2mlUnreadable_call($made['key'], 'GET', 'ping'), 'ping');
    });
});

// Test: the order of the two limits, and the daily wait, on a real reply
test('#435 review: over HTTP, the per-minute refusal comes first and the daily one says the time left', function () use ($db): void
{
    $fixture = g2mlUnreadable_fixture($db); // A global administrator's account.
    $made    = g2ml_apiGenerateKey($fixture['user'], '[default]', 'limits', array('urls:read'), null);
    $keyRow  = array('apiKeyUID' => (int) $made['apiKeyUID']);
    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `rateLimitOverride` = 1 WHERE `apiKeyUID` = ' . $keyRow['apiKeyUID']);
    g2mlLimit435_log($db, $keyRow, 200, 82800); // 23 hours ago.

    // The daily limit of one is already used up.
    $daily = g2mlUnreadable_call((string) $made['plaintextKey'], 'GET', 'ping');
    assert_same(429, $daily['status']);
    assert_same('rate_limit_daily', $daily['body']['error']['error_code']);
    assert_same(1, preg_match('/^Retry-After: (\d+)/m', $daily['headers'], $found));
    assert_true((int) $found[1] >= 3500 && (int) $found[1] <= 3601, 'Expected about an hour, got ' . $found[1]);

    // Now over the per-minute limit as well.
    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = 1 WHERE `apiKeyUID` = ' . $keyRow['apiKeyUID']);
    g2mlLimit435_log($db, $keyRow, 200, 5);

    // The same key once more.
    $both = g2mlUnreadable_call((string) $made['plaintextKey'], 'GET', 'ping');
    assert_same('rate_limit_minute', $both['body']['error']['error_code']);
    assert_same(1, preg_match('/^Retry-After: (\d+)/m', $both['headers'], $minute)); // As expected.
    assert_true((int) $minute[1] >= 50 && (int) $minute[1] <= 56, 'Expected about 56 seconds (#451), got ' . $minute[1]); // The counted call is 5 seconds old.
});

// Test: every figure that falls back notes that it could not be read
test('#434 review: each click figure counts its own failed reads', function () use ($db): void
{
    $from = '2026-01-01 00:00:00';
    $to   = '2026-01-02 00:00:00';

    // With the log gone: the first try and the fallback each count one, where there is a fallback.
    g2mlUnreadable_withoutTable($db, 'tblActivityLog', function () use ($from, $to): void
    {
        $figures = array(
            'clicks over time' => array(2, function () use ($from, $to) { return g2ml_analyticsClicksOverTime('[default]', null, $from, $to); }),
            'totals'           => array(2, function () use ($from, $to) { return g2ml_analyticsTotals('[default]', null, $from, $to); }),
            'top links'        => array(2, function () use ($from, $to) { return g2ml_analyticsTopLinks('[default]', $from, $to); }),
            'breakdown'        => array(1, function () use ($from, $to) { return g2ml_analyticsBreakdown('[default]', null, 'browserName', $from, $to); }),
            'scan sources'     => array(1, function () use ($from, $to) { return g2ml_analyticsScanSources('[default]', null, $from, $to); }),
        );

        // One figure at a time.
        foreach ($figures as $label => $figure)
        {
            $before = g2ml_analyticsUnreadableCount();
            $figure[1]();
            assert_same($figure[0], g2ml_analyticsUnreadableCount() - $before, $label);
        }
    });

    // With only the daily table gone, the log rows alone are still noted as incomplete.
    g2mlUnreadable_withoutTable($db, 'tblDailyClickCounts', function () use ($from, $to): void
    {
        $figures = array(
            'clicks over time' => function () use ($from, $to) { return g2ml_analyticsClicksOverTime('[default]', null, $from, $to); },
            'totals'           => function () use ($from, $to) { return g2ml_analyticsTotals('[default]', null, $from, $to); },
            'top links'        => function () use ($from, $to) { return g2ml_analyticsTopLinks('[default]', $from, $to); },
            'link clicks'      => function () use ($from) { return g2ml_analyticsLinkClicksSince(array(1), $from); },
        );

        // One figure at a time.
        foreach ($figures as $label => $figure)
        {
            $before = g2ml_analyticsUnreadableCount();
            assert_true($figure() !== null, $label . ' still answers, for the dashboard');
            assert_same(1, g2ml_analyticsUnreadableCount() - $before, $label);
        }
    });
});

// Test: the API never passes on a count that leaves the daily totals out
test('#434 review: an unreadable daily table gives 503 on the link and analytics routes', function () use ($db): void
{
    $made    = g2mlReview_org($db);
    $context = g2ml_apiurls_test_context(array('title' => 'After'), array('code' => $made['code']));

    // Hide the daily totals.
    g2mlUnreadable_withoutTable($db, 'tblDailyClickCounts', function () use ($db, $made, $context): void
    {
        foreach (array('g2ml_apiHandleUrlsList', 'g2ml_apiHandleUrlsGet', 'g2ml_apiHandleUrlsUpdate', 'g2ml_apiHandleAnalyticsSummary', 'g2ml_apiHandleAnalyticsGet') as $handler)
        {
            g2mlReview_forgetPlans();
            assert_same(503, g2mlReview_handle(function () use ($handler, $made, $context) { return $handler($made['keyRow'], $context); })['status'], $handler);
        }

        // The PUT was refused before it saved anything.
        assert_same('Before', g2mlReview_value($db, 'SELECT `title` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID']));
    });
});

// Test: the unreadable-plan guards in the handlers
test('#434 review: an unreadable plan gives 503 from the click counts and both analytics routes', function () use ($db): void
{
    $made    = g2mlReview_org($db);
    $context = g2ml_apiurls_test_context(array(), array('code' => $made['code']));

    // Hide the plan table.
    g2mlUnreadable_withoutTable($db, 'tblSubscriptionTiers', function () use ($made, $context): void
    {
        foreach (array('g2ml_apiHandleUrlsGet', 'g2ml_apiHandleAnalyticsSummary', 'g2ml_apiHandleAnalyticsGet') as $handler)
        {
            g2mlReview_forgetPlans();
            assert_same(503, g2mlReview_handle(function () use ($handler, $made, $context) { return $handler($made['keyRow'], $context); })['status'], $handler);
        }
    });
});

// Test: the country breakdown does not answer "not in your plan" on a guess
test('#434 review: a read that fails while checking country figures gives 503, not 403', function () use ($db): void
{
    $made    = g2mlReview_org($db); // On the Free plan, which has no country figures.
    $context = g2ml_apiurls_test_context(array(), array('code' => $made['code']));
    $_GET['dimension'] = 'countryCode';

    // Always take the query value away again.
    try
    {
        $ordinary = g2mlReview_handle(function () use ($made, $context) { return g2ml_apiHandleAnalyticsGet($made['keyRow'], $context); });
        assert_same(403, $ordinary['status']);
        g2mlReview_forgetPlans();

        // A run where nothing fails, to count how often the owner's role is read.
        $total = 0;
        g2mlReview_forgetPlans();
        g2mlReview_flaky($db, 'tblUsers', 'role', 0, -1, function (callable $count) use ($made, $context, &$total): void
        {
            g2mlReview_handle(function () use ($made, $context) { return g2ml_apiHandleAnalyticsGet($made['keyRow'], $context); });
            $total = $count();
        });
        g2mlReview_forgetPlans();

        // The last reading is the country check's own: the window was worked out before it.
        g2mlReview_flaky($db, 'tblUsers', 'role', $total, $total, function () use ($made, $context): void
        {
            assert_same(503, g2mlReview_handle(function () use ($made, $context) { return g2ml_apiHandleAnalyticsGet($made['keyRow'], $context); })['status']);
        });
    }
    finally
    {
        unset($_GET['dimension']);
        g2mlReview_forgetPlans();
    }
});

// Test: nothing is saved when the short domain cannot be read
test('#434 review: an unreadable short domain stops an API create and a PUT before they save', function () use ($db): void
{
    $made = g2mlReview_org($db);

    // Without `isDefault` the own-domain check still works; only the default domain cannot be read.
    g2mlReview_withoutColumn($db, 'tblOrgShortDomains', 'isDefault', function () use ($db, $made): void
    {
        foreach (array('api', 'cuercode') as $via)
        {
            $created = createShortURL('https://example.com/a', array('orgHandle' => $made['org'], 'userUID' => $made['user'], 'createdVia' => $via, 'customCode' => $via . $made['org']));
            assert_false($created['success'], $via);
        }

        // A single create through the API.
        $posted = g2mlReview_handle(function () use ($made) { return g2ml_apiHandleUrlsCreate($made['keyRow'], g2ml_apiurls_test_context(array('destination_url' => 'https://example.com/b', 'custom_code' => 'p' . $made['org']))); });
        assert_same(503, $posted['status']);
        assert_same('service_unavailable', $posted['code']);

        // A row of a bulk create.
        $bulk = g2ml_apiHandleUrlsBulkCreate($made['keyRow'], g2ml_apiurls_test_context(array('items' => array(array('destination_url' => 'https://example.com/c', 'custom_code' => 'b' . $made['org'])))));
        assert_same('service_unavailable', $bulk['results'][0]['error_code']);

        // A change to the existing link.
        $put = g2mlReview_handle(function () use ($made) { return g2ml_apiHandleUrlsUpdate($made['keyRow'], g2ml_apiurls_test_context(array('title' => 'After'), array('code' => $made['code']))); });
        assert_same(503, $put['status']);

        // Only the link made with the organisation is there, unchanged.
        assert_same('1', g2mlReview_value($db, "SELECT COUNT(*) FROM `tblShortURLs` WHERE `orgHandle` = '" . $made['org'] . "'"));
        assert_same('Before', g2mlReview_value($db, 'SELECT `title` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID']));
    });
});

// Test: nothing is saved when the own-domain check could not be read
test('#434 review: an own-domain check that cannot be read refuses an API create and PUT', function () use ($db): void
{
    $made = g2mlReview_org($db);
    // One active custom domain, so the check has a row to read.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrgShortDomains` (`orgHandle`, `shortDomain`, `isActive`) VALUES ('" . $made['org'] . "', '" . $made['org'] . ".example', 1)");

    // Only the first read fails, which is the check's own.
    g2mlReview_flaky($db, 'tblOrgShortDomains', 'shortDomain', 1, 1, function () use ($db, $made): void
    {
        $posted = g2mlReview_handle(function () use ($made) { return g2ml_apiHandleUrlsCreate($made['keyRow'], g2ml_apiurls_test_context(array('destination_url' => 'https://example.com/b', 'custom_code' => 'p' . $made['org']))); });
        assert_same(503, $posted['status'], 'POST');
        assert_same('0', g2mlReview_value($db, "SELECT COUNT(*) FROM `tblShortURLs` WHERE `shortCode` = 'p" . $made['org'] . "'"));
    });

    // The same for a change of destination.
    g2mlReview_flaky($db, 'tblOrgShortDomains', 'shortDomain', 1, 1, function () use ($db, $made): void
    {
        $put = g2mlReview_handle(function () use ($made) { return g2ml_apiHandleUrlsUpdate($made['keyRow'], g2ml_apiurls_test_context(array('destination_url' => 'https://example.com/new'), array('code' => $made['code']))); });
        assert_same(503, $put['status'], 'PUT');
        assert_same('https://example.com/r', g2mlReview_value($db, 'SELECT `destinationURL` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID']));
    });

    // The dashboard and website keep working on the built-in list.
    g2mlReview_flaky($db, 'tblOrgShortDomains', 'shortDomain', 1, 1, function () use ($made): void
    {
        assert_true(createShortURL('https://example.com/web', array('orgHandle' => $made['org'], 'userUID' => $made['user'], 'customCode' => 'w' . $made['org']))['success']);
    });
});

// Test: a PUT that cannot read the link back afterwards says to try again
test('#434 review: a PUT whose reload fails answers 503', function () use ($db): void
{
    $made = g2mlReview_org($db);

    // The reload selects `startDate`; the reads and the write before it do not.
    g2mlReview_withoutColumn($db, 'tblShortURLs', 'startDate', function () use ($made): void
    {
        $put = g2mlReview_handle(function () use ($made) { return g2ml_apiHandleUrlsUpdate($made['keyRow'], g2ml_apiurls_test_context(array('title' => 'After'), array('code' => $made['code']))); });
        assert_same(503, $put['status']);
    });

    // And an ordinary one answers with the stored values and the window.
    g2mlReview_forgetPlans();
    $done = g2ml_apiHandleUrlsUpdate($made['keyRow'], g2ml_apiurls_test_context(array('title' => 'Later'), array('code' => $made['code'])));
    assert_same('Later', $done['title']);
    assert_same(0, $done['click_count']);
    assert_true($done['click_count_since'] !== null);
});

// Test: a create the database could not save is "try again", under its own name
test('#434 review: a create the database could not save answers 503, keeping create_failed or code_generation_failed', function () use ($db): void
{
    $fixture = g2mlUnreadable_fixture($db); // A global administrator: no limit is counted first.
    $keyRow  = array('userUID' => $fixture['user'], 'orgHandle' => '[default]', 'apiKeyUID' => 0, 'permissions' => array('urls:write'));
    $create  = function (array $extra) use ($keyRow): array
    {
        return g2mlReview_handle(function () use ($keyRow, $extra) { return g2ml_apiHandleUrlsCreate($keyRow, g2ml_apiurls_test_context(array('destination_url' => 'https://example.com/s') + $extra)); });
    };

    // With the link table gone, neither kind of create can be saved. The hourly
    // limit on links (D-174) reads that table first, so it is off for this check.
    $savedSettings = $GLOBALS['_g2ml_settings_cache']; // As loaded.
    $GLOBALS['_g2ml_settings_cache']['System']['api.link_creates_per_hour'] = 0; // Off.
    g2mlUnreadable_withoutTable($db, 'tblShortURLs', function () use ($create): void
    {
        $custom = $create(array('custom_code' => 'rev-save-fail'));
        assert_same(array(503, 'create_failed'), array($custom['status'], $custom['code']));
        $random = $create(array());
        assert_same(array(503, 'code_generation_failed'), array($random['status'], $random['code']));
    });
    $GLOBALS['_g2ml_settings_cache'] = $savedSettings; // On again.

    // A value the database refuses is not "try again": it would fail every time.
    // Each of the error numbers that mean this is made to happen in turn.
    foreach (array(1048, 1264, 1265, 1292, 1366, 1406) as $number)
    {
        g2ml_apiurls_test_exec($db, "CREATE TRIGGER `g2ml_review_refuse` BEFORE INSERT ON `tblShortURLs` FOR EACH ROW SIGNAL SQLSTATE '22001' SET MYSQL_ERRNO = " . $number);

        // Always remove the trigger.
        try
        {
            $refused = $create(array('custom_code' => 'rev-bad-' . $number));
            assert_same(array(422, 'create_failed'), array($refused['status'], $refused['code']), 'Error ' . $number);
        }
        finally
        {
            g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_review_refuse`');
        }
    }
});

// Test: a test copy's access check that cannot be read does not call the key bad
test('#434 review: a fault in the test-copy access check gives check_failed, not an invalid key', function () use ($db): void
{
    require_once __DIR__ . '/settings_scope_dedupe_test.php'; // Defines the DB_ constants.
    $made = g2mlReview_org($db); // Not a global administrator, so the list of named people is read.

    // This run counts as the live copy, so the key is checked in a process of its own, as test_gate_test.php does.
    g2mlReview_withoutColumn($db, 'tblTestCopyAccess', 'userUID', function () use ($made): void
    {
        assert_same('check_failed', g2mlGateTest_verifyKey('alpha', 'alpha.go2my.link', $made['key']));
    });

    // With the list readable, the same key is simply not allowed there.
    assert_same('test_copy', g2mlGateTest_verifyKey('alpha', 'alpha.go2my.link', $made['key']));
});

// Test: with the settings unreadable, nobody can know whether the API is switched off (#450)
test('#450: with the settings unreadable the API answers 503, not as if it were switched on', function () use ($db): void
{
    $fixture = g2mlUnreadable_fixture($db); // Owner, key and link.

    // With the settings there, ping answers.
    assert_same(200, g2mlUnreadable_call($fixture['key'], 'GET', 'ping')['status']);

    // Hide the settings, where the off switch lives.
    g2mlUnreadable_withoutTable($db, 'tblSettings', function () use ($fixture): void
    {
        g2mlUnreadable_assert503(g2mlUnreadable_call($fixture['key'], 'GET', 'ping'), 'ping without tblSettings');
    });
});
