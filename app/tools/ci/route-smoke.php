<?php

declare(strict_types=1);

$base_url = rtrim((string) (getenv('ROUTE_SMOKE_BASE_URL') ?: ($argv[1] ?? '')), '/');
if ($base_url === '') {
    fwrite(STDERR, "Set ROUTE_SMOKE_BASE_URL or pass the base URL as the first argument.\n");
    exit(2);
}

$account_id = 'GAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAWHF';
$federation_id = 'GARSGIZDEMRSGIZDEMRSGIZDEMRSGIZDEMRSGIZDEMRSGIZDEMRSG6NV';
$checks = [
    ['path' => '/health', 'status' => 200, 'json_fields' => ['status' => 'ok']],
    ['path' => '/', 'status' => 200],
    [
        'path' => '/tfm/',
        'status' => 200,
        'body_contains' => 'id="tfm-amount" value="100"',
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/tfm/?amount=3%2C25',
        'status' => 302,
        'location' => '/who_are_you?return_to=' . rawurlencode('/tfm/?amount=3%2C25#donate'),
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/tfm/?council=xdr',
        'status' => 200,
        'response_headers' => ['cache-control' => 'private, no-store'],
        'body_not_contains' => 'name="xdr"',
        'absent_response_headers' => ['set-cookie'],
    ],
    ['path' => '/tools/', 'status' => 200],
    [
        'path' => '/tools/payment',
        'status' => 302,
        'location' => '/who_are_you?return_to=%2Ftools%2Fpayment',
    ],
    [
        'path' => '/tools/create_account',
        'status' => 302,
        'location' => '/who_are_you?return_to=%2Ftools%2Fcreate_account',
    ],
    [
        'path' => '/tools/open_trustlines',
        'status' => 302,
        'location' => '/who_are_you?return_to=%2Ftools%2Fopen_trustlines',
    ],
    [
        'path' => '/tools/consolidate',
        'status' => 200,
        'response_headers' => [
            'cache-control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'referrer-policy' => 'no-referrer',
        ],
        'absent_response_headers' => ['set-cookie'],
    ],
    ['path' => '/accounts/', 'status' => 200],
    ['path' => '/documents/', 'status' => 200],
    ['path' => '/tokens/?format=json', 'status' => 200, 'json' => true],
    [
        'path' => '/federation?type=id&q=' . $federation_id,
        'status' => 200,
        'json_fields' => ['stellar_address' => 'route_smoke*bsn.expert', 'account_id' => $federation_id],
        'response_headers' => ['content-type' => 'application/json', 'access-control-allow-origin' => '*'],
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/federation?type=id&q=' . $account_id,
        'status' => 404,
        'json_fields' => ['error' => 'Account not found'],
    ],
    [
        'path' => '/federation?type=id&q=invalid',
        'status' => 400,
        'json_fields' => ['error' => 'Wrong account id format.'],
    ],
    ['path' => '/graph', 'status' => 200],
    [
        'path' => '/api/',
        'status' => 401,
        'json' => true,
        'response_headers' => [
            'www-authenticate' => 'Bearer realm="bsn"',
            'cache-control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ],
    ],
    [
        'path' => '/api/mtla/members',
        'status' => 401,
        'json' => true,
        'response_headers' => [
            'www-authenticate' => 'Bearer realm="bsn"',
            'cache-control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ],
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/api/mtla/members',
        'method' => 'OPTIONS',
        'status' => 204,
        'request_headers' => [
            'Origin: https://client.example',
            'Access-Control-Request-Method: GET',
            'Access-Control-Request-Headers: authorization',
        ],
        'response_headers' => [
            'access-control-allow-origin' => '*',
            'access-control-allow-methods' => 'GET, OPTIONS',
            'access-control-allow-headers' => 'Authorization',
        ],
        'body' => '',
    ],
    [
        'path' => '/api/mtla/members',
        'method' => 'POST',
        'status' => 405,
        'response_headers' => ['allow' => 'GET, OPTIONS'],
    ],
    [
        'path' => '/mcp',
        'status' => 405,
        'response_headers' => ['allow' => 'POST'],
    ],
    [
        'path' => '/mcp',
        'method' => 'POST',
        'status' => 200,
        'request_headers' => [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
        ],
        'request_body' => json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'clientInfo' => ['name' => 'route-smoke', 'version' => '1'],
            ],
        ], JSON_THROW_ON_ERROR),
        'response_headers' => [
            'content-type' => 'application/json; charset=utf-8',
            'cache-control' => 'no-store',
            'x-content-type-options' => 'nosniff',
        ],
        'body_contains' => '"name":"bsn-expert"',
        'json' => true,
    ],
    [
        'path' => '/mcp',
        'method' => 'POST',
        'status' => 200,
        'request_headers' => [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'MCP-Protocol-Version: 2026-07-28',
            'Mcp-Method: tools/list',
        ],
        'request_body' => json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'route-smoke', 'version' => '1'],
                    'io.modelcontextprotocol/clientCapabilities' => [],
                ],
            ],
        ], JSON_THROW_ON_ERROR),
        'body_contains' => '"name":"bsn.account.get"',
        'json' => true,
    ],
    [
        'path' => '/mcp',
        'method' => 'POST',
        'status' => 403,
        'request_headers' => [
            'Content-Type: application/json',
            'Origin: https://attacker.example',
        ],
        'request_body' => json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/list',
            'params' => [],
        ], JSON_THROW_ON_ERROR),
        'body_contains' => 'Forbidden Origin',
        'json' => true,
    ],
    [
        'path' => '/who_are_you?return_to=%2Ftools%2Fpayment',
        'status' => 200,
        'body_contains' => 'href="/who_are_you?return_to=%2Ftools%2Fpayment"',
        'body_not_contains' => '%2Fwho_are_you%3Freturn_to',
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/who_are_you/modal',
        'status' => 200,
        'body_contains' => 'action="/preferences" method="post"',
        'absent_response_headers' => ['set-cookie'],
    ],
    [
        'path' => '/preferences',
        'method' => 'POST',
        'use_cookie_jar' => true,
        'request_body' => http_build_query(['current_account' => $account_id, 'return_to' => '/tools/payment?memo=1']),
        'status' => 303,
        'location' => '/tools/payment?memo=1&current_account=' . $account_id,
    ],
    [
        'path' => '/preferences',
        'method' => 'POST',
        'use_cookie_jar' => true,
        'request_body' => http_build_query([
            'current_account' => 'GBAFR44OY2EXAVZ6TL3ENEWEATKLHCKVGKQAZLZFWKUDYXVCLKOMZEIU',
            'return_to' => '/tools/payment?memo=1&current_account=' . $account_id . '#form',
        ]),
        'status' => 303,
        'location' => '/tools/payment?memo=1#form',
    ],
    [
        'path' => '/preferences?' . http_build_query(['current_account' => $account_id, 'return_to' => 'https://example.invalid/away']),
        'status' => 302,
        'location' => '/',
    ],
    [
        'path' => '/telegram/webhook',
        'method' => 'POST',
        'status' => 403,
        'request_headers' => ['Content-Type: application/json'],
    ],
    ['path' => '/token/XLM?ci=1', 'status' => 301, 'location' => '/tokens/XLM?ci=1'],
    ['path' => '/contracts/demo?ci=1', 'status' => 301, 'location' => '/documents/demo?ci=1'],
    [
        'path' => '/api/contacts/sync',
        'method' => 'OPTIONS',
        'status' => 204,
        'request_headers' => [
            'Origin: https://client.example',
            'Access-Control-Request-Method: POST',
            'Access-Control-Request-Headers: authorization,content-type',
        ],
        'response_headers' => [
            'access-control-allow-origin' => '*',
            'access-control-allow-methods' => 'POST, OPTIONS',
            'access-control-allow-headers' => 'Authorization, Content-Type',
            'access-control-max-age' => '86400',
        ],
        'body' => '',
    ],
    ['path' => '/route-that-must-not-exist-ci-1', 'status' => 404],
    ['path' => '/route-that-must-not-exist-ci-2', 'status' => 404],
    [
        'path' => '/graph',
        'method' => 'POST',
        'status' => 405,
        'response_headers' => ['allow' => 'GET'],
    ],
    ['path' => '/route-that-must-not-exist-ci-3', 'status' => 404],
    ['path' => '/graph', 'status' => 200],
    ['path' => '/composer.lock', 'status' => 404],
    ['path' => '/composer.json', 'status' => 404],
    ['path' => '/Caddyfile', 'status' => 404],
    ['path' => '/cron/root', 'status' => 404],
    ['path' => '/twig/page.twig', 'status' => 404],
    ['path' => '/tests/MarkdownRendererTest.php', 'status' => 404],
    ['path' => '/worker.php', 'status' => 404],
];

foreach (['/.env.production', '/.git/config', '/wp-login.php', '/phpinfo.php', '/actuator/health', '/id_rsa', '/backup.sql'] as $path) {
    $checks[] = ['path' => $path, 'status' => 404, 'body' => ''];
}

$errors = [];
$cookie_jar = curl_share_init();
curl_share_setopt($cookie_jar, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);
foreach ($checks as $check) {
    $headers = [];
    $header_counts = [];
    $Curl = curl_init($base_url . $check['path']);
    if ($Curl === false) {
        $errors[] = $check['path'] . ': unable to initialize cURL';
        continue;
    }

    if ($check['use_cookie_jar'] ?? false) {
        curl_setopt($Curl, CURLOPT_SHARE, $cookie_jar);
        curl_setopt($Curl, CURLOPT_COOKIEFILE, '');
    }
    curl_setopt_array($Curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => $check['method'] ?? 'GET',
        CURLOPT_HTTPHEADER => array_merge(
            ['Accept: text/html, application/json;q=0.9'],
            $check['request_headers'] ?? []
        ),
        CURLOPT_HEADERFUNCTION => static function ($Curl, string $line) use (&$headers, &$header_counts): int {
            $length = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $headers[$name] = trim($parts[1]);
                $header_counts[$name] = ($header_counts[$name] ?? 0) + 1;
            }

            return $length;
        },
    ]);
    if (array_key_exists('request_body', $check)) {
        curl_setopt($Curl, CURLOPT_POSTFIELDS, $check['request_body']);
    }

    $body = curl_exec($Curl);
    $status = curl_getinfo($Curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($Curl);

    if ($body === false) {
        $errors[] = sprintf('%s: request failed: %s', $check['path'], $error);
        continue;
    }
    if ($status !== $check['status']) {
        $errors[] = sprintf('%s: expected HTTP %d, got %d', $check['path'], $check['status'], $status);
        continue;
    }

    foreach ($check['response_headers'] ?? [] as $name => $expected_value) {
        $actual_value = $headers[$name] ?? null;
        if ($actual_value !== $expected_value) {
            $errors[] = sprintf(
                '%s: expected header %s: %s, got %s',
                $check['path'],
                $name,
                $expected_value,
                $actual_value ?? '(missing)'
            );
        }
        if (($header_counts[$name] ?? 0) !== 1) {
            $errors[] = sprintf(
                '%s: expected header %s exactly once, got %d occurrences',
                $check['path'],
                $name,
                $header_counts[$name] ?? 0
            );
        }
    }

    foreach ($check['absent_response_headers'] ?? [] as $name) {
        if (isset($headers[$name])) {
            $errors[] = sprintf('%s: response must not include header %s', $check['path'], $name);
        }
    }

    if (array_key_exists('body', $check) && $body !== $check['body']) {
        $errors[] = sprintf('%s: expected an empty response body', $check['path']);
    }

    if (isset($check['body_contains']) && !str_contains($body, $check['body_contains'])) {
        $errors[] = sprintf('%s: expected response body to contain %s', $check['path'], $check['body_contains']);
    }

    if (isset($check['body_not_contains']) && str_contains($body, $check['body_not_contains'])) {
        $errors[] = sprintf('%s: response body must not contain %s', $check['path'], $check['body_not_contains']);
    }

    if (isset($check['location'])) {
        $location = $headers['location'] ?? '';
        $actual_path = parse_url($location, PHP_URL_PATH) ?: '';
        $actual_query = parse_url($location, PHP_URL_QUERY);
        if ($actual_query !== null) {
            $actual_path .= '?' . $actual_query;
        }
        $fragment = parse_url($location, PHP_URL_FRAGMENT);
        if (is_string($fragment)) {
            $actual_path .= '#' . $fragment;
        }
        if ($actual_path !== $check['location']) {
            $errors[] = sprintf(
                '%s: expected Location %s, got %s',
                $check['path'],
                $check['location'],
                $location ?: '(missing)'
            );
        }
    }

    if (($check['json'] ?? false) || isset($check['json_fields'])) {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $Exception) {
            $errors[] = sprintf('%s: invalid JSON: %s', $check['path'], $Exception->getMessage());
            continue;
        }
        foreach ($check['json_fields'] ?? [] as $name => $expected_value) {
            if (($decoded[$name] ?? null) !== $expected_value) {
                $errors[] = sprintf('%s: unexpected JSON field %s', $check['path'], $name);
            }
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, sprintf("Route smoke passed for %d HTTP contracts.\n", count($checks)));
