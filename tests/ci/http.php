<?php

declare(strict_types=1);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function client(): CurlHandle
{
    $client = curl_init();
    check($client !== false, 'Could not initialize the loopback HTTP client.');
    curl_setopt_array($client, [
        CURLOPT_COOKIEFILE => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 8,
    ]);
    return $client;
}

function request(
    CurlHandle $client,
    string $path,
    int $expectedStatus,
    ?array $fields = null,
    int $attempts = 1,
    bool $multipart = false
): array {
    $headerValues = [];
    $readingHeaders = false;
    curl_setopt($client, CURLOPT_URL, 'http://127.0.0.1' . $path);
    curl_setopt($client, CURLOPT_HEADERFUNCTION, static function (CurlHandle $client, string $line) use (&$headerValues, &$readingHeaders): int {
        // cURL includes interim responses and trailers in this callback.
        if (str_starts_with($line, 'HTTP/')) {
            $headerValues = [];
            $readingHeaders = true;
        } elseif ($line === "\r\n" || $line === "\n") {
            $readingHeaders = false;
        } elseif ($readingHeaders) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = strtolower($name);
            if (in_array($name, [
                'location', 'allow', 'content-type', 'content-disposition', 'cache-control',
                'x-content-type-options', 'content-security-policy',
            ], true)) {
                $headerValues[$name][] = trim($value);
            }
        }
        return strlen($line);
    });
    if ($fields === null) {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($client, CURLOPT_POST, true);
        curl_setopt($client, CURLOPT_POSTFIELDS, $multipart ? $fields : http_build_query($fields));
    }

    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        $body = curl_exec($client);
        if ($body !== false) {
            break;
        }
        if ($attempt < $attempts) {
            usleep(250_000);
        }
    }
    $method = $fields === null ? 'GET' : 'POST';
    check(is_string($body), "{$method} {$path} failed (curl error " . curl_errno($client) . ').');
    $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
    check($status === $expectedStatus, "{$method} {$path} returned HTTP {$status}, expected {$expectedStatus}.");

    $headers = [];
    foreach ($headerValues as $name => $values) {
        $acceptsList = in_array($name, ['allow', 'cache-control', 'content-security-policy'], true);
        check($acceptsList || count($values) === 1, "Unexpected repeated {$name} response header.");
        $headers[$name] = implode(', ', $values);
    }
    return ['headers' => $headers, 'body' => $body];
}

function redirect(array $response, string $location): void
{
    check(($response['headers']['location'] ?? '') === $location, "Expected redirect to {$location}.");
}

function contains(array $response, string $text, string $message): void
{
    check(str_contains($response['body'], $text), $message);
}

function htmlAttributes(string $tag): array
{
    preg_match_all(
        '~([a-z_:][\w:.-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>\x60]+)))?~i',
        $tag,
        $matches,
        PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
    );
    $attributes = [];
    foreach ($matches as [, $name, $doubleQuoted, $singleQuoted, $unquoted]) {
        $attributes[strtolower($name)] ??= html_entity_decode(
            $doubleQuoted ?? $singleQuoted ?? $unquoted ?? '',
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }
    return $attributes;
}

function csrf(array $response, string $action): string
{
    $attributeText = '(?:"[^"]*"|\'[^\']*\'|[^<>"\'])*';
    $markup = preg_replace('~<!--.*?-->~s', '', $response['body']) ?? '';
    preg_match_all('~<form(?=[\s>])(' . $attributeText . ')>(.*?)</form\s*>~is', $markup, $forms, PREG_SET_ORDER);

    $token = '';
    foreach ($forms as [, $formTag, $body]) {
        $form = htmlAttributes($formTag);
        if (($form['action'] ?? '') !== $action || strtolower($form['method'] ?? '') !== 'post') {
            continue;
        }
        preg_match_all('~<input(?=[\s/>])(' . $attributeText . ')>~i', $body, $inputs, PREG_SET_ORDER);
        foreach ($inputs as [, $inputTag]) {
            $input = htmlAttributes($inputTag);
            if (($input['name'] ?? '') === 'csrf_token' && strtolower($input['type'] ?? '') === 'hidden') {
                $token = $input['value'] ?? '';
                break 2;
            }
        }
    }
    check(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, "Expected a CSRF token in the POST form for {$action}.");
    return $token;
}
