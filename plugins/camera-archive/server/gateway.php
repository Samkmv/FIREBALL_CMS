<?php

declare(strict_types=1);

// Standalone server endpoint. The CMS calls it over authenticated HTTPS.
require __DIR__ . '/../src/Archive.php';

use Fireball\CameraArchive\Archive;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function jsonResponse(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    exit(json_encode($body, JSON_THROW_ON_ERROR));
}

function command(array $arguments, string $input = '', ?array $environment = null): string
{
    $process = proc_open($arguments, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes, null, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Process unavailable.');
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1], 65536);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0 || $output === false) {
        throw new RuntimeException('Process failed.', $status);
    }

    return $output;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, ['error' => 'method']);
}

$token = (string)getenv('CAMERA_ARCHIVE_TOKEN');
if (!preg_match('/\A[a-fA-F0-9]{64}\z/', $token)
    || !hash_equals('Bearer ' . $token, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
    jsonResponse(401, ['error' => 'authorization']);
}

$raw = file_get_contents('php://input', false, null, 0, 8193);
$data = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true) : null;
if (!is_array($data)
    || !in_array($data['action'] ?? null, ['list', 'video'], true)
    || !is_string($data['host'] ?? null) || !filter_var($data['host'], FILTER_VALIDATE_IP)
    || !is_int($data['port'] ?? null) || $data['port'] < 1 || $data['port'] > 65535
    || !is_int($data['channel'] ?? null) || $data['channel'] < 1 || $data['channel'] > 4096
    || !is_string($data['user'] ?? null) || !is_string($data['password'] ?? null)
    || $data['user'] === '' || $data['password'] === ''
    || max(strlen($data['user']), strlen($data['password'])) > 63
    || preg_match('/[\x00-\x1f\x7f]/', $data['user'] . $data['password'])
    || !is_string($data['timezone'] ?? null) || !in_array($data['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
    || !is_int($data['from'] ?? null) || !is_int($data['to'] ?? null)
    || $data['from'] <= 0 || $data['to'] <= $data['from'] || $data['to'] > time() + 5
    || $data['to'] - $data['from'] > 27 * 3600
    || ($data['action'] === 'video' && Archive::interval($data['from'] . '-' . $data['to']) === null)) {
    jsonResponse(400, ['error' => 'request']);
}

$helper = getenv('CAMERA_ARCHIVE_NETSDK') ?: '/opt/fireball-camera-archive/dahua-archive';
$input = implode("\n", [$data['host'], $data['port'], $data['user'], $data['password']]) . "\n";
$environment = array_intersect_key(getenv(), array_flip(['PATH', 'LD_LIBRARY_PATH', 'LANG']));
$environment['TZ'] = $data['timezone'];
$arguments = [$helper, $data['action'], (string)$data['channel'], (string)$data['from'], (string)$data['to']];

if ($data['action'] === 'list') {
    try {
        $result = command(['/usr/bin/timeout', '-k', '1s', '15s', ...$arguments], $input, $environment);
        $clips = [];
        foreach (explode("\n", trim($result)) as $clipId) {
            $interval = Archive::interval($clipId);
            if ($interval !== null && $interval['from'] < $data['to'] && $interval['to'] > $data['from']) {
                $clips[$clipId] = $clipId;
            }
        }
        jsonResponse(200, ['clips' => array_values($clips)]);
    } catch (RuntimeException $error) {
        $reason = match ($error->getCode()) {
            3 => 'recorder_login',
            4 => 'recorder_query',
            7 => 'recorder_clock',
            default => 'recorder',
        };
        jsonResponse(502, ['error' => $reason]);
    }
}

$directory = (string)getenv('CAMERA_ARCHIVE_CACHE_DIR');
if ($directory === '' || !is_dir($directory) || !is_writable($directory)) {
    jsonResponse(503, ['error' => 'cache']);
}
$id = hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), $token);
$path = $directory . '/' . $id . '.mp4';
// Fixed lock slots avoid growing the number of lock files with recording history.
$lock = fopen($directory . '/lock-' . substr($id, 0, 2), 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    jsonResponse(503, ['error' => 'busy']);
}
$rawFile = $directory . '/' . $id . '.dav';
$temporary = $directory . '/' . $id . '.pending';
$video = false;
try {
    $modified = @filemtime($path);
    if ($modified === false || $modified < time() - 900) {
        @unlink($rawFile);
        @unlink($temporary);
        command(['/usr/bin/timeout', '-k', '1s', '50s', ...$arguments, $rawFile], $input, $environment);
        $probe = '/usr/bin/ffprobe';
        $codec = trim(command(['/usr/bin/timeout', '4s', $probe, '-v', 'error', '-select_streams', 'v:0',
            '-protocol_whitelist', 'file', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', $rawFile]));
        if ($codec === '') {
            throw new RuntimeException('No recording video.');
        }
        $encode = $codec === 'h264' ? ['-c:v', 'copy'] : ['-c:v', 'libx264', '-preset', 'ultrafast'];
        command(['/usr/bin/timeout', '-k', '1s', '45s', '/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-protocol_whitelist', 'file', '-i', $rawFile, '-map', '0:v:0', '-map', '0:a:0?', ...$encode, '-c:a', 'aac',
            '-movflags', '+faststart', '-f', 'mp4', $temporary]);
        $size = filesize($temporary);
        $duration = (float)trim(command(['/usr/bin/timeout', '4s', $probe, '-v', 'error',
            '-show_entries', 'format=duration', '-of', 'csv=p=0', $temporary]));
        if ($size === false || $size <= 0 || $size > 268435456 || $duration <= 0 || $duration > $data['to'] - $data['from']) {
            throw new RuntimeException('Recording exceeds the permitted interval or size.');
        }
        if (!rename($temporary, $path)) {
            throw new RuntimeException('Unable to cache recording.');
        }
    }
    $video = fopen($path, 'rb');
} catch (Throwable) {
    // Errors never include credentials, device paths, or captured process output.
} finally {
    @unlink($rawFile);
    @unlink($temporary);
    flock($lock, LOCK_UN);
    fclose($lock);
}
if ($video === false) {
    jsonResponse(502, ['error' => 'recording']);
}
$stat = fstat($video);
header('Content-Type: video/mp4');
header('Content-Length: ' . $stat['size']);
fpassthru($video);
fclose($video);
