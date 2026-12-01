<?php

namespace Fireball\VpnManagerV2\Services;

final class RealityClientParameters
{
    public function resolve(array $stream, ?string $previousServerName = null): array
    {
        $reality = is_array($stream['realitySettings'] ?? null) ? $stream['realitySettings'] : [];
        $client = is_array($reality['settings'] ?? null) ? $reality['settings'] : [];
        $serverNames = $this->allowedValues(
            $reality,
            'serverNames',
            static fn(string $name): bool => filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        );
        $shortIds = $this->allowedValues(
            $reality,
            'shortIds',
            static fn(string $id): bool => preg_match('/\A(?:[a-f0-9]{2}){0,8}\z/i', $id) === 1
        );

        $sni = $this->select($serverNames, [
            $serverNames === null ? null : $previousServerName,
            $client['serverName'] ?? null,
            $reality['serverName'] ?? null,
            $this->firstString((array)($client['serverNames'] ?? [])),
        ]);

        return [
            'sni' => $sni !== null && filter_var($sni, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? $sni : null,
            'fp' => $this->firstString([$client['fingerprint'] ?? null, $reality['fingerprint'] ?? null, 'chrome']),
            'pbk' => $this->firstString([$client['publicKey'] ?? null, $reality['publicKey'] ?? null]),
            'sid' => $this->select($shortIds, [$client['shortId'] ?? null, $reality['shortId'] ?? null], true),
            'spx' => $this->firstString([$client['spiderX'] ?? null, $reality['spiderX'] ?? null]),
            'pqv' => $this->firstString([$client['mldsa65Verify'] ?? null, $reality['mldsa65Verify'] ?? null]),
        ];
    }

    private function allowedValues(array $reality, string $key, callable $isValid): ?array
    {
        if (!array_key_exists($key, $reality)) {
            return null;
        }
        $allowed = [];
        foreach ((array)$reality[$key] as $value) {
            if (is_string($value) && $isValid(trim($value))) {
                $allowed[strtolower(trim($value))] = trim($value);
            }
        }

        return $allowed;
    }

    private function select(?array $allowed, array $preferred, bool $allowEmpty = false): ?string
    {
        foreach ($preferred as $value) {
            if (!is_string($value) || (!$allowEmpty && trim($value) === '') || $value === '[redacted]') {
                continue;
            }
            $value = trim($value);
            if ($allowed === null) {
                return $value;
            }
            if (array_key_exists(strtolower($value), $allowed)) {
                return $allowed[strtolower($value)];
            }
        }

        return $allowed === null || $allowed === [] ? null : reset($allowed);
    }

    private function firstString(array $values): ?string
    {
        return $this->select(null, $values);
    }
}
