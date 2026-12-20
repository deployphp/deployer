<?php
/*
## Installing

Require the Paymos recipe in your `deploy.php` file:

```php
require 'contrib/paymos.php';

set('paymos_api_key', fn() => getenv('PAYMOS_API_KEY') ?: '');
set('paymos_api_secret', fn() => getenv('PAYMOS_API_SECRET') ?: '');
set('paymos_project_id', fn() => getenv('PAYMOS_PROJECT_ID') ?: '');
set('paymos_webhook_url', 'https://shop.example.com/webhooks/paymos');
```

[Paymos](https://paymos.io/) is a custodial crypto payment processor supporting
4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI`) and gold-backed `XAUT` across 13
mainnet deposit networks. Both Production (`pk_live_*`) and Sandbox
(`pk_test_*`) keys target the single API origin `https://api.paymos.io`.

See the [Paymos API Overview](https://paymos.io/docs/overview) and the
[Webhook Verification Guide](https://paymos.io/docs/webhooks/verify) for key
creation and signature verification details.

## Usage

Run pre-release credential and project checks before switching the live symlink,
and verify webhook signature rejection right after releasing:

```php
before('deploy:symlink', 'paymos:check-api');
before('deploy:symlink', 'paymos:check-project');
after('deploy:symlink', 'paymos:verify-webhook');
```

You can also invoke each task directly:

```bash
dep paymos:check-api
dep paymos:check-project
dep paymos:verify-webhook
```
 */

namespace Deployer;

use Deployer\Exception\ConfigurationException;
use Deployer\Exception\Exception;

// Payment API key (`pk_live_*` or `pk_test_*`). Payout (`rk_*`) and widget (`wgt_*`) keys are rejected; prefer loading from environment variables.
set('paymos_api_key', '');

// Payment API secret (`sk_live_*` or `sk_test_*`) matching the live/test environment of `paymos_api_key`.
set('paymos_api_secret', '');

// Paymos API origin. Locked to `https://api.paymos.io` unless `paymos_allow_loopback_http` is strictly `true`.
set('paymos_api_url', 'https://api.paymos.io');

// Paymos project ID (`prj_*`) verified by `paymos:check-project`.
set('paymos_project_id', '');

// Deployed merchant HTTPS webhook endpoint verified by `paymos:verify-webhook`.
set('paymos_webhook_url', '');

// Optional webhook signing secret (`whsec_*`) used only when `paymos_webhook_send_signed_probe` is `true`.
set('paymos_webhook_secret', '');

// Require the webhook endpoint to reject an intentionally invalid `X-Webhook-Signature` with HTTP 400, 401, or 403.
set('paymos_webhook_verify_unsigned', true);

// Send an additional validly signed synthetic test webhook probe when `paymos_webhook_secret` is configured and require HTTP `2xx`.
set('paymos_webhook_send_signed_probe', false);

// Strict boolean opt-in allowing canonical loopback HTTP (`127.0.0.1`, `localhost`, `[::1]`) for local CI testing.
set('paymos_allow_loopback_http', false);

// HTTP connect and transfer timeout in seconds (`1` to `120`).
set('paymos_timeout', 10);

desc('Checks Paymos API credentials and connectivity via signed HMAC-SHA256 request');
task('paymos:check-api', function (): void {
    $creds = paymos_validate_credentials(get('paymos_api_key'), get('paymos_api_secret'));
    $allowLoopback = paymos_validate_bool_option(get('paymos_allow_loopback_http', false), 'paymos_allow_loopback_http');
    $apiTarget = paymos_validate_api_url(get('paymos_api_url', 'https://api.paymos.io'), $allowLoopback);
    $timeout = paymos_validate_timeout(get('paymos_timeout', 10));

    $path = '/v1/invoices';
    $query = paymos_canonical_query(['limit' => '1']);
    $timestamp = (string) time();
    $stringToSign = paymos_string_to_sign($timestamp, 'GET', $path, $query, '');
    $signature = paymos_sign_request($creds['api_secret'], $stringToSign);
    $authorization = 'HMAC-SHA256 ' . $creds['api_key'] . ':' . $signature;
    $secrets = [$creds['api_key'], $creds['api_secret'], $signature];

    $response = paymos_http_request(
        'GET',
        $apiTarget['base_url'] . $path . $query,
        [
            'Accept: application/json',
            'Authorization: ' . $authorization,
            'User-Agent: paymos-deployer/1.0.0',
            'X-Request-Timestamp: ' . $timestamp,
        ],
        '',
        $timeout,
        $apiTarget['is_loopback'],
        $secrets,
    );

    paymos_assert_api_json_success($response, 'Paymos API connectivity check', $secrets);

    $message = sprintf(
        'Paymos API check passed (%s, key %s, HTTP %d).',
        $creds['environment'],
        paymos_mask_key($creds['api_key']),
        $response['status'],
    );
    writeln(paymos_redact_secrets($message, $secrets));
})->once();

desc('Checks Paymos invoice list access for configured project_id');
task('paymos:check-project', function (): void {
    $creds = paymos_validate_credentials(get('paymos_api_key'), get('paymos_api_secret'));
    $projectId = paymos_validate_project_id(get('paymos_project_id'));
    $allowLoopback = paymos_validate_bool_option(get('paymos_allow_loopback_http', false), 'paymos_allow_loopback_http');
    $apiTarget = paymos_validate_api_url(get('paymos_api_url', 'https://api.paymos.io'), $allowLoopback);
    $timeout = paymos_validate_timeout(get('paymos_timeout', 10));

    $path = '/v1/invoices';
    $query = paymos_canonical_query([
        'project_id' => $projectId,
        'limit' => '1',
    ]);
    $timestamp = (string) time();
    $stringToSign = paymos_string_to_sign($timestamp, 'GET', $path, $query, '');
    $signature = paymos_sign_request($creds['api_secret'], $stringToSign);
    $authorization = 'HMAC-SHA256 ' . $creds['api_key'] . ':' . $signature;
    $secrets = [$creds['api_key'], $creds['api_secret'], $signature];

    $response = paymos_http_request(
        'GET',
        $apiTarget['base_url'] . $path . $query,
        [
            'Accept: application/json',
            'Authorization: ' . $authorization,
            'User-Agent: paymos-deployer/1.0.0',
            'X-Request-Timestamp: ' . $timestamp,
        ],
        '',
        $timeout,
        $apiTarget['is_loopback'],
        $secrets,
    );

    paymos_assert_api_json_success($response, 'Paymos project check', $secrets);

    $message = sprintf(
        'Paymos project check passed (%s, %s, key %s, HTTP %d).',
        $projectId,
        $creds['environment'],
        paymos_mask_key($creds['api_key']),
        $response['status'],
    );
    writeln(paymos_redact_secrets($message, $secrets));
})->once();

desc('Verifies deployed merchant Paymos webhook endpoint signature handling');
task('paymos:verify-webhook', function (): void {
    $allowLoopback = paymos_validate_bool_option(get('paymos_allow_loopback_http', false), 'paymos_allow_loopback_http');
    $verifyUnsigned = paymos_validate_bool_option(get('paymos_webhook_verify_unsigned', true), 'paymos_webhook_verify_unsigned');
    $sendSignedProbe = paymos_validate_bool_option(get('paymos_webhook_send_signed_probe', false), 'paymos_webhook_send_signed_probe');
    $timeout = paymos_validate_timeout(get('paymos_timeout', 10));

    if (!$verifyUnsigned && !$sendSignedProbe) {
        throw new ConfigurationException(
            'Enable at least one of "paymos_webhook_verify_unsigned" or "paymos_webhook_send_signed_probe".',
        );
    }

    $target = paymos_validate_webhook_url(get('paymos_webhook_url'), $allowLoopback);
    $rawSecret = get('paymos_webhook_secret', '');
    $webhookSecret = '';
    $secrets = [];

    if ($sendSignedProbe) {
        $webhookSecret = paymos_validate_webhook_secret($rawSecret);
        $secrets[] = $webhookSecret;
    } elseif (is_string($rawSecret) && $rawSecret !== '') {
        $webhookSecret = paymos_validate_webhook_secret($rawSecret);
        $secrets[] = $webhookSecret;
    }

    $resolveList = [];
    if (!$target['is_loopback'] && filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
        $safeIps = paymos_resolve_safe_ips($target['host']);
        $formattedIps = array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
            $safeIps,
        );
        $resolveList[] = sprintf('%s:%d:%s', $target['host'], $target['port'], implode(',', $formattedIps));
    }

    $now = time();
    $payload = json_encode(
        [
            'event_id' => 'evt_deploy_probe_' . $now,
            'event_type' => 'invoice.created',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_deploy_probe',
                'amount' => '1.00',
                'currency' => 'USD',
                'is_test' => true,
            ],
        ],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );

    if ($verifyUnsigned) {
        $invalidSigHeader = 't=' . $now . ',v1=' . str_repeat('0', 64);
        $unsignedResponse = paymos_http_request(
            'POST',
            $target['url'],
            [
                'Accept: application/json',
                'Content-Type: application/json',
                'User-Agent: paymos-deployer/1.0.0',
                'X-Webhook-Signature: ' . $invalidSigHeader,
            ],
            $payload,
            $timeout,
            $target['is_loopback'],
            $secrets,
            $resolveList,
        );

        $unsignedStatus = $unsignedResponse['status'];
        if ($unsignedStatus >= 300 && $unsignedStatus <= 399) {
            throw new Exception(paymos_redact_secrets(
                sprintf('Paymos webhook endpoint returned HTTP %d redirect; webhook endpoints must not redirect.', $unsignedStatus),
                $secrets,
            ));
        }
        if ($unsignedStatus >= 200 && $unsignedStatus <= 299) {
            throw new Exception(paymos_redact_secrets(
                sprintf(
                    'Paymos webhook endpoint accepted an invalid X-Webhook-Signature with HTTP %d. Ensure signature verification is enabled before releasing traffic.',
                    $unsignedStatus,
                ),
                $secrets,
            ));
        }
        if (!in_array($unsignedStatus, [400, 401, 403], true)) {
            $detail = paymos_format_error_detail($unsignedResponse['body'], $unsignedStatus, $secrets);
            throw new Exception(paymos_redact_secrets(
                sprintf(
                    'Paymos webhook unsigned-rejection check expected HTTP 400, 401, or 403 but received HTTP %d%s.',
                    $unsignedStatus,
                    $detail !== '' ? ' (' . $detail . ')' : '',
                ),
                $secrets,
            ));
        }

        writeln(paymos_redact_secrets(
            sprintf('Paymos webhook invalid-signature probe rejected as expected (HTTP %d).', $unsignedStatus),
            $secrets,
        ));
    }

    if ($sendSignedProbe) {
        $signedDigest = paymos_sign_webhook_payload($webhookSecret, $payload, $now);
        $signedHeader = 't=' . $now . ',v1=' . $signedDigest;
        $signedSecrets = [...$secrets, $signedDigest];
        $signedResponse = paymos_http_request(
            'POST',
            $target['url'],
            [
                'Accept: application/json',
                'Content-Type: application/json',
                'User-Agent: paymos-deployer/1.0.0',
                'X-Webhook-Signature: ' . $signedHeader,
            ],
            $payload,
            $timeout,
            $target['is_loopback'],
            $signedSecrets,
            $resolveList,
        );

        $signedStatus = $signedResponse['status'];
        if ($signedStatus >= 300 && $signedStatus <= 399) {
            throw new Exception(paymos_redact_secrets(
                sprintf('Paymos webhook signed probe received HTTP %d redirect; redirects are forbidden.', $signedStatus),
                $signedSecrets,
            ));
        }
        if ($signedStatus < 200 || $signedStatus > 299) {
            $detail = paymos_format_error_detail($signedResponse['body'], $signedStatus, $signedSecrets);
            throw new Exception(paymos_redact_secrets(
                sprintf(
                    'Paymos webhook signed probe failed with HTTP %d%s.',
                    $signedStatus,
                    $detail !== '' ? ' (' . $detail . ')' : '',
                ),
                $signedSecrets,
            ));
        }

        writeln(paymos_redact_secrets(
            sprintf('Paymos webhook signed probe succeeded (HTTP %d).', $signedStatus),
            $signedSecrets,
        ));
    }
})->once();

if (!function_exists('Deployer\paymos_canonical_query')) {
    /**
     * Build an RFC 3986 sorted query string with leading "?" (or "" when empty).
     *
     * @param array<string, string|int|list<string|int>> $params
     */
    function paymos_canonical_query(array $params): string
    {
        if ($params === []) {
            return '';
        }

        $pairs = [];
        foreach ($params as $key => $value) {
            $encodedKey = rawurlencode((string) $key);
            if (is_array($value)) {
                $encodedValues = [];
                foreach ($value as $item) {
                    $encodedValues[] = rawurlencode((string) $item);
                }
                usort($encodedValues, 'strcmp');
                foreach ($encodedValues as $encodedItem) {
                    $pairs[] = [$encodedKey, $encodedItem];
                }
            } else {
                $pairs[] = [$encodedKey, rawurlencode((string) $value)];
            }
        }

        if ($pairs === []) {
            return '';
        }

        usort(
            $pairs,
            static function (array $left, array $right): int {
                $keyCmp = strcmp($left[0], $right[0]);
                if ($keyCmp !== 0) {
                    return $keyCmp;
                }
                return strcmp($left[1], $right[1]);
            },
        );

        $segments = [];
        foreach ($pairs as [$encodedKey, $encodedValue]) {
            $segments[] = $encodedKey . '=' . $encodedValue;
        }

        return '?' . implode('&', $segments);
    }

    /**
     * Build the Paymos canonical request string to sign.
     * Empty body uses "" (never sha256("")).
     */
    function paymos_string_to_sign(
        string|int $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $bodyHash = $body === '' ? '' : hash('sha256', $body);

        return (string) $timestamp . "\n"
            . strtoupper($method) . "\n"
            . $path . "\n"
            . $query . "\n"
            . $bodyHash;
    }

    /**
     * Compute the Base64-encoded HMAC-SHA256 signature for a Paymos canonical request string.
     */
    function paymos_sign_request(string $apiSecret, string $stringToSign): string
    {
        return base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));
    }

    /**
     * Build the Paymos Authorization header value: "HMAC-SHA256 <api_key>:<base64_sig>".
     */
    function paymos_authorization_header(
        string $apiKey,
        string $apiSecret,
        string|int $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $stringToSign = paymos_string_to_sign($timestamp, $method, $path, $query, $body);
        $signature = paymos_sign_request($apiSecret, $stringToSign);

        return 'HMAC-SHA256 ' . $apiKey . ':' . $signature;
    }

    /**
     * Compute lowercase 64-hex HMAC-SHA256 webhook signature over "<timestamp>.<rawBody>".
     */
    function paymos_sign_webhook_payload(string $secret, string $rawBody, int $timestamp): string
    {
        return hash_hmac('sha256', (string) $timestamp . '.' . $rawBody, $secret);
    }

    /**
     * Build a Paymos X-Webhook-Signature header value: "t=<unix>,v1=<64-lower-hex>".
     */
    function paymos_build_webhook_signature_header(string $secret, string $rawBody, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . paymos_sign_webhook_payload($secret, $rawBody, $timestamp);
    }

    /**
     * Verify a Paymos X-Webhook-Signature header using constant-time HMAC comparison.
     */
    function paymos_verify_webhook_signature(
        string $signatureHeader,
        string $rawBody,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null
    ): bool {
        if ($secret === '' || trim($secret) === '' || $toleranceSeconds < 0) {
            return false;
        }
        if ($signatureHeader === '' || strlen($signatureHeader) > 8192) {
            return false;
        }
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $signatureHeader) === 1) {
            return false;
        }

        $parts = explode(',', $signatureHeader);
        if (count($parts) > 32) {
            return false;
        }

        $timestamp = null;
        $timestampCount = 0;
        $signatures = [];

        foreach ($parts as $part) {
            $trimmed = trim($part, " \t");
            if ($trimmed === '') {
                return false;
            }
            $kv = explode('=', $trimmed, 2);
            if (count($kv) !== 2) {
                return false;
            }
            $key = $kv[0];
            $value = $kv[1];

            if ($key === 't') {
                if (preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value) !== 1) {
                    return false;
                }
                $parsedTs = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if (!is_int($parsedTs) || $parsedTs > 253402300799) {
                    return false;
                }
                $timestamp = $parsedTs;
                $timestampCount++;
                continue;
            }

            if ($key === 'v1') {
                if (preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
                    return false;
                }
                $signatures[] = $value;
                if (count($signatures) > 16) {
                    return false;
                }
            }
        }

        if ($timestamp === null || $timestampCount !== 1 || $signatures === []) {
            return false;
        }

        $currentTime = $now ?? time();
        if (abs($currentTime - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = paymos_sign_webhook_payload($secret, $rawBody, $timestamp);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify a webhook signature and decode its Paymos event envelope.
     *
     * @return array<string, mixed>
     */
    function paymos_decode_verified_webhook(
        string $signatureHeader,
        string $rawBody,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null
    ): array {
        if (!paymos_verify_webhook_signature($signatureHeader, $rawBody, $secret, $toleranceSeconds, $now)) {
            throw new Exception('Webhook signature verification failed.');
        }

        try {
            $decoded = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Exception('Webhook payload is not valid JSON.');
        }

        if (!is_array($decoded)) {
            throw new Exception('Webhook payload must decode to a JSON object.');
        }

        if (!isset($decoded['event_id']) || !is_string($decoded['event_id']) || trim($decoded['event_id']) === '') {
            throw new Exception('Webhook payload missing valid event_id.');
        }
        if (!isset($decoded['event_type']) || !is_string($decoded['event_type']) || trim($decoded['event_type']) === '') {
            throw new Exception('Webhook payload missing valid event_type.');
        }
        if (!isset($decoded['version']) || !is_int($decoded['version']) || $decoded['version'] < 1) {
            throw new Exception('Webhook payload missing valid version.');
        }
        if (!isset($decoded['occurred_at']) || !is_int($decoded['occurred_at']) || $decoded['occurred_at'] < 0) {
            throw new Exception('Webhook payload missing valid occurred_at.');
        }
        if (!isset($decoded['data']) || !is_array($decoded['data'])) {
            throw new Exception('Webhook payload missing valid data object.');
        }

        return $decoded;
    }

    /**
     * Validate Paymos Payment API key (`pk_live_*`/`pk_test_*`) and matching API secret (`sk_live_*`/`sk_test_*`).
     *
     * @return array{api_key: string, api_secret: string, environment: 'live'|'test'}
     */
    function paymos_validate_credentials(mixed $apiKey, mixed $apiSecret): array
    {
        if (!is_string($apiKey) || $apiKey === '') {
            throw new ConfigurationException('Please configure "paymos_api_key" with a Paymos Payment key (pk_live_* or pk_test_*).');
        }
        if (preg_match('/\Ark_/i', $apiKey) === 1) {
            throw new ConfigurationException(
                'Payout keys (rk_*) are not accepted for deployment checks. Configure a Payment key (pk_live_* or pk_test_*).',
            );
        }
        if (preg_match('/\A(?:wgt|rs|sk|whsec)_/i', $apiKey) === 1) {
            throw new ConfigurationException(
                'Invalid "paymos_api_key" prefix. Configure a Payment API key starting with pk_live_ or pk_test_.',
            );
        }
        if (preg_match('/\Apk_(live|test)_[\x21-\x39\x3b-\x7e]+\z/', $apiKey, $keyMatch) !== 1) {
            throw new ConfigurationException(
                'Invalid "paymos_api_key" format. Expected pk_live_* or pk_test_* containing printable ASCII characters without whitespace or colons.',
            );
        }

        if (!is_string($apiSecret) || $apiSecret === '') {
            throw new ConfigurationException('Please configure "paymos_api_secret" with a Paymos API secret (sk_live_* or sk_test_*).');
        }
        if (preg_match('/\A(?:rs|pk|rk|wgt|whsec)_/i', $apiSecret) === 1) {
            throw new ConfigurationException(
                'Invalid "paymos_api_secret" prefix. Expected sk_live_* or sk_test_* (never rs_*, pk_*, rk_*, wgt_*, or whsec_*).',
            );
        }
        if (preg_match('/\Ask_(live|test)_[\x21-\x7e]+\z/', $apiSecret, $secretMatch) !== 1) {
            throw new ConfigurationException(
                'Invalid "paymos_api_secret" format. Expected sk_live_* or sk_test_* containing printable ASCII characters without whitespace.',
            );
        }

        $keyEnv = $keyMatch[1] === 'live' ? 'live' : 'test';
        $secretEnv = $secretMatch[1] === 'live' ? 'live' : 'test';
        if ($keyEnv !== $secretEnv) {
            throw new ConfigurationException(
                sprintf(
                    'Environment mismatch between "paymos_api_key" (%s) and "paymos_api_secret" (%s). Both must be live or both must be test.',
                    $keyEnv,
                    $secretEnv,
                ),
            );
        }

        return [
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'environment' => $keyEnv,
        ];
    }

    /**
     * Validate a Paymos project identifier (`prj_*`).
     */
    function paymos_validate_project_id(mixed $projectId): string
    {
        if (!is_string($projectId) || $projectId === '') {
            throw new ConfigurationException('Please configure "paymos_project_id" (expected prj_*).');
        }
        if (preg_match('/\Aprj_[A-Za-z0-9_-]{1,64}\z/', $projectId) !== 1) {
            throw new ConfigurationException('Invalid "paymos_project_id" format. Expected prj_<alphanumeric/underscore/hyphen>.');
        }

        return $projectId;
    }

    /**
     * Validate a Paymos webhook signing secret (`whsec_*`).
     */
    function paymos_validate_webhook_secret(mixed $secret): string
    {
        if (!is_string($secret) || $secret === '') {
            throw new ConfigurationException('Please configure "paymos_webhook_secret" (expected whsec_*).');
        }
        if (preg_match('/\Awhsec_[\x21-\x7e]+\z/', $secret) !== 1) {
            throw new ConfigurationException('Invalid "paymos_webhook_secret" format. Expected whsec_* with printable ASCII characters.');
        }

        return $secret;
    }

    /**
     * Strictly validate a boolean configuration option (never accepts truthy strings or ints).
     */
    function paymos_validate_bool_option(mixed $value, string $optionName): bool
    {
        if (!is_bool($value)) {
            throw new ConfigurationException(sprintf('Configuration "%s" must be a strict boolean (true or false).', $optionName));
        }

        return $value;
    }

    /**
     * Strictly validate timeout seconds (`1`..`120`).
     */
    function paymos_validate_timeout(mixed $timeout): int
    {
        if (!is_int($timeout) || $timeout < 1 || $timeout > 120) {
            throw new ConfigurationException('Configuration "paymos_timeout" must be an integer between 1 and 120 seconds.');
        }

        return $timeout;
    }

    /**
     * Validate and normalize Paymos API base URL.
     * Locked to `https://api.paymos.io` unless `$allowLoopbackHttp === true` for canonical loopback HTTP.
     *
     * @return array{base_url: string, is_loopback: bool}
     */
    function paymos_validate_api_url(mixed $url, bool $allowLoopbackHttp = false): array
    {
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            throw new ConfigurationException('Configuration "paymos_api_url" must be a non-empty URL string.');
        }
        if (preg_match('/[^\x21-\x7e]|[\\\\<>"\'`@#?]/', $url) === 1) {
            throw new ConfigurationException('Configuration "paymos_api_url" contains disallowed characters, userinfo, query, or fragment.');
        }

        if (preg_match('/\Ahttps:\/\/api\.paymos\.io(?::443)?\/?\z/i', $url) === 1) {
            return [
                'base_url' => 'https://api.paymos.io',
                'is_loopback' => false,
            ];
        }

        if ($allowLoopbackHttp === true
            && preg_match('/\Ahttp:\/\/(127\.0\.0\.1|localhost|\[::1\])(?::([1-9][0-9]{0,4}))?\/?\z/i', $url, $m) === 1
        ) {
            $host = strtolower($m[1]);
            $portPart = '';
            if (isset($m[2])) {
                $port = (int) $m[2];
                if ($port < 1 || $port > 65535) {
                    throw new ConfigurationException('Configuration "paymos_api_url" has an invalid port number.');
                }
                $portPart = ':' . $port;
            }

            return [
                'base_url' => 'http://' . $host . $portPart,
                'is_loopback' => true,
            ];
        }

        throw new ConfigurationException(
            'Configuration "paymos_api_url" is locked to https://api.paymos.io (set "paymos_allow_loopback_http" to boolean true only for canonical loopback HTTP testing).',
        );
    }

    /**
     * Validate a deployed merchant webhook URL with strict SSRF and self-target protection.
     *
     * @return array{url: string, host: string, port: int, scheme: 'http'|'https', is_loopback: bool}
     */
    function paymos_validate_webhook_url(mixed $url, bool $allowLoopbackHttp = false): array
    {
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            throw new ConfigurationException('Please configure "paymos_webhook_url" with a valid HTTPS webhook endpoint URL.');
        }
        if (preg_match('/[^\x21-\x7e]|[\\\\<>"\'`#]/', $url) === 1) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" contains disallowed characters, non-ASCII bytes, or URL fragments.');
        }

        if (preg_match('/\A(https?):\/\/([^\/?#]+)(\/[^#]*)?\z/i', $url, $parts) !== 1) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must be a valid HTTP(S) URL.');
        }

        $scheme = strtolower($parts[1]) === 'https' ? 'https' : 'http';
        $authority = $parts[2];

        if (str_contains($authority, '@')) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must not contain embedded credentials (userinfo).');
        }

        $host = '';
        $port = $scheme === 'https' ? 443 : 80;

        if (str_starts_with($authority, '[')) {
            if (preg_match('/\A\[([^\]]+)\](?::([1-9][0-9]{0,4}))?\z/', $authority, $v6) !== 1) {
                throw new ConfigurationException('Configuration "paymos_webhook_url" has an invalid IPv6 host or port.');
            }
            $host = strtolower($v6[1]);
            if (str_contains($host, '%')) {
                throw new ConfigurationException('Configuration "paymos_webhook_url" must not include an IPv6 zone identifier.');
            }
            if (isset($v6[2])) {
                $port = (int) $v6[2];
            }
        } else {
            if (substr_count($authority, ':') > 1) {
                throw new ConfigurationException('Configuration "paymos_webhook_url" has an invalid authority.');
            }
            if (str_contains($authority, ':')) {
                [$rawHost, $rawPort] = explode(':', $authority, 2);
                if (preg_match('/\A[1-9][0-9]{0,4}\z/', $rawPort) !== 1) {
                    throw new ConfigurationException('Configuration "paymos_webhook_url" has an invalid port.');
                }
                $host = strtolower($rawHost);
                $port = (int) $rawPort;
            } else {
                $host = strtolower($authority);
            }
        }

        if ($host === '' || strlen($host) > 253 || $port < 1 || $port > 65535) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" has an invalid host or port.');
        }

        if (str_ends_with($host, '.')) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must not use a trailing dot in the hostname.');
        }

        $normalizedHost = rtrim($host, '.');
        if ($normalizedHost === 'paymos.io' || str_ends_with($normalizedHost, '.paymos.io')) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must point to your merchant endpoint, never paymos.io or *.paymos.io.');
        }

        $isCanonicalLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($isCanonicalLoopback) {
            if ($allowLoopbackHttp !== true) {
                throw new ConfigurationException(
                    'Loopback webhook URLs require "paymos_allow_loopback_http" to be explicitly set to boolean true.',
                );
            }

            return [
                'url' => $url,
                'host' => $host,
                'port' => $port,
                'scheme' => $scheme,
                'is_loopback' => true,
            ];
        }

        if ($scheme !== 'https') {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must use https:// for non-loopback endpoints.');
        }

        if (str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.home.arpa')
        ) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must not target local or internal hostnames.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (paymos_is_blocked_ip($host)) {
                throw new ConfigurationException('Configuration "paymos_webhook_url" must not target private, loopback, link-local, or cloud metadata IP addresses.');
            }

            return [
                'url' => $url,
                'host' => $host,
                'port' => $port,
                'scheme' => 'https',
                'is_loopback' => false,
            ];
        }

        if (paymos_looks_like_obfuscated_ipv4($host)) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must not use non-canonical numeric IP representations.');
        }

        if (!str_contains($host, '.')) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must use a fully qualified public domain name.');
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                throw new ConfigurationException('Configuration "paymos_webhook_url" contains an invalid hostname.');
            }
        }
        $tld = $labels[count($labels) - 1];
        if (preg_match('/\A[0-9]+\z/', $tld) === 1) {
            throw new ConfigurationException('Configuration "paymos_webhook_url" must not use an all-numeric top-level domain.');
        }

        return [
            'url' => $url,
            'host' => $host,
            'port' => $port,
            'scheme' => 'https',
            'is_loopback' => false,
        ];
    }

    /**
     * Detect integer, hex, zero-prefixed decimal/octal, or shorthand IPv4 literals (e.g. 2130706433, 0x7f000001, 127.1, 0177.0.0.1, 08.0.0.1).
     */
    function paymos_looks_like_obfuscated_ipv4(string $host): bool
    {
        if (preg_match('/\A(?:0x[0-9a-f]+|[0-9]+)\z/i', $host) === 1) {
            return true;
        }
        $parts = explode('.', $host);
        if (count($parts) >= 2 && count($parts) <= 4) {
            foreach ($parts as $part) {
                if (preg_match('/\A(?:0x[0-9a-f]+|0[0-9]*|[1-9][0-9]*)\z/i', $part) !== 1) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Return true if an IPv4 or IPv6 address is non-public (private, loopback, link-local, CGNAT, metadata, multicast, or special-purpose).
     * IPv6 enforces a strict IANA Global Unicast (2000::/3) allowlist minus special-purpose sub-ranges.
     */
    function paymos_is_blocked_ip(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        $packedLen = strlen($packed);
        if ($packedLen === 4) {
            return paymos_is_blocked_ipv4_bytes($packed);
        }

        if ($packedLen !== 16) {
            return true;
        }

        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        $b2 = ord($packed[2]);
        $b3 = ord($packed[3]);

        // Strict IPv6 allowlist: ONLY IANA Global Unicast 2000::/3 may proceed.
        // Rejects ::/128, ::1/128, ::ffff:0:0/96, ::ffff:0:0:0/96, 64:ff9b::/96, 64:ff9b:1::/48,
        // 100::/64, 5f00::/16, fc00::/7, fe00::/9 (incl. fe80::/10, fec0::/10), ff00::/8, 0000::/8, etc.
        if (($b0 & 0xE0) !== 0x20) {
            return true;
        }

        // 2001::/16 special-purpose sub-ranges
        if ($b0 === 0x20 && $b1 === 0x01) {
            // 2001::/32 (Teredo)
            if ($b2 === 0x00 && $b3 === 0x00) {
                return true;
            }
            // 2001:2::/48 (Benchmarking, RFC 5180)
            if ($b2 === 0x00 && $b3 === 0x02 && ord($packed[4]) === 0x00 && ord($packed[5]) === 0x00) {
                return true;
            }
            // 2001:10::/28 (ORCHID) and 2001:20::/28 (ORCHIDv2)
            if ($b2 === 0x00 && (($b3 & 0xF0) === 0x10 || ($b3 & 0xF0) === 0x20)) {
                return true;
            }
            // 2001:db8::/32 (Documentation, RFC 3849)
            if ($b2 === 0x0D && $b3 === 0xB8) {
                return true;
            }
        }

        // 2002::/16 (6to4 — blocked unconditionally)
        if ($b0 === 0x20 && $b1 === 0x02) {
            return true;
        }

        // 3fff::/20 (Documentation, RFC 9637)
        if ($b0 === 0x3F && $b1 === 0xFF && ($b2 & 0xF0) === 0x00) {
            return true;
        }

        return false;
    }

    /**
     * Check packed 4-byte IPv4 address against all non-public ranges.
     */
    function paymos_is_blocked_ipv4_bytes(string $packed): bool
    {
        if (strlen($packed) !== 4) {
            return true;
        }
        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        $b2 = ord($packed[2]);

        // 0.0.0.0/8 (this network), 10.0.0.0/8 (private), 127.0.0.0/8 (loopback)
        if ($b0 === 0 || $b0 === 10 || $b0 === 127) {
            return true;
        }
        // 100.64.0.0/10 (CGNAT)
        if ($b0 === 100 && $b1 >= 64 && $b1 <= 127) {
            return true;
        }
        // 169.254.0.0/16 (link-local & cloud metadata 169.254.169.254)
        if ($b0 === 169 && $b1 === 254) {
            return true;
        }
        // 172.16.0.0/12 (private)
        if ($b0 === 172 && $b1 >= 16 && $b1 <= 31) {
            return true;
        }
        // 192.0.0.0/24, 192.0.2.0/24 (TEST-NET-1), 192.88.99.0/24 (6to4 relay), 192.168.0.0/16 (private)
        if ($b0 === 192 && (($b1 === 0 && ($b2 === 0 || $b2 === 2)) || ($b1 === 88 && $b2 === 99) || $b1 === 168)) {
            return true;
        }
        // 198.18.0.0/15 (benchmarking), 198.51.100.0/24 (TEST-NET-2)
        if ($b0 === 198 && ($b1 === 18 || $b1 === 19 || ($b1 === 51 && $b2 === 100))) {
            return true;
        }
        // 203.0.113.0/24 (TEST-NET-3)
        if ($b0 === 203 && $b1 === 0 && $b2 === 113) {
            return true;
        }
        // 224.0.0.0/4 (multicast) and 240.0.0.0/4 (reserved & broadcast)
        if ($b0 >= 224) {
            return true;
        }

        return false;
    }

    /**
     * Resolve a public webhook domain and fail closed if any resolved address is non-public.
     *
     * @return list<string>
     */
    function paymos_resolve_safe_ips(string $host): array
    {
        $ips = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                foreach ($ipv4s as $ipv4) {
                    $ips[] = $ipv4;
                }
            }
        }

        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new Exception('Unable to resolve public DNS records for Paymos webhook endpoint.');
        }

        foreach ($ips as $ip) {
            if (paymos_is_blocked_ip($ip)) {
                throw new Exception('Paymos webhook endpoint resolved to a blocked private, loopback, link-local, or metadata IP address.');
            }
        }

        return $ips;
    }

    /**
     * Mask a key for diagnostic logs. Only `pk_live_*` / `pk_test_*` expose their prefix and last 4 characters;
     * secrets and unrecognized strings return "****".
     */
    function paymos_mask_key(string $key): string
    {
        if (preg_match('/\A(pk_(?:live|test)_)([\x21-\x7e]+)\z/', $key, $m) === 1) {
            $prefix = $m[1];
            $suffix = $m[2];
            if (strlen($suffix) < 8) {
                return $prefix . '****';
            }

            return $prefix . '****' . substr($suffix, -4);
        }

        return '****';
    }

    /**
     * Read big-endian uint32 at element index `$idx` from a packed binary offset string without allocating arrays.
     */
    function paymos_u32_at(string $bin, int $idx): int
    {
        $o = $idx * 4;

        return (ord($bin[$o]) << 24)
            | (ord($bin[$o + 1]) << 16)
            | (ord($bin[$o + 2]) << 8)
            | ord($bin[$o + 3]);
    }

    /**
     * Return byte length (2, 3, or 4) if `$text[$i]` starts a valid UTF-8 multibyte sequence, else 0.
     */
    function paymos_valid_utf8_multibyte_len(string $text, int $i, int $len): int
    {
        $b0 = ord($text[$i]);
        if ($b0 >= 0xC2 && $b0 <= 0xDF) {
            if ($i + 1 < $len) {
                $b1 = ord($text[$i + 1]);
                if ($b1 >= 0x80 && $b1 <= 0xBF) {
                    return 2;
                }
            }
            return 0;
        }
        if ($b0 >= 0xE0 && $b0 <= 0xEF) {
            if ($i + 2 < $len) {
                $b1 = ord($text[$i + 1]);
                $b2 = ord($text[$i + 2]);
                if ($b2 < 0x80 || $b2 > 0xBF) {
                    return 0;
                }
                if ($b0 === 0xE0) {
                    return ($b1 >= 0xA0 && $b1 <= 0xBF) ? 3 : 0;
                }
                if ($b0 === 0xED) {
                    return ($b1 >= 0x80 && $b1 <= 0x9F) ? 3 : 0;
                }
                return ($b1 >= 0x80 && $b1 <= 0xBF) ? 3 : 0;
            }
            return 0;
        }
        if ($b0 >= 0xF0 && $b0 <= 0xF4) {
            if ($i + 3 < $len) {
                $b1 = ord($text[$i + 1]);
                $b2 = ord($text[$i + 2]);
                $b3 = ord($text[$i + 3]);
                if ($b2 < 0x80 || $b2 > 0xBF || $b3 < 0x80 || $b3 > 0xBF) {
                    return 0;
                }
                if ($b0 === 0xF0) {
                    return ($b1 >= 0x90 && $b1 <= 0xBF) ? 4 : 0;
                }
                if ($b0 === 0xF4) {
                    return ($b1 >= 0x80 && $b1 <= 0x8F) ? 4 : 0;
                }
                return ($b1 >= 0x80 && $b1 <= 0xBF) ? 4 : 0;
            }
            return 0;
        }

        return 0;
    }

    /**
     * Advance past an OSC/DCS/SOS/PM/APC payload until BEL (if `$allowBel`), ST (`ESC \`), C1 ST (`\xC2\x9C`), or CR/LF.
     */
    function paymos_scan_string_escape_end(string $text, int $start, int $len, bool $allowBel): int
    {
        $i = $start;
        while ($i < $len) {
            $cur = ord($text[$i]);
            if ($allowBel && $cur === 0x07) {
                return $i + 1;
            }
            if ($cur === 0x1B) {
                if ($i + 1 < $len && ord($text[$i + 1]) === 0x5C) {
                    return $i + 2;
                }
                return $i;
            }
            if ($cur === 0xC2 && $i + 1 < $len && ord($text[$i + 1]) === 0x9C) {
                return $i + 2;
            }
            if ($cur === 0x9C) {
                return $i + 1;
            }
            if ($cur === 0x0A || $cur === 0x0D) {
                return $i;
            }
            $i++;
        }

        return $i;
    }

    /**
     * Check whether a parsed CSI sequence is a standard SGR, erase (`K`/`J`), cursor (`H`/`f`), or DEC private mode (`?Nh`/`?Nl`).
     */
    function paymos_is_standard_strip_csi(string $params, string $intermediates, string $final): bool
    {
        if ($intermediates !== '' || $final === '') {
            return false;
        }
        if ($final === 'm' && preg_match('/\A[0-9;:?]*\z/', $params) === 1) {
            return true;
        }
        if (($final === 'K' || $final === 'J') && preg_match('/\A[0-9;?]*\z/', $params) === 1) {
            return true;
        }
        if (($final === 'H' || $final === 'f') && preg_match('/\A[0-9;]*\z/', $params) === 1) {
            return true;
        }
        if (($final === 'h' || $final === 'l') && preg_match('/\A\?[0-9;]*\z/', $params) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Sanitize ANSI/CSI/OSC/DCS/nF/2-byte ESC/C1 (UTF-8 and raw 8-bit) and C0/DEL/line separators in O(N) time.
     * When `$buildMap` is true, returns packed monotone uint32 `$rawToClean` mapping raw byte offsets [0..len] to clean byte offsets.
     *
     * @return array{clean: string, raw_to_clean: ?string}
     */
    function paymos_sanitize_with_map(string $text, bool $buildMap): array
    {
        $len = strlen($text);
        if ($len === 0) {
            return [
                'clean' => '',
                'raw_to_clean' => $buildMap ? pack('N', 0) : null,
            ];
        }

        $out = '';
        $map = '';
        $cleanPos = 0;
        $i = 0;

        while ($i < $len) {
            $b = ord($text[$i]);

            // Fast ASCII printable slice (0x20..0x7E)
            if ($b >= 0x20 && $b <= 0x7E) {
                $runStart = $i;
                $i++;
                while ($i < $len) {
                    $nb = ord($text[$i]);
                    if ($nb < 0x20 || $nb > 0x7E) {
                        break;
                    }
                    $i++;
                }
                $runLen = $i - $runStart;
                $out .= substr($text, $runStart, $runLen);
                if ($buildMap) {
                    for ($k = 0; $k < $runLen; $k++) {
                        $map .= pack('N', $cleanPos + $k);
                    }
                }
                $cleanPos += $runLen;
                continue;
            }

            // 7-bit ESC sequences
            if ($b === 0x1B) {
                $seqStart = $i;
                if ($i + 1 >= $len) {
                    $i++;
                } else {
                    $next = ord($text[$i + 1]);
                    if ($next === 0x5B) {
                        $i += 2;
                        while ($i < $len && ord($text[$i]) >= 0x30 && ord($text[$i]) <= 0x3F) {
                            $i++;
                        }
                        while ($i < $len && ord($text[$i]) >= 0x20 && ord($text[$i]) <= 0x2F) {
                            $i++;
                        }
                        if ($i < $len && ord($text[$i]) >= 0x40 && ord($text[$i]) <= 0x7E) {
                            $i++;
                        }
                    } elseif ($next === 0x5D) {
                        $i = paymos_scan_string_escape_end($text, $i + 2, $len, true);
                    } elseif ($next === 0x50 || $next === 0x58 || $next === 0x5E || $next === 0x5F) {
                        $i = paymos_scan_string_escape_end($text, $i + 2, $len, false);
                    } elseif ($next >= 0x20 && $next <= 0x2F) {
                        $i += 2;
                        while ($i < $len && ord($text[$i]) >= 0x20 && ord($text[$i]) <= 0x2F) {
                            $i++;
                        }
                        if ($i < $len && ord($text[$i]) >= 0x30 && ord($text[$i]) <= 0x7E) {
                            $i++;
                        }
                    } elseif ($next >= 0x30 && $next <= 0x7E) {
                        $i += 2;
                    } else {
                        $i++;
                    }
                }

                if ($buildMap) {
                    $map .= str_repeat(pack('N', $cleanPos), $i - $seqStart);
                }
                continue;
            }

            // C0 controls (0x00..0x1F except 0x1B) and DEL (0x7F)
            if ($b < 0x20 || $b === 0x7F) {
                $out .= ' ';
                if ($buildMap) {
                    $map .= pack('N', $cleanPos);
                }
                $cleanPos++;
                $i++;
                continue;
            }

            // UTF-8 C1 control block U+0080..U+009F (0xC2 0x80..0x9F)
            if ($b === 0xC2 && $i + 1 < $len) {
                $next = ord($text[$i + 1]);
                if ($next >= 0x80 && $next <= 0x9F) {
                    $seqStart = $i;
                    if ($next === 0x9B) {
                        $i += 2;
                        while ($i < $len && ord($text[$i]) >= 0x30 && ord($text[$i]) <= 0x3F) {
                            $i++;
                        }
                        while ($i < $len && ord($text[$i]) >= 0x20 && ord($text[$i]) <= 0x2F) {
                            $i++;
                        }
                        if ($i < $len && ord($text[$i]) >= 0x40 && ord($text[$i]) <= 0x7E) {
                            $i++;
                        }
                        if ($buildMap) {
                            $map .= str_repeat(pack('N', $cleanPos), $i - $seqStart);
                        }
                    } elseif ($next === 0x9D) {
                        $i = paymos_scan_string_escape_end($text, $i + 2, $len, true);
                        if ($buildMap) {
                            $map .= str_repeat(pack('N', $cleanPos), $i - $seqStart);
                        }
                    } elseif ($next === 0x90 || $next === 0x98 || $next === 0x9E || $next === 0x9F) {
                        $i = paymos_scan_string_escape_end($text, $i + 2, $len, false);
                        if ($buildMap) {
                            $map .= str_repeat(pack('N', $cleanPos), $i - $seqStart);
                        }
                    } else {
                        $out .= ' ';
                        if ($buildMap) {
                            $map .= pack('N', $cleanPos) . pack('N', $cleanPos);
                        }
                        $cleanPos++;
                        $i += 2;
                    }
                    continue;
                }
            }

            // Unicode Line / Paragraph Separator U+2028 / U+2029
            if ($b === 0xE2 && $i + 2 < $len && ord($text[$i + 1]) === 0x80) {
                $third = ord($text[$i + 2]);
                if ($third === 0xA8 || $third === 0xA9) {
                    $out .= ' ';
                    if ($buildMap) {
                        $packedPos = pack('N', $cleanPos);
                        $map .= $packedPos . $packedPos . $packedPos;
                    }
                    $cleanPos++;
                    $i += 3;
                    continue;
                }
            }

            // Valid UTF-8 multibyte character (kept verbatim)
            if ($b >= 0xC2) {
                $utf8Len = paymos_valid_utf8_multibyte_len($text, $i, $len);
                if ($utf8Len > 0) {
                    $out .= substr($text, $i, $utf8Len);
                    if ($buildMap) {
                        for ($k = 0; $k < $utf8Len; $k++) {
                            $map .= pack('N', $cleanPos + $k);
                        }
                    }
                    $cleanPos += $utf8Len;
                    $i += $utf8Len;
                    continue;
                }
            }

            // Invalid raw 8-bit C1 bytes (0x80..0x9F outside valid UTF-8)
            if ($b <= 0x9F) {
                $seqStart = $i;
                if ($b === 0x9B) {
                    $i++;
                    while ($i < $len && ord($text[$i]) >= 0x30 && ord($text[$i]) <= 0x3F) {
                        $i++;
                    }
                    while ($i < $len && ord($text[$i]) >= 0x20 && ord($text[$i]) <= 0x2F) {
                        $i++;
                    }
                    if ($i < $len && ord($text[$i]) >= 0x40 && ord($text[$i]) <= 0x7E) {
                        $i++;
                    }
                } elseif ($b === 0x9D) {
                    $i = paymos_scan_string_escape_end($text, $i + 1, $len, true);
                } elseif ($b === 0x90 || $b === 0x98 || $b === 0x9E || $b === 0x9F) {
                    $i = paymos_scan_string_escape_end($text, $i + 1, $len, false);
                } else {
                    $i++;
                }
                if ($buildMap) {
                    $map .= str_repeat(pack('N', $cleanPos), $i - $seqStart);
                }
                continue;
            }

            // Other non-UTF-8 high bytes (>= 0xA0) kept verbatim
            $out .= $text[$i];
            if ($buildMap) {
                $map .= pack('N', $cleanPos);
            }
            $cleanPos++;
            $i++;
        }

        if ($buildMap) {
            $map .= pack('N', $cleanPos);
        }

        return [
            'clean' => $out,
            'raw_to_clean' => $buildMap ? $map : null,
        ];
    }

    /**
     * Build an O(N) packed-offset projection over a raw slice for secret detection:
     * - `$stripNonSgrCsiParams === false`: strips SGR/erase/cursor/DEC-mode/OSC/DCS and escape introducers only,
     *   preserving non-SGR CSI param+final payloads, 2-byte ESC second bytes, and nF final bytes.
     * - `$stripNonSgrCsiParams === true`: same, except also strips param/intermediate bytes before a non-SGR CSI final byte.
     *
     * @return array{text: string, starts: string, ends: string, has_non_sgr_params: bool}
     */
    function paymos_build_preserving_projection(string $slice, int $baseOffset, bool $stripNonSgrCsiParams): array
    {
        $len = strlen($slice);
        $out = '';
        $starts = '';
        $ends = '';
        $hasNonSgrParams = false;
        $i = 0;

        while ($i < $len) {
            $b = ord($slice[$i]);

            // Fast ASCII printable slice
            if ($b >= 0x20 && $b <= 0x7E) {
                $runStart = $i;
                $i++;
                while ($i < $len) {
                    $nb = ord($slice[$i]);
                    if ($nb < 0x20 || $nb > 0x7E) {
                        break;
                    }
                    $i++;
                }
                $runLen = $i - $runStart;
                $out .= substr($slice, $runStart, $runLen);
                for ($k = $runStart; $k < $i; $k++) {
                    $starts .= pack('N', $baseOffset + $k);
                    $ends .= pack('N', $baseOffset + $k + 1);
                }
                continue;
            }

            // CSI introducer: ESC [, UTF-8 \xC2\x9B, or raw 8-bit \x9B
            $csiIntroLen = 0;
            if ($b === 0x1B && $i + 1 < $len && ord($slice[$i + 1]) === 0x5B) {
                $csiIntroLen = 2;
            } elseif ($b === 0xC2 && $i + 1 < $len && ord($slice[$i + 1]) === 0x9B) {
                $csiIntroLen = 2;
            } elseif ($b === 0x9B) {
                $csiIntroLen = 1;
            }

            if ($csiIntroLen > 0) {
                $paramStart = $i + $csiIntroLen;
                $j = $paramStart;
                while ($j < $len && ord($slice[$j]) >= 0x30 && ord($slice[$j]) <= 0x3F) {
                    $j++;
                }
                $paramEnd = $j;
                while ($j < $len && ord($slice[$j]) >= 0x20 && ord($slice[$j]) <= 0x2F) {
                    $j++;
                }
                $interEnd = $j;
                $final = '';
                $finalPos = -1;
                if ($j < $len && ord($slice[$j]) >= 0x40 && ord($slice[$j]) <= 0x7E) {
                    $final = $slice[$j];
                    $finalPos = $j;
                    $j++;
                }

                $params = substr($slice, $paramStart, $paramEnd - $paramStart);
                $intermediates = substr($slice, $paramEnd, $interEnd - $paramEnd);

                if (paymos_is_standard_strip_csi($params, $intermediates, $final)) {
                    $i = $j;
                    continue;
                }

                if ($interEnd > $paramStart) {
                    $hasNonSgrParams = true;
                }

                if ($stripNonSgrCsiParams) {
                    if ($finalPos !== -1) {
                        $out .= $final;
                        $starts .= pack('N', $baseOffset + $finalPos);
                        $ends .= pack('N', $baseOffset + $finalPos + 1);
                    }
                    $i = $j;
                    continue;
                }

                // Strip ONLY the CSI introducer; preserve param, intermediate, and final bytes verbatim
                $keepLen = $j - $paramStart;
                if ($keepLen > 0) {
                    $out .= substr($slice, $paramStart, $keepLen);
                    for ($k = $paramStart; $k < $j; $k++) {
                        $starts .= pack('N', $baseOffset + $k);
                        $ends .= pack('N', $baseOffset + $k + 1);
                    }
                }
                $i = $j;
                continue;
            }

            // Remaining 7-bit ESC sequences (OSC, DCS/SOS/PM/APC, nF, 2-byte ESC, lone ESC)
            if ($b === 0x1B) {
                if ($i + 1 >= $len) {
                    $i++;
                    continue;
                }
                $next = ord($slice[$i + 1]);
                if ($next === 0x5D) {
                    $i = paymos_scan_string_escape_end($slice, $i + 2, $len, true);
                    continue;
                }
                if ($next === 0x50 || $next === 0x58 || $next === 0x5E || $next === 0x5F) {
                    $i = paymos_scan_string_escape_end($slice, $i + 2, $len, false);
                    continue;
                }
                if ($next >= 0x20 && $next <= 0x2F) {
                    // nF sequence: strip ESC + intermediate bytes, preserve final byte
                    $j = $i + 2;
                    while ($j < $len && ord($slice[$j]) >= 0x20 && ord($slice[$j]) <= 0x2F) {
                        $j++;
                    }
                    if ($j < $len && ord($slice[$j]) >= 0x30 && ord($slice[$j]) <= 0x7E) {
                        $out .= $slice[$j];
                        $starts .= pack('N', $baseOffset + $j);
                        $ends .= pack('N', $baseOffset + $j + 1);
                        $j++;
                    }
                    $i = $j;
                    continue;
                }
                if ($next >= 0x30 && $next <= 0x7E) {
                    // 2-byte ESC: strip ESC, preserve second byte
                    $out .= $slice[$i + 1];
                    $starts .= pack('N', $baseOffset + $i + 1);
                    $ends .= pack('N', $baseOffset + $i + 2);
                    $i += 2;
                    continue;
                }
                $i++;
                continue;
            }

            // C0 controls and DEL
            if ($b < 0x20 || $b === 0x7F) {
                $out .= ' ';
                $starts .= pack('N', $baseOffset + $i);
                $ends .= pack('N', $baseOffset + $i + 1);
                $i++;
                continue;
            }

            // UTF-8 C1 controls (non-CSI, since 0x9B was handled above)
            if ($b === 0xC2 && $i + 1 < $len) {
                $next = ord($slice[$i + 1]);
                if ($next >= 0x80 && $next <= 0x9F) {
                    if ($next === 0x9D) {
                        $i = paymos_scan_string_escape_end($slice, $i + 2, $len, true);
                    } elseif ($next === 0x90 || $next === 0x98 || $next === 0x9E || $next === 0x9F) {
                        $i = paymos_scan_string_escape_end($slice, $i + 2, $len, false);
                    } else {
                        $out .= ' ';
                        $starts .= pack('N', $baseOffset + $i);
                        $ends .= pack('N', $baseOffset + $i + 2);
                        $i += 2;
                    }
                    continue;
                }
            }

            // U+2028 / U+2029
            if ($b === 0xE2 && $i + 2 < $len && ord($slice[$i + 1]) === 0x80) {
                $third = ord($slice[$i + 2]);
                if ($third === 0xA8 || $third === 0xA9) {
                    $out .= ' ';
                    $starts .= pack('N', $baseOffset + $i);
                    $ends .= pack('N', $baseOffset + $i + 3);
                    $i += 3;
                    continue;
                }
            }

            // Valid UTF-8 multibyte character
            if ($b >= 0xC2) {
                $utf8Len = paymos_valid_utf8_multibyte_len($slice, $i, $len);
                if ($utf8Len > 0) {
                    $out .= substr($slice, $i, $utf8Len);
                    for ($k = 0; $k < $utf8Len; $k++) {
                        $starts .= pack('N', $baseOffset + $i + $k);
                        $ends .= pack('N', $baseOffset + $i + $k + 1);
                    }
                    $i += $utf8Len;
                    continue;
                }
            }

            // Invalid raw 8-bit C1 bytes (non-0x9B)
            if ($b <= 0x9F) {
                if ($b === 0x9D) {
                    $i = paymos_scan_string_escape_end($slice, $i + 1, $len, true);
                } elseif ($b === 0x90 || $b === 0x98 || $b === 0x9E || $b === 0x9F) {
                    $i = paymos_scan_string_escape_end($slice, $i + 1, $len, false);
                } else {
                    $i++;
                }
                continue;
            }

            $out .= $slice[$i];
            $starts .= pack('N', $baseOffset + $i);
            $ends .= pack('N', $baseOffset + $i + 1);
            $i++;
        }

        return [
            'text' => $out,
            'starts' => $starts,
            'ends' => $ends,
            'has_non_sgr_params' => $hasNonSgrParams,
        ];
    }

    /**
     * Strip ANSI CSI/SGR/OSC/DCS/nF/2-byte ESC/aborted ESC/C1 control sequences and C0/C1 controls in O(N) time.
     */
    function paymos_strip_ansi_and_controls(string $text): string
    {
        return paymos_sanitize_with_map($text, false)['clean'];
    }

    /**
     * Parse fixed-length ASCII hex digits into an integer code point, or -1 if invalid.
     */
    function paymos_parse_hex_slice(string $text, int $start, int $length): int
    {
        $end = $start + $length;
        if ($start < 0 || $end > strlen($text)) {
            return -1;
        }
        $slice = substr($text, $start, $length);
        if (!ctype_xdigit($slice)) {
            return -1;
        }

        return (int) hexdec($slice);
    }

    /**
     * Check whether an ASCII byte is a word character (`[A-Za-z0-9_]`).
     */
    function paymos_is_word_byte(int $ord): bool
    {
        return ($ord >= 0x30 && $ord <= 0x39)
            || ($ord >= 0x41 && $ord <= 0x5A)
            || ($ord >= 0x61 && $ord <= 0x7A)
            || $ord === 0x5F;
    }

    /**
     * Check whether index `$idx` is a valid left boundary for a secret token (including escaped control prefixes).
     */
    function paymos_is_secret_start_boundary(string $text, int $idx): bool
    {
        if ($idx <= 0) {
            return true;
        }
        $prev = ord($text[$idx - 1]);
        if (!paymos_is_word_byte($prev)) {
            return true;
        }
        if ($idx >= 2 && $text[$idx - 2] === '\\' && in_array($prev, [0x6E, 0x72, 0x74, 0x62, 0x66, 0x76, 0x30], true)) {
            return true;
        }
        if ($idx >= 3 && $text[$idx - 3] === '%') {
            $cp = paymos_parse_hex_slice($text, $idx - 2, 2);
            if ($cp >= 0 && ($cp <= 0x1F || $cp === 0x7F)) {
                return true;
            }
        }
        if ($idx >= 4 && $text[$idx - 4] === '\\' && ($text[$idx - 3] === 'x' || $text[$idx - 3] === 'X')) {
            $cp = paymos_parse_hex_slice($text, $idx - 2, 2);
            if ($cp >= 0 && ($cp <= 0x1F || $cp === 0x7F)) {
                return true;
            }
        }
        if ($idx >= 6 && $text[$idx - 6] === '\\' && ($text[$idx - 5] === 'u' || $text[$idx - 5] === 'U')) {
            $cp = paymos_parse_hex_slice($text, $idx - 4, 4);
            if ($cp >= 0 && ($cp <= 0x1F || $cp === 0x7F)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Perform one O(N) packed-offset escape decode pass (%XX, \xXX, \uXXXX, \u{...}, \/, and control escapes \n/\r/\t/\b/\f/\v/\0).
     *
     * @param array{text: string, starts: ?string, ends: ?string, base_offset: int} $state
     * @return array{state: array{text: string, starts: string, ends: string, base_offset: int}, changed: bool}
     */
    function paymos_decode_one_pass(array $state): array
    {
        $text = $state['text'];
        $startsBin = $state['starts'];
        $endsBin = $state['ends'];
        $baseOffset = $state['base_offset'];
        $len = strlen($text);

        $out = '';
        $outStarts = '';
        $outEnds = '';
        $changed = false;
        $i = 0;

        while ($i < $len) {
            $ch = $text[$i];

            if ($ch === '\\') {
                $j = $i;
                while ($j < $len && $text[$j] === '\\') {
                    $j++;
                }

                if ($j < $len) {
                    $next = $text[$j];
                    $runLen = $j - $i;
                    $decodedChar = null;
                    $escapeEnd = -1;

                    if ($next === '/') {
                        $decodedChar = '/';
                        $escapeEnd = $j;
                    } elseif (($runLen % 2) === 1 && in_array($next, ['n', 'r', 't', 'b', 'f', 'v', '0'], true)) {
                        $decodedChar = ' ';
                        $escapeEnd = $j;
                    } elseif (($next === 'x' || $next === 'X') && $j + 2 < $len) {
                        $cp = paymos_parse_hex_slice($text, $j + 1, 2);
                        if ($cp >= 0x20 && $cp <= 0x7E) {
                            $decodedChar = chr($cp);
                            $escapeEnd = $j + 2;
                        } elseif ($cp >= 0x00 && ($cp <= 0x1F || $cp === 0x7F)) {
                            $decodedChar = ' ';
                            $escapeEnd = $j + 2;
                        }
                    } elseif (($next === 'u' || $next === 'U') && $j + 2 < $len && $text[$j + 1] === '{') {
                        $closeIdx = -1;
                        $limit = min($len - 1, $j + 8);
                        for ($k = $j + 2; $k <= $limit; $k++) {
                            if ($text[$k] === '}') {
                                $closeIdx = $k;
                                break;
                            }
                        }
                        $hexLen = $closeIdx - ($j + 2);
                        if ($closeIdx !== -1 && $hexLen >= 1 && $hexLen <= 6) {
                            $cp = paymos_parse_hex_slice($text, $j + 2, $hexLen);
                            if ($cp >= 0x20 && $cp <= 0x7E) {
                                $decodedChar = chr($cp);
                                $escapeEnd = $closeIdx;
                            } elseif ($cp >= 0x00 && ($cp <= 0x1F || $cp === 0x7F)) {
                                $decodedChar = ' ';
                                $escapeEnd = $closeIdx;
                            }
                        }
                    } elseif (($next === 'u' || $next === 'U') && $j + 4 < $len) {
                        $cp = paymos_parse_hex_slice($text, $j + 1, 4);
                        if ($cp >= 0x20 && $cp <= 0x7E) {
                            $decodedChar = chr($cp);
                            $escapeEnd = $j + 4;
                        } elseif ($cp >= 0x00 && ($cp <= 0x1F || $cp === 0x7F)) {
                            $decodedChar = ' ';
                            $escapeEnd = $j + 4;
                        }
                    }

                    if ($decodedChar !== null) {
                        $out .= $decodedChar;
                        if ($startsBin !== null && $endsBin !== null) {
                            $outStarts .= substr($startsBin, $i * 4, 4);
                            $outEnds .= substr($endsBin, $escapeEnd * 4, 4);
                        } else {
                            $outStarts .= pack('N', $baseOffset + $i);
                            $outEnds .= pack('N', $baseOffset + $escapeEnd + 1);
                        }
                        $changed = true;
                        $i = $escapeEnd + 1;
                        continue;
                    }
                }

                $bsLen = $j - $i;
                $out .= substr($text, $i, $bsLen);
                if ($startsBin !== null && $endsBin !== null) {
                    $outStarts .= substr($startsBin, $i * 4, $bsLen * 4);
                    $outEnds .= substr($endsBin, $i * 4, $bsLen * 4);
                } else {
                    for ($k = $i; $k < $j; $k++) {
                        $outStarts .= pack('N', $baseOffset + $k);
                        $outEnds .= pack('N', $baseOffset + $k + 1);
                    }
                }
                $i = $j;
                continue;
            }

            if ($ch === '%' && $i + 2 < $len) {
                $cp = paymos_parse_hex_slice($text, $i + 1, 2);
                if ($cp >= 0x20 && $cp <= 0x7E) {
                    $out .= chr($cp);
                    if ($startsBin !== null && $endsBin !== null) {
                        $outStarts .= substr($startsBin, $i * 4, 4);
                        $outEnds .= substr($endsBin, ($i + 2) * 4, 4);
                    } else {
                        $outStarts .= pack('N', $baseOffset + $i);
                        $outEnds .= pack('N', $baseOffset + $i + 3);
                    }
                    $changed = true;
                    $i += 3;
                    continue;
                }
                if ($cp >= 0x00 && ($cp <= 0x1F || $cp === 0x7F)) {
                    $out .= ' ';
                    if ($startsBin !== null && $endsBin !== null) {
                        $outStarts .= substr($startsBin, $i * 4, 4);
                        $outEnds .= substr($endsBin, ($i + 2) * 4, 4);
                    } else {
                        $outStarts .= pack('N', $baseOffset + $i);
                        $outEnds .= pack('N', $baseOffset + $i + 3);
                    }
                    $changed = true;
                    $i += 3;
                    continue;
                }
            }

            $runStart = $i;
            $i++;
            while ($i < $len && $text[$i] !== '\\' && $text[$i] !== '%') {
                $i++;
            }
            $runLen = $i - $runStart;
            $out .= substr($text, $runStart, $runLen);
            if ($startsBin !== null && $endsBin !== null) {
                $outStarts .= substr($startsBin, $runStart * 4, $runLen * 4);
                $outEnds .= substr($endsBin, $runStart * 4, $runLen * 4);
            } else {
                for ($k = $runStart; $k < $i; $k++) {
                    $outStarts .= pack('N', $baseOffset + $k);
                    $outEnds .= pack('N', $baseOffset + $k + 1);
                }
            }
        }

        return [
            'state' => [
                'text' => $out,
                'starts' => $outStarts,
                'ends' => $outEnds,
                'base_offset' => 0,
            ],
            'changed' => $changed,
        ];
    }

    /**
     * Append a detected span `[offset, endOffset]` mapped through packed binary offset tables into `$spans`.
     *
     * @param list<array{0: int, 1: int}> $spans
     */
    function paymos_push_mapped_span(
        int $offset,
        int $endOffset,
        ?string $startsBin,
        ?string $endsBin,
        int $baseOffset,
        array &$spans
    ): void {
        if ($endOffset < $offset) {
            return;
        }
        $spanStart = $startsBin !== null ? paymos_u32_at($startsBin, $offset) : ($baseOffset + $offset);
        $spanEnd = $endsBin !== null ? paymos_u32_at($endsBin, $endOffset) : ($baseOffset + $endOffset + 1);
        if ($spanEnd > $spanStart && $spanStart >= 0) {
            $spans[] = [$spanStart, $spanEnd];
        }
    }

    /**
     * Collect all substring match spans in O(N) using strpos().
     *
     * @param list<array{0: int, 1: int}> $spans
     */
    function paymos_collect_substring_spans(
        string $haystack,
        string $needle,
        bool $caseInsensitive,
        ?string $startsBin,
        ?string $endsBin,
        int $baseOffset,
        array &$spans
    ): void {
        $needleLen = strlen($needle);
        $hayLen = strlen($haystack);
        if ($needleLen === 0 || $needleLen > $hayLen) {
            return;
        }

        $searchHay = $caseInsensitive ? strtolower($haystack) : $haystack;
        $searchNeedle = $caseInsensitive ? strtolower($needle) : $needle;
        $pos = 0;

        while ($pos <= $hayLen - $needleLen) {
            $idx = strpos($searchHay, $searchNeedle, $pos);
            if ($idx === false) {
                break;
            }
            paymos_push_mapped_span($idx, $idx + $needleLen - 1, $startsBin, $endsBin, $baseOffset, $spans);
            $pos = $idx + $needleLen;
        }
    }

    /**
     * Check whether `$text` immediately before `$offset` ends with an auth scheme keyword (case-insensitive).
     */
    function paymos_preceded_by_auth_scheme(string $text, int $offset): bool
    {
        foreach (['hmac-sha256', 'bearer', 'basic', 'token'] as $scheme) {
            $sLen = strlen($scheme);
            if ($offset >= $sLen && strtolower(substr($text, $offset - $sLen, $sLen)) === $scheme) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scan auth scheme tokens (`HMAC-SHA256`, `Bearer`, `Basic`, `Token`) in strict O(N) time.
     * Supports `[ \t=+:]` separators, quotes / JSON-escaped quotes, repeated/adjacent schemes,
     * and skips unquoted RFC 9110 HTTP challenge attributes (`Basic realm="Paymos"`).
     *
     * @param list<array{0: int, 1: int}> $spans
     * @return bool False only if PCRE fails (caller fails closed).
     */
    function paymos_collect_auth_spans(
        string $text,
        ?string $startsBin,
        ?string $endsBin,
        int $baseOffset,
        array &$spans
    ): bool {
        $count = preg_match_all('/HMAC-SHA256|Bearer|Basic|Token/i', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($count === false) {
            return false;
        }
        if ($count === 0) {
            return true;
        }

        $len = strlen($text);
        foreach ($matches[0] as $match) {
            $scheme = $match[0];
            $offset = $match[1];
            $schemeLen = strlen($scheme);

            if (!paymos_is_secret_start_boundary($text, $offset) && !paymos_preceded_by_auth_scheme($text, $offset)) {
                continue;
            }

            $pos = $offset + $schemeLen;

            // Handle quoted repeated scheme names such as: Bearer "Bearer" REALTOKEN99
            if ($offset > 0 && ($text[$offset - 1] === '"' || $text[$offset - 1] === "'")) {
                $openQuote = $text[$offset - 1];
                if ($offset >= 2 && $text[$offset - 2] === '\\') {
                    if ($pos + 1 < $len && $text[$pos] === '\\' && $text[$pos + 1] === $openQuote) {
                        $pos += 2;
                    }
                } elseif ($pos < $len && $text[$pos] === $openQuote) {
                    $pos++;
                }
            }

            // Require 1+ separator characters from [ \t=+:] (also handles empty quoted tokens like: Bearer "" REALTOKEN99)
            $emptyQuoteRetries = 0;
            while (true) {
                $sepStart = $pos;
                $hasNonWsSep = false;
                while ($pos < $len) {
                    $c = $text[$pos];
                    if ($c === ' ' || $c === "\t") {
                        $pos++;
                    } elseif ($c === '=' || $c === '+' || $c === ':') {
                        $hasNonWsSep = true;
                        $pos++;
                    } else {
                        break;
                    }
                }
                if ($pos === $sepStart || $pos >= $len) {
                    break;
                }

                // Optional opening quote (" or ' or \" or \')
                $quoteChar = '';
                $escapedQuote = false;
                if ($text[$pos] === '\\' && $pos + 1 < $len && ($text[$pos + 1] === '"' || $text[$pos + 1] === "'")) {
                    $quoteChar = $text[$pos + 1];
                    $escapedQuote = true;
                    $pos += 2;
                } elseif ($text[$pos] === '"' || $text[$pos] === "'") {
                    $quoteChar = $text[$pos];
                    $pos++;
                }

                $tokStart = $pos;
                while ($pos < $len) {
                    $c = $text[$pos];
                    $ord = ord($c);
                    if ($ord <= 0x20 || $ord >= 0x7F) {
                        break;
                    }
                    if ($c === ',' || $c === '}' || $c === ']' || $c === ';') {
                        break;
                    }
                    if ($quoteChar !== '') {
                        if ($escapedQuote && $c === '\\' && $pos + 1 < $len && $text[$pos + 1] === $quoteChar) {
                            break;
                        }
                        if (!$escapedQuote && $c === $quoteChar) {
                            break;
                        }
                        if ($c === '\\') {
                            $escAdv = paymos_quoted_escape_len($text, $pos, $len);
                            if ($escAdv > 0) {
                                $pos += $escAdv;
                                continue;
                            }
                            break;
                        }
                    } elseif ($c === '"' || $c === "'" || $c === '\\') {
                        break;
                    }
                    $pos++;
                }

                $tokLen = $pos - $tokStart;
                if ($tokLen === 0) {
                    if ($quoteChar !== '' && $emptyQuoteRetries < 4) {
                        if ($escapedQuote && $pos + 1 < $len && $text[$pos] === '\\' && $text[$pos + 1] === $quoteChar) {
                            $pos += 2;
                            $emptyQuoteRetries++;
                            continue;
                        }
                        if (!$escapedQuote && $pos < $len && $text[$pos] === $quoteChar) {
                            $pos++;
                            $emptyQuoteRetries++;
                            continue;
                        }
                    }
                    break;
                }

                $tok = substr($text, $tokStart, $tokLen);
                if ($tok === '[REDACTED]') {
                    break;
                }

                // Skip RFC 9110 HTTP challenge attributes ONLY when whitespace-separated and quoted (e.g., Basic realm="Paymos")
                if (!$hasNonWsSep
                    && $quoteChar === ''
                    && $pos < $len
                    && $text[$pos] === '"'
                    && preg_match('/\A(?:realm|error|error_description|error_uri|scope|charset|qop|nonce|opaque|algorithm|stale|domain)=\z/i', $tok) === 1
                ) {
                    break;
                }

                paymos_push_mapped_span($tokStart, $pos - 1, $startsBin, $endsBin, $baseOffset, $spans);
                break;
            }
        }

        return true;
    }

    /**
     * Return length of a recognized escape sequence inside a quoted auth token (`\uXXXX`, `\u{...}`, `\xXX`, `\\`, `\"`, `\'`, `\/`), or 0.
     */
    function paymos_quoted_escape_len(string $text, int $pos, int $len): int
    {
        if ($pos + 1 >= $len || $text[$pos] !== '\\') {
            return 0;
        }
        $next = $text[$pos + 1];
        if ($next === '\\' || $next === '"' || $next === "'" || $next === '/') {
            return 2;
        }
        if (($next === 'x' || $next === 'X') && $pos + 3 < $len && ctype_xdigit(substr($text, $pos + 2, 2))) {
            return 4;
        }
        if (($next === 'u' || $next === 'U') && $pos + 3 < $len && $text[$pos + 2] === '{') {
            $limit = min($len - 1, $pos + 9);
            for ($k = $pos + 3; $k <= $limit; $k++) {
                if ($text[$k] === '}') {
                    $hexLen = $k - ($pos + 3);
                    if ($hexLen >= 1 && $hexLen <= 6 && ctype_xdigit(substr($text, $pos + 3, $hexLen))) {
                        return $k - $pos + 1;
                    }
                    return 0;
                }
            }
            return 0;
        }
        if (($next === 'u' || $next === 'U') && $pos + 5 < $len && ctype_xdigit(substr($text, $pos + 2, 4))) {
            return 6;
        }

        return 0;
    }

    /**
     * Collect secret/auth/signature redaction spans on a single state in linear time.
     *
     * @param list<string> $sortedSecrets
     * @param list<array{0: int, 1: int}> $spans
     * @return bool False only if PCRE encounters an error (caller fails closed).
     */
    function paymos_collect_redaction_spans(
        string $text,
        ?string $startsBin,
        ?string $endsBin,
        int $baseOffset,
        array $sortedSecrets,
        array &$spans
    ): bool {
        foreach ($sortedSecrets as $secret) {
            paymos_collect_substring_spans($text, $secret, false, $startsBin, $endsBin, $baseOffset, $spans);
            if (str_contains($secret, '/')) {
                paymos_collect_substring_spans($text, str_replace('/', '\\/', $secret), false, $startsBin, $endsBin, $baseOffset, $spans);
            }
            $urlEncoded = rawurlencode($secret);
            if ($urlEncoded !== $secret) {
                paymos_collect_substring_spans($text, $urlEncoded, true, $startsBin, $endsBin, $baseOffset, $spans);
            }
            if (strlen($secret) >= 8) {
                paymos_collect_substring_spans($text, base64_encode($secret), false, $startsBin, $endsBin, $baseOffset, $spans);
            }
        }

        if (!paymos_collect_auth_spans($text, $startsBin, $endsBin, $baseOffset, $spans)) {
            return false;
        }

        // X-Webhook-Signature header values (raw header or JSON-keyed)
        $whHeaderCount = preg_match_all(
            '/(?<![A-Za-z0-9_-])X-Webhook-Signature(?:\\\\?["\'])?[ \t]*[:=]+[ \t]*(?:\\\\?["\'])?([^\r\n"\'\\\\]{1,512})/i',
            $text,
            $whHeaderMatches,
            PREG_OFFSET_CAPTURE,
        );
        if ($whHeaderCount === false) {
            return false;
        }
        if ($whHeaderCount > 0) {
            foreach ($whHeaderMatches[1] as $match) {
                $val = $match[0];
                $offset = $match[1];
                if ($val !== '[REDACTED]') {
                    paymos_push_mapped_span($offset, $offset + strlen($val) - 1, $startsBin, $endsBin, $baseOffset, $spans);
                }
            }
        }

        // Full t=...,v1=... signature strings
        $whValCount = preg_match_all(
            '/(?<![A-Za-z0-9_])t[=:]+[0-9]{1,19}(?:,[ \t]*v[1-9][0-9]*[=:]+(?:\\\\?["\'])?[0-9a-f]{16,128}(?:\\\\?["\'])?)+/i',
            $text,
            $whValMatches,
            PREG_OFFSET_CAPTURE,
        );
        if ($whValCount === false) {
            return false;
        }
        if ($whValCount > 0) {
            foreach ($whValMatches[0] as $match) {
                $val = $match[0];
                $offset = $match[1];
                paymos_push_mapped_span($offset, $offset + strlen($val) - 1, $startsBin, $endsBin, $baseOffset, $spans);
            }
        }

        // Standalone or JSON-keyed v1=<hex> / v1 = <hex> / {"v1": "<hex>"} / v1= "  <hex>" signature fragments
        $v1Count = preg_match_all(
            '/(?<![A-Za-z0-9_])v[1-9][0-9]*(?:\\\\?["\'])?[ \t]*[=:]+[ \t]*(?:\\\\?["\'])?[ \t]*([0-9a-f]{16,128})(?![0-9a-fA-F_])/i',
            $text,
            $v1Matches,
            PREG_OFFSET_CAPTURE,
        );
        if ($v1Count === false) {
            return false;
        }
        if ($v1Count > 0) {
            foreach ($v1Matches[1] as $match) {
                $val = $match[0];
                $offset = $match[1];
                paymos_push_mapped_span($offset, $offset + strlen($val) - 1, $startsBin, $endsBin, $baseOffset, $spans);
            }
        }

        // Paymos prefixed tokens (sk_*, pk_*, rk_*, rs_*, whsec_*, wgt_*) supporting full printable ASCII (incl. $ and :sig),
        // while keeping already-masked public keys (pk_live_****cdef / pk_test_****cdef) unredacted.
        $tokenCount = preg_match_all(
            '/(?:(?:pk|rk|sk|rs)_(?:live|test)_|whsec_|wgt_)[^\s,"\'}\];\\\\<>]+/i',
            $text,
            $tokenMatches,
            PREG_OFFSET_CAPTURE,
        );
        if ($tokenCount === false) {
            return false;
        }
        if ($tokenCount > 0) {
            foreach ($tokenMatches[0] as $match) {
                $val = $match[0];
                $offset = $match[1];
                if (!paymos_is_secret_start_boundary($text, $offset)) {
                    continue;
                }
                if (preg_match('/\Apk_(?:live|test)_\*{4}[A-Za-z0-9_-]{0,4}[).]*\z/', $val) === 1) {
                    continue;
                }
                paymos_push_mapped_span($offset, $offset + strlen($val) - 1, $startsBin, $endsBin, $baseOffset, $spans);
            }
        }

        // Embedded URL userinfo credentials
        $urlUserCount = preg_match_all(
            '/https?:\/\/([^\/\s@:]+:[^\/\s@]+)@/i',
            $text,
            $urlUserMatches,
            PREG_OFFSET_CAPTURE,
        );
        if ($urlUserCount === false) {
            return false;
        }
        if ($urlUserCount > 0) {
            foreach ($urlUserMatches[1] as $match) {
                $val = $match[0];
                $offset = $match[1];
                paymos_push_mapped_span($offset, $offset + strlen($val) - 1, $startsBin, $endsBin, $baseOffset, $spans);
            }
        }

        return true;
    }

    /**
     * Collect spans across up to 4 escape-decoded passes of `$text` (excluding pass 0, which the caller already scanned).
     *
     * @param list<string> $sortedSecrets
     * @param list<array{0: int, 1: int}> $spans
     * @return bool False only on PCRE error.
     */
    function paymos_scan_decodes_only(
        string $text,
        ?string $startsBin,
        ?string $endsBin,
        int $baseOffset,
        array $sortedSecrets,
        array &$spans
    ): bool {
        if (!str_contains($text, '\\') && !str_contains($text, '%')) {
            return true;
        }

        $current = [
            'text' => $text,
            'starts' => $startsBin,
            'ends' => $endsBin,
            'base_offset' => $baseOffset,
        ];

        for ($pass = 0; $pass < 4; $pass++) {
            $decoded = paymos_decode_one_pass($current);
            if (!$decoded['changed']) {
                break;
            }
            $current = $decoded['state'];
            if (!paymos_collect_redaction_spans(
                $current['text'],
                $current['starts'],
                $current['ends'],
                0,
                $sortedSecrets,
                $spans,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Scan escape-bearing regions of `$clean` using safe-boundary cluster windows (bounded RAM, zero seam splits).
     *
     * @param list<string> $sortedSecrets
     * @param list<array{0: int, 1: int}> $cleanSpans
     * @return bool False only on PCRE error.
     */
    function paymos_scan_decode_clusters(
        string $clean,
        array $sortedSecrets,
        int $maxSecretLen,
        array &$cleanSpans
    ): bool {
        if (!str_contains($clean, '\\') && !str_contains($clean, '%')) {
            return true;
        }

        $cleanLen = strlen($clean);
        if ($cleanLen <= 65536) {
            return paymos_scan_decodes_only($clean, null, null, 0, $sortedSecrets, $cleanSpans);
        }

        $minLeadContext = max(512, min(8192, $maxSecretLen * 4));
        $maxWindowBytes = 131072;
        $scanPos = 0;

        while ($scanPos < $cleanLen) {
            $skip = strcspn($clean, '\\%', $scanPos);
            $escPos = $scanPos + $skip;
            if ($escPos >= $cleanLen) {
                break;
            }

            // Expand window backward to a safe boundary outside contiguous tokens, escapes, and long auth separators
            $winStart = max(0, $escPos - $minLeadContext);
            $backLimit = max(0, $escPos - 16384);
            while ($winStart > $backLimit) {
                $prevCh = $clean[$winStart - 1];
                $isDelim = $prevCh === ',' || $prevCh === '}' || $prevCh === ']' || $prevCh === ';';
                if ($isDelim) {
                    break;
                }
                $isWsOrSep = $prevCh === ' ' || $prevCh === "\t" || $prevCh === '=' || $prevCh === '+' || $prevCh === ':';
                if ($isWsOrSep) {
                    // Walk past contiguous [ \t=+:] separator plus one preceding word (e.g. Bearer + 2100 spaces + %52...)
                    $sepBack = $winStart - 1;
                    while ($sepBack > $backLimit) {
                        $sc = $clean[$sepBack - 1];
                        if ($sc !== ' ' && $sc !== "\t" && $sc !== '=' && $sc !== '+' && $sc !== ':') {
                            break;
                        }
                        $sepBack--;
                    }
                    $wordBack = $sepBack;
                    while ($wordBack > $backLimit && paymos_is_word_byte(ord($clean[$wordBack - 1]))) {
                        $wordBack--;
                    }
                    $winStart = $wordBack;
                    break;
                }
                $winStart--;
            }

            // Expand window forward past contiguous escape / token clusters without splitting runs
            $winEnd = min($cleanLen, $escPos + 4096);
            $hardEnd = min($cleanLen, $winStart + $maxWindowBytes);
            while ($winEnd < $hardEnd) {
                // Consume any contiguous non-delimiter token / backslash / percent run at $winEnd
                while ($winEnd < $hardEnd) {
                    $c = $clean[$winEnd];
                    if ($c === ' ' || $c === "\t" || $c === ',' || $c === '}' || $c === ']' || $c === ';') {
                        break;
                    }
                    $winEnd++;
                }
                if ($winEnd >= $hardEnd) {
                    break;
                }
                // Merge nearby escape clusters within 2048 bytes into the same window
                $nextSkip = strcspn($clean, '\\%', $winEnd);
                if ($nextSkip <= 2048 && ($winEnd + $nextSkip) < $hardEnd) {
                    $winEnd = min($hardEnd, $winEnd + $nextSkip + 1024);
                    continue;
                }
                break;
            }

            $slice = substr($clean, $winStart, $winEnd - $winStart);
            if (!paymos_scan_decodes_only($slice, null, null, $winStart, $sortedSecrets, $cleanSpans)) {
                return false;
            }

            if ($winEnd >= $cleanLen) {
                break;
            }
            $nextPos = $winEnd - min(2048, $minLeadContext);
            $scanPos = $nextPos > $escPos ? $nextPos : ($escPos + 1);
        }

        return true;
    }

    /**
     * Build cached Shift-Or bitmask NFA tables for all 15 fixed Paymos secret/auth/webhook prefixes.
     *
     * @return array{
     *     keywords: list<string>,
     *     lengths: list<int>,
     *     accept_bits: list<int>,
     *     char_masks: list<array<int, int>>
     * }
     */
    function paymos_nfa_tables(): array
    {
        /** @var array{keywords: list<string>, lengths: list<int>, accept_bits: list<int>, char_masks: list<array<int, int>>}|null $cached */
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $keywords = [
            // 0..9: Paymos prefixed tokens
            'pk_live_',
            'pk_test_',
            'rk_live_',
            'rk_test_',
            'sk_live_',
            'sk_test_',
            'rs_live_',
            'rs_test_',
            'whsec_',
            'wgt_',
            // 10..13: Auth schemes
            'hmac-sha256',
            'bearer',
            'basic',
            'token',
            // 14: Webhook v1 prefix
            'v1',
        ];

        $lengths = [];
        $acceptBits = [];
        $charMasks = [];

        foreach ($keywords as $idx => $kw) {
            $kwLen = strlen($kw);
            $lengths[$idx] = $kwLen;
            $acceptBits[$idx] = 1 << ($kwLen - 1);
            $map = [];
            for ($b = 0; $b < $kwLen; $b++) {
                $ord = ord($kw[$b]);
                $map[$ord] = ($map[$ord] ?? 0) | (1 << $b);
            }
            $charMasks[$idx] = $map;
        }

        $cached = [
            'keywords' => $keywords,
            'lengths' => $lengths,
            'accept_bits' => $acceptBits,
            'char_masks' => $charMasks,
        ];

        return $cached;
    }

    /**
     * Advance all 15 Shift-Or NFA states by one byte (mandatory when `$optional === false`, optional `mask |= adv` when `$optional === true`).
     *
     * @param array<int, int> $masks
     * @param array<int, array<int, int>> $starts
     * @param array{keywords: list<string>, lengths: list<int>, accept_bits: list<int>, char_masks: list<array<int, int>>} $tables
     * @return list<array{0: int, 1: int}> Accepted pairs `[$keywordIdx, $matchRawStart]`.
     */
    function paymos_nfa_feed_byte(
        int $byteOrd,
        int $rawPos,
        bool $allowSeed,
        bool $allowAuthSeed,
        bool $optional,
        array &$masks,
        array &$starts,
        array $tables
    ): array {
        $lower = ($byteOrd >= 0x41 && $byteOrd <= 0x5A) ? ($byteOrd + 32) : $byteOrd;
        $charMasks = $tables['char_masks'];
        $lengths = $tables['lengths'];
        $acceptBits = $tables['accept_bits'];
        $accepted = [];

        for ($k = 0; $k < 15; $k++) {
            $oldMask = $masks[$k];
            $cm = $charMasks[$k][$lower] ?? 0;
            if ($cm === 0) {
                if (!$optional) {
                    $masks[$k] = 0;
                }
                continue;
            }

            $seed = ($allowSeed || ($k >= 10 && $k <= 13 && $allowAuthSeed)) ? 1 : 0;
            if ($oldMask === 0 && $seed === 0) {
                continue;
            }

            $advMask = (($oldMask << 1) | $seed) & $cm;
            if ($advMask === 0) {
                if (!$optional) {
                    $masks[$k] = 0;
                }
                continue;
            }

            $kwLen = $lengths[$k];
            for ($b = $kwLen - 1; $b >= 0; $b--) {
                $bit = 1 << $b;
                if (($advMask & $bit) !== 0) {
                    $candStart = $b === 0 ? $rawPos : $starts[$k][$b - 1];
                    if ($optional && (($oldMask & $bit) !== 0)) {
                        if ($candStart < $starts[$k][$b]) {
                            $starts[$k][$b] = $candStart;
                        }
                    } else {
                        $starts[$k][$b] = $candStart;
                    }
                }
            }

            $masks[$k] = $optional ? ($oldMask | $advMask) : $advMask;

            if (($advMask & $acceptBits[$k]) !== 0) {
                $accepted[] = [$k, $starts[$k][$kwLen - 1]];
            }
        }

        return $accepted;
    }

    /**
     * Flush an active NFA secret-prefix tail into `$rawSpans` (preserving masked `pk_*` keys).
     *
     * @param array{
     *     in_secret: bool,
     *     secret_start: int,
     *     secret_end: int,
     *     secret_has_tail: bool,
     *     secret_is_pk: bool,
     *     secret_tail_buf: string,
     *     auth_state: int,
     *     auth_scheme_quote: string,
     *     auth_scheme_esc_quote: bool,
     *     auth_has_non_ws_sep: bool,
     *     auth_quote: string,
     *     auth_esc_quote: bool,
     *     auth_empty_retries: int,
     *     auth_tok_start: int,
     *     auth_tok_end: int,
     *     auth_tok_buf: string,
     *     v1_state: int,
     *     v1_hex_count: int,
     *     v1_start: int,
     *     v1_end: int,
     *     prev_auth_accept: bool
     * } $st
     * @param list<array{0: int, 1: int}> $rawSpans
     */
    function paymos_nfa_flush_secret(array &$st, array &$rawSpans): void
    {
        if ($st['in_secret'] && $st['secret_has_tail'] && $st['secret_end'] > $st['secret_start']) {
            $isMaskedPk = $st['secret_is_pk']
                && preg_match('/\A\*{4}[A-Za-z0-9_-]{0,4}[).]*\z/', $st['secret_tail_buf']) === 1;
            if (!$isMaskedPk) {
                $rawSpans[] = [$st['secret_start'], $st['secret_end']];
            }
        }
        $st['in_secret'] = false;
        $st['secret_start'] = -1;
        $st['secret_end'] = -1;
        $st['secret_has_tail'] = false;
        $st['secret_is_pk'] = false;
        $st['secret_tail_buf'] = '';
    }

    /**
     * Flush an active NFA auth-scheme token into `$rawSpans` (skipping quoted whitespace-separated RFC 9110 challenge attributes).
     *
     * @param array{
     *     in_secret: bool,
     *     secret_start: int,
     *     secret_end: int,
     *     secret_has_tail: bool,
     *     secret_is_pk: bool,
     *     secret_tail_buf: string,
     *     auth_state: int,
     *     auth_scheme_quote: string,
     *     auth_scheme_esc_quote: bool,
     *     auth_has_non_ws_sep: bool,
     *     auth_quote: string,
     *     auth_esc_quote: bool,
     *     auth_empty_retries: int,
     *     auth_tok_start: int,
     *     auth_tok_end: int,
     *     auth_tok_buf: string,
     *     v1_state: int,
     *     v1_hex_count: int,
     *     v1_start: int,
     *     v1_end: int,
     *     prev_auth_accept: bool
     * } $st
     * @param list<array{0: int, 1: int}> $rawSpans
     */
    function paymos_nfa_flush_auth(array &$st, string $stopChar, array &$rawSpans): void
    {
        if ($st['auth_state'] === 3
            && $st['auth_tok_start'] >= 0
            && $st['auth_tok_end'] > $st['auth_tok_start']
            && $st['auth_tok_buf'] !== '[REDACTED]'
        ) {
            $isChallenge = !$st['auth_has_non_ws_sep']
                && $st['auth_quote'] === ''
                && $stopChar === '"'
                && preg_match('/\A(?:realm|error|error_description|error_uri|scope|charset|qop|nonce|opaque|algorithm|stale|domain)=\z/i', $st['auth_tok_buf']) === 1;
            if (!$isChallenge) {
                $rawSpans[] = [$st['auth_tok_start'], $st['auth_tok_end']];
            }
        }
        $st['auth_tok_start'] = -1;
        $st['auth_tok_end'] = -1;
        $st['auth_tok_buf'] = '';
    }

    /**
     * Flush an active NFA `v1` hex signature tail into `$rawSpans`.
     *
     * @param array{
     *     in_secret: bool,
     *     secret_start: int,
     *     secret_end: int,
     *     secret_has_tail: bool,
     *     secret_is_pk: bool,
     *     secret_tail_buf: string,
     *     auth_state: int,
     *     auth_scheme_quote: string,
     *     auth_scheme_esc_quote: bool,
     *     auth_has_non_ws_sep: bool,
     *     auth_quote: string,
     *     auth_esc_quote: bool,
     *     auth_empty_retries: int,
     *     auth_tok_start: int,
     *     auth_tok_end: int,
     *     auth_tok_buf: string,
     *     v1_state: int,
     *     v1_hex_count: int,
     *     v1_start: int,
     *     v1_end: int,
     *     prev_auth_accept: bool
     * } $st
     * @param list<array{0: int, 1: int}> $rawSpans
     */
    function paymos_nfa_flush_v1(array &$st, int $stopByteOrd, array &$rawSpans): void
    {
        if ($st['v1_state'] === 3
            && $st['v1_hex_count'] >= 16
            && $st['v1_hex_count'] <= 128
            && $st['v1_start'] >= 0
            && $st['v1_end'] > $st['v1_start']
        ) {
            $badFollow = $stopByteOrd === 0x5F
                || ($stopByteOrd >= 0x30 && $stopByteOrd <= 0x39)
                || ($stopByteOrd >= 0x41 && $stopByteOrd <= 0x46)
                || ($stopByteOrd >= 0x61 && $stopByteOrd <= 0x66);
            if (!$badFollow) {
                $rawSpans[] = [$st['v1_start'], $st['v1_end']];
            }
        }
        $st['v1_state'] = 0;
        $st['v1_hex_count'] = 0;
        $st['v1_start'] = -1;
        $st['v1_end'] = -1;
    }

    /**
     * Transition NFA tail state machines upon keyword accept events.
     *
     * @param array{
     *     in_secret: bool,
     *     secret_start: int,
     *     secret_end: int,
     *     secret_has_tail: bool,
     *     secret_is_pk: bool,
     *     secret_tail_buf: string,
     *     auth_state: int,
     *     auth_scheme_quote: string,
     *     auth_scheme_esc_quote: bool,
     *     auth_has_non_ws_sep: bool,
     *     auth_quote: string,
     *     auth_esc_quote: bool,
     *     auth_empty_retries: int,
     *     auth_tok_start: int,
     *     auth_tok_end: int,
     *     auth_tok_buf: string,
     *     v1_state: int,
     *     v1_hex_count: int,
     *     v1_start: int,
     *     v1_end: int,
     *     prev_auth_accept: bool
     * } $st
     * @param list<array{0: int, 1: int}> $accepted
     * @param list<array{0: int, 1: int}> $rawSpans
     */
    function paymos_nfa_handle_accepted(array &$st, array $accepted, int $nextPos, string $rawStr, array &$rawSpans): void
    {
        foreach ($accepted as [$kwIdx, $matchStart]) {
            if ($kwIdx <= 9) {
                if (!$st['in_secret']) {
                    $st['in_secret'] = true;
                    $st['secret_start'] = $matchStart;
                    $st['secret_end'] = $nextPos;
                    $st['secret_has_tail'] = false;
                    $st['secret_is_pk'] = ($kwIdx === 0 || $kwIdx === 1);
                    $st['secret_tail_buf'] = '';
                } else {
                    $st['secret_end'] = $nextPos;
                }
            } elseif ($kwIdx <= 13) {
                $st['prev_auth_accept'] = true;
                if ($st['auth_state'] === 3 && $st['auth_tok_start'] >= 0 && $st['auth_tok_end'] > $st['auth_tok_start']) {
                    paymos_nfa_flush_auth($st, '', $rawSpans);
                }
                if ($st['auth_state'] === 0 || $st['auth_state'] === 3) {
                    $st['auth_state'] = 1;
                    $st['auth_has_non_ws_sep'] = false;
                    $st['auth_quote'] = '';
                    $st['auth_esc_quote'] = false;
                    $st['auth_empty_retries'] = 0;
                    $st['auth_scheme_quote'] = '';
                    $st['auth_scheme_esc_quote'] = false;
                    if ($matchStart > 0 && ($rawStr[$matchStart - 1] === '"' || $rawStr[$matchStart - 1] === "'")) {
                        $st['auth_scheme_quote'] = $rawStr[$matchStart - 1];
                        $st['auth_scheme_esc_quote'] = $matchStart >= 2 && $rawStr[$matchStart - 2] === '\\';
                    }
                }
            } elseif ($kwIdx === 14 && $st['v1_state'] === 0) {
                $st['v1_state'] = 1;
                $st['v1_hex_count'] = 0;
                $st['v1_start'] = -1;
                $st['v1_end'] = -1;
            }
        }
    }

    /**
     * Single-pass O(N) / O(1)-RAM optional-CSI Shift-Or bitmask NFA over raw input containing ESC/C1 bytes.
     * - Normal bytes must match verbatim; SGR (`m`), OSC, and DCS/SOS/PM/APC are skipped transparently.
     * - Any non-SGR CSI final byte (and param bytes), nF ESC final byte, or 2-byte ESC second byte may either advance a keyword state or be skipped as ANSI noise.
     * - Captures secret tails, auth tokens, and `v1` hex signatures in the exact same single forward pass (zero lookahead, zero windowing).
     *
     * @param list<array{0: int, 1: int}> $rawSpans
     */
    function paymos_scan_raw_esc_nfa(string $raw, array &$rawSpans): void
    {
        $len = strlen($raw);
        if ($len === 0) {
            return;
        }

        $tables = paymos_nfa_tables();
        /** @var array<int, int> $masks */
        $masks = array_fill(0, 15, 0);
        /** @var array<int, array<int, int>> $starts */
        $starts = [];
        for ($k = 0; $k < 15; $k++) {
            $starts[$k] = array_fill(0, $tables['lengths'][$k], 0);
        }

        $atBoundary = true;
        $st = [
            'in_secret' => false,
            'secret_start' => -1,
            'secret_end' => -1,
            'secret_has_tail' => false,
            'secret_is_pk' => false,
            'secret_tail_buf' => '',
            'auth_state' => 0,
            'auth_scheme_quote' => '',
            'auth_scheme_esc_quote' => false,
            'auth_has_non_ws_sep' => false,
            'auth_quote' => '',
            'auth_esc_quote' => false,
            'auth_empty_retries' => 0,
            'auth_tok_start' => -1,
            'auth_tok_end' => -1,
            'auth_tok_buf' => '',
            'v1_state' => 0,
            'v1_hex_count' => 0,
            'v1_start' => -1,
            'v1_end' => -1,
            'prev_auth_accept' => false,
        ];

        $i = 0;
        while ($i < $len) {
            $b = ord($raw[$i]);

            // 1) CSI introducer: ESC [, UTF-8 \xC2\x9B, or raw 8-bit \x9B
            $csiIntroLen = 0;
            if ($b === 0x1B && $i + 1 < $len && ord($raw[$i + 1]) === 0x5B) {
                $csiIntroLen = 2;
            } elseif ($b === 0xC2 && $i + 1 < $len && ord($raw[$i + 1]) === 0x9B) {
                $csiIntroLen = 2;
            } elseif ($b === 0x9B) {
                $csiIntroLen = 1;
            }

            if ($csiIntroLen > 0) {
                $paramStart = $i + $csiIntroLen;
                $j = $paramStart;
                while ($j < $len && ord($raw[$j]) >= 0x30 && ord($raw[$j]) <= 0x3F) {
                    $j++;
                }
                $paramEnd = $j;
                while ($j < $len && ord($raw[$j]) >= 0x20 && ord($raw[$j]) <= 0x2F) {
                    $j++;
                }
                $interEnd = $j;
                $finalPos = -1;
                $finalByte = 0;
                if ($j < $len && ord($raw[$j]) >= 0x40 && ord($raw[$j]) <= 0x7E) {
                    $finalPos = $j;
                    $finalByte = ord($raw[$j]);
                    $j++;
                }

                $params = substr($raw, $paramStart, $paramEnd - $paramStart);
                $intermediates = substr($raw, $paramEnd, $interEnd - $paramEnd);

                // SGR (`m` with [0-9;:?]* params and no intermediates): skip transparently
                if ($finalPos !== -1 && $finalByte === 0x6D && $intermediates === '' && preg_match('/\A[0-9;:?]*\z/', $params) === 1) {
                    $i = $j;
                    continue;
                }

                // Non-SGR CSI: update v1 hex tail if payload is purely hex digits (e.g. \x1b[0123456789a)
                if ($st['v1_state'] === 2 || $st['v1_state'] === 3) {
                    $payload = $params . ($finalPos !== -1 ? chr($finalByte) : '');
                    if ($payload !== '' && $intermediates === '' && ctype_xdigit($payload)) {
                        if ($st['v1_state'] === 2) {
                            $st['v1_state'] = 3;
                            $st['v1_start'] = $paramStart;
                            $st['v1_hex_count'] = strlen($payload);
                        } else {
                            $st['v1_hex_count'] += strlen($payload);
                        }
                        $st['v1_end'] = $j;
                    }
                }

                // Non-SGR CSI: optionally feed parameter bytes (if any) and/or final byte into NFA
                $accepted = [];
                if ($paramEnd > $paramStart) {
                    $savedMasks = $masks;
                    $savedStarts = $starts;
                    for ($p = $paramStart; $p < $paramEnd; $p++) {
                        $accP = paymos_nfa_feed_byte(
                            ord($raw[$p]),
                            $p,
                            true,
                            $st['prev_auth_accept'],
                            true,
                            $masks,
                            $starts,
                            $tables,
                        );
                        foreach ($accP as $item) {
                            $accepted[] = $item;
                        }
                    }
                    if ($finalPos !== -1) {
                        $accAfterParams = paymos_nfa_feed_byte(
                            $finalByte,
                            $finalPos,
                            true,
                            $st['prev_auth_accept'],
                            true,
                            $masks,
                            $starts,
                            $tables,
                        );
                        foreach ($accAfterParams as $item) {
                            $accepted[] = $item;
                        }
                        $accFinalOnly = paymos_nfa_feed_byte(
                            $finalByte,
                            $finalPos,
                            true,
                            $st['prev_auth_accept'],
                            true,
                            $savedMasks,
                            $savedStarts,
                            $tables,
                        );
                        foreach ($accFinalOnly as $item) {
                            $accepted[] = $item;
                        }
                        for ($k = 0; $k < 15; $k++) {
                            $diff = $savedMasks[$k] & ~$masks[$k];
                            $both = $savedMasks[$k] & $masks[$k];
                            $kwLen = $tables['lengths'][$k];
                            if ($diff !== 0 || $both !== 0) {
                                for ($bitIdx = 0; $bitIdx < $kwLen; $bitIdx++) {
                                    $bit = 1 << $bitIdx;
                                    if (($diff & $bit) !== 0) {
                                        $starts[$k][$bitIdx] = $savedStarts[$k][$bitIdx];
                                    } elseif (($both & $bit) !== 0 && $savedStarts[$k][$bitIdx] < $starts[$k][$bitIdx]) {
                                        $starts[$k][$bitIdx] = $savedStarts[$k][$bitIdx];
                                    }
                                }
                                $masks[$k] |= $savedMasks[$k];
                            }
                        }
                    }
                } elseif ($finalPos !== -1) {
                    $accepted = paymos_nfa_feed_byte(
                        $finalByte,
                        $finalPos,
                        true,
                        $st['prev_auth_accept'],
                        true,
                        $masks,
                        $starts,
                        $tables,
                    );
                }

                if ($accepted !== []) {
                    paymos_nfa_handle_accepted($st, $accepted, $j, $raw, $rawSpans);
                }
                $atBoundary = true;
                $i = $j;
                continue;
            }

            // 2) Remaining 7-bit ESC sequences (OSC, DCS/SOS/PM/APC, nF, 2-byte ESC, lone ESC)
            if ($b === 0x1B) {
                if ($i + 1 >= $len) {
                    $i++;
                    continue;
                }
                $next = ord($raw[$i + 1]);
                if ($next === 0x5D) {
                    $i = paymos_scan_string_escape_end($raw, $i + 2, $len, true);
                    continue;
                }
                if ($next === 0x50 || $next === 0x58 || $next === 0x5E || $next === 0x5F) {
                    $i = paymos_scan_string_escape_end($raw, $i + 2, $len, false);
                    continue;
                }
                if ($next >= 0x20 && $next <= 0x2F) {
                    $j = $i + 2;
                    while ($j < $len && ord($raw[$j]) >= 0x20 && ord($raw[$j]) <= 0x2F) {
                        $j++;
                    }
                    if ($j < $len && ord($raw[$j]) >= 0x30 && ord($raw[$j]) <= 0x7E) {
                        $accNf = paymos_nfa_feed_byte(ord($raw[$j]), $j, true, $st['prev_auth_accept'], true, $masks, $starts, $tables);
                        $j++;
                        if ($accNf !== []) {
                            paymos_nfa_handle_accepted($st, $accNf, $j, $raw, $rawSpans);
                        }
                    }
                    $atBoundary = true;
                    $i = $j;
                    continue;
                }
                if ($next >= 0x30 && $next <= 0x7E) {
                    $acc2 = paymos_nfa_feed_byte($next, $i + 1, true, $st['prev_auth_accept'], true, $masks, $starts, $tables);
                    $j = $i + 2;
                    if ($acc2 !== []) {
                        paymos_nfa_handle_accepted($st, $acc2, $j, $raw, $rawSpans);
                    }
                    $atBoundary = true;
                    $i = $j;
                    continue;
                }
                $i++;
                continue;
            }

            // 3) UTF-8 C1 (non-CSI, since \xC2\x9B was handled above)
            if ($b === 0xC2 && $i + 1 < $len) {
                $next = ord($raw[$i + 1]);
                if ($next >= 0x80 && $next <= 0x9F) {
                    if ($next === 0x9D) {
                        $i = paymos_scan_string_escape_end($raw, $i + 2, $len, true);
                        continue;
                    }
                    if ($next === 0x90 || $next === 0x98 || $next === 0x9E || $next === 0x9F) {
                        $i = paymos_scan_string_escape_end($raw, $i + 2, $len, false);
                        continue;
                    }
                    paymos_nfa_flush_secret($st, $rawSpans);
                    if ($st['auth_state'] === 3) {
                        paymos_nfa_flush_auth($st, ' ', $rawSpans);
                        $st['auth_state'] = 0;
                    } elseif ($st['auth_state'] === 1) {
                        $st['auth_state'] = 2;
                    }
                    paymos_nfa_flush_v1($st, 0x20, $rawSpans);
                    $masks = array_fill(0, 15, 0);
                    $atBoundary = true;
                    $st['prev_auth_accept'] = false;
                    $i += 2;
                    continue;
                }
            }

            // 4) Invalid raw 8-bit C1 bytes (non-0x9B)
            if ($b >= 0x80 && $b <= 0x9F) {
                if ($b === 0x9D) {
                    $i = paymos_scan_string_escape_end($raw, $i + 1, $len, true);
                } elseif ($b === 0x90 || $b === 0x98 || $b === 0x9E || $b === 0x9F) {
                    $i = paymos_scan_string_escape_end($raw, $i + 1, $len, false);
                } else {
                    $i++;
                }
                continue;
            }

            // 5) Valid UTF-8 multibyte (non-C1) or U+2028/U+2029
            if ($b >= 0xC2) {
                $utf8Len = paymos_valid_utf8_multibyte_len($raw, $i, $len);
                $stepLen = $utf8Len > 0 ? $utf8Len : 1;
                paymos_nfa_flush_secret($st, $rawSpans);
                if ($st['auth_state'] === 3) {
                    paymos_nfa_flush_auth($st, '', $rawSpans);
                    $st['auth_state'] = 0;
                } elseif ($st['auth_state'] === 1 || $st['auth_state'] === 2) {
                    $st['auth_state'] = 0;
                }
                paymos_nfa_flush_v1($st, $b, $rawSpans);
                $masks = array_fill(0, 15, 0);
                $atBoundary = true;
                $st['prev_auth_accept'] = false;
                $i += $stepLen;
                continue;
            }

            // 6) Normal ASCII byte (0x00..0x7F excluding 0x1B)
            $ch = ($b < 0x20 || $b === 0x7F) ? ' ' : $raw[$i];
            $chOrd = ord($ch);
            $nextPos = $i + 1;

            if ($st['in_secret']) {
                $isTokenChar = $chOrd >= 0x21 && $chOrd <= 0x7E
                    && $ch !== ',' && $ch !== '"' && $ch !== "'" && $ch !== '}' && $ch !== ']' && $ch !== ';' && $ch !== '\\' && $ch !== '<' && $ch !== '>';
                if ($isTokenChar) {
                    $st['secret_has_tail'] = true;
                    $st['secret_end'] = $nextPos;
                    if (strlen($st['secret_tail_buf']) < 24) {
                        $st['secret_tail_buf'] .= $ch;
                    }
                } else {
                    paymos_nfa_flush_secret($st, $rawSpans);
                }
            }

            if ($st['auth_state'] === 1) {
                if ($st['auth_scheme_quote'] !== '' && $ch === $st['auth_scheme_quote'] && !$st['auth_scheme_esc_quote']) {
                    $st['auth_scheme_quote'] = '';
                } elseif ($st['auth_scheme_quote'] !== '' && $st['auth_scheme_esc_quote'] && $ch === '\\' && $i + 1 < $len && $raw[$i + 1] === $st['auth_scheme_quote']) {
                    $st['auth_scheme_quote'] = '';
                    $st['auth_scheme_esc_quote'] = false;
                    $nextPos = $i + 2;
                } elseif ($ch === ' ' || $ch === "\t") {
                    $st['auth_state'] = 2;
                } elseif ($ch === '=' || $ch === '+' || $ch === ':') {
                    $st['auth_state'] = 2;
                    $st['auth_has_non_ws_sep'] = true;
                } else {
                    $st['auth_state'] = 0;
                }
            } elseif ($st['auth_state'] === 2) {
                if ($ch === ' ' || $ch === "\t") {
                    // remain in IN_SEP
                } elseif ($ch === '=' || $ch === '+' || $ch === ':') {
                    $st['auth_has_non_ws_sep'] = true;
                } elseif ($ch === '\\' && $i + 1 < $len && ($raw[$i + 1] === '"' || $raw[$i + 1] === "'")) {
                    $st['auth_quote'] = $raw[$i + 1];
                    $st['auth_esc_quote'] = true;
                    $st['auth_state'] = 3;
                    $st['auth_tok_start'] = -1;
                    $st['auth_tok_end'] = -1;
                    $st['auth_tok_buf'] = '';
                    $nextPos = $i + 2;
                } elseif ($ch === '"' || $ch === "'") {
                    $st['auth_quote'] = $ch;
                    $st['auth_esc_quote'] = false;
                    $st['auth_state'] = 3;
                    $st['auth_tok_start'] = -1;
                    $st['auth_tok_end'] = -1;
                    $st['auth_tok_buf'] = '';
                } elseif ($chOrd >= 0x21 && $chOrd <= 0x7E && $ch !== ',' && $ch !== '}' && $ch !== ']' && $ch !== ';' && $ch !== '\\') {
                    $st['auth_state'] = 3;
                    $st['auth_tok_start'] = $i;
                    $st['auth_tok_end'] = $nextPos;
                    $st['auth_tok_buf'] = $ch;
                } else {
                    $st['auth_state'] = 0;
                }
            } elseif ($st['auth_state'] === 3) {
                $isDelim = $chOrd <= 0x20 || $chOrd >= 0x7F || $ch === ',' || $ch === '}' || $ch === ']' || $ch === ';';
                if ($isDelim) {
                    paymos_nfa_flush_auth($st, $ch, $rawSpans);
                    $st['auth_state'] = 0;
                } elseif ($st['auth_quote'] !== '') {
                    if ($st['auth_esc_quote'] && $ch === '\\' && $i + 1 < $len && $raw[$i + 1] === $st['auth_quote']) {
                        $wasEmpty = $st['auth_tok_start'] === -1;
                        paymos_nfa_flush_auth($st, $ch, $rawSpans);
                        $nextPos = $i + 2;
                        if ($wasEmpty && $st['auth_empty_retries'] < 4) {
                            $st['auth_empty_retries']++;
                            $st['auth_state'] = 1;
                            $st['auth_quote'] = '';
                            $st['auth_esc_quote'] = false;
                            $st['auth_has_non_ws_sep'] = false;
                        } else {
                            $st['auth_state'] = 0;
                        }
                    } elseif (!$st['auth_esc_quote'] && $ch === $st['auth_quote']) {
                        $wasEmpty = $st['auth_tok_start'] === -1;
                        paymos_nfa_flush_auth($st, $ch, $rawSpans);
                        if ($wasEmpty && $st['auth_empty_retries'] < 4) {
                            $st['auth_empty_retries']++;
                            $st['auth_state'] = 1;
                            $st['auth_quote'] = '';
                            $st['auth_esc_quote'] = false;
                            $st['auth_has_non_ws_sep'] = false;
                        } else {
                            $st['auth_state'] = 0;
                        }
                    } elseif ($ch === '\\') {
                        $escAdv = paymos_quoted_escape_len($raw, $i, $len);
                        if ($escAdv > 0) {
                            if ($st['auth_tok_start'] === -1) {
                                $st['auth_tok_start'] = $i;
                            }
                            $nextPos = $i + $escAdv;
                            $st['auth_tok_end'] = $nextPos;
                            if (strlen($st['auth_tok_buf']) < 64) {
                                $st['auth_tok_buf'] .= substr($raw, $i, $escAdv);
                            }
                        } else {
                            paymos_nfa_flush_auth($st, $ch, $rawSpans);
                            $st['auth_state'] = 0;
                        }
                    } else {
                        if ($st['auth_tok_start'] === -1) {
                            $st['auth_tok_start'] = $i;
                        }
                        $st['auth_tok_end'] = $nextPos;
                        if (strlen($st['auth_tok_buf']) < 64) {
                            $st['auth_tok_buf'] .= $ch;
                        }
                    }
                } elseif ($ch === '"' || $ch === "'" || $ch === '\\') {
                    paymos_nfa_flush_auth($st, $ch, $rawSpans);
                    $st['auth_state'] = 0;
                } else {
                    $st['auth_tok_end'] = $nextPos;
                    if (strlen($st['auth_tok_buf']) < 64) {
                        $st['auth_tok_buf'] .= $ch;
                    }
                }
            }

            if ($st['v1_state'] === 1) {
                if ($ch === ' ' || $ch === "\t" || $ch === '"' || $ch === "'") {
                    // allow JSON quotes / spaces before separator
                } elseif ($ch === '\\' && $i + 1 < $len && ($raw[$i + 1] === '"' || $raw[$i + 1] === "'")) {
                    $nextPos = $i + 2;
                } elseif ($ch === '=' || $ch === ':') {
                    $st['v1_state'] = 2;
                } else {
                    $st['v1_state'] = 0;
                }
            } elseif ($st['v1_state'] === 2) {
                if ($ch === '=' || $ch === ':' || $ch === ' ' || $ch === "\t" || $ch === '"' || $ch === "'") {
                    // allow repeated sep, quotes, and spaces before hex
                } elseif ($ch === '\\' && $i + 1 < $len && ($raw[$i + 1] === '"' || $raw[$i + 1] === "'")) {
                    $nextPos = $i + 2;
                } elseif (ctype_xdigit($ch)) {
                    $st['v1_state'] = 3;
                    $st['v1_hex_count'] = 1;
                    $st['v1_start'] = $i;
                    $st['v1_end'] = $nextPos;
                } else {
                    $st['v1_state'] = 0;
                }
            } elseif ($st['v1_state'] === 3) {
                if (ctype_xdigit($ch)) {
                    $st['v1_hex_count']++;
                    $st['v1_end'] = $nextPos;
                } else {
                    paymos_nfa_flush_v1($st, $chOrd, $rawSpans);
                }
            }

            $seedBoundary = $atBoundary || paymos_is_secret_start_boundary($raw, $i);
            $accNorm = paymos_nfa_feed_byte($chOrd, $i, $seedBoundary, $st['prev_auth_accept'], false, $masks, $starts, $tables);
            $st['prev_auth_accept'] = false;
            if ($accNorm !== []) {
                paymos_nfa_handle_accepted($st, $accNorm, $nextPos, $raw, $rawSpans);
            }

            $atBoundary = !paymos_is_word_byte($chOrd);
            $i = $nextPos;
        }

        paymos_nfa_flush_secret($st, $rawSpans);
        if ($st['auth_state'] === 3) {
            paymos_nfa_flush_auth($st, '', $rawSpans);
        }
        paymos_nfa_flush_v1($st, 0, $rawSpans);
    }

    /**
     * Scrub ANSI/control sequences, Paymos credentials, auth headers, webhook signatures, and explicit secrets in O(N) time
     * and bounded low memory (unwindowed clean Pass 0, unwindowed O(1)-RAM raw ESC NFA, and safe-boundary decode clusters).
     *
     * @param list<string> $secretValues
     */
    function paymos_redact_secrets(string $value, array $secretValues = []): string
    {
        if ($value === '') {
            return '';
        }

        $uniqueSecrets = [];
        $maxSecretLen = 0;
        foreach ($secretValues as $secret) {
            $sLen = strlen($secret);
            if ($sLen >= 4) {
                $uniqueSecrets[$secret] = true;
                if ($sLen > $maxSecretLen) {
                    $maxSecretLen = $sLen;
                }
            }
        }
        $sortedSecrets = array_keys($uniqueSecrets);
        usort($sortedSecrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        $hasEscOrHigh = preg_match('/[\x1b\x80-\x9f]/', $value);
        if ($hasEscOrHigh === false) {
            return '[REDACTED]';
        }
        $needsRawMap = $hasEscOrHigh === 1;

        $sanitized = paymos_sanitize_with_map($value, $needsRawMap);
        $clean = $sanitized['clean'];
        $rawToClean = $sanitized['raw_to_clean'];
        if ($clean === '') {
            return '';
        }

        $cleanSpans = [];
        $cleanLen = strlen($clean);

        // 1) Unwindowed Pass 0 over full $clean (zero offset-map RAM, zero seam leaks)
        if (!paymos_collect_redaction_spans($clean, null, null, 0, $sortedSecrets, $cleanSpans)) {
            return '[REDACTED]';
        }

        // 2) Safe-boundary cluster-anchored decode passes over $clean when escapes (\ or %) exist
        if (!paymos_scan_decode_clusters($clean, $sortedSecrets, $maxSecretLen, $cleanSpans)) {
            return '[REDACTED]';
        }

        // 3) When ESC/C1 bytes exist in raw input, run unwindowed O(1)-RAM Shift-Or NFA over full raw input
        if ($needsRawMap && $rawToClean !== null) {
            $rawLen = strlen($value);
            $rawSpans = [];
            paymos_scan_raw_esc_nfa($value, $rawSpans);

            // Also match explicit $secretValues across non-SGR ESC projections when custom secrets are supplied
            if ($sortedSecrets !== []) {
                $windowSize = 65536;
                $overlap = max(2048, min(32768, $maxSecretLen * 4));
                $step = $windowSize - $overlap;
                for ($offset = 0; $offset < $rawLen; $offset += $step) {
                    $slice = $rawLen <= $windowSize ? $value : substr($value, $offset, $windowSize);
                    $proj = paymos_build_preserving_projection($slice, $offset, false);
                    foreach ($sortedSecrets as $secret) {
                        paymos_collect_substring_spans($proj['text'], $secret, false, $proj['starts'], $proj['ends'], 0, $rawSpans);
                    }
                    if ($proj['has_non_sgr_params']) {
                        unset($proj);
                        $projFinal = paymos_build_preserving_projection($slice, $offset, true);
                        foreach ($sortedSecrets as $secret) {
                            paymos_collect_substring_spans($projFinal['text'], $secret, false, $projFinal['starts'], $projFinal['ends'], 0, $rawSpans);
                        }
                        unset($projFinal);
                    } else {
                        unset($proj);
                    }
                    if ($rawLen <= $windowSize || $offset + $windowSize >= $rawLen) {
                        break;
                    }
                }
            }

            foreach ($rawSpans as [$rStart, $rEnd]) {
                if ($rStart < 0 || $rEnd > $rawLen || $rEnd <= $rStart) {
                    continue;
                }
                $cStart = paymos_u32_at($rawToClean, $rStart);
                $cEnd = paymos_u32_at($rawToClean, $rEnd);
                if ($cEnd > $cStart) {
                    $cleanSpans[] = [$cStart, $cEnd];
                }
            }
        }

        if ($cleanSpans === []) {
            return $clean;
        }

        usort(
            $cleanSpans,
            static function (array $a, array $b): int {
                if ($a[0] !== $b[0]) {
                    return $a[0] <=> $b[0];
                }
                return $b[1] <=> $a[1];
            },
        );

        $merged = [$cleanSpans[0]];
        $spanCount = count($cleanSpans);
        for ($i = 1; $i < $spanCount; $i++) {
            $lastIdx = count($merged) - 1;
            $start = $cleanSpans[$i][0];
            $end = $cleanSpans[$i][1];
            if ($start <= $merged[$lastIdx][1]) {
                if ($end > $merged[$lastIdx][1]) {
                    $merged[$lastIdx][1] = $end;
                }
            } else {
                $merged[] = [$start, $end];
            }
        }

        $out = '';
        $cursor = 0;
        foreach ($merged as [$start, $end]) {
            if ($start > $cursor) {
                $out .= substr($clean, $cursor, $start - $cursor);
            }
            $out .= '[REDACTED]';
            $cursor = $end;
        }
        if ($cursor < $cleanLen) {
            $out .= substr($clean, $cursor);
        }

        return $out;
    }

    /**
     * Parse RFC 9457 Problem Details from an HTTP response body with secret redaction.
     * Top-level `code` and `field` remain authoritative (never replaced with a field-level error item).
     *
     * @param list<string> $secretValues
     * @return array{
     *     type: ?string,
     *     title: ?string,
     *     status: ?int,
     *     detail: ?string,
     *     code: ?string,
     *     field: ?string,
     *     trace_id: ?string,
     *     errors: list<array{code: string, message: string, field?: string}>
     * }|null
     */
    function paymos_parse_problem_details(string $rawBody, ?int $httpStatus = null, array $secretValues = []): ?array
    {
        if (trim($rawBody) === '') {
            return null;
        }

        try {
            $parsed = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($parsed) || array_is_list($parsed)) {
            return null;
        }

        $parsedStatus = $parsed['status'] ?? null;
        if ($httpStatus !== null && $parsedStatus !== null) {
            if (!is_int($parsedStatus) || $parsedStatus !== $httpStatus) {
                return null;
            }
        }

        $hasMarker = (isset($parsed['type']) && is_string($parsed['type']))
            || (isset($parsed['title']) && is_string($parsed['title']))
            || (isset($parsed['detail']) && is_string($parsed['detail']))
            || (isset($parsed['code']) && is_string($parsed['code']))
            || (isset($parsed['errors']) && is_array($parsed['errors']));

        if (!$hasMarker) {
            return null;
        }

        $safeErrors = [];
        if (isset($parsed['errors']) && is_array($parsed['errors'])) {
            foreach ($parsed['errors'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $entry = [
                    'code' => isset($item['code']) && is_string($item['code'])
                        ? paymos_redact_secrets($item['code'], $secretValues)
                        : '',
                    'message' => isset($item['message']) && is_string($item['message'])
                        ? paymos_redact_secrets($item['message'], $secretValues)
                        : '',
                ];
                if (isset($item['field']) && is_string($item['field'])) {
                    $entry['field'] = paymos_redact_secrets($item['field'], $secretValues);
                }
                $safeErrors[] = $entry;
            }
        }

        return [
            'type' => isset($parsed['type']) && is_string($parsed['type'])
                ? paymos_redact_secrets($parsed['type'], $secretValues)
                : null,
            'title' => isset($parsed['title']) && is_string($parsed['title'])
                ? paymos_redact_secrets($parsed['title'], $secretValues)
                : null,
            'status' => is_int($parsedStatus) ? $parsedStatus : $httpStatus,
            'detail' => isset($parsed['detail']) && is_string($parsed['detail'])
                ? paymos_redact_secrets($parsed['detail'], $secretValues)
                : null,
            'code' => isset($parsed['code']) && is_string($parsed['code'])
                ? paymos_redact_secrets($parsed['code'], $secretValues)
                : null,
            'field' => isset($parsed['field']) && is_string($parsed['field'])
                ? paymos_redact_secrets($parsed['field'], $secretValues)
                : null,
            'trace_id' => isset($parsed['trace_id']) && is_string($parsed['trace_id'])
                ? paymos_redact_secrets($parsed['trace_id'], $secretValues)
                : null,
            'errors' => $safeErrors,
        ];
    }

    /**
     * Format a concise, secret-redacted error summary preferring RFC 9457 Problem Details.
     *
     * @param list<string> $secretValues
     */
    function paymos_format_error_detail(string $rawBody, int $httpStatus, array $secretValues = []): string
    {
        $problem = paymos_parse_problem_details($rawBody, $httpStatus, $secretValues);
        if ($problem !== null) {
            $parts = [];
            if ($problem['code'] !== null && $problem['code'] !== '') {
                $parts[] = 'code: ' . $problem['code'];
            }
            if ($problem['field'] !== null && $problem['field'] !== '') {
                $parts[] = 'field: ' . $problem['field'];
            }
            if ($problem['title'] !== null && $problem['title'] !== '') {
                $parts[] = $problem['title'];
            }
            if ($problem['detail'] !== null && $problem['detail'] !== '' && $problem['detail'] !== $problem['title']) {
                $parts[] = $problem['detail'];
            }
            if ($problem['trace_id'] !== null && $problem['trace_id'] !== '') {
                $parts[] = 'trace_id: ' . $problem['trace_id'];
            }
            if ($parts === [] && $problem['errors'] !== []) {
                foreach ($problem['errors'] as $errItem) {
                    $label = $errItem['field'] ?? $errItem['code'];
                    $msg = $errItem['message'] !== '' ? $errItem['message'] : $errItem['code'];
                    if ($label !== '' && $msg !== '' && $label !== $msg) {
                        $parts[] = $label . ': ' . $msg;
                    } elseif ($msg !== '') {
                        $parts[] = $msg;
                    } elseif ($label !== '') {
                        $parts[] = $label;
                    }
                    if (count($parts) >= 4) {
                        break;
                    }
                }
            }
            $summary = implode('; ', $parts);
            return substr($summary, 0, 240);
        }

        $redacted = trim(paymos_redact_secrets($rawBody, $secretValues));
        if ($redacted === '') {
            return '';
        }

        return substr($redacted, 0, 240);
    }

    /**
     * Assert that a Paymos API call returned HTTP 2xx with a JSON object/array body.
     *
     * @param array{status: int, body: string, headers: array<string, string>} $response
     * @param list<string> $secretValues
     */
    function paymos_assert_api_json_success(array $response, string $context, array $secretValues): void
    {
        $status = $response['status'];
        if ($status >= 300 && $status <= 399) {
            throw new Exception(paymos_redact_secrets(
                sprintf('%s failed: unexpected HTTP %d redirect (redirects are disabled).', $context, $status),
                $secretValues,
            ));
        }

        if ($status < 200 || $status > 299) {
            $detail = paymos_format_error_detail($response['body'], $status, $secretValues);
            throw new Exception(paymos_redact_secrets(
                sprintf(
                    '%s failed with HTTP %d%s.',
                    $context,
                    $status,
                    $detail !== '' ? ' (' . $detail . ')' : '',
                ),
                $secretValues,
            ));
        }

        try {
            $decoded = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Exception(paymos_redact_secrets(
                sprintf('%s failed: Paymos API returned non-JSON body (HTTP %d).', $context, $status),
                $secretValues,
            ));
        }

        if (!is_array($decoded)) {
            throw new Exception(paymos_redact_secrets(
                sprintf('%s failed: Paymos API returned unexpected JSON payload (HTTP %d).', $context, $status),
                $secretValues,
            ));
        }
    }

    /**
     * Execute a hardened zero-redirect, TLS 1.2+ verified, header- and body-bounded (<= 64 KiB headers, <= 1 MiB body) HTTP request via cURL.
     *
     * @param list<string> $headers
     * @param list<string> $secretValues
     * @param list<string> $resolveList
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    function paymos_http_request(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeout,
        bool $allowLoopbackHttp,
        array $secretValues = [],
        array $resolveList = []
    ): array {
        if (!extension_loaded('curl')) {
            throw new Exception('The PHP cURL extension is required for Paymos deployment checks.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Failed to initialize cURL for Paymos HTTP request.');
        }

        $upperMethod = strtoupper($method);
        $maxResponseBytes = 1048576; // 1 MiB body cap
        $maxHeaderBytes = 65536;     // 64 KiB header cap
        $maxHeaderCount = 256;

        $responseBody = '';
        $responseBytes = 0;
        $responseTooLarge = false;

        $responseHeaders = [];
        $headerBytes = 0;
        $headerCount = 0;
        $headersTooLarge = false;

        $requestHeaders = $headers;
        if ($upperMethod === 'POST' && $body === '') {
            $hasContentLength = false;
            foreach ($requestHeaders as $hdr) {
                if (stripos($hdr, 'content-length:') === 0) {
                    $hasContentLength = true;
                    break;
                }
            }
            if (!$hasContentLength) {
                $requestHeaders[] = 'Content-Length: 0';
            }
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => $upperMethod,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_MAXFILESIZE => $maxResponseBytes,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curlHandle, string $headerLine) use (&$responseHeaders, &$headerBytes, &$headerCount, &$headersTooLarge, $maxHeaderBytes, $maxHeaderCount): int {
                $len = strlen($headerLine);
                $headerBytes += $len;
                $headerCount++;
                if ($headerCount > $maxHeaderCount || $headerBytes > $maxHeaderBytes) {
                    $headersTooLarge = true;
                    return 0;
                }
                $trimmed = trim($headerLine);
                $colon = strpos($trimmed, ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $colon)));
                    $val = trim(substr($trimmed, $colon + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $val;
                    }
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curlHandle, string $chunk) use (&$responseBody, &$responseBytes, &$responseTooLarge, $maxResponseBytes): int {
                $chunkLen = strlen($chunk);
                if ($responseBytes + $chunkLen > $maxResponseBytes) {
                    $responseTooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                $responseBytes += $chunkLen;
                return $chunkLen;
            },
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = $allowLoopbackHttp ? 'http,https' : 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = $allowLoopbackHttp ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        if ($body !== '' || $upperMethod === 'POST') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($resolveList !== []) {
            $options[CURLOPT_RESOLVE] = $resolveList;
        }

        if (!curl_setopt_array($ch, $options)) {
            unset($ch);
            throw new Exception('Failed to configure cURL security options for Paymos HTTP request.');
        }

        $ok = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        unset($ch);

        if ($headersTooLarge) {
            throw new Exception('Paymos HTTP response headers exceeded the 64 KiB / 256-header safety limit.');
        }

        if ($responseTooLarge || $curlErrno === CURLE_FILESIZE_EXCEEDED) {
            throw new Exception('Paymos HTTP response exceeded the 1 MiB safety limit.');
        }

        if ($ok === false) {
            $safeErr = paymos_redact_secrets($curlError !== '' ? $curlError : ('cURL error #' . $curlErrno), $secretValues);
            throw new Exception('Paymos HTTP transport error: ' . $safeErr);
        }

        return [
            'status' => $statusCode,
            'body' => $responseBody,
            'headers' => $responseHeaders,
        ];
    }
}
