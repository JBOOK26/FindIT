<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

function createMatchingAccount(PDO $pdo, string $role, string $label): array
{
    $email = 'findit-matching-' . strtolower($label) . '@example.test';
    $name = 'FindIT Matching ' . $label;
    $password = bin2hex(random_bytes(24));
    $insert = $pdo->prepare("INSERT INTO users (student_id, full_name, email, password_hash, role, account_status)
        VALUES (:student_id, :name, :email, :hash, :role, 'active')");
    $insert->execute([
        'student_id' => $role === 'student' ? 'MATCHING-' . $label : null,
        'name' => $name,
        'email' => $email,
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'role' => $role,
    ]);
    $id = $pdo->lastInsertId();
    check($id !== false && $id !== '0', 'Could not create a fictional matching account.');
    return ['id' => $id, 'name' => $name, 'email' => $email, 'password' => $password];
}

function signInMatchingAccount(CurlHandle $client, array $account): void
{
    $login = request($client, '/pages/login.php', 200);
    redirect(request($client, '/pages/login.php', 303, [
        'csrf_token' => csrf($login, 'login.php'),
        'email' => $account['email'],
        'password' => $account['password'],
    ]), 'account.php');
    contains(request($client, '/pages/account.php', 200), 'Welcome, ' . $account['name'], 'The fictional matching account did not sign in.');
}

function insertMatchingReport(PDO $pdo, PDOStatement $insert, string $reporter, string $category, string $type, array $fields): array
{
    $report = ['reporter_id' => $reporter, 'category_id' => $category, 'item_type' => $type] + $fields + [
        'status' => 'open',
        'description' => 'Canvas pouch',
        'location' => 'South Gym',
        'occurred_at' => null,
    ];
    $insert->execute($report);
    $id = $pdo->lastInsertId();
    check($id !== false && $id !== '0', 'Could not create a fictional matching report.');
    return ['id' => $id] + $report;
}

function matchingSnapshot(PDO $pdo): array
{
    $snapshot = [];
    foreach (['items', 'claims', 'activity_logs', 'notifications'] as $table) {
        $snapshot[$table] = $pdo->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

function matchingElement(string $html, string $tag, string $attribute, string $value): ?string
{
    preg_match_all('~<' . $tag . '\b([^>]*)>(.*?)</' . $tag . '\s*>~is', $html, $elements, PREG_SET_ORDER);
    foreach ($elements as [, $attributes, $content]) {
        if ((htmlAttributes($attributes)[$attribute] ?? null) === $value) {
            return $content;
        }
    }
    return null;
}

function matchingText(string $html): string
{
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function matchingTags(string $html, string $tagPattern): array
{
    preg_match_all(
        '~<(' . $tagPattern . ')(?=[\s/>])((?:"[^"]*"|\'[^\']*\'|[^<>"\'])*)>~i',
        $html,
        $tags,
        PREG_SET_ORDER
    );
    return $tags;
}

function matchingLinks(string $html, string $route): array
{
    $links = [];
    foreach (matchingTags($html, 'a') as [, , $attributes]) {
        $target = parse_url(htmlAttributes($attributes)['href'] ?? '');
        if (($target['path'] ?? '') !== $route) {
            continue;
        }
        check(!isset($target['scheme']) && !isset($target['host']), 'A matching link did not use a local report route.');
        parse_str($target['query'] ?? '', $query);
        $links[] = $query;
    }
    return $links;
}

function matchingReasons(string $html): array
{
    $list = matchingElement($html, 'ul', 'aria-label', 'Matching reasons');
    check($list !== null, 'The expected matching reasons list is missing.');
    preg_match_all('~<li\b[^>]*>(.*?)</li\s*>~is', $list, $items);
    return array_map('matchingText', $items[1]);
}

function matchingCards(array $response, ?string $lostId = null): array
{
    $section = matchingElement($response['body'], 'section', 'id', $lostId === null ? 'potential-matches' : 'selected-report');
    check($section !== null, 'The expected matching section is missing.');
    preg_match_all('~<article\b[^>]*>(.*?)</article\s*>~is', $section, $articles);
    $cards = [];
    $heading = $lostId === null ? 'h3' : 'h4';
    $route = $lostId === null ? 'item-details.php' : 'admin-match-review.php';
    foreach ($articles[1] as $article) {
        $links = matchingLinks($article, $route);
        check(count($links) === 1, 'Expected one Found report link per suggestion.');
        if ($lostId !== null) {
            check(($links[0]['lost_id'] ?? null) === $lostId, 'The staff suggestion links to the wrong Lost report.');
        }
        $id = $links[0][$lostId === null ? 'id' : 'found_id'] ?? null;
        check(is_string($id) && ctype_digit($id), 'A matching link does not identify a Found report.');
        preg_match_all('~<' . $heading . '\b[^>]*>(.*?)</' . $heading . '\s*>~is', $article, $titles);
        check(count($titles[1]) === 1, 'Expected one title per matching suggestion.');
        $cards[] = ['id' => $id, 'title' => matchingText($titles[1][0]), 'reasons' => matchingReasons($article)];
    }
    return $cards;
}

function expectedMatchingCard(array $report, array $reasons): array
{
    return ['id' => $report['id'], 'title' => $report['title'], 'reasons' => $reasons];
}

function checkMatchingComparison(array $response, array $lost, array $found, array $reasons): void
{
    foreach (['lost' => $lost, 'found' => $found] as $type => $report) {
        $titleId = $type . '-report-title';
        $panel = matchingElement($response['body'], 'article', 'aria-labelledby', $titleId);
        check($panel !== null, "The {$type} comparison panel is missing.");
        $title = matchingElement($panel, 'h2', 'id', $titleId);
        check($title !== null && matchingText($title) === $report['title'], "The {$type} comparison title does not match.");
        preg_match('~<h3\b[^>]*>\s*Description\s*</h3>\s*<p\b[^>]*>(.*?)</p\s*>~is', $panel, $description);
        check(matchingText($description[1] ?? '') === $report['description'], "The {$type} comparison description does not match.");
        preg_match('~<dt\b[^>]*>\s*Location\s*</dt>\s*<dd\b[^>]*>(.*?)</dd\s*>~is', $panel, $location);
        check(matchingText($location[1] ?? '') === $report['location'], "The {$type} comparison location does not match.");
        check(matchingLinks($panel, 'item-details.php') === [['id' => $report['id']]], "The {$type} comparison links to the wrong report.");
    }
    check(matchingReasons($response['body']) === $reasons, 'The comparison did not show the expected reasons.');
}

function matchingReportReferences(string $body, ?string $staffBackLink): array
{
    $idKeys = ['id', 'item_id', 'report_id', 'lost_id', 'found_id'];
    $reportPages = [
        'my-report-details.php', 'item-details.php', 'item-photo.php', 'edit-report.php',
        'admin-match-review.php', 'admin-matches.php', 'admin-reports.php', 'admin-report-details.php', 'claim-item.php',
    ];
    $references = [];
    foreach (matchingTags($body, '[a-z][a-z0-9:-]*') as [, $tag, $attributeText]) {
        $attributes = htmlAttributes($attributeText);
        if (in_array($attributes['name'] ?? null, $idKeys, true) && isset($attributes['value'])) {
            $references[] = $attributes['value'];
        }
        foreach (['data-item-id', 'data-report-id', 'data-lost-id', 'data-found-id'] as $key) {
            if (isset($attributes[$key])) {
                $references[] = $attributes[$key];
            }
        }
        foreach (['href', 'action', 'formaction', 'src'] as $key) {
            $url = $attributes[$key] ?? null;
            if ($url === null || (strtolower($tag) === 'a' && $key === 'href' && $url === $staffBackLink)) {
                continue;
            }
            $target = parse_url($url);
            parse_str($target['query'] ?? '', $query);
            if (!in_array(basename($target['path'] ?? ''), $reportPages, true)) {
                unset($query['id']);
            }
            foreach ($idKeys as $idKey) {
                if (is_string($query[$idKey] ?? null)) {
                    $references[] = $query[$idKey];
                }
            }
        }
    }
    return $references;
}

function checkMatchingPrivacy(array $response, array $reports, string $context, bool $signedOut = false, ?string $staffLostId = null): void
{
    if ($signedOut) {
        redirect($response, '/pages/login.php');
    } else {
        check(!array_key_exists('location', $response['headers']), "{$context} returned an unexpected Location header.");
    }

    $body = $response['body'];
    $headerText = $response['header_text'];
    $text = html_entity_decode(strip_tags($body) . "\n" . $headerText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $content = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8') . "\n" . $text;
    $staffBackLink = $staffLostId === null ? null : 'admin-matches.php?lost_id=' . $staffLostId . '#selected-report';
    $references = matchingReportReferences($body, $staffBackLink);
    foreach ($reports as $report) {
        foreach (['title', 'description', 'location'] as $field) {
            check(!str_contains($content, $report[$field]), "{$context} exposed private report content.");
        }
        $id = preg_quote($report['id'], '~');
        check(
            !in_array($report['id'], $references, true)
            && preg_match('~[?&](?:id|item_id|report_id|lost_id|found_id)=' . $id . '(?![0-9])~', $text) === 0,
            "{$context} exposed a report-specific reference."
        );
    }
    check(
        matchingElement($body, 'section', 'id', 'potential-matches') === null
        && matchingElement($body, 'section', 'id', 'selected-report') === null
        && matchingElement($body, 'h2', 'id', 'lost-report-title') === null
        && matchingElement($body, 'h2', 'id', 'found-report-title') === null,
        "{$context} exposed matching details."
    );
}

try {
    $owner = client();
    $other = client();
    $admin = client();
    $anonymous = client();
    $probe = request($anonymous, '/findit-ci-runtime.php', 200, attempts: 20);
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
    check($expectedHost !== '' && $identity === ['findit', $expectedHost, 'utf8mb4'], 'Unexpected database identity for matching fixtures.');
    check((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'Expected no existing users before fixture setup.');
    foreach (matchingSnapshot($pdo) as $table => $rows) {
        check($rows === [], "Expected a fresh {$table} table before fixture setup.");
    }

    $categories = $pdo->query('SELECT name, id FROM categories WHERE is_active = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['Electronics', 'Keys', 'Bags', 'IDs and Cards', 'Clothing and Accessories'] as $category) {
        check(isset($categories[$category]), 'A seeded matching fixture category is missing.');
    }
    $studentA = createMatchingAccount($pdo, 'student', 'A');
    $studentB = createMatchingAccount($pdo, 'student', 'B');
    $staff = createMatchingAccount($pdo, 'administrator', 'Staff');
    $insert = $pdo->prepare('INSERT INTO items (reporter_id, category_id, item_type, title, description, location, occurred_at, status)
        VALUES (:reporter_id, :category_id, :item_type, :title, :description, :location, :occurred_at, :status)');

    $electronics = (string) $categories['Electronics'];
    $lost = insertMatchingReport($pdo, $insert, $studentA['id'], $electronics, 'lost', [
        'title' => 'Zephyr camera lens', 'description' => 'Matte alloy turquoise serial camera lens',
        'location' => 'North Library Annex', 'occurred_at' => '2025-02-10 12:00:00',
    ]);
    $ranked = [];
    foreach ([
        'description' => ['title' => 'Camera lens case', 'description' => 'Camera lens matte alloy'],
        'location' => ['title' => 'Camera lens cradle', 'location' => 'Library Annex'],
        'near' => ['title' => 'Camera lens wrap', 'occurred_at' => '2025-02-13 12:00:00'],
        'edge' => ['title' => 'Camera lens crate', 'occurred_at' => '2025-02-24 12:00:00'],
        'before' => ['title' => 'Camera lens parcel', 'occurred_at' => '2025-02-10 11:59:59'],
        'late' => ['title' => 'Camera lens sleeve', 'description' => 'Camera lens', 'location' => 'Library Stadium', 'occurred_at' => '2025-02-24 12:00:01'],
        'one_title' => ['title' => 'Zephyr holster', 'description' => 'Matte alloy turquoise serial'],
    ] as $key => $fields) {
        $ranked[$key] = insertMatchingReport($pdo, $insert, $studentB['id'], $electronics, 'found', $fields);
    }
    $baseReasons = ['Same category', 'Similar title'];
    // The first three score 12, then the 14-day boundary scores 11.
    // The newer over-14-day report wins the tie at 10 over the pre-loss report.
    $expectedRanking = [
        expectedMatchingCard($ranked['near'], [...$baseReasons, 'Occurrence dates are close']),
        expectedMatchingCard($ranked['location'], [...$baseReasons, 'Similar reported location']),
        expectedMatchingCard($ranked['description'], [...$baseReasons, 'Similar description']),
        expectedMatchingCard($ranked['edge'], [...$baseReasons, 'Occurrence dates are close']),
        expectedMatchingCard($ranked['late'], $baseReasons),
    ];

    $clothing = (string) $categories['Clothing and Accessories'];
    $scoringLost = insertMatchingReport($pdo, $insert, $studentA['id'], $clothing, 'lost', [
        'title' => 'Amber fabric canvas satchel buckle', 'description' => 'Copper clasp braided ivory ribbon',
        'location' => 'North Library Annex Lobby', 'occurred_at' => '2025-02-10 12:00:00',
    ]);
    $scoring = [];
    foreach ([
        'title_cap' => ['title' => 'Amber fabric canvas satchel buckle sleeve'],
        'description_cap' => ['title' => 'Amber fabric canvas satchel tag', 'description' => 'Copper clasp braided ivory ribbon'],
        'location_at_half' => ['title' => 'Amber fabric canvas satchel lining', 'description' => 'Copper clasp', 'location' => 'North Library'],
        'location_below_half' => ['title' => 'Amber fabric canvas satchel carrier', 'description' => 'Copper clasp braided', 'location' => 'North Library courtyard'],
        'three_days' => ['title' => 'Amber fabric canvas satchel wrap', 'description' => 'Copper clasp', 'occurred_at' => '2025-02-13 12:00:00'],
        'after_three_days' => ['title' => 'Amber fabric canvas satchel tote', 'description' => 'Copper clasp', 'occurred_at' => '2025-02-13 12:00:01'],
    ] as $key => $fields) {
        $scoring[$key] = insertMatchingReport($pdo, $insert, $studentB['id'], $clothing, 'found', $fields);
    }
    $descriptionReasons = [...$baseReasons, 'Similar description'];
    // These three score 24. Just after day three and the 2-of-5 location score 23.
    // The five-title candidate scores 20 and falls outside the top five.
    $expectedScoring = [
        expectedMatchingCard($scoring['three_days'], [...$descriptionReasons, 'Occurrence dates are close']),
        expectedMatchingCard($scoring['location_at_half'], [...$descriptionReasons, 'Similar reported location']),
        expectedMatchingCard($scoring['description_cap'], $descriptionReasons),
        expectedMatchingCard($scoring['after_three_days'], [...$descriptionReasons, 'Occurrence dates are close']),
        expectedMatchingCard($scoring['location_below_half'], $descriptionReasons),
    ];

    $keys = (string) $categories['Keys'];
    $eligibilityFields = [
        'title' => 'Riverton keyring token', 'description' => 'Brushed cobalt clasp',
        'location' => 'East Science Atrium', 'occurred_at' => '2025-02-10 12:00:00',
    ];
    $eligibilityLost = insertMatchingReport($pdo, $insert, $studentA['id'], $keys, 'lost', $eligibilityFields);
    $eligible = insertMatchingReport($pdo, $insert, $studentB['id'], $keys, 'found', [
        'title' => 'Unmarked tether', 'description' => 'Brushed cobalt',
    ]);
    $sameOwner = insertMatchingReport($pdo, $insert, $studentA['id'], $keys, 'found', $eligibilityFields);
    insertMatchingReport($pdo, $insert, $studentB['id'], (string) $categories['IDs and Cards'], 'found', $eligibilityFields);
    insertMatchingReport($pdo, $insert, $studentB['id'], $keys, 'lost', $eligibilityFields);
    $ineligible = [];
    foreach (['cancelled', 'claimed', 'resolved', 'matched'] as $status) {
        $ineligible[$status] = insertMatchingReport($pdo, $insert, $studentB['id'], $keys, 'found', [
            'title' => "Riverton keyring token {$status}", 'status' => $status,
        ] + $eligibilityFields);
    }
    insertMatchingReport($pdo, $insert, $studentB['id'], $keys, 'found', [
        'title' => 'Unmarked loop', 'description' => 'Brushed',
    ] + $eligibilityFields);

    $bags = (string) $categories['Bags'];
    $windowFields = [
        'title' => 'Indigo satchel harness', 'description' => 'Woven copper buckle',
        'location' => 'West Music Tower', 'occurred_at' => '2025-02-10 12:00:00',
    ];
    $windowLost = insertMatchingReport($pdo, $insert, $studentA['id'], $bags, 'lost', $windowFields);
    $outsideWindow = insertMatchingReport($pdo, $insert, $studentB['id'], $bags, 'found', [
        'title' => 'Indigo satchel harness carrier',
    ] + $windowFields);
    $insideWindow = insertMatchingReport($pdo, $insert, $studentB['id'], $bags, 'found', ['title' => 'Indigo wrapper']);
    signInMatchingAccount($owner, $studentA);
    signInMatchingAccount($other, $studentB);
    signInMatchingAccount($admin, $staff);

    $before = matchingSnapshot($pdo);
    $read = static function (CurlHandle $client, string $path, int $status, ?array $fields = null) use ($pdo, &$before): array {
        $inspectHeaders = $status === 303 || $status >= 400;
        check(curl_setopt($client, CURLOPT_HEADER, $inspectHeaders), 'Could not configure the matching response inspection.');
        $response = request($client, $path, $status, $fields);
        if ($inspectHeaders) {
            $size = curl_getinfo($client, CURLINFO_HEADER_SIZE);
            check(is_int($size) && $size > 0 && $size <= strlen($response['body']), 'Could not separate the matching response headers.');
            $response['header_text'] = substr($response['body'], 0, $size);
            $response['body'] = substr($response['body'], $size);
        }
        foreach (matchingSnapshot($pdo) as $table => $rows) {
            check($rows === $before[$table], "A matching request changed the {$table} table.");
        }
        return $response;
    };

    $privateRoute = '/pages/my-report-details.php?id=';
    $privateReport = $read($owner, $privateRoute . $lost['id'], 200);
    contains($privateReport, $lost['title'], 'The owner could not view the Lost fixture.');
    check(matchingCards($privateReport) === $expectedRanking, 'Owner ranking did not return the expected ordered five IDs and reasons.');

    $eligibility = $read($owner, $privateRoute . $eligibilityLost['id'], 200);
    check(matchingCards($eligibility) === [
        expectedMatchingCard($eligible, ['Same category', 'Similar description']),
    ], 'Eligibility did not return only the expected description-only match.');
    $scoringPage = $read($owner, $privateRoute . $scoringLost['id'], 200);
    check(matchingCards($scoringPage) === $expectedScoring, 'The location, date, or scoring caps changed the expected ranking.');
    echo "PASS A: Owner suggestions verified with exact titles, reasons, scoring boundaries, ranking, and eligibility.\n";

    $reviewRoute = '/pages/admin-match-review.php?lost_id=';
    $stalePair = $reviewRoute . $windowLost['id'] . '&found_id=' . $outsideWindow['id'];
    $previousComparison = $read($admin, $stalePair, 200);
    checkMatchingComparison($previousComparison, $windowLost, $outsideWindow, [
        ...$descriptionReasons, 'Similar reported location', 'Occurrence dates are close',
    ]);

    // A second seed block pushes the previously reviewable pair outside the window.
    $candidateIds = [$outsideWindow['id'], $insideWindow['id']];
    for ($index = 1; $index <= 119; $index++) {
        $unrelated = insertMatchingReport($pdo, $insert, $studentB['id'], $bags, 'found', ['title' => "Orange canvas tote {$index}"]);
        $candidateIds[] = $unrelated['id'];
    }
    $candidateQuery = $pdo->prepare("SELECT id FROM items WHERE category_id = :category AND reporter_id <> :owner
        AND item_type = 'found' AND status = 'open' ORDER BY id DESC");
    $candidateQuery->execute(['category' => $bags, 'owner' => $studentA['id']]);
    check(
        array_map('strval', $candidateQuery->fetchAll(PDO::FETCH_COLUMN)) === array_reverse($candidateIds),
        'Expected all 121 boundary fixture candidates in descending database ID order.'
    );

    $before = matchingSnapshot($pdo);
    $window = $read($owner, $privateRoute . $windowLost['id'], 200);
    check(matchingCards($window) === [
        expectedMatchingCard($insideWindow, $baseReasons),
    ], 'The 120-candidate window did not include only the expected boundary match.');
    echo "PASS B: Candidate 120 matched and the stronger candidate 121 stayed outside the scoring window.\n";

    $foundControl = $read($other, $privateRoute . $ranked['near']['id'], 200);
    contains($foundControl, $ranked['near']['title'], 'The second student could not view their own Found fixture.');
    check(matchingElement($foundControl['body'], 'section', 'id', 'potential-matches') === null, 'An owner Found report showed a Lost matching section.');
    $secretReports = [$lost, $ranked['near'], $ranked['location'], $ranked['description'], $ranked['edge'], $ranked['late']];
    $studentDenial = $read($other, $privateRoute . $lost['id'], 404);
    contains($studentDenial, 'This report could not be found.', 'Expected the private report denial message.');
    checkMatchingPrivacy($studentDenial, $secretReports, 'Private report denial');
    $signedOutDenial = $read($anonymous, $privateRoute . $lost['id'], 303);
    checkMatchingPrivacy($signedOutDenial, $secretReports, 'Signed-out report denial', signedOut: true);
    echo "PASS C: The same private Lost report denied another student and redirected a signed-out viewer.\n";

    $staffRoute = '/pages/admin-matches.php?lost_id=' . $lost['id'];
    $currentPair = $reviewRoute . $lost['id'] . '&found_id=' . $ranked['near']['id'];
    $dashboard = $read($admin, $staffRoute, 200);
    check(matchingCards($dashboard, $lost['id']) === $expectedRanking, 'Staff ranking did not return the expected ordered five IDs and reasons.');
    $comparison = $read($admin, $currentPair, 200);
    checkMatchingComparison($comparison, $lost, $ranked['near'], $expectedRanking[0]['reasons']);

    foreach ([$staffRoute, $currentPair] as $staffPath) {
        $denied = $read($owner, $staffPath, 403);
        contains($denied, 'An active administrator account is required.', 'Expected the administrator-only denial.');
        checkMatchingPrivacy($denied, $secretReports, 'Student staff-route denial');
        $signedOut = $read($anonymous, $staffPath, 303);
        checkMatchingPrivacy($signedOut, $secretReports, 'Signed-out staff-route denial', signedOut: true);
    }
    $methodDenial = $read($admin, $currentPair, 405, []);
    check(($methodDenial['headers']['allow'] ?? '') === 'GET', 'The staff review did not restrict access to GET.');
    checkMatchingPrivacy($methodDenial, $secretReports, 'Staff method denial');

    foreach ([
        [$reviewRoute . 'bad&found_id=' . $ranked['near']['id'], [$lost, $ranked['near']]],
        [$reviewRoute . $eligibilityLost['id'] . '&found_id=' . $ineligible['cancelled']['id'], [$eligibilityLost, $ineligible['cancelled']]],
        [$reviewRoute . $eligibilityLost['id'] . '&found_id=' . $sameOwner['id'], [$eligibilityLost, $sameOwner]],
        [$stalePair, [$windowLost, $outsideWindow]],
        [$reviewRoute . $lost['id'] . '&found_id=' . $ranked['before']['id'], [$lost, $ranked['before']]],
    ] as [$route, $reports]) {
        $denied = $read($admin, $route, 404);
        contains($denied, 'This pair is unavailable.', 'Expected the unavailable comparison message.');
        // An authorized reviewer may retain a back link to the selected Lost report.
        checkMatchingPrivacy($denied, $reports, 'Unavailable staff comparison', staffLostId: $reports[0]['id']);
    }
    echo "PASS D: Staff comparison verified; unauthorized and unavailable pairs disclosed no matching details.\n";
    echo "PASS E: Matching requests preserved reports, claims, activity logs, and notifications.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
