<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

const BULK_INBOX = 'notifications.php?view=unread&page=';
const BULK_TABLES = ['users', 'categories', 'items', 'claims', 'activity_logs', 'notifications'];
const BULK_STALE_VIEW = 'This notification view changed or expired. Review the list and try again.';
const BULK_CSRF_DENIAL_STATUS = 403;
const BULK_CSRF_DENIED = 'Your form session expired. Open Notifications and try again.';
const BULK_NO_CHANGES = 'There were no unread notifications in this view to update.';

final class BulkReadAssertion extends RuntimeException {}

function bulkCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new BulkReadAssertion($message);
    }
}

function bulkControlEnabled(Dom\Element $control): bool
{
    if ($control->hasAttribute('disabled')) {
        return false;
    }
    for ($parent = $control->parentElement; $parent !== null; $parent = $parent->parentElement) {
        if ($parent->localName !== 'fieldset' || !$parent->hasAttribute('disabled')) {
            continue;
        }
        // Controls inside the first legend are exempt from this fieldset's disabled state.
        $legend = $parent->firstElementChild;
        while ($legend !== null && $legend->localName !== 'legend') {
            $legend = $legend->nextElementSibling;
        }
        if ($legend === null || !$legend->contains($control)) {
            return false;
        }
    }
    return true;
}

function bulkSubmitControl(Dom\Element $control): bool
{
    $type = strtolower($control->getAttribute('type') ?? ($control->localName === 'button' ? 'submit' : ''));
    return in_array($control->localName, ['button', 'input'], true) && $type === 'submit';
}

function bulkReadForm(array $response, string $action): array
{
    $document = Dom\HTMLDocument::createFromString($response['body'], LIBXML_NOERROR, 'UTF-8');
    $controls = $document->querySelectorAll('button[name], input[name], select[name], textarea[name]');
    $matches = [];
    foreach ($document->getElementsByTagName('form') as $form) {
        if ($form->getAttribute('action') !== $action || strtolower($form->getAttribute('method') ?? '') !== 'post') {
            continue;
        }
        $byName = [];
        foreach ($controls as $control) {
            $associatedForm = $control->hasAttribute('form')
                ? $document->getElementById($control->getAttribute('form'))
                : $control->closest('form');
            if ($associatedForm === $form) {
                $byName[$control->getAttribute('name')][] = $control;
            }
        }
        foreach ($byName['action'] ?? [] as $submitter) {
            if (bulkSubmitControl($submitter) && $submitter->getAttribute('value') === 'mark-all') {
                $matches[] = [$form, $submitter, $byName];
            }
        }
    }
    bulkCheck(count($matches) === 1, 'Expected one Mark All POST form for the current view.');
    [$form, $submitter, $byName] = $matches[0];
    bulkCheck(bulkControlEnabled($submitter), 'The Mark All submit control is disabled.');
    bulkCheck(($submitter->getAttribute('formaction') ?? $form->getAttribute('action')) === $action
        && strtolower($submitter->getAttribute('formmethod') ?? $form->getAttribute('method')) === 'post'
        && strtolower($submitter->getAttribute('formenctype') ?? $form->getAttribute('enctype') ?? 'application/x-www-form-urlencoded')
            === 'application/x-www-form-urlencoded'
        && !$submitter->hasAttribute('formtarget') && $document->querySelector('base[href]') === null,
        'The Mark All form has an unexpected submission override.');
    foreach ($byName['action'] as $control) {
        bulkCheck(bulkSubmitControl($control) || !bulkControlEnabled($control), 'The Mark All form duplicated the submitted action.');
    }

    $fields = ['action' => 'mark-all'];
    foreach (['snapshot', 'csrf_token'] as $name) {
        $inputs = $byName[$name] ?? [];
        bulkCheck(count($inputs) <= 1, 'The Mark All form duplicated a required field.');
        $input = $inputs[0] ?? null;
        bulkCheck($input !== null && $input->localName === 'input' && strtolower($input->getAttribute('type') ?? '') === 'hidden'
            && bulkControlEnabled($input) && preg_match('/\A[a-f0-9]{64}\z/', $input->getAttribute('value') ?? '') === 1,
            'The Mark All form has a missing or malformed token.');
        $fields[$name] = $input->getAttribute('value');
    }
    return $fields;
}

function bulkState(PDO $pdo): array
{
    $state = [];
    foreach (BULK_TABLES as $table) {
        $state[$table] = $pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $state;
}

function bulkTimestamp(mixed $value): bool
{
    return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value) === 1;
}

function bulkDatabaseTime(PDO $pdo): string
{
    $timestamp = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    bulkCheck(bulkTimestamp($timestamp), 'Could not read the disposable database clock.');
    return $timestamp;
}

function checkBulkWriteSet(array $before, array $after, int|string $recipient, array $expectedIds, ?array $readWindow = null): void
{
    $pending = array_fill_keys(array_map('strval', $expectedIds), true);
    [$lower, $upper] = $readWindow ?? [null, null];
    bulkCheck($pending === [] || (bulkTimestamp($lower) && bulkTimestamp($upper) && strcmp($lower, $upper) <= 0),
        'Expected ordered database clock bounds for the read timestamps.');
    foreach ($before['notifications'] as $index => &$row) {
        $id = (string) $row['id'];
        if (!isset($pending[$id])) {
            continue;
        }
        bulkCheck((string) $row['recipient_id'] === (string) $recipient && $row['read_at'] === null,
            'The expected write set includes a foreign or previously read notification.');
        $timestamp = $after['notifications'][$index]['read_at'] ?? null;
        bulkCheck(bulkTimestamp($timestamp),
            'An expected unread notification did not receive a read timestamp.');
        // MariaDB stores these timestamps to the second. Equal endpoints are valid.
        bulkCheck(strcmp($timestamp, $lower) >= 0 && strcmp($timestamp, $upper) <= 0,
            'A newly read notification has a timestamp outside the database clock bounds.');
        $row['read_at'] = $timestamp;
        unset($pending[$id]);
    }
    unset($row);
    bulkCheck($pending === [], 'The expected write set contains an unknown notification.');
    bulkCheck($before === $after, 'The action changed a database row or field outside the expected read timestamps.');
}

function bulkRequest(CurlHandle $http, string $route, int $status, ?array $fields = null): array
{
    bulkCheck(curl_setopt($http, CURLOPT_HEADER, true), 'Could not capture the bulk-read response headers.');
    try {
        $response = request($http, $route, $status, $fields);
        $headerSize = curl_getinfo($http, CURLINFO_HEADER_SIZE);
    } finally {
        curl_setopt($http, CURLOPT_HEADER, false);
    }
    bulkCheck(is_int($headerSize) && $headerSize > 0 && $headerSize <= strlen($response['body']),
        'Could not separate the bulk-read response headers.');
    $response['status'] = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
    $response['header_text'] = substr($response['body'], 0, $headerSize);
    $response['body'] = substr($response['body'], $headerSize);
    return $response;
}

function checkBulkPrivacy(array $response, array $privateAlerts): void
{
    $body = $response['body'];
    $content = rawurldecode(html_entity_decode($body . "\n" . strip_tags($body) . "\n" . $response['header_text'],
        ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    preg_match_all('~<input\b([^>]*)>~i', $body, $inputs);
    $hiddenIds = [];
    foreach ($inputs[1] as $tag) {
        $input = htmlAttributes($tag);
        if (in_array($input['name'] ?? '', ['notification_id', 'lost_id', 'found_id', 'item_id', 'report_id'], true)) {
            $hiddenIds[$input['name']][] = $input['value'] ?? '';
        }
    }
    foreach ($privateAlerts as $alert) {
        bulkCheck(!str_contains($content, $alert['event_key']), 'The response exposed a private notification event key.');
        foreach ($alert['private_text'] as $text) {
            bulkCheck(!str_contains($content, $text), 'The response exposed private report text.');
        }
        $id = preg_quote((string) $alert['id'], '~');
        bulkCheck(preg_match('~(?:notifications\.php\?[^\s<>"\']*?\bopen=|[?&]notification_id=|^(?:x-)?notification-id:\s*)'
            . $id . '(?![0-9])~im', $content) === 0
            && !in_array((string) $alert['id'], $hiddenIds['notification_id'] ?? [], true),
            'The response exposed a private notification ID or destination.');
        foreach ([$alert['lost_item_id'], $alert['found_item_id']] as $reportId) {
            $id = preg_quote((string) $reportId, '~');
            bulkCheck(preg_match('~(?:(?:my-report-details|item-details|item-photo|edit-report)\.php\?[^\s<>"\']*?\bid='
                . '|[?&](?:lost_id|found_id|item_id|report_id)=|^(?:x-)?(?:lost|found|item|report)-id:\s*)'
                . $id . '(?![0-9])~im', $content) === 0,
                'The response exposed a private report ID or destination.');
            foreach (['lost_id', 'found_id', 'item_id', 'report_id'] as $name) {
                bulkCheck(!in_array((string) $reportId, $hiddenIds[$name] ?? [], true),
                    'The response exposed a private report ID or destination.');
            }
        }
    }
}

function checkBulkCache(array $response): void
{
    $directives = array_map('trim', explode(',', strtolower($response['headers']['cache-control'] ?? '')));
    bulkCheck(in_array('private', $directives, true) && in_array('no-store', $directives, true)
        && !in_array('public', $directives, true), 'The authenticated response lacks private no-store cache controls.');
}

function checkBulkRedirect(array $response, string $action, array $privateAlerts): void
{
    redirect($response, $action);
    checkBulkCache($response);
    checkBulkPrivacy($response, $privateAlerts);
}

function checkBulkFeedback(array $response, string $expected): void
{
    preg_match_all('~<p\b([^>]*)>(.*?)</p\s*>~is', $response['body'], $paragraphs, PREG_SET_ORDER);
    $statuses = [];
    foreach ($paragraphs as [, $tag, $content]) {
        if ((htmlAttributes($tag)['role'] ?? null) === 'status') {
            $statuses[] = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }
    bulkCheck($statuses === [$expected], 'The inbox did not report the exact expected bulk-read feedback.');
}

function checkBulkCsrfDenial(array $response): void
{
    bulkCheck($response['status'] === BULK_CSRF_DENIAL_STATUS
        && !isset($response['headers']['location']) && str_contains($response['body'], BULK_CSRF_DENIED),
        'A bulk-read request without valid CSRF did not receive the expected denial.');
}

function checkBulkInbox(array $response, array $expectedIds, int $unread, ?string $pagination = null): void
{
    checkBulkCache($response);
    preg_match_all('~<a\b([^>]*)>~i', $response['body'], $anchors);
    $labels = [];
    $ids = [];
    foreach ($anchors[1] as $tag) {
        $attributes = htmlAttributes($tag);
        $href = $attributes['href'] ?? '';
        if ($href === 'notifications.php' && ($attributes['aria-current'] ?? '') === 'page') {
            $labels[] = $attributes['aria-label'] ?? '';
        }
        $link = parse_url($href);
        parse_str($link['query'] ?? '', $query);
        if (($link['path'] ?? '') === 'notifications.php' && isset($query['open'])) {
            $ids[] = $query['open'];
        }
    }
    bulkCheck($labels === [$unread === 0 ? 'Notifications' : "Notifications, {$unread} unread"],
        'The bell did not show the full recipient unread count.');
    bulkCheck($ids === array_map('strval', $expectedIds), 'The unread inbox did not show the exact expected page IDs.');
    bulkCheck($pagination === null
        ? !str_contains($response['body'], 'aria-label="Notification pages"')
        : str_contains($response['body'], $pagination), 'The unread inbox reported unexpected pagination.');
    if ($expectedIds === []) {
        bulkCheck(str_contains($response['body'], 'No unread notifications'), 'The unread inbox did not show its empty state.');
    }
}

function signInBulkStudent(CurlHandle $http, array $student): void
{
    $login = request($http, '/pages/login.php', 200);
    redirect(request($http, '/pages/login.php', 303, [
        'email' => $student['email'], 'password' => $student['password'], 'csrf_token' => csrf($login, 'login.php'),
    ]), 'account.php');
}

function ageBulkSnapshot(CurlHandle $http, string $recipient, string $token, int $captureStarted): void
{
    // The authenticated fixture session belongs to this container and this test client.
    bulkCheck(ini_get('session.save_handler') === 'files' && session_save_path() === '/run/findit-php'
        && session_status() === PHP_SESSION_NONE, 'The test cannot safely age the snapshot outside its disposable session store.');
    $sessionIds = [];
    foreach (curl_getinfo($http, CURLINFO_COOKIELIST) ?: [] as $cookie) {
        $parts = explode("\t", $cookie);
        if (count($parts) === 7 && in_array($parts[0], ['127.0.0.1', '#HttpOnly_127.0.0.1'], true)
            && $parts[5] === session_name() && preg_match('/\A[a-zA-Z0-9,-]{22,128}\z/', $parts[6]) === 1) {
            $sessionIds[] = $parts[6];
        }
    }
    bulkCheck(count($sessionIds) === 1, 'Expected one authenticated fixture session.');
    session_id($sessionIds[0]);
    bulkCheck(session_start(['use_cookies' => false, 'use_strict_mode' => true, 'cache_limiter' => '']),
        'Could not open the disposable authenticated session.');
    try {
        $snapshot = $_SESSION['notification_read_snapshot'] ?? null;
        $expires = $snapshot['expires'] ?? null;
        bulkCheck(session_id() === $sessionIds[0] && (string) ($_SESSION['user']['id'] ?? '') === $recipient
            && (string) ($snapshot['recipient'] ?? '') === $recipient && ($snapshot['role'] ?? '') === 'student'
            && ($snapshot['token'] ?? '') === $token, 'The authenticated fixture snapshot did not match the test form.');
        bulkCheck(is_int($expires) && $expires >= $captureStarted + 900 && $expires <= time() + 900,
            'The snapshot was not issued with the expected 15-minute lifetime.');
        $_SESSION['notification_read_snapshot']['expires'] = time() - 1;
    } finally {
        $saved = session_write_close();
    }
    bulkCheck($saved, 'Could not save the expired fixture snapshot.');
}

function checkRejectedBulkSnapshot(PDO $pdo, CurlHandle $http, string $action, array $fields, string $recipient, array $privateAlerts): void
{
    $before = bulkState($pdo);
    $response = bulkRequest($http, '/pages/' . $action, 303, $fields);
    checkBulkRedirect($response, $action, $privateAlerts);
    checkBulkWriteSet($before, bulkState($pdo), $recipient, []);
    $feedback = bulkRequest($http, '/pages/' . $action, 200);
    checkBulkCache($feedback);
    checkBulkFeedback($feedback, BULK_STALE_VIEW);
    checkBulkPrivacy($feedback, $privateAlerts);
    checkBulkWriteSet($before, bulkState($pdo), $recipient, []);
}

function bulkReadPreflight(): void
{
    $action = BULK_INBOX . '2';
    $csrf = str_repeat('a', 64);
    $snapshot = str_repeat('b', 64);
    $form = '<form action="notifications.php?view=unread&amp;page=2" method="POST">'
        . '<input value="' . $snapshot . '" type="hidden" name="snapshot">'
        . '<input name="csrf_token" value="' . $csrf . '" type="hidden">'
        . '<button value="mark-all" type="submit" name="action">Read all</button></form>';
    $decoy = str_replace(['mark-all', $snapshot], ['check-matches', str_repeat('c', 64)], $form);
    $reply = static fn (string $body = '', string $headers = '', array $parsed = [], int $status = 200): array =>
        ['body' => $body, 'header_text' => $headers, 'headers' => $parsed, 'status' => $status];
    $checkForm = static function (string $markup) use ($reply, $action, $snapshot, $csrf): void {
        $actual = bulkReadForm($reply($markup), $action);
        bulkCheck($actual['action'] === 'mark-all' && $actual['snapshot'] === $snapshot && $actual['csrf_token'] === $csrf,
            'The parser selected the wrong Mark All form fields.');
    };
    $checkForm($decoy . '<!--' . $form . '-->' . $form);
    $checkForm(str_replace(['method="POST">', '</form>'],
        ['method="POST"><fieldset disabled><legend>', '</legend></fieldset></form>'], $form));
    $checkForm(str_replace('<button ', '<button formaction="notifications.php?view=unread&amp;page=2" formmethod="POST" ', $form));
    checkBulkFeedback($reply('<p role="status">' . BULK_STALE_VIEW . '</p>'), BULK_STALE_VIEW);
    checkBulkCsrfDenial($reply(BULK_CSRF_DENIED, status: BULK_CSRF_DENIAL_STATUS));

    $timestamp = '2026-01-01 09:00:00';
    $readWindow = [$timestamp, $timestamp];
    $rows = [];
    for ($id = 101; $id <= 108; $id++) {
        $rows[] = ['id' => $id, 'recipient_id' => $id === 103 ? 2 : 1, 'read_at' => $id === 105 ? '2026-01-01 08:00:00' : null,
            'created_at' => $timestamp, 'event_key' => 'match:31:' . ($id + 100), 'type' => 'possible_match'];
    }
    $private = ['id' => 103, 'lost_item_id' => 31, 'found_item_id' => 203, 'event_key' => 'match:31:203', 'private_text' => ['Fictional signal flag']];
    $faults = [];
    foreach ([false, true] as $useStrings) {
        $before = ['notifications' => $useStrings ? array_map(static function (array $row): array {
            $row['id'] = (string) $row['id'];
            $row['recipient_id'] = (string) $row['recipient_id'];
            return $row;
        }, $rows) : $rows, 'users' => [['id' => 1, 'account_status' => 'active']]];
        $alert = $private;
        if ($useStrings) {
            foreach (['id', 'lost_item_id', 'found_item_id'] as $field) {
                $alert[$field] = (string) $alert[$field];
            }
        }
        $expected = $useStrings ? ['101', '102'] : [101, 102];
        $after = $before;
        $after['notifications'][0]['read_at'] = $timestamp;
        $after['notifications'][1]['read_at'] = $timestamp;
        checkBulkWriteSet($before, $after, '1', $expected, $readWindow);
        checkBulkWriteSet($after, $after, 1, []);
        checkBulkPrivacy($reply('<a href="notifications.php?open=1030">Other alert</a>', "Location: /pages/login.php\r\n"), [$alert]);

        $stateFaults = [
            'only page 2 was marked' => [1, null, 'read_at', 'An expected unread notification did not receive a read timestamp.'],
            'foreign recipient changed' => [2, $timestamp, 'read_at'],
            'post-snapshot alert changed' => [3, $timestamp, 'read_at'],
            'read timestamp overwritten' => [4, $timestamp, 'read_at'],
            'expired alert changed' => [5, $timestamp, 'read_at'],
            'unavailable alert changed' => [6, $timestamp, 'read_at'],
            'stale linked alert changed' => [7, $timestamp, 'read_at'],
            'unrelated field changed' => [7, 'unexpected', 'event_key'],
            'historical read timestamp' => [0, '2026-01-01 08:59:59', 'read_at',
                'A newly read notification has a timestamp outside the database clock bounds.'],
            'future read timestamp' => [1, '2026-01-01 09:00:01', 'read_at',
                'A newly read notification has a timestamp outside the database clock bounds.'],
        ];
        foreach ($stateFaults as $label => $mutation) {
            [$index, $value, $field] = $mutation;
            $wrong = $after;
            $wrong['notifications'][$index][$field] = $value;
            $faults[] = [$label, $mutation[3] ?? 'The action changed a database row or field outside the expected read timestamps.',
                static fn () => checkBulkWriteSet($before, $wrong, 1, $expected, $readWindow)];
        }
        $faults[] = ['redirect did not write', 'An expected unread notification did not receive a read timestamp.',
            static fn () => checkBulkWriteSet($before, $before, 1, $expected, $readWindow)];
        $faults[] = ['foreign ID in expected set', 'The expected write set includes a foreign or previously read notification.',
            static fn () => checkBulkWriteSet($before, $after, 1, [103], $readWindow)];
        $faults[] = ['private ID in location header', 'The response exposed a private notification ID or destination.',
            static fn () => checkBulkPrivacy($reply('', "Location: /pages/notifications.php?open=%31%30%33\r\n"), [$alert])];
        $faults[] = ['private ID in response body', 'The response exposed a private notification ID or destination.',
            static fn () => checkBulkPrivacy($reply('<input value="103" type="hidden" name="notification_id">'), [$alert])];
        $faults[] = ['private event key', 'The response exposed a private notification event key.',
            static fn () => checkBulkPrivacy($reply('match&#58;31&#58;203'), [$alert])];
    }
    $faults[] = ['foreign snapshot accepted', 'The inbox did not report the exact expected bulk-read feedback.',
        static fn () => checkBulkFeedback($reply('<p role="status">One notification marked as read.</p>'), BULK_STALE_VIEW)];
    $faults[] = ['replaced snapshot accepted', 'The action changed a database row or field outside the expected read timestamps.',
        static fn () => checkBulkWriteSet($before, $after, 1, [])];
    $faults[] = ['missing CSRF accepted', 'A bulk-read request without valid CSRF did not receive the expected denial.',
        static fn () => checkBulkCsrfDenial($reply('', '', ['location' => $action], 303))];
    foreach ([200, 204, 303] as $wrongStatus) {
        $faults[] = ['CSRF denial with HTTP ' . $wrongStatus, 'A bulk-read request without valid CSRF did not receive the expected denial.',
            static fn () => checkBulkCsrfDenial($reply(BULK_CSRF_DENIED, status: $wrongStatus))];
    }
    $faults[] = ['CSRF denial redirect header', 'A bulk-read request without valid CSRF did not receive the expected denial.',
        static fn () => checkBulkCsrfDenial($reply(BULK_CSRF_DENIED, '', ['location' => $action], BULK_CSRF_DENIAL_STATUS))];
    $faults[] = ['wrong Mark All form', 'The parser selected the wrong Mark All form fields.',
        static fn () => $checkForm(str_replace('check-matches', 'mark-all', $decoy))];
    $faults[] = ['malformed token', 'The Mark All form has a missing or malformed token.',
        static fn () => bulkReadForm($reply(str_replace($snapshot, 'malformed', $form)), $action)];
    $formFaults = [
        'disabled submit' => [str_replace('<button ', '<button disabled ', $form), 'The Mark All submit control is disabled.'],
        'disabled snapshot' => [str_replace('name="snapshot"', 'disabled name="snapshot"', $form), 'The Mark All form has a missing or malformed token.'],
        'disabled fieldset' => [str_replace(['method="POST">', '</form>'],
            ['method="POST"><fieldset disabled>', '</fieldset></form>'], $form), 'The Mark All submit control is disabled.'],
        'snapshot in disabled fieldset' => [str_replace('<input value="' . $snapshot . '" type="hidden" name="snapshot">',
            '<fieldset disabled><input value="' . $snapshot . '" type="hidden" name="snapshot"></fieldset>', $form),
            'The Mark All form has a missing or malformed token.'],
        'foreign form owner' => [str_replace('name="snapshot"', 'name="snapshot" form="another-form"', $form),
            'The Mark All form has a missing or malformed token.'],
        'formaction override' => [str_replace('<button ', '<button formaction="notifications.php?view=unread&amp;page=1" ', $form),
            'The Mark All form has an unexpected submission override.'],
        'formmethod override' => [str_replace('<button ', '<button formmethod="get" ', $form), 'The Mark All form has an unexpected submission override.'],
        'missing submit' => [str_replace('type="submit"', 'type="button"', $form), 'Expected one Mark All POST form for the current view.'],
        'ambiguous submit' => [$form . $form, 'Expected one Mark All POST form for the current view.'],
        'duplicate snapshot' => [str_replace('</form>', '<input name="snapshot" type="hidden" value="' . $snapshot . '"></form>', $form),
            'The Mark All form duplicated a required field.'],
        'duplicate action' => [str_replace('</form>', '<input name="action" type="hidden" value="mark-one"></form>', $form),
            'The Mark All form duplicated the submitted action.'],
    ];
    foreach ($formFaults as $label => [$markup, $message]) {
        $faults[] = [$label, $message, static fn () => bulkReadForm($reply($markup), $action)];
    }

    $redirectHeaders = ['location' => $action, 'cache-control' => 'private, no-store'];
    checkBulkRedirect($reply('<a href="notifications.php">Back</a>', "Link: </pages/account.php>; rel=\"up\"\r\n", $redirectHeaders, 303),
        $action, [$private]);
    $faults[] = ['replay foreign notification link', 'The response exposed a private notification ID or destination.',
        static fn () => checkBulkRedirect($reply('', "Link: </pages/notifications.php?open=103>; rel=\"related\"\r\n", $redirectHeaders, 303), $action, [$private])];
    $faults[] = ['late-alert foreign notification link', 'The response exposed a private notification ID or destination.',
        static fn () => checkBulkRedirect($reply('<a href="notifications.php?open=103">Alert</a>', '', $redirectHeaders, 303), $action, [$private])];
    $faults[] = ['late-alert foreign event key', 'The response exposed a private notification event key.',
        static fn () => checkBulkRedirect($reply('match&#58;31&#58;203', '', $redirectHeaders, 303), $action, [$private])];
    $faults[] = ['private report destination in Link', 'The response exposed a private report ID or destination.',
        static fn () => checkBulkRedirect($reply('', "Link: </pages/item-details.php?id=203>; rel=\"related\"\r\n", $redirectHeaders, 303), $action, [$private])];
    $faults[] = ['public cache on redirect', 'The authenticated response lacks private no-store cache controls.',
        static fn () => checkBulkRedirect($reply('', '', ['location' => $action, 'cache-control' => 'public, no-store'], 303), $action, [$private])];
    foreach ($faults as [$label, $message, $exercise]) {
        try {
            $exercise();
        } catch (BulkReadAssertion $exception) {
            bulkCheck($exception->getMessage() === $message, "Preflight reached the wrong assertion for {$label}.");
            continue;
        }
        bulkCheck(false, "Preflight missed the deliberate fault for {$label}.");
    }
    printf("PASS: Bulk-read preflight checked actual form, privacy, and write-set assertions. %d faulty fixtures failed as expected.\n",
        count($faults));
}

try {
    if (($argv[1] ?? null) === '--preflight') {
        bulkReadPreflight();
        exit(0);
    }

    $owner = client();
    $runtime = json_decode(request($owner, '/findit-ci-runtime.php', 200, attempts: 20)['body'], true, flags: JSON_THROW_ON_ERROR);
    bulkCheck(($runtime['sapi'] ?? null) === 'apache2handler' && intdiv($runtime['version_id'] ?? 0, 100) === 804
        && ($runtime['pdo_mysql'] ?? null) === true && ($runtime['session_writable'] ?? null) === true
        && ($runtime['logs_all_errors'] ?? null) === true && ($runtime['claims_enabled'] ?? null) === false,
        'Expected the disposable PHP 8.4 Apache runtime with claims disabled.');

    require '/var/www/html/config/database.php';
    $expectedHost = $argv[1] ?? '';
    $identity = $pdo->query('SELECT DATABASE(), @@hostname, @@character_set_connection')->fetch(PDO::FETCH_NUM);
    bulkCheck(preg_match('/\Afindit-smoke-[a-f0-9]{12}-db\z/', $expectedHost) === 1
        && $identity === ['findit', $expectedHost, 'utf8mb4'], 'Unexpected database identity for the bulk-read fixture.');
    $tables = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
    $expectedTables = BULK_TABLES;
    sort($expectedTables);
    bulkCheck($tables === $expectedTables, 'The disposable schema does not match the complete bulk-read snapshot inventory.');
    $pdo->exec("SET SESSION time_zone = '+08:00'");
    foreach (bulkState($pdo) as $table => $rows) {
        bulkCheck($table === 'categories' || $rows === [], 'Expected an empty disposable database apart from the category seed.');
    }

    $insertUser = $pdo->prepare("INSERT INTO users (student_id, full_name, email, password_hash, role, account_status)
        VALUES (?, ?, ?, ?, 'student', 'active')");
    $students = [];
    foreach (['A', 'B', 'Revoked'] as $label) {
        $email = 'findit-bulk-' . strtolower($label) . '@example.test';
        $password = bin2hex(random_bytes(24));
        $insertUser->execute(['BULK-READ-' . $label, 'Fictional Bulk Read ' . $label, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $students[] = ['id' => (string) $pdo->lastInsertId(), 'email' => $email, 'password' => $password];
    }
    [$studentA, $studentB, $revoked] = $students;
    $category = $pdo->query("SELECT id FROM categories WHERE name = 'Electronics' AND is_active = 1")->fetchColumn();
    bulkCheck($category !== false, 'Missing active bulk-read fixture category.');
    $insertItem = $pdo->prepare('INSERT INTO items (reporter_id, category_id, item_type, title, description, location, status)
        VALUES (?, ?, ?, ?, ?, ?, ?)');
    $seedItem = static function (string $reporter, string $type, string $label, string $status = 'open') use ($pdo, $insertItem, $category): array {
        $title = 'Fictional bulk-read report ' . $label;
        $description = 'Fictional bulk-read detail for ' . $label;
        $insertItem->execute([$reporter, $category, $type, $title, $description, 'Fictional campus desk', $status]);
        return ['id' => (string) $pdo->lastInsertId(), 'title' => $title, 'description' => $description];
    };
    $insertAlert = $pdo->prepare("INSERT INTO notifications
        (recipient_id, type, lost_item_id, found_item_id, event_key, created_at, read_at, unavailable_at)
        VALUES (?, 'possible_match', ?, ?, ?, TIMESTAMPADD(DAY, ?, CURRENT_TIMESTAMP),
            IF(?, TIMESTAMPADD(SECOND, -5, CURRENT_TIMESTAMP), NULL), IF(?, CURRENT_TIMESTAMP, NULL))");
    $seedAlert = static function (string $recipient, array $lost, array $found, int $age = 0, bool $read = false, bool $unavailable = false)
        use ($pdo, $insertAlert): array {
        $eventKey = 'match:' . $lost['id'] . ':' . $found['id'];
        $insertAlert->execute([$recipient, $lost['id'], $found['id'], $eventKey, $age, (int) $read, (int) $unavailable]);
        return ['id' => (string) $pdo->lastInsertId(), 'lost_item_id' => $lost['id'], 'found_item_id' => $found['id'],
            'event_key' => $eventKey, 'private_text' => [$lost['title'], $lost['description'], $found['title'], $found['description']]];
    };

    $lostA = $seedItem($studentA['id'], 'lost', 'A Lost');
    $lostB = $seedItem($studentB['id'], 'lost', 'B Lost');
    $lostRevoked = $seedItem($revoked['id'], 'lost', 'Revoked Lost');
    $foundA = $seedItem($studentA['id'], 'found', 'B Found');
    $peerAlert = $seedAlert($studentB['id'], $lostB, $foundA);
    $revokedAlert = $seedAlert($revoked['id'], $lostRevoked, $seedItem($studentB['id'], 'found', 'Revoked Found'));
    $eligible = [];
    for ($number = 1; $number <= 13; $number++) {
        $eligible[] = $seedAlert($studentA['id'], $lostA, $seedItem($studentB['id'], 'found', "A Found {$number}"));
    }
    $excluded = [
        $seedAlert($studentA['id'], $lostA, $seedItem($studentB['id'], 'found', 'Already read'), read: true),
        $seedAlert($studentA['id'], $lostA, $seedItem($studentB['id'], 'found', 'Expired'), age: -91),
        $seedAlert($studentA['id'], $lostA, $seedItem($studentB['id'], 'found', 'Unavailable'), unavailable: true),
        $seedAlert($studentA['id'], $lostA, $seedItem($studentB['id'], 'found', 'Cancelled', 'cancelled')),
    ];
    $lateFound = $seedItem($studentB['id'], 'found', 'Late arrival');
    $ownerAlerts = [...$eligible, ...$excluded];
    $privateFromOwner = [$peerAlert, $revokedAlert, ...array_slice($excluded, 1)];
    $allAlerts = [...$ownerAlerts, $peerAlert, $revokedAlert];
    $eligibleIds = array_column($eligible, 'id');
    $firstPageIds = array_slice(array_reverse($eligibleIds), 0, 12);
    $secondPageIds = [$eligibleIds[0]];

    $peer = client();
    $revokedClient = client();
    signInBulkStudent($owner, $studentA);
    signInBulkStudent($peer, $studentB);
    signInBulkStudent($revokedClient, $revoked);
    $firstPage = BULK_INBOX . '1';
    $secondPage = BULK_INBOX . '2';

    $revokedInbox = bulkRequest($revokedClient, '/pages/' . $firstPage, 200);
    checkBulkInbox($revokedInbox, [$revokedAlert['id']], 1);
    $revokedForm = bulkReadForm($revokedInbox, $firstPage);
    $suspend = $pdo->prepare("UPDATE users SET account_status = 'suspended' WHERE id = ? AND account_status = 'active'");
    $suspend->execute([$revoked['id']]);
    bulkCheck($suspend->rowCount() === 1, 'Could not revoke the disposable student before the authorization check.');

    $before = bulkState($pdo);
    $page = bulkRequest($owner, '/pages/' . $firstPage, 200);
    checkBulkInbox($page, $firstPageIds, 13, 'Page 1 of 2');
    checkBulkPrivacy($page, $privateFromOwner);
    $originalForm = bulkReadForm($page, $firstPage);
    foreach ([[], ['csrf_token' => 'invalid']] as $csrfFields) {
        $fields = $csrfFields + ['action' => 'mark-all', 'snapshot' => $originalForm['snapshot']];
        $response = bulkRequest($owner, '/pages/' . $firstPage, BULK_CSRF_DENIAL_STATUS, $fields);
        checkBulkCache($response);
        checkBulkCsrfDenial($response);
        checkBulkPrivacy($response, $allAlerts);
        checkBulkWriteSet($before, bulkState($pdo), $studentA['id'], []);
    }
    $anonymous = client();
    foreach ([null, $originalForm] as $fields) {
        $response = bulkRequest($anonymous, '/pages/' . $firstPage, 303, $fields);
        redirect($response, '/pages/login.php');
        checkBulkPrivacy($response, $allAlerts);
        checkBulkWriteSet($before, bulkState($pdo), $studentA['id'], []);
    }
    $response = bulkRequest($revokedClient, '/pages/' . $firstPage, 403, $revokedForm);
    checkBulkCache($response);
    bulkCheck(!isset($response['headers']['location']) && str_contains($response['body'], 'An active account is required.'),
        'The revoked session did not receive the expected access denial.');
    checkBulkPrivacy($response, $allAlerts);
    checkBulkWriteSet($before, bulkState($pdo), $revoked['id'], []);

    $captureStarted = time();
    $page = bulkRequest($owner, '/pages/' . $secondPage, 200);
    checkBulkInbox($page, $secondPageIds, 13, 'Page 2 of 2');
    $pageTwoForm = bulkReadForm($page, $secondPage);
    bulkCheck($pageTwoForm['snapshot'] !== $originalForm['snapshot'], 'A fresh inbox load did not replace the earlier snapshot.');
    $peerInbox = bulkRequest($peer, '/pages/' . $firstPage, 200);
    checkBulkInbox($peerInbox, [$peerAlert['id']], 1);
    checkBulkPrivacy($peerInbox, $ownerAlerts);
    $foreignForm = bulkReadForm($peerInbox, $firstPage);
    $foreignForm['snapshot'] = $pageTwoForm['snapshot'];
    checkRejectedBulkSnapshot($pdo, $peer, $firstPage, $foreignForm, $studentB['id'], $ownerAlerts);

    // Age only the existing synthetic session's snapshot, keeping its valid CSRF and recipient.
    ageBulkSnapshot($owner, $studentA['id'], $pageTwoForm['snapshot'], $captureStarted);
    checkRejectedBulkSnapshot($pdo, $owner, $secondPage, $pageTwoForm, $studentA['id'], $privateFromOwner);
    $page = bulkRequest($owner, '/pages/' . $secondPage, 200);
    $form = bulkReadForm($page, $secondPage);
    bulkCheck($form['snapshot'] !== $originalForm['snapshot'], 'The replaced snapshot was unexpectedly issued again.');
    checkRejectedBulkSnapshot($pdo, $owner, $secondPage, array_replace($form, ['snapshot' => $originalForm['snapshot']]),
        $studentA['id'], $privateFromOwner);
    foreach ([null, 'malformed', ['invalid']] as $token) {
        $form = bulkReadForm(bulkRequest($owner, '/pages/' . $secondPage, 200), $secondPage);
        if ($token === null) {
            unset($form['snapshot']);
        } else {
            $form['snapshot'] = $token;
        }
        checkRejectedBulkSnapshot($pdo, $owner, $secondPage, $form, $studentA['id'], $privateFromOwner);
    }
    checkBulkWriteSet($before, bulkState($pdo), $studentA['id'], []);
    echo "PASS A: CSRF, signed-out, and revoked-session requests left all tables intact.\n";
    echo "PASS B: Foreign, replaced, missing, malformed, and expired snapshots were denied without writes.\n";

    $page = bulkRequest($owner, '/pages/' . $secondPage, 200);
    checkBulkInbox($page, $secondPageIds, 13, 'Page 2 of 2');
    checkBulkPrivacy($page, $privateFromOwner);
    $form = bulkReadForm($page, $secondPage);
    $lateAlert = $seedAlert($studentA['id'], $lostA, $lateFound);
    $before = bulkState($pdo);
    // Both connections use the campus time-zone offset. Bracket the POST with the database clock.
    $lower = bulkDatabaseTime($pdo);
    $response = bulkRequest($owner, '/pages/' . $secondPage, 303, $form);
    $readWindow = [$lower, bulkDatabaseTime($pdo)];
    checkBulkRedirect($response, $secondPage, $privateFromOwner);
    $after = bulkState($pdo);
    checkBulkWriteSet($before, $after, $studentA['id'], $eligibleIds, $readWindow);
    $inbox = bulkRequest($owner, '/pages/' . $secondPage, 200);
    checkBulkFeedback($inbox, '13 notifications marked as read.');
    checkBulkInbox($inbox, [$lateAlert['id']], 1);
    checkBulkPrivacy($inbox, $privateFromOwner);
    checkBulkWriteSet($after, bulkState($pdo), $studentA['id'], []);
    echo "PASS C: The page-two snapshot marked exactly the thirteen eligible alerts and left the late arrival unread.\n";

    // The redirected GET clamps the unread inbox to page one and issues a new snapshot for the late arrival.
    $form = bulkReadForm($inbox, $firstPage);
    $lower = bulkDatabaseTime($pdo);
    $response = bulkRequest($owner, '/pages/' . $firstPage, 303, $form);
    $readWindow = [$lower, bulkDatabaseTime($pdo)];
    checkBulkRedirect($response, $firstPage, $privateFromOwner);
    $afterLate = bulkState($pdo);
    checkBulkWriteSet($after, $afterLate, $studentA['id'], [$lateAlert['id']], $readWindow);
    $readAt = $afterLate['notifications'][array_key_last($afterLate['notifications'])]['read_at'];
    $clockAdvanced = false;
    for ($attempt = 0; $attempt < 30; $attempt++) {
        if (strcmp(bulkDatabaseTime($pdo), $readAt) > 0) {
            $clockAdvanced = true;
            break;
        }
        usleep(100_000);
    }
    bulkCheck($clockAdvanced, 'The disposable database clock did not advance before the replay.');
    // Replay before the next inbox GET so the original token still applies.
    $response = bulkRequest($owner, '/pages/' . $firstPage, 303, $form);
    checkBulkRedirect($response, $firstPage, $privateFromOwner);
    checkBulkWriteSet($afterLate, bulkState($pdo), $studentA['id'], []);
    $empty = bulkRequest($owner, '/pages/' . $firstPage, 200);
    checkBulkFeedback($empty, BULK_NO_CHANGES);
    checkBulkInbox($empty, [], 0);
    checkBulkPrivacy($empty, $privateFromOwner);
    checkBulkWriteSet($afterLate, bulkState($pdo), $studentA['id'], []);
    echo "PASS D: Replaying the same valid snapshot kept all timestamps and rows unchanged.\n";
} catch (BulkReadAssertion $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
