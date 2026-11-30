<?php

namespace Fireball\CameraArchive;

use App\Services\ChatCipher;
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

    private function request(array $payload, $file = null): string
    {
        $settings = self::settings();
        if (empty($settings['url']) || empty($settings['token']) || !function_exists('curl_init')) {
            throw new RuntimeException('Настройте HTTPS-обработчик архивов.');
        }
        $token = self::decrypt($settings['token']);
        $curl = curl_init($settings['url']);
        $body = '';
        $length = 0;
        $limit = $file === null ? 65536 : self::MAX_VIDEO;
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $file === null ? 18 : 115,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, &$body, &$length, $limit): int {
                $length += strlen($chunk);
                if ($length > $limit) {
                    return 0;
                }
                if ($file !== null) {
                    return fwrite($file, $chunk) ?: 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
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
