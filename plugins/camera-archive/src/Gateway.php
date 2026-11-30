<?php

namespace Fireball\CameraArchive;

use App\Services\ChatCipher;
use FBL\UpdateLock;
use InvalidArgumentException;
use RuntimeException;

final class Gateway
{
    private const MAX_VIDEO = 268435456;
    // Mirrors the clock tolerance in the standalone NetSDK helper.
    private const RECORDER_CLOCK_MARGIN = 5;

    public static function settings(): array
    {
        return (array)plugin_setting('camera-archive', 'gateway', []);
    }

    public static function configure(array $data): void
    {
        $url = trim((string)($data['url'] ?? ''));
        $parsed = parse_url($url);
        $token = trim((string)($data['token'] ?? ''));
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || ($parsed['scheme'] ?? '') !== 'https'
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['fragment']) || isset($parsed['query']))) {
            throw new InvalidArgumentException('Укажите полный HTTPS-адрес обработчика архива.');
        }
        if ($token !== '' && !preg_match('/\A[a-fA-F0-9]{64}\z/', $token)) {
            throw new InvalidArgumentException('Токен обработчика должен содержать 64 шестнадцатеричных символа.');
        }
        $encrypted = $token !== '' ? Sources::encrypt($token) : (self::settings()['token'] ?? '');
        if ($url !== '' && $encrypted === '') {
            throw new InvalidArgumentException('Введите токен обработчика.');
        }
        plugin_setting_set('camera-archive', 'gateway', ['url' => $url, 'token' => $encrypted]);
    }

    public function list(array $camera, int $from, int $to): array
    {
        $payload = $this->payload($camera, $from, $to, 'list');
        $data = json_decode($this->request($payload), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data['clips'] ?? null)) {
            throw new RuntimeException('Обработчик вернул неверный список записей.');
        }
        $clips = [];
        foreach ($data['clips'] as $id) {
            $clip = is_string($id) ? Archive::interval($id) : null;
            if ($clip !== null && $clip['from'] < $to && $clip['to'] > $from) {
                $recordedFrom = $clip['from'] + self::RECORDER_CLOCK_MARGIN;
                $recordedTo = $clip['to'] - self::RECORDER_CLOCK_MARGIN - 1;
                if ($recordedTo >= $recordedFrom) {
                    $clips[$id] = $clip + ['recorded_from' => $recordedFrom, 'recorded_to' => $recordedTo];
                }
            }
        }
        uasort($clips, static fn(array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

        return $clips;
    }

    public function video(array $camera, array $clip)
    {
        $payload = $this->payload($camera, $clip['from'], $clip['to'], 'video');
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Не удалось открыть временный файл архива.');
        }
        try {
            $this->request($payload, $file);
            return $file;
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        }
    }

    public function windowState(array $camera, array $clip, array $access, bool $prepare): string
    {
        $payload = $this->windowPayload($camera, $clip, $access, $prepare ? 'window_prepare' : 'window_status');
        $data = json_decode($this->request($payload), true, 8, JSON_THROW_ON_ERROR);
        $state = $data['state'] ?? '';
        if (!in_array($state, ['ready', 'preparing', 'busy', 'missing', 'failed'], true)) {
            throw new RuntimeException('Invalid archive export response.');
        }
        return $state;
    }

    public function streamWindow(array $camera, array $clip, array $access, string $filename, bool $download): never
    {
        $head = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD';
        $range = $head || isset($_SERVER['HTTP_IF_RANGE']) ? '' : (string)($_SERVER['HTTP_RANGE'] ?? '');
        $payload = $this->windowPayload($camera, $clip, $access, 'window_video') + ['head' => $head, 'range' => $range];
        $curl = $this->connection($payload, 115);
        UpdateLock::stream(static function () use ($curl, $filename, $download, $head): void {
            @ini_set('zlib.output_compression', '0');
            $status = 0;
            $headers = [];
            $send = false;
            $written = 0;
            $length = 0;
            curl_setopt($curl, CURLOPT_HEADERFUNCTION, static function ($handle, string $line) use (
                &$status, &$headers, &$send, &$length, $filename, $download, $head
            ): int {
                if (preg_match('~^HTTP/\S+ (\d{3})~', $line, $match)) {
                    $status = (int)$match[1];
                    $headers = [];
                } elseif (trim($line) === '') {
                    $sizeHeader = $head ? 'x-archive-length' : 'content-length';
                    $length = (int)($headers[$sizeHeader] ?? 0);
                    $contentRange = $headers['content-range'] ?? '';
                    if (in_array($status, [200, 206], true) && ($headers['content-type'] ?? '') === 'video/mp4'
                        && $length > 0 && $length <= self::MAX_VIDEO
                        && ($status !== 206 || preg_match('~\Abytes \d+-\d+/\d+\z~', $contentRange))) {
                        http_response_code($status);
                        header('Content-Type: video/mp4');
                        header('Accept-Ranges: bytes');
                        header('Content-Length: ' . $length);
                        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
                        if ($status === 206) {
                            header('Content-Range: ' . $contentRange);
                        }
                        $send = true;
                    }
                } elseif (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $headers[strtolower($key)] = trim($value);
                }
                return strlen($line);
            });
            curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$send, &$written, &$length, $head): int {
                $bytes = strlen($chunk);
                if ($send && !$head) {
                    $written += $bytes;
                    if ($written > $length || connection_aborted()) {
                        return 0;
                    }
                    echo $chunk;
                }
                return $bytes;
            });
            curl_exec($curl);
            if (!$send && !headers_sent()) {
                $contentRange = $headers['content-range'] ?? '';
                if ($status === 416 && preg_match('~\Abytes \*/\d+\z~', $contentRange)) {
                    header('Content-Range: ' . $contentRange);
                }
                http_response_code(in_array($status, [403, 404, 416], true) ? $status : 502);
                header('Content-Length: 0');
            }
        }, db());
    }

    private function windowPayload(array $camera, array $clip, array $access, string $action): array
    {
        return $this->payload($camera, $clip['from'], $clip['to'], $action)
            + ['access_from' => $access['from'], 'access_to' => $access['to']];
    }

    private function payload(array $camera, int $from, int $to, string $action): array
    {
        $recorder = Sources::recorder((int)$camera['site_id']);
        if ($recorder === null || $recorder['host'] === '') {
            throw new RuntimeException('Регистратор не настроен.');
        }

        return [
            'action' => $action, 'host' => $recorder['host'], 'port' => (int)$recorder['sdk_port'],
            'user' => $recorder['username'], 'password' => self::decrypt($recorder['password_encrypted']),
            'timezone' => $recorder['timezone'], 'channel' => (int)$camera['channel'],
            'from' => $from, 'to' => $to,
        ];
    }

    private static function decrypt(string $value): string
    {
        $plain = base64_decode(ChatCipher::decrypt($value), true);
        if ($plain === false || $plain === '') {
            throw new RuntimeException('Не удалось расшифровать настройки архива.');
        }

        return $plain;
    }

    private function connection(array $payload, int $timeout): \CurlHandle
    {
        $settings = self::settings();
        if (empty($settings['url']) || empty($settings['token']) || !function_exists('curl_init')) {
            throw new RuntimeException('Настройте HTTPS-обработчик архивов.');
        }
        $token = self::decrypt($settings['token']);
        $curl = curl_init($settings['url']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
        ]);
        return $curl;
    }

    private function request(array $payload, $file = null): string
    {
        $curl = $this->connection($payload, $file === null ? 18 : 115);
        $body = '';
        $length = 0;
        $limit = $file === null ? 65536 : self::MAX_VIDEO;
        curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use ($file, &$body, &$length, $limit): int {
                $length += strlen($chunk);
                if ($length > $limit) {
                    return 0;
                }
                if ($file !== null) {
                    return fwrite($file, $chunk) ?: 0;
                }
                $body .= $chunk;

                return strlen($chunk);
        });
        $success = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $type = curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        if ($file === null && $success && $status !== 200) {
            $error = json_decode($body, true);
            throw new InvalidArgumentException(match ($error['error'] ?? '') {
                'authorization' => 'Обработчик отклонил токен. Проверьте, что токены совпадают.',
                'recorder_login' => 'Обработчик не смог войти на регистратор. Проверьте IP, порт DMSS, логин и пароль.',
                'recorder_query' => 'Регистратор отклонил запрос списка записей. Проверьте номер канала и права просмотра архива.',
                'recorder_clock' => 'Проверьте время регистратора и часовой пояс в его карточке.',
                default => 'Обработчик архива вернул ошибку. Проверьте его настройки и соединение с регистратором.',
            });
        }
        if (!$success || $status !== 200 || $length === 0 || ($file !== null && $type !== 'video/mp4')) {
            throw new RuntimeException('Не удалось получить запись или список записей от обработчика.');
        }

        return $body;
    }
}
