<?php

declare(strict_types=1);

use Fireball\CameraArchive\Archive;

final class CameraArchiveWindowExport
{
    public const SECONDS = 600;

    private const BUILD_TIMEOUT = 420;
    private const READY_TIMEOUT = 900;
    private const SLOTS = 2;
    private const MAX_VIDEO_BYTES = 268435456;
    private const MAX_RAW_BYTES = 536870912;
    private const CLOCK_MARGIN = 5;

    public static function handle(string $directory, array $request, string $helper, string $input, string $token): never
    {
        $root = $directory . '/windows';
        if (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root)) {
            jsonResponse(503, ['error' => 'workspace']);
        }

        $key = hash_hmac('sha256', json_encode([
            $request['host'], $request['port'], $request['channel'], $request['timezone'],
            $request['user'], $request['from'], $request['to'],
        ], JSON_THROW_ON_ERROR), $token);
        $job = self::lookup($root, $key);
        if ($job !== null && $job['state'] === 'ready') {
            if ($job['source_from'] < $request['access_from'] || $job['source_to'] > $request['access_to']) {
                jsonResponse(403, ['error' => 'window_access']);
            }
            if ($request['action'] === 'window_video') {
                self::send($job['path'] . '/' . $key . '.mp4', $request);
            }
        }
        if ($request['action'] !== 'window_prepare') {
            if ($request['action'] === 'window_video') {
                jsonResponse(404, ['error' => 'window_missing']);
            }
            jsonResponse(200, ['state' => $job['state'] ?? 'missing']);
        }
        if ($job !== null && $job['state'] !== 'failed') {
            jsonResponse(200, ['state' => $job['state']]);
        }

        // One detached exporter at a time limits contention with live cameras.
        $lock = @fopen($root . '/build.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            jsonResponse(200, ['state' => 'busy']);
        }
        try {
            $job = self::lookup($root, $key);
            if ($job !== null && $job['state'] !== 'failed') {
                $state = $job['state'];
            } elseif (self::preparing($root)) {
                $state = 'busy';
            } else {
                $path = $job['path'] ?? self::slot($root);
                self::clear($path);
                self::save($path, ['key' => $key, 'state' => 'preparing', 'expires' => time() + self::BUILD_TIMEOUT + 10]);
                self::launch($root, $path, $key, $helper, $input, $request);
                $state = 'preparing';
            }
        } catch (Throwable) {
            if (isset($path)) {
                self::clear($path);
            }
            $state = 'failed';
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        jsonResponse(200, ['state' => $state]);
    }

    private static function metadata(string $path): ?array
    {
        $data = @file_get_contents($path . '/state.json');
        $state = is_string($data) ? json_decode($data, true) : null;

        return is_array($state) && ($state['expires'] ?? 0) > time() ? $state : null;
    }

    private static function lookup(string $root, string $key): ?array
    {
        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $path = $root . '/' . $slot;
            $state = self::metadata($path);
            if (($state['key'] ?? null) === $key) {
                return $state + ['path' => $path];
            }
        }
        return null;
    }

    private static function slot(string $root): string
    {
        $oldest = PHP_INT_MAX;
        $selected = $root . '/0';
        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $path = $root . '/' . $slot;
            $state = self::metadata($path);
            if ($state === null || $state['expires'] < $oldest) {
                $selected = $path;
                $oldest = $state['expires'] ?? 0;
            }
        }
        if (!is_dir($selected) && !mkdir($selected, 0700)) {
            throw new RuntimeException('Cannot open export workspace.');
        }
        return $selected;
    }

    private static function preparing(string $root): bool
    {
        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            if ((self::metadata($root . '/' . $slot)['state'] ?? null) === 'preparing') {
                return true;
            }
        }
        return false;
    }

    private static function save(string $path, array $state): void
    {
        if (file_put_contents($path . '/state.new', json_encode($state, JSON_THROW_ON_ERROR)) === false
            || !rename($path . '/state.new', $path . '/state.json')) {
            throw new RuntimeException('Cannot save export status.');
        }
    }

    private static function clear(string $path): void
    {
        foreach (new FilesystemIterator($path) as $file) {
            if ($file->isFile() && preg_match('/\A(?:state\.(?:json|new)|input\.dav|parts\.txt|part-[0-9]+\.mp4|[a-f0-9]{64}\.mp4)\z/', $file->getFilename())) {
                @unlink($file->getPathname());
            }
        }
    }

    private static function launch(string $root, string $path, string $key, string $helper, string $input, array $request): void
    {
        // Credentials travel through a pipe and are never written to export state.
        $process = proc_open(['/bin/sh', '-c',
            '/usr/bin/setsid /usr/bin/php -n "$1" "$2" "$3" "$4" <&3 3<&- >/dev/null 2>&1 &',
            'archive-export', __FILE__, $root, $path, $key],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'r']],
            $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start export worker.');
        }
        unset($request['user'], $request['password']);
        $data = json_encode([$helper, $input, $request], JSON_THROW_ON_ERROR) . "\n";
        $written = fwrite($pipes[3], $data);
        fclose($pipes[3]);
        if (proc_close($process) !== 0 || $written !== strlen($data)) {
            throw new RuntimeException('Cannot queue export.');
        }
    }

    public static function worker(string $root, string $path, string $key): void
    {
        [$helper, $input, $request] = json_decode((string)fgets(STDIN, 8193), true, 12, JSON_THROW_ON_ERROR);
        $lock = fopen($root . '/build.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        $state = self::metadata($path);
        if (($state['key'] ?? null) !== $key || $state['state'] !== 'preparing') {
            flock($lock, LOCK_UN);
            fclose($lock);
            return;
        }
        $lifetime = 15;
        try {
            $bounds = self::build($path, $key, $helper, $input, $request);
            $lifetime = self::READY_TIMEOUT;
            self::save($path, ['key' => $key, 'state' => 'ready', 'expires' => time() + $lifetime] + $bounds);
        } catch (Throwable) {
            self::clear($path);
            self::save($path, ['key' => $key, 'state' => 'failed', 'expires' => time() + $lifetime]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        sleep($lifetime);
        $lock = fopen($root . '/build.lock', 'ce');
        if ($lock !== false && flock($lock, LOCK_EX)) {
            $data = @file_get_contents($path . '/state.json');
            if (is_string($data) && (json_decode($data, true)['key'] ?? null) === $key
                && self::metadata($path) === null) {
                self::clear($path);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function build(string $path, string $key, string $helper, string $input, array $request): array
    {
        $deadline = time() + self::BUILD_TIMEOUT;
        $environment = ['PATH' => '/usr/bin:/bin', 'TZ' => $request['timezone']];
        $channel = (string)$request['channel'];
        $from = $request['from'];
        $to = $request['to'];
        $listing = self::run([$helper, 'list', $channel, (string)max($request['access_from'], $from - 3600), (string)$to],
            $deadline, 25, $input, $environment);
        $sourceFrom = $to;
        $sourceTo = $from;
        $cursor = $from;
        $parts = [];
        $bytes = 0;
        $raw = $path . '/input.dav';
        foreach (explode("\n", trim($listing)) as $id) {
            $clip = Archive::interval($id);
            if ($clip === null || $clip['from'] < $request['access_from'] || $clip['to'] > $request['access_to']) {
                continue;
            }
            $recordedFrom = $clip['from'] + self::CLOCK_MARGIN;
            $start = max($cursor, $recordedFrom);
            $end = min($to, $clip['to'] - self::CLOCK_MARGIN);
            if ($end <= $start) {
                continue;
            }
            self::run(['/usr/bin/prlimit', '--fsize=' . (self::MAX_RAW_BYTES + 1), '--core=0', '--',
                $helper, 'window-file', $channel, (string)$clip['from'], (string)$clip['to'], $raw], $deadline, 145, $input, $environment);
            $partName = 'part-' . count($parts) . '.mp4';
            $part = $path . '/' . $partName;
            self::encode($raw, $part, $start - $recordedFrom, $end - $start, self::MAX_VIDEO_BYTES - $bytes, $deadline);
            unlink($raw);
            $size = filesize($part);
            if ($size === false || $size <= 0 || $bytes + $size >= self::MAX_VIDEO_BYTES) {
                throw new RuntimeException('Export exceeds workspace limit.');
            }
            $bytes += $size;
            $parts[] = "file '" . $partName . "'";
            $sourceFrom = min($sourceFrom, $clip['from']);
            $sourceTo = max($sourceTo, $clip['to']);
            $cursor = $end;
            if ($cursor >= $to) {
                break;
            }
        }
        if ($parts === []) {
            throw new RuntimeException('No eligible archive footage.');
        }
        $manifest = $path . '/parts.txt';
        if (file_put_contents($manifest, implode("\n", $parts) . "\n") === false) {
            throw new RuntimeException('Cannot write archive manifest.');
        }
        $video = $path . '/' . $key . '.mp4';
        self::run(['/usr/bin/prlimit', '--fsize=' . (self::MAX_VIDEO_BYTES + 1), '--core=0', '--', '/usr/bin/ffmpeg',
            '-nostdin', '-v', 'error', '-f', 'concat', '-safe', '1', '-protocol_whitelist', 'file', '-i', $manifest,
            '-c', 'copy', '-t', (string)self::SECONDS, '-movflags', '+faststart', $video], $deadline, 35);
        foreach (array_keys($parts) as $index) {
            unlink($path . '/part-' . $index . '.mp4');
        }
        unlink($manifest);
        $size = filesize($video);
        $duration = (float)trim(self::run(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'format=duration',
            '-of', 'csv=p=0', $video], $deadline, 4));
        if ($size === false || $size <= 0 || $size > self::MAX_VIDEO_BYTES || $duration <= 0 || $duration > self::SECONDS + 1) {
            throw new RuntimeException('Export duration or size is invalid.');
        }
        return ['source_from' => $sourceFrom, 'source_to' => $sourceTo];
    }

    private static function encode(string $input, string $output, int $offset, int $duration, int $limit, int $deadline): void
    {
        $audio = trim(self::run(['/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'a:0', '-show_entries',
            'stream=codec_name', '-of', 'csv=p=0', $input], $deadline, 4));
        $arguments = $audio === '' ? ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo', '-map', '1:a:0', '-shortest']
            : ['-map', '0:a:0'];
        self::run(['/usr/bin/prlimit', '--fsize=' . ($limit + 1), '--core=0', '--', '/usr/bin/ffmpeg',
            '-nostdin', '-v', 'error', '-threads', '1', '-filter_threads', '1', '-protocol_whitelist', 'file',
            '-i', $input, ...$arguments, '-map', '0:v:0',
            '-ss', (string)$offset, '-t', (string)$duration,
            '-vf', 'scale=960:540:force_original_aspect_ratio=decrease:force_divisible_by=2,pad=960:540:(ow-iw)/2:(oh-ih)/2,fps=15,format=yuv420p',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '27', '-maxrate', '1200k', '-bufsize', '2400k', '-threads', '2',
            '-c:a', 'aac', '-b:a', '64k', '-ar', '48000', '-ac', '2', $output], $deadline, 90);
    }

    private static function run(array $arguments, int $deadline, int $timeout, string $input = '', ?array $environment = null): string
    {
        $remaining = min($timeout, $deadline - time());
        if ($remaining <= 0) {
            throw new RuntimeException('Export deadline exceeded.');
        }
        return cameraArchiveCommand(['/usr/bin/timeout', '-k', '1s', (string)$remaining, ...$arguments], $input, $environment);
    }

    private static function send(string $path, array $request): never
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            jsonResponse(404, ['error' => 'window_missing']);
        }
        $stat = fstat($file);
        $size = (int)($stat['size'] ?? 0);
        $head = $request['head'] ?? false;
        $range = $head ? '' : ($request['range'] ?? '');
        $bytes = Fireball\CameraArchive\MediaResponse::range($range, $size);
        if ($bytes === null) {
            fclose($file);
            header('Content-Range: bytes */' . $size);
            jsonResponse(416, ['error' => 'range']);
        }
        [$first, $last] = $bytes;
        if (fseek($file, $first) !== 0) {
            fclose($file);
            jsonResponse(502, ['error' => 'recording']);
        }
        http_response_code($range === '' ? 200 : 206);
        header('Content-Type: video/mp4');
        header('Accept-Ranges: bytes');
        $length = $last - $first + 1;
        header('Content-Length: ' . ($head ? 0 : $length));
        if ($head) {
            header('X-Archive-Length: ' . $length);
        }
        if ($range !== '') {
            header("Content-Range: bytes $first-$last/$size");
        }
        if (!$head) {
            $remaining = $last - $first + 1;
            while ($remaining > 0 && !connection_aborted()) {
                $chunk = fread($file, min(262144, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        }
        fclose($file);
        exit;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && $argc === 4) {
    require __DIR__ . '/../src/Archive.php';
    require __DIR__ . '/command.php';
    CameraArchiveWindowExport::worker($argv[1], $argv[2], $argv[3]);
}
