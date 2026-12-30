<?php

namespace Fireball\VpnManagerV2\Support;

use Fireball\VpnManagerV2\Services\RoscomVpnRouting;

/** Operator-owned asset store. Xray reads the active pair via its current symlink. */
final class RoscomGeoBundle
{
    private const ASSETS = ['geoip.dat', 'geosite.dat'];
    private const MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(private readonly string $directory, private readonly string $xray)
    {
        if (realpath($directory) !== $directory || !is_dir($directory) || !is_writable($directory)
            || !is_file($xray) || !is_executable($xray)) {
            throw new \RuntimeException('Choose an existing private asset directory and an executable Xray binary.');
        }
    }

    public function install(array $assets, array $digests): string
    {
        return $this->locked(function () use ($assets, $digests): string {
            $active = $this->target('current');
            $releases = $this->directory . '/releases';
            if (!is_dir($releases) && !mkdir($releases, 0700) || is_link($releases)) {
                throw new \RuntimeException('Cannot initialize the asset releases directory.');
            }
            $stage = $this->directory . '/.candidate-' . bin2hex(random_bytes(12));
            if (!mkdir($stage, 0700)) {
                throw new \RuntimeException('Cannot stage the Geo asset pair.');
            }
            try {
                foreach (self::ASSETS as $name) {
                    $source = $assets[$name] ?? '';
                    $digest = strtolower($digests[$name] ?? '');
                    clearstatcache(true, $source);
                    if (!is_file($source) || filesize($source) < 1 || filesize($source) > self::MAX_BYTES
                        || preg_match('/\A[a-f0-9]{64}\z/D', $digest) !== 1 || !copy($source, $stage . '/' . $name)
                        || !hash_equals($digest, hash_file('sha256', $stage . '/' . $name) ?: '')) {
                        throw new \RuntimeException('Geo asset size or SHA-256 verification failed for ' . $name . '.');
                    }
                    $digests[$name] = $digest;
                }
                $this->verifyXray($stage);
                $revision = hash('sha256', implode(':', [$digests['geoip.dat'], $digests['geosite.dat']]));
                $target = 'releases/' . $revision;
                $installed = $this->directory . '/' . $target;
                if (is_dir($installed)) {
                    foreach (self::ASSETS as $name) {
                        if (is_link($installed) || !is_file($installed . '/' . $name)
                            || !hash_equals($digests[$name], hash_file('sha256', $installed . '/' . $name) ?: '')) {
                            throw new \RuntimeException('The existing revision does not match the candidate.');
                        }
                    }
                } elseif (!rename($stage, $installed)) {
                    throw new \RuntimeException('Cannot publish the verified asset pair.');
                }
                if ($active !== $target) {
                    if ($active !== null) {
                        $this->point('previous', $active);
                    }
                    $this->point('current', $target);
                }
                return $revision;
            } finally {
                foreach (self::ASSETS as $name) {
                    if (is_file($stage . '/' . $name)) {
                        unlink($stage . '/' . $name);
                    }
                }
                if (is_dir($stage)) {
                    rmdir($stage);
                }
            }
        });
    }

    public function rollback(): string
    {
        return $this->locked(function (): string {
            $active = $this->target('current');
            $previous = $this->target('previous');
            if ($active === null || $previous === null || $previous === $active) {
                throw new \RuntimeException('A different previous asset pair is required.');
            }
            $this->assertRevision($previous);
            $this->verifyXray($this->directory . '/' . $previous);
            $this->point('current', $previous);
            $this->point('previous', $active);
            return basename($previous);
        });
    }

    public function status(): array
    {
        return ['current' => $this->target('current'), 'previous' => $this->target('previous')];
    }

    private function assertRevision(string $target): void
    {
        $hashes = [];
        foreach (self::ASSETS as $name) {
            $asset = $this->directory . '/' . $target . '/' . $name;
            if (is_link($asset) || !is_file($asset) || filesize($asset) > self::MAX_BYTES) {
                throw new \RuntimeException('The previous asset pair is incomplete.');
            }
            $hashes[] = hash_file('sha256', $asset);
        }
        if (!hash_equals(basename($target), hash('sha256', implode(':', $hashes)))) {
            throw new \RuntimeException('The previous asset pair failed integrity verification.');
        }
    }

    private function verifyXray(string $assets): void
    {
        $base = (new RoscomVpnRouting())->source();
        $rules = [];
        foreach (['Block', 'Proxy', 'Direct'] as $group) {
            foreach (['Sites' => 'domain', 'Ip' => 'ip'] as $suffix => $field) {
                if ($base[$group . $suffix] !== []) {
                    $rules[] = ['type' => 'field', $field => $base[$group . $suffix], 'outboundTag' => 'checked'];
                }
            }
        }
        $file = $this->directory . '/.validation-' . bin2hex(random_bytes(12)) . '.json';
        $configuration = ['outbounds' => [['tag' => 'checked', 'protocol' => 'blackhole']],
            'routing' => ['domainStrategy' => 'IPIfNonMatch', 'rules' => $rules]];
        if (file_put_contents($file, json_encode($configuration, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write the isolated Xray validation profile.');
        }
        try {
            // Use a file for output so validation does not block on full stdout buffers.
            $process = proc_open([$this->xray, 'run', '-test', '-config', $file],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes, $this->directory, ['XRAY_LOCATION_ASSET' => $assets]);
            if (!is_resource($process) || proc_close($process) !== 0) {
                throw new \RuntimeException('Xray rejected the candidate pair or a required RoscomVPN category is missing.');
            }
        } finally {
            unlink($file);
        }
    }

    private function target(string $name): ?string
    {
        $file = $this->directory . '/' . $name;
        clearstatcache(true, $file);
        if (!is_link($file)) {
            if (file_exists($file)) {
                throw new \RuntimeException('Unexpected file in the Geo asset activation path.');
            }
            return null;
        }
        $target = readlink($file);
        if ($target === false || !preg_match('~\Areleases/[a-f0-9]{64}\z~D', $target)
            || !is_dir($this->directory . '/' . $target) || is_link($this->directory . '/' . $target)) {
            throw new \RuntimeException('Invalid Geo asset revision pointer.');
        }
        return $target;
    }

    private function point(string $name, string $target): void
    {
        $pending = $this->directory . '/.pointer-' . bin2hex(random_bytes(12));
        if (!symlink($target, $pending)) {
            throw new \RuntimeException('Cannot create a Geo asset revision pointer.');
        }
        if (!rename($pending, $this->directory . '/' . $name)) {
            unlink($pending);
            throw new \RuntimeException('Cannot switch the active Geo asset revision.');
        }
    }

    private function locked(callable $task): mixed
    {
        $lockPath = $this->directory . '/.lock';
        $lock = is_link($lockPath) ? false : fopen($lockPath, 'c');
        if (!is_resource($lock)) {
            throw new \RuntimeException('Cannot open the Geo asset lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock the Geo asset store.');
            }
            return $task();
        } finally {
            fclose($lock);
        }
    }
}
