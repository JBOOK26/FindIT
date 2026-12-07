<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

const INBOX_ACTION = 'notifications.php?view=all&page=1';
const INBOX_ROUTE = '/pages/' . INBOX_ACTION;

function createNotificationStudent(PDO $pdo, string $label): array
{
    $name = 'FindIT Notification Student ' . $label;
    $email = 'findit-notifications-' . strtolower($label) . '@example.test';
    $password = bin2hex(random_bytes(24));
    $insert = $pdo->prepare("INSERT INTO users (student_id, full_name, email, password_hash, role, account_status)
        VALUES (?, ?, ?, ?, 'student', 'active')");
    $insert->execute(['NOTIFICATION-' . $label, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
    $id = $pdo->lastInsertId();
    check($id !== false && $id !== '0', 'Could not create a fictional notification student.');
    return ['id' => $id, 'name' => $name, 'email' => $email, 'password' => $password];
}

function signInNotificationStudent(CurlHandle $client, array $student): void
{
    $login = request($client, '/pages/login.php', 200);
    redirect(request($client, '/pages/login.php', 303, [
        'csrf_token' => csrf($login, 'login.php'),
        'email' => $student['email'],
        'password' => $student['password'],
    ]), 'account.php');
    contains(request($client, '/pages/account.php', 200), 'Welcome, ' . $student['name'], 'The fictional notification student did not sign in.');
}

function insertNotificationReport(PDO $pdo, PDOStatement $insert, array $fields): array
{
    $insert->execute($fields);
    $id = $pdo->lastInsertId();
    check($id !== false && $id !== '0', 'Could not create a fictional notification report.');
    return ['id' => $id] + $fields;
}

function notificationRows(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM notifications ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function notificationReportState(PDO $pdo): array
{
    $state = [];
    foreach (['items', 'claims', 'activity_logs'] as $table) {
        $state[$table] = $pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $state;
}

function checkNotificationReports(array $stored, array $fixtures): void
{
    check(count($stored) === count($fixtures), 'Unexpected report inventory before notification discovery.');
    foreach ($fixtures as $index => $expected) {
        foreach ($expected as $field => $value) {
            check((string) $stored[$index][$field] === $value, "A stored notification report has an unexpected {$field}.");
        }
    }
}

function checkDiscoveredEvents(array $actual, array $expected, string $context): void
{
    check(count($actual) === count($expected), "{$context}: unexpected notification count.");
    foreach ($expected as $index => $event) {
        $row = $actual[$index];
        check((string) $row['recipient_id'] === $event['recipient_id'], "{$context}: match notification went to the wrong recipient.");
        check($row['type'] === 'possible_match' && $row['claim_id'] === null, "{$context}: expected an item match event without a claim.");
        check($row['event_key'] === $event['event_key'], "{$context}: unexpected match event key.");
        check(
            (string) $row['lost_item_id'] === $event['lost_item_id'] && (string) $row['found_item_id'] === $event['found_item_id'],
            "{$context}: incorrect Lost or Found report reference."
        );
        check(ctype_digit((string) $row['id']) && is_string($row['created_at']) && $row['created_at'] !== '', "{$context}: missing notification identity or creation time.");
        check($row['read_at'] === null && $row['unavailable_at'] === null, "{$context}: a new alert is not unread and available.");
    }
}

function checkNotificationInbox(array $response, array $rows, bool $hasMore = false): void
{
    $body = $response['body'];
    $labels = [];
    preg_match_all('~<a\b([^>]*)>~i', $body, $anchors);
    foreach ($anchors[1] as $attributes) {
        $link = htmlAttributes($attributes);
        if (($link['href'] ?? null) === 'notifications.php' && ($link['aria-current'] ?? null) === 'page') {
            $labels[] = $link['aria-label'] ?? '';
        }
    }
    $unread = count(array_filter($rows, static fn (array $row): bool => $row['read_at'] === null));
    $expectedLabel = $unread === 0 ? 'Notifications' : "Notifications, {$unread} unread";
    check($labels === [$expectedLabel], 'The inbox bell has the wrong unread count.');

    $expectedCards = [];
    foreach ($rows as $row) {
        $expectedCards[(string) $row['id']] = $row['read_at'] === null ? 'Unread' : 'Read';
    }
    $cards = [];
    preg_match_all('~<section\b([^>]*)>(.*?)</section\s*>~is', $body, $sections, PREG_SET_ORDER);
    foreach ($sections as [, $attributes, $section]) {
        if ((htmlAttributes($attributes)['aria-label'] ?? null) !== 'Notifications list') {
            continue;
        }
        preg_match_all('~<article\b[^>]*>(.*?)</article\s*>~is', $section, $articles);
        foreach ($articles[1] as $article) {
            check(preg_match('~<h2\b[^>]*>\s*Possible match\s*</h2>~i', $article) === 1, 'Expected a possible-match inbox card.');
            check(str_contains($article, 'A possible match was found for your Lost report.'), 'The inbox card did not show the match alert message.');
            preg_match_all('~<span\b[^>]*>\s*(Unread|Read)\s*</span>~', $article, $states);
            check(count($states[1]) === 1, 'The inbox card has no unique read state.');
            preg_match_all('~<a\b([^>]*)>~i', $article, $links);
            $ids = [];
            foreach ($links[1] as $linkAttributes) {
                $link = parse_url(htmlAttributes($linkAttributes)['href'] ?? '');
                parse_str($link['query'] ?? '', $query);
                if (($link['path'] ?? '') === 'notifications.php' && is_string($query['open'] ?? null)) {
                    $ids[] = $query['open'];
                }
            }
            check(count($ids) === 1 && ctype_digit($ids[0]) && !isset($cards[$ids[0]]), 'The inbox card has an invalid or duplicate alert link.');
            $cards[$ids[0]] = $states[1][0];
        }
    }
    ksort($cards);
    ksort($expectedCards);
    check($cards === $expectedCards, 'The inbox did not show the exact expected alert IDs and read states.');
    if ($rows === []) {
        contains($response, 'No notifications yet', 'Expected the empty notification inbox.');
    }
    $label = $hasMore ? 'Check remaining reports' : 'Check for matches';
    $otherLabel = $hasMore ? 'Check for matches' : 'Check remaining reports';
    contains($response, $label, 'The inbox did not expose the expected discovery action.');
    check(!str_contains($body, $otherLabel), 'The inbox exposed an inconsistent discovery cursor.');
}

function submitNotificationDiscovery(CurlHandle $client, array $page, bool $more): array
{
    redirect(request($client, INBOX_ROUTE, 303, [
        'action' => 'check-matches',
        'csrf_token' => csrf($page, INBOX_ACTION),
    ]), INBOX_ACTION);
    $inbox = request($client, INBOX_ROUTE, 200);
    contains(
        $inbox,
        $more ? 'Checked 3 open Lost reports for possible matches. More reports are ready to check.'
            : 'Checked one open Lost report for possible matches. This check is complete.',
        'The discovery feedback did not confirm the expected batch and continuation.'
    );
    return $inbox;
}

function notificationEvent(string $recipient, string $lost, string $found): array
{
    return [
        'recipient_id' => $recipient, 'lost_item_id' => $lost, 'found_item_id' => $found,
        'event_key' => "match:{$lost}:{$found}",
    ];
}

function notificationRowsFor(array $rows, string $recipient): array
{
    return array_values(array_filter($rows, static fn (array $row): bool => (string) $row['recipient_id'] === $recipient));
}

function checkAppendedNotification(array $rows, array $previous, array $event, string $context): void
{
    $count = count($previous);
    check(array_slice($rows, 0, $count) === $previous, "{$context}: an existing notification changed.");
    checkDiscoveredEvents(array_slice($rows, $count), [$event], $context);
}

function requestNotificationWithHeaders(CurlHandle $client, string $route, int $status, ?array $fields = null): array
{
    check(curl_setopt($client, CURLOPT_HEADER, true), 'Could not enable notification response header capture.');
    try {
        $response = request($client, $route, $status, $fields);
        $size = curl_getinfo($client, CURLINFO_HEADER_SIZE);
    } finally {
        curl_setopt($client, CURLOPT_HEADER, false);
    }
    check(is_int($size) && $size > 0 && $size <= strlen($response['body']), 'Could not separate notification response headers.');
    return [
        'headers' => $response['headers'],
        'header_text' => substr($response['body'], 0, $size),
        'body' => substr($response['body'], $size),
    ];
}

function notificationPrivacyViolation(array $response, array $events, array $fixtures): ?string
{
    $body = $response['body'];
    $content = rawurldecode(html_entity_decode(
        $body . "\n" . strip_tags($body) . "\n" . ($response['header_text'] ?? ''),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    ));
    foreach ($events as $event) {
        if (str_contains($content, $event['event_key'])) {
            return 'a private event key';
        }
        foreach ([$event['lost_item_id'], $event['found_item_id']] as $reportId) {
            $fixture = $fixtures[$reportId];
            foreach (['title', 'description'] as $field) {
                if (str_contains($content, $fixture[$field])) {
                    return 'private report information';
                }
            }
            $id = preg_quote((string) $reportId, '~');
            $reportUrl = '(?:my-report-details|item-details|item-photo|edit-report)\.php\?[^\s<>"\']*?\bid=';
            $reportQuery = '[?&](?:lost_id|found_id|item_id|report_id)=';
            $reportHeader = '^(?:x-)?(?:lost|found|item|report)-id:\s*';
            if (preg_match('~(?:' . $reportUrl . '|' . $reportQuery . '|' . $reportHeader . ')' . $id . '(?![0-9])~im', $content) !== 0) {
                return 'a private report destination or identifier';
            }
        }
        if (isset($event['id'])) {
            $id = preg_quote((string) $event['id'], '~');
            if (preg_match('~notifications\.php\?[^\s<>"\']*?\bopen=' . $id . '(?![0-9])~i', $content) !== 0) {
                return 'a private notification destination';
            }
        }
    }
    return null;
}

function checkNotificationPrivacy(array $response, array $events, array $fixtures, string $context): void
{
    $violation = notificationPrivacyViolation($response, $events, $fixtures);
    check($violation === null, "{$context} exposed {$violation}.");
}

// Run with php tests/ci/notifications.php --preflight. No HTTP server or database is needed.
function preflightNotificationPrivacy(): void
{
    $event = ['id' => 901, 'lost_item_id' => 142, 'found_item_id' => 185, 'event_key' => 'match:142:185'];
    $fixtures = [
        142 => ['title' => 'Fictional sapphire compass', 'description' => 'Numbered brass dial'],
        185 => ['title' => 'Fictional amber lantern', 'description' => 'Etched glass rim'],
    ];
    $generic = 'This notification is unavailable or has already been read.';
    $reportLeak = 'a private report destination or identifier';
    $cases = [
        'generic feedback' => [$generic, '', null],
        'generic redirect' => ['', "HTTP/1.1 303 See Other\r\nLocation: /pages/login.php\r\n", null],
        'unrelated identifier' => ['<a href="item-details.php?id=1420">Report</a>', '', null],
        'report query identifier' => ['<a href="?page=1&amp;found_id=%31%38%35">Report</a>', '', $reportLeak],
        'encoded report destination' => ['<a href="my-report-details.php?id=&#49;42">Report</a>', '', $reportLeak],
        'event key' => ['match&#58;142&#58;185', '', 'a private event key'],
        'report title' => ['Fictional sapphire compass', '', 'private report information'],
        'report description' => ['Etched glass rim', '', 'private report information'],
        'notification destination' => ['<a href="notifications.php?view=all&amp;open=901">Alert</a>', '', 'a private notification destination'],
        'report header identifier' => ['', "X-Item-ID: 185\r\n", $reportLeak],
        'report redirect header' => ['', "Location: /pages/item-photo.php?id=142\r\n", $reportLeak],
        'event key header' => ['', "X-Event: match%3A142%3A185\r\n", 'a private event key'],
    ];
    foreach ([$event, array_map('strval', $event)] as $row) {
        foreach ($cases as $label => [$body, $headerText, $expected]) {
            $response = ['body' => $body, 'header_text' => $headerText];
            $actual = notificationPrivacyViolation($response, [$row], $fixtures);
            check($actual === $expected, "Notification privacy preflight failed for {$label}.");
        }
    }
    echo "PASS: Notification privacy preflight with integer and string IDs (24 checks).\n";
}

function checkFreshMatchSuggestions(array $response, array $expectedIds): void
{
    preg_match_all('~<section\b([^>]*)>(.*?)</section\s*>~is', $response['body'], $sections, PREG_SET_ORDER);
    $ids = [];
    foreach ($sections as [, $attributes, $section]) {
        if ((htmlAttributes($attributes)['id'] ?? null) !== 'potential-matches') {
            continue;
        }
        preg_match_all('~<a\b([^>]*)>~i', $section, $links);
        foreach ($links[1] as $link) {
            $target = parse_url(htmlAttributes($link)['href'] ?? '');
            parse_str($target['query'] ?? '', $query);
            if (($target['path'] ?? null) === 'item-details.php' && is_string($query['id'] ?? null)) {
                $ids[] = $query['id'];
            }
        }
    }
    check($ids === $expectedIds, 'The fresh candidate and its original match were not both ranked for the owner.');
}

function waitForNotificationClock(PDO $pdo, string $timestamp): void
{
    // TIMESTAMP values have one-second precision. Cross that boundary before comparing a replay.
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $now = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
        if (is_string($now) && strcmp($now, $timestamp) > 0) {
            return;
        }
        usleep(100_000);
    }
    check(false, 'The disposable database clock did not advance before rediscovery.');
}

try {
    if (($argv[1] ?? null) === '--preflight') {
        preflightNotificationPrivacy();
        exit(0);
    }

    $owner = client();
    $reporter = client();
    $probe = request($owner, '/findit-ci-runtime.php', 200, attempts: 20);
    $runtime = json_decode($probe['body'], true, flags: JSON_THROW_ON_ERROR);
    check(
        ($runtime['sapi'] ?? null) === 'apache2handler' && intdiv($runtime['version_id'] ?? 0, 100) === 804
        && ($runtime['pdo_mysql'] ?? null) === true && ($runtime['session_writable'] ?? null) === true,
        'Expected PHP 8.4 under Apache with PDO MySQL and writable sessions.'
    );
    check(($runtime['claims_enabled'] ?? null) === false, 'Student claims must stay disabled.');

    require '/var/www/html/config/database.php';
    $expectedHost = $argv[1] ?? '';
    $identity = $pdo->query('SELECT DATABASE(), @@hostname, @@character_set_connection')->fetch(PDO::FETCH_NUM);
    check($expectedHost !== '' && $identity === ['findit', $expectedHost, 'utf8mb4'], 'Unexpected database identity for notification fixtures.');
    check((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'Expected a fresh user table before fixture setup.');
    foreach (notificationReportState($pdo) as $table => $rows) {
        check($rows === [], "Expected a fresh {$table} table before fixture setup.");
    }
    check(notificationRows($pdo) === [], 'Expected a fresh notification table before fixture setup.');

    $studentA = createNotificationStudent($pdo, 'A');
    $studentB = createNotificationStudent($pdo, 'B');
    $category = $pdo->query("SELECT id FROM categories WHERE name = 'Electronics' AND is_active = 1")->fetchColumn();
    check($category !== false, 'Missing active fixture category.');
    $insert = $pdo->prepare('INSERT INTO items (reporter_id, category_id, item_type, title, description, location, occurred_at, status)
        VALUES (:reporter_id, :category_id, :item_type, :title, :description, :location, :occurred_at, :status)');
    $fixtures = [];
    $seed = static function (string $who, string $type, string $title, string $description, string $status = 'open')
        use ($pdo, $insert, $category, &$fixtures): string {
        $report = insertNotificationReport($pdo, $insert, [
            'reporter_id' => $who, 'category_id' => (string) $category, 'item_type' => $type,
            'title' => $title, 'description' => $description, 'location' => 'Fictional campus collection desk',
            'occurred_at' => '2025-02-10 12:00:00', 'status' => $status,
        ]);
        $fixtures[$report['id']] = $report;
        return $report['id'];
    };

    // B's older Lost ID falls before A's cursor, so a shared offset would skip B's distinct match.
    $reporterLost = $seed($studentB['id'], 'lost', 'Silver harmonica', 'Chromed reed');
    $reporterFound = $seed($studentA['id'], 'found', 'Silver harmonica', 'Chromed reed');
    $reporterEvent = notificationEvent($studentB['id'], $reporterLost, $reporterFound);

    // These strong textual pairs remain ineligible because of report state or ownership.
    $seed($studentA['id'], 'lost', 'Obsidian compass', 'Hinged dial', 'cancelled');
    $seed($studentB['id'], 'found', 'Obsidian compass', 'Hinged dial');
    $expected = [];
    foreach ([
        ['Quartz astrolabe', 'Etched brass'],
        ['Indigo satchel', 'Woven cord'],
        ['Cobalt metronome', 'Ticking pendulum'],
        ['Cedar flute', 'Lacquered mouthpiece'],
    ] as [$title, $description]) {
        $lost = $seed($studentA['id'], 'lost', $title, $description);
        $found = $seed($studentB['id'], 'found', $title, $description);
        $expected[] = notificationEvent($studentA['id'], $lost, $found);
    }
    $seed($studentA['id'], 'found', 'Quartz astrolabe', 'Etched brass');
    $seed($studentB['id'], 'found', 'Cobalt metronome', 'Ticking pendulum', 'cancelled');
    $seed($studentB['id'], 'found', 'Cedar flute', 'Lacquered mouthpiece', 'resolved');
    $before = notificationReportState($pdo);
    checkNotificationReports($before['items'], array_values($fixtures));

    $seedFreshMatch = static function (array $event, array $existing) use ($pdo, $seed, $owner, $studentB, &$fixtures, &$before): array {
        $lost = $fixtures[$event['lost_item_id']];
        $newId = $seed($studentB['id'], 'found', $lost['title'], $lost['description']);
        $seeded = notificationReportState($pdo);
        $previous = $seeded;
        array_pop($previous['items']);
        check($previous === $before, 'Fresh match setup changed earlier reports, claims, or activity logs.');
        checkNotificationReports($seeded['items'], array_values($fixtures));
        $eligible = array_filter($seeded['items'], static fn (array $report): bool =>
            $report['item_type'] === 'found' && $report['status'] === 'open'
            && (string) $report['category_id'] === $lost['category_id']
            && (string) $report['reporter_id'] !== $lost['reporter_id']
            && $report['title'] === $lost['title'] && $report['description'] === $lost['description']
        );
        check(array_map('strval', array_column($eligible, 'id')) === [$event['found_item_id'], $newId], 'Unexpected eligible fixture candidates for fresh discovery.');
        $page = request($owner, '/pages/my-report-details.php?id=' . rawurlencode($lost['id']), 200);
        checkFreshMatchSuggestions($page, [$newId, $event['found_item_id']]);
        check(notificationRows($pdo) === $existing && notificationReportState($pdo) === $seeded, 'Preparing or viewing the fresh match unexpectedly wrote data.');
        $before = $seeded;
        return notificationEvent($lost['reporter_id'], $lost['id'], $newId);
    };

    signInNotificationStudent($owner, $studentA);
    signInNotificationStudent($reporter, $studentB);
    $inbox = request($owner, INBOX_ROUTE, 200);
    checkNotificationInbox($inbox, []);
    $beforeDenial = notificationRows($pdo);
    check($beforeDenial === [], 'Opening the inbox unexpectedly created a notification.');
    foreach ([[], ['csrf_token' => 'invalid']] as $csrfFields) {
        $denial = request($owner, INBOX_ROUTE, 403, ['action' => 'check-matches'] + $csrfFields);
        contains($denial, 'Your form session expired.', 'Expected discovery CSRF denial.');
        check(!isset($denial['headers']['location']), 'A denied discovery request redirected.');
        check(notificationRows($pdo) === $beforeDenial, 'Rejected discovery changed notification rows.');
    }
    check(notificationReportState($pdo) === $before, 'Rejected discovery changed reports, claims, or activity logs.');
    echo "PASS A: Discovery requires a valid CSRF token and rejected requests left no partial notification rows.\n";

    $inbox = submitNotificationDiscovery($owner, $inbox, more: true);
    $firstBatch = notificationRows($pdo);
    checkDiscoveredEvents($firstBatch, array_slice($expected, 0, 3), 'First discovery batch');
    checkNotificationInbox($inbox, $firstBatch, hasMore: true);

    $reporterInbox = request($reporter, INBOX_ROUTE, 200);
    checkNotificationInbox($reporterInbox, []);
    $reporterInbox = submitNotificationDiscovery($reporter, $reporterInbox, more: false);
    $afterReporter = notificationRows($pdo);
    checkAppendedNotification($afterReporter, $firstBatch, $reporterEvent, 'Reporter discovery with independent cursor');
    $reporterRows = notificationRowsFor($afterReporter, $studentB['id']);
    checkNotificationInbox($reporterInbox, $reporterRows);

    $inbox = submitNotificationDiscovery($owner, $inbox, more: false);
    $original = notificationRows($pdo);
    $initialEvents = [...array_slice($expected, 0, 3), $reporterEvent, $expected[3]];
    checkDiscoveredEvents($original, $initialEvents, 'Completed discovery');
    check(array_slice($original, 0, 4) === $afterReporter, 'Continuation changed notification rows from the first batch or the other session.');
    checkNotificationInbox($inbox, notificationRowsFor($original, $studentA['id']));
    check(notificationReportState($pdo) === $before, 'Discovery changed reports, claims, or activity logs.');
    echo "PASS B: A's three-plus-one discovery and B's interleaved first batch created the exact alerts independently.\n";

    $firstId = (string) $original[0]['id'];
    $openAlert = INBOX_ROUTE . '&open=' . rawurlencode($firstId);
    check($original[0]['read_at'] === null, 'Cross-account mark-one needs an unread target.');
    $crossMark = requestNotificationWithHeaders($reporter, INBOX_ROUTE, 303, [
        'action' => 'mark-one', 'notification_id' => $firstId, 'csrf_token' => csrf($reporterInbox, INBOX_ACTION),
    ]);
    redirect($crossMark, INBOX_ACTION);
    check(notificationRows($pdo) === $original, 'Cross-account mark-one changed notification rows.');
    checkNotificationPrivacy($crossMark, [$original[0]], $fixtures, 'Cross-account mark-one redirect');
    $reporterInbox = requestNotificationWithHeaders($reporter, INBOX_ROUTE, 200);
    contains($reporterInbox, 'This notification is unavailable or has already been read.', 'Expected generic cross-account mark-one feedback.');
    checkNotificationPrivacy($reporterInbox, [$original[0]], $fixtures, 'Cross-account mark-one feedback');
    checkNotificationInbox($reporterInbox, $reporterRows);
    check(notificationRows($pdo) === $original && notificationReportState($pdo) === $before, 'Cross-account mark-one changed application state.');

    foreach ([null, ['action' => 'mark-one', 'notification_id' => $firstId]] as $fields) {
        $signedOut = requestNotificationWithHeaders(client(), INBOX_ROUTE, 303, $fields);
        redirect($signedOut, '/pages/login.php');
        checkNotificationPrivacy($signedOut, $original, $fixtures, 'Signed-out notification response');
        check(notificationRows($pdo) === $original && notificationReportState($pdo) === $before, 'A signed-out notification request changed application state.');
    }

    $freshUnread = $seedFreshMatch($expected[3], $original);
    waitForNotificationClock($pdo, max(array_column($original, 'created_at')));
    foreach ([true, false] as $hasMore) {
        $inbox = submitNotificationDiscovery($owner, $inbox, $hasMore);
        $rows = notificationRows($pdo);
        if ($hasMore) {
            check($rows === $original, 'Rediscovery added or modified an unread notification before its batch.');
        } else {
            checkAppendedNotification($rows, $original, $freshUnread, 'Unread rediscovery');
            $original = $rows;
        }
        checkNotificationInbox($inbox, notificationRowsFor($original, $studentA['id']), $hasMore);
    }
    echo "PASS C: Unread rediscovery preserved existing rows and created the fresh alert in the continuation batch.\n";

    redirect(request($owner, $openAlert, 303), 'my-report-details.php?id=' . rawurlencode($expected[0]['lost_item_id']) . '#potential-matches');
    check(notificationRows($pdo) === $original, 'Opening the alert changed its read state.');
    redirect(request($owner, INBOX_ROUTE, 303, [
        'action' => 'mark-one', 'notification_id' => $firstId, 'csrf_token' => csrf($inbox, INBOX_ACTION),
    ]), INBOX_ACTION);
    $inbox = request($owner, INBOX_ROUTE, 200);
    contains($inbox, 'Notification marked as read.', 'Expected confirmation of the mark-one action.');
    $marked = notificationRows($pdo);
    $readAt = $marked[0]['read_at'] ?? null;
    check(is_string($readAt) && $readAt !== '', 'Mark-one did not store a read timestamp.');
    $afterMark = $original;
    $afterMark[0]['read_at'] = $readAt;
    check($marked === $afterMark, 'Mark-one changed fields or notifications beyond the selected read timestamp.');
    checkNotificationInbox($inbox, notificationRowsFor($afterMark, $studentA['id']));
    $freshRead = $seedFreshMatch($expected[0], $afterMark);
    waitForNotificationClock($pdo, $readAt);

    foreach ([true, false] as $hasMore) {
        $inbox = submitNotificationDiscovery($owner, $inbox, $hasMore);
        $rows = notificationRows($pdo);
        if ($hasMore) {
            check(array_slice($rows, 0, count($afterMark)) === $afterMark, 'Rediscovery changed a stored read timestamp or notification row.');
            checkAppendedNotification($rows, $afterMark, $freshRead, 'Read-state rediscovery');
            $afterMark = $rows;
        } else {
            check($rows === $afterMark, 'Rediscovery changed a stored read timestamp or notification row.');
        }
        checkNotificationInbox($inbox, notificationRowsFor($afterMark, $studentA['id']), $hasMore);
    }
    echo "PASS D: Mark-one changed only the selected timestamp, and rediscovery preserved it while discovering another alert.\n";

    checkNotificationInbox(request($reporter, INBOX_ROUTE, 200), $reporterRows);
    $otherDenial = requestNotificationWithHeaders($reporter, $openAlert, 404);
    contains($otherDenial, 'This notification is no longer available.', 'Expected the Found reporter to be denied the private match alert.');
    check(!isset($otherDenial['headers']['location']), 'A denied match alert exposed a destination.');
    checkNotificationPrivacy($otherDenial, notificationRowsFor($afterMark, $studentA['id']), $fixtures, 'Denied match alert');
    check(notificationRows($pdo) === $afterMark, 'Viewing the inbox or a denied alert changed notification rows.');
    check(notificationReportState($pdo) === $before, 'Notification actions changed reports, claims, or activity logs.');
    echo "PASS E: Cross-account and signed-out requests preserved private alerts and application state.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
