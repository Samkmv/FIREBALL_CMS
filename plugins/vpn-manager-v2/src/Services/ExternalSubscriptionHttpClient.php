<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Exceptions\ThreeXuiTransportException;
use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Support\BoundedResponseBody;
use Fireball\VpnManagerV2\Support\NetworkTargetGuard;

final class ExternalSubscriptionHttpClient
{
    private const MAX_REDIRECTS = 3;
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];
    private const CONNECT_TIMEOUT_MS = 15_000;

    /** The optional transport is for trusted offline tests. Address checks still run on every hop. */
    public function __construct(private readonly ?\Closure $request = null)
    {
    }

    public function fetch(string $url, int $timeout, int $maxBytes): string
    {
        if ($this->request === null && !function_exists('curl_init')) {
            $this->fail('curl_required');
        }

        $guard = new NetworkTargetGuard();
        $deadline = hrtime(true) + max(1, $timeout) * 1_000_000_000;
        $visited = [];
        for ($hop = 0; ; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array($scheme, ['http', 'https'], true)) {
                $this->fail($hop === 0 ? 'external_url' : 'external_redirect');
            }
            if (isset($visited[$url]) || ($hop > 0 && (isset($parts['user']) || isset($parts['pass'])))) {
                $this->fail('external_redirect');
            }
            $visited[$url] = true;

            try {
                $addresses = $guard->validatedRequestAddresses($url, false);
            } catch (ThreeXuiTransportException) {
                $this->fail('external_address');
            }
            $remainingMs = (int)(($deadline - hrtime(true)) / 1_000_000);
            if ($remainingMs < 1) {
                $this->fail('external_timeout');
            }
            $request = $this->request ?? $this->get(...);
            $response = $request($url, $guard->curlResolveEntries($url, $addresses), $remainingMs, $maxBytes);
            $status = $response['status'];
            if ($status >= 200 && $status < 300) {
                return $response['body'];
            }
            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                $this->fail('external_http', $status);
            }

            $next = $response['redirect'];
            if ($hop >= self::MAX_REDIRECTS || $next === ''
                || ($scheme === 'https' && strtolower((string)parse_url($next, PHP_URL_SCHEME)) !== 'https')) {
                $this->fail('external_redirect');
            }
            $url = $next;
        }
    }

    private function get(string $url, array $resolve, int $remainingMs, int $maxBytes): array
    {
        $body = new BoundedResponseBody($maxBytes);
        $handle = curl_init($url);
        if ($handle === false) {
            $this->fail('external_fetch');
        }
        $options = [
            CURLOPT_WRITEFUNCTION => $body->append(...),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT_MS => min(self::CONNECT_TIMEOUT_MS, $remainingMs),
            CURLOPT_TIMEOUT_MS => $remainingMs,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'FIREBALL-CMS-VPN-Manager/3.0.0',
            CURLOPT_HTTPHEADER => ['Accept: text/plain, application/json;q=0.9, */*;q=0.5'],
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'HTTP,HTTPS';
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($resolve !== []) {
            $options[CURLOPT_RESOLVE] = $resolve;
        }
        if (!curl_setopt_array($handle, $options)) {
            $this->fail('external_fetch');
        }
        $result = curl_exec($handle);
        if ($result === false) {
            $error = curl_errno($handle);
            $this->fail(match (true) {
                $body->exceeded => 'external_size',
                $error === CURLE_OPERATION_TIMEDOUT => 'external_timeout',
                in_array($error, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE], true) => 'external_tls',
                default => 'external_fetch',
            });
        }

        return [
            'status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $body->body,
            // libcurl resolves relative Location headers without following them.
            'redirect' => (string)curl_getinfo($handle, CURLINFO_REDIRECT_URL),
        ];
    }

    private function fail(string $key, ?int $status = null): never
    {
        $message = \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_' . $key);
        throw new ValidationException($status === null ? $message : sprintf($message, $status));
    }
}
