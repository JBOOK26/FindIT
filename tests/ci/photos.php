<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

const PHOTO_UPLOADS = '/var/www/html/uploads';
const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

// Two generated 2 × 2 RGB images with only IHDR, IDAT, and IEND chunks.
const PHOTO_FIXTURE_PNGS = [
    'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEklEQVR4nGOQdLsj6XaHAUIBAB92BO1+J3YLAAAAAElFTkSuQmCC',
    'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEklEQVR4nGO4ZC55yVySAUIBACKqBIl0bmhUAAAAAElFTkSuQmCC',
];

function registerPhotoStudent(PDO $pdo, CurlHandle $client, string $marker, string $suffix): string
{
    $name = "FindIT Photo Student {$suffix}";
    $email = "findit-photos-{$marker}-{$suffix}@example.test";
    $password = bin2hex(random_bytes(24));
    $form = request($client, '/pages/register.php', 200);

    redirect(request($client, '/pages/register.php', 303, [
        'csrf_token' => csrf($form, 'register.php'),
        'full_name' => $name,
        'student_id' => "PHOTO-{$marker}-{$suffix}",
        'email' => $email,
        'password' => $password,
        'confirm_password' => $password,
    ]), 'account.php');
    contains(request($client, '/pages/account.php', 200), "Welcome, {$name}", 'The expected fictional student did not sign in.');

    $lookup = $pdo->prepare("SELECT id FROM users WHERE email = ? AND role = 'student' AND account_status = 'active'");
    $lookup->execute([$email]);
    $id = $lookup->fetchColumn();
    check($id !== false, 'The fictional student account is missing.');
    return (string) $id;
}

function buildPhotoFixtures(string $marker): array
{
    // The container removes the fixture directory with the session tmpfs.
    $directory = "/run/findit-php/photo-fixtures-{$marker}";
    check(mkdir($directory, 0700), 'Could not create the private photo fixture directory.');

    $pngs = [];
    $files = [];
    $fileinfo = new finfo(FILEINFO_MIME_TYPE);
    foreach (PHOTO_FIXTURE_PNGS as $index => $encoded) {
        $bytes = base64_decode($encoded, true);
        check(is_string($bytes) && str_starts_with($bytes, PNG_SIGNATURE), 'The embedded PNG fixture is invalid.');
        $path = "{$directory}/fixture-{$index}.png";
        check(file_put_contents($path, $bytes) === strlen($bytes), 'Could not write the PNG fixture.');
        $image = getimagesize($path);
        check(
            $fileinfo->file($path) === 'image/png' && $image !== false
            && $image[0] === 2 && $image[1] === 2 && $image[2] === IMAGETYPE_PNG,
            'Fileinfo or getimagesize did not recognize the fixture as a 2 × 2 PNG.'
        );
        $pngs[] = $bytes;
        $files[] = new CURLFile($path, 'image/png', "fixture-{$index}.png");
    }
    check($pngs[0] !== $pngs[1], 'The two PNG fixtures must differ.');

    $invalid = "{$directory}/invalid.png";
    $text = 'FindIT synthetic non-image fixture.';
    check(file_put_contents($invalid, $text) === strlen($text), 'Could not write the invalid fixture.');
    check($fileinfo->file($invalid) === 'text/plain', 'The rejection fixture must be plain text.');
    return [$pngs, $files, new CURLFile($invalid, 'image/png', 'invalid.png')];
}

function findPhotoReport(PDOStatement $query, string $value): array
{
    $query->execute([$value]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    check(count($rows) === 1, 'Expected exactly one matching report row.');
    return $rows[0];
}

function managedPhotoPath(array $report): string
{
    $path = $report['image_path'];
    check(
        is_string($path) && preg_match('~\Auploads/item-[a-f0-9]{48}\.png\z~', $path) === 1,
        'The report does not reference a server-generated PNG filename.'
    );
    return $path;
}

function checkStoredPhoto(string $path, string $bytes, string $context): void
{
    $absolute = PHOTO_UPLOADS . '/' . basename($path);
    clearstatcache(true, $absolute);
    check(is_file($absolute) && !is_link($absolute), "{$context}: expected managed photo file is missing or invalid.");
    check(file_get_contents($absolute) === $bytes, "{$context}: stored bytes differ from the fixture.");
}

function uploadInventory(): array
{
    $entries = scandir(PHOTO_UPLOADS);
    check($entries !== false, 'Could not read the disposable upload directory.');
    return array_values(array_diff($entries, ['.', '..']));
}

function checkUploadInventory(array $expected, string $context): void
{
    sort($expected, SORT_STRING);
    check(uploadInventory() === $expected, "{$context}: unexpected file inventory in the upload directory.");
}

function checkDeliveredPng(array $response, string $bytes): void
{
    $headers = $response['headers'];
    check($response['body'] === $bytes, 'Delivered PNG bytes differ from the fixture.');
    check(($headers['content-type'] ?? '') === 'image/png', 'Delivered photo did not have PNG MIME type.');
    check(($headers['content-disposition'] ?? '') === 'inline', 'Expected inline photo delivery.');
    $cache = array_unique(array_map('trim', explode(',', strtolower($headers['cache-control'] ?? ''))));
    sort($cache, SORT_STRING);
    check($cache === ['no-store', 'private'], 'Expected private, no-store caching for photo delivery.');
    check(($headers['x-content-type-options'] ?? '') === 'nosniff', 'Expected the nosniff response header.');
    check(
        ($headers['content-security-policy'] ?? '') === "default-src 'none'; sandbox",
        'Expected the photo response content security policy.'
    );
}

function checkPhotoDenied(array $response, string $context, bool $expectEmpty = true): void
{
    $body = $response['body'];
    check(
        !str_starts_with(strtolower($response['headers']['content-type'] ?? ''), 'image/')
        && !str_contains($body, PNG_SIGNATURE),
        "{$context}: denied response exposed image content."
    );
    if ($expectEmpty) {
        check($body === '', "{$context}: denied photo response exposed a body.");
    }
}

try {
    $owner = client();
    $other = client();
    $anonymous = client();
    $probe = request($owner, '/findit-ci-runtime.php', 200, attempts: 20);
    $runtime = json_decode($probe['body'], true, flags: JSON_THROW_ON_ERROR);
    check(
        ($runtime['sapi'] ?? null) === 'apache2handler' && intdiv($runtime['version_id'] ?? 0, 100) === 804
        && ($runtime['pdo_mysql'] ?? null) === true && ($runtime['fileinfo'] ?? null) === true
        && ($runtime['session_writable'] ?? null) === true && ($runtime['uploads_writable'] ?? null) === true,
        'Expected PHP 8.4 under Apache with PDO MySQL, Fileinfo, and writable fixture directories.'
    );
    check(
        ($runtime['file_uploads'] ?? null) === true && ($runtime['upload_max_filesize'] ?? null) === '6M'
        && ($runtime['post_max_size'] ?? null) === '8M',
        'The Apache handler did not report the expected photo-mode upload settings.'
    );
    check(($runtime['claims_enabled'] ?? null) === false, 'Student claims must stay disabled.');
    echo "Apache reports file uploads enabled, upload_max_filesize=6M, and post_max_size=8M.\n";

    require '/var/www/html/config/database.php';
    $expectedHost = $argv[1] ?? '';
    $identity = $pdo->query('SELECT DATABASE(), @@hostname, @@character_set_connection')->fetch(PDO::FETCH_NUM);
    check($expectedHost !== '' && $identity === ['findit', $expectedHost, 'utf8mb4'], 'Unexpected database identity for photo fixtures.');
    check(
        (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0,
        'Expected a fresh database with no users or reports.'
    );
    $category = $pdo->query("SELECT id FROM categories WHERE name = 'Electronics' AND is_active = 1")->fetchColumn();
    check($category !== false, 'The seeded active category was not found.');
    $initialFiles = uploadInventory();
    $marker = bin2hex(random_bytes(8));
    [$pngs, $files, $invalidFile] = buildPhotoFixtures($marker);
    $ownerId = registerPhotoStudent($pdo, $owner, $marker, 'A');
    $otherId = registerPhotoStudent($pdo, $other, $marker, 'B');
    check($ownerId !== $otherId, 'The photo suite needs two distinct students.');

    $fields = [
        'item_type' => 'lost',
        'category_id' => (string) $category,
        'title' => "FindIT photo fixture {$marker}",
        'description' => "Fictional photo reference {$marker}.",
        'location' => 'Fictional library desk',
        'occurred_at' => '',
    ];
    $form = request($owner, '/pages/report-item.php', 200);
    redirect(request($owner, '/pages/report-item.php', 303, $fields + [
        'csrf_token' => csrf($form, 'report-item.php'),
        'item_photo' => $files[0],
    ], multipart: true), 'report-item.php?reported=1');
    $created = findPhotoReport($pdo->prepare('SELECT * FROM items WHERE title = ?'), $fields['title']);
    check((string) $created['reporter_id'] === $ownerId && $created['status'] === 'open', 'The uploaded photo is not on the owner’s open report.');
    $firstPath = managedPhotoPath($created);
    checkStoredPhoto($firstPath, $pngs[0], 'Initial upload');
    checkUploadInventory([...$initialFiles, basename($firstPath)], 'Initial upload');
    echo "PASS A: The open report has the first PNG and the stored bytes match.\n";

    $id = rawurlencode((string) $created['id']);
    $byId = $pdo->prepare('SELECT * FROM items WHERE id = ?');
    $photoRoute = "/pages/item-photo.php?id={$id}";
    checkDeliveredPng(request($owner, $photoRoute, 200), $pngs[0]);
    checkDeliveredPng(request($other, $photoRoute, 200), $pngs[0]);
    $anonymousDenial = request($anonymous, $photoRoute, 303);
    redirect($anonymousDenial, '/pages/login.php');
    checkPhotoDenied($anonymousDenial, 'Signed-out photo request');
    $directDenial = request($other, '/' . $firstPath, 403);
    checkPhotoDenied($directDenial, 'Direct upload URL', expectEmpty: false);
    foreach ([$marker, $fields['title'], $fields['description'], $pngs[0], base64_encode($pngs[0])] as $privateValue) {
        check(!str_contains($directDenial['body'], $privateValue), 'Direct upload URL: denied response exposed private fixture data.');
    }
    echo "PASS B: Protected delivery, exact bytes and headers, signed-out denial, and Apache direct denial verified.\n";

    $editAction = "edit-report.php?id={$id}";
    $editRoute = '/pages/' . $editAction;
    $updatedLocation = 'Fictional library west desk';
    $fields['location'] = $updatedLocation;
    $edit = request($owner, $editRoute, 200);
    redirect(request($owner, $editRoute, 303, $fields + [
        'csrf_token' => csrf($edit, $editAction),
    ], multipart: true), "my-report-details.php?id={$id}&updated=1");
    $edited = findPhotoReport($byId, $id);
    $textChanges = ['location' => true, 'updated_at' => true];
    check(
        $edited['location'] === $updatedLocation
        && array_diff_key($edited, $textChanges) === array_diff_key($created, $textChanges),
        'Text-only editing did not preserve the existing report and photo reference.'
    );
    checkStoredPhoto($firstPath, $pngs[0], 'Text-only edit');
    checkDeliveredPng(request($owner, $photoRoute, 200), $pngs[0]);
    checkUploadInventory([...$initialFiles, basename($firstPath)], 'Text-only edit');
    echo "PASS C: Text-only editing preserved the original file, reference, and delivered bytes.\n";

    $edit = request($owner, $editRoute, 200);
    redirect(request($owner, $editRoute, 303, $fields + [
        'csrf_token' => csrf($edit, $editAction),
        'item_photo' => $files[1],
    ], multipart: true), "my-report-details.php?id={$id}&updated=1");
    $replaced = findPhotoReport($byId, $id);
    $secondPath = managedPhotoPath($replaced);
    $photoChanges = ['image_path' => true, 'updated_at' => true];
    check(
        $firstPath !== $secondPath
        && array_diff_key($replaced, $photoChanges) === array_diff_key($edited, $photoChanges),
        'Replacement did not update only the photo reference and update timestamp.'
    );
    checkStoredPhoto($secondPath, $pngs[1], 'Replacement');
    $replacementFiles = [...$initialFiles, basename($secondPath)];
    checkUploadInventory($replacementFiles, 'Replacement');
    checkDeliveredPng(request($owner, $photoRoute, 200), $pngs[1]);
    echo "PASS D: Replacement stored and served the second PNG and removed the old managed file.\n";

    $edit = request($owner, $editRoute, 200);
    $reportInventory = $pdo->prepare('SELECT * FROM items ORDER BY id');
    $reportInventory->execute();
    $beforeRejection = $reportInventory->fetchAll(PDO::FETCH_ASSOC);
    $denied = request($owner, $editRoute, 200, array_replace($fields, ['location' => 'Fictional rejected change']) + [
        'csrf_token' => csrf($edit, $editAction),
        'item_photo' => $invalidFile,
    ], multipart: true);
    contains($denied, 'Choose a valid JPEG, PNG, or WebP photo up to 24 megapixels.', 'Invalid image content did not get the expected form error.');
    check(!isset($denied['headers']['location']), 'The rejected upload returned a redirect.');
    check(findPhotoReport($byId, $id) === $replaced, 'The rejected upload changed the report row.');
    $reportInventory->execute();
    check($reportInventory->fetchAll(PDO::FETCH_ASSOC) === $beforeRejection, 'The rejected upload changed the report inventory.');
    checkStoredPhoto($secondPath, $pngs[1], 'Invalid upload rejection');
    checkUploadInventory($replacementFiles, 'Invalid upload rejection');
    echo "PASS F: Mislabeled non-image content was rejected without a database change or orphaned file.\n";

    $cancelAction = "my-report-details.php?id={$id}&confirm=1";
    $confirm = request($owner, '/pages/' . $cancelAction, 200);
    redirect(request($owner, '/pages/' . $cancelAction, 303, [
        'csrf_token' => csrf($confirm, $cancelAction),
        'action' => 'cancel',
    ]), "my-report-details.php?id={$id}&cancelled=1");

    $cancelled = findPhotoReport($byId, $id);
    $statusChanges = ['status' => true, 'updated_at' => true];
    check(
        $cancelled['status'] === 'cancelled'
        && array_diff_key($cancelled, $statusChanges) === array_diff_key($replaced, $statusChanges),
        'Cancellation did not preserve the report row and its photo reference.'
    );
    checkDeliveredPng(request($owner, $photoRoute, 200), $pngs[1]);
    $privateDenial = request($other, $photoRoute, 404);
    check(!str_contains($privateDenial['body'], $marker) && !str_contains($privateDenial['body'], basename($secondPath)), 'Cancelled photo denial exposed fixture identifiers.');
    checkPhotoDenied($privateDenial, 'Cancelled photo request by another student');
    check(findPhotoReport($byId, $id) === $cancelled, 'The denied photo request changed the cancelled report.');
    checkDeliveredPng(request($owner, $photoRoute, 200), $pngs[1]);
    checkStoredPhoto($secondPath, $pngs[1], 'Cancellation');
    checkUploadInventory($replacementFiles, 'Cancellation');
    echo "PASS E: Cancellation retained the file and allowed only the student owner to retrieve it.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
