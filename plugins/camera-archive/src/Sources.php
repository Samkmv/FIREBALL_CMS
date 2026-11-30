<?php

namespace Fireball\CameraArchive;

use App\Services\ChatCipher;
use InvalidArgumentException;

final class Sources
{
    public const ADDRESS_FIELDS = ['city' => 120, 'street' => 190, 'house' => 50];

    private static ?array $active = null;

    public static function cameras(): array
    {
        if (self::$active !== null) {
            return self::$active;
        }

        $rows = db()->query(
            "SELECT COALESCE(c.local_archive_id, c.id) AS id, c.name, c.channel, r.name AS site_name,
                    r.id AS site_id, r.host
             FROM camera_archive_channels c JOIN camera_archive_recorders r ON r.id = c.recorder_id
             WHERE c.enabled = 1 AND r.enabled = 1 ORDER BY r.name, c.channel"
        )->get() ?: [];

        return self::$active = array_column($rows, null, 'id');
    }

    public static function recorders(): array
    {
        return db()->query(
            "SELECT id, name, host, sdk_port, timezone, username, enabled, city, street, house,
                    (password_encrypted <> '') AS has_password FROM camera_archive_recorders ORDER BY name, id"
        )->get() ?: [];
    }

    public static function channels(): array
    {
        return db()->query('SELECT * FROM camera_archive_channels ORDER BY recorder_id, channel')->get() ?: [];
    }

    public static function channel(int $id): ?array
    {
        return db()->query('SELECT * FROM camera_archive_channels WHERE id = ?', [$id])->getOne() ?: null;
    }

    public static function address(array $source): string
    {
        return implode(', ', array_filter([$source['city'] ?? '', $source['street'] ?? '', $source['house'] ?? ''],
            static fn(string $part): bool => $part !== ''));
    }

    public static function recorder(int $id): ?array
    {
        return db()->query('SELECT * FROM camera_archive_recorders WHERE id = ?', [$id])->getOne() ?: null;
    }

    public static function saveRecorder(array $data): int
    {
        $id = (int)($data['id'] ?? 0);
        $existing = $id > 0 ? self::recorder($id) : null;
        if ($id > 0 && $existing === null) {
            throw new InvalidArgumentException('Регистратор не найден.');
        }
        $name = self::name($data['name'] ?? '');
        $host = trim((string)($data['host'] ?? ''));
        $username = trim((string)($data['username'] ?? ''));
        $port = self::integer($data['sdk_port'] ?? '', 1, 65535);
        $timezone = (string)($data['timezone'] ?? '');
        $password = (string)($data['password'] ?? '');
        if (($data['source_type'] ?? null) === 'local') {
            $host = '';
        } elseif (($data['source_type'] ?? null) === 'dahua' && $host === '') {
            throw new InvalidArgumentException(return_translation('camera_archive_admin_host_required'));
        }
        if ($host !== '' && (!filter_var($host, FILTER_VALIDATE_IP) || $username === '' || $port === null
            || preg_match('/[\x00-\x1f\x7f]/', $username . $password) || strlen($username) > 63 || strlen($password) > 63
            || !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))) {
            throw new InvalidArgumentException('Укажите IP, порт DMSS, часовой пояс и логин регистратора. Логин и пароль — до 63 байт.');
        }
        $encrypted = $existing['password_encrypted'] ?? '';
        if ($password !== '' && $host !== '') {
            $encrypted = self::encrypt($password);
        }
        $enabled = empty($data['enabled']) ? 0 : 1;
        if ($host !== '' && $enabled && $encrypted === '') {
            throw new InvalidArgumentException('Введите пароль перед включением регистратора.');
        }
        if ($existing !== null && ($existing['host'] === '') !== ($host === '')) {
            throw new InvalidArgumentException('Для другого типа источника добавьте новый регистратор.');
        }

        $address = self::addressValues($data, $existing ?? []);
        $values = [$name, $host, $port ?? 37777, $host === '' ? 'Europe/Moscow' : $timezone,
            $host === '' ? '' : $username, $host === '' ? '' : $encrypted, $enabled, ...$address];
        if ($existing !== null) {
            // Preserve a password submitted concurrently when this form leaves it blank.
            if ($password === '' && $host !== '') {
                unset($values[5]);
                db()->query(
                    'UPDATE camera_archive_recorders SET name=?, host=?, sdk_port=?, timezone=?, username=?, enabled=?, city=?, street=?, house=? WHERE id=?',
                    [...array_values($values), $id]
                );
            } else {
                db()->query(
                    'UPDATE camera_archive_recorders SET name=?, host=?, sdk_port=?, timezone=?, username=?, password_encrypted=?, enabled=?, city=?, street=?, house=? WHERE id=?',
                    [...$values, $id]
                );
            }
            return $id;
        }

        db()->query(
            'INSERT INTO camera_archive_recorders (name, host, sdk_port, timezone, username, password_encrypted, enabled, city, street, house) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $values
        );

        return (int)db()->getInsertId();
    }

    public static function saveChannel(array $data): void
    {
        $id = (int)($data['id'] ?? 0);
        $existing = $id > 0 ? self::channel($id) : null;
        $recorderId = (int)($data['recorder_id'] ?? 0);
        if ($id > 0 && ($existing === null || (int)$existing['recorder_id'] !== $recorderId)) {
            throw new InvalidArgumentException(return_translation('camera_archive_admin_camera_recorder_mismatch'));
        }
        $recorder = self::recorder($recorderId);
        $channel = self::integer($data['channel'] ?? '', 1, 4096);
        $name = self::name($data['name'] ?? '');
        $legacyId = self::integer($data['local_archive_id'] ?? '', 1, 1000000);
        $local = $recorder !== null && $recorder['host'] === '';
        if ($recorder === null || $channel === null || ($local && $legacyId === null)) {
            throw new InvalidArgumentException('Укажите канал от 1 до 4096 и ID каталога для локального источника.');
        }
        $values = [$channel, $name, $local ? $legacyId : null, empty($data['enabled']) ? 0 : 1,
            ...self::addressValues($data, $existing ?? [])];
        if ($id > 0) {
            db()->query(
                'UPDATE camera_archive_channels SET channel=?, name=?, local_archive_id=?, enabled=?, city=?, street=?, house=? WHERE id=? AND recorder_id=?',
                [...$values, $id, $recorderId]
            );
            return;
        }
        db()->query(
            'INSERT INTO camera_archive_channels (channel, name, local_archive_id, enabled, city, street, house, recorder_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [...$values, $recorderId]
        );
    }

    private static function addressValues(array $data, array $existing): array
    {
        if (array_intersect_key($data, self::ADDRESS_FIELDS) === []) {
            $data = $existing;
        }
        $values = [];
        foreach (self::ADDRESS_FIELDS as $key => $limit) {
            $value = $data[$key] ?? '';
            if (!is_string($value) || mb_strlen($value = trim($value)) > $limit) {
                throw new InvalidArgumentException(return_translation('camera_archive_admin_address_invalid'));
            }
            $values[] = $value;
        }
        $filled = array_filter($values, static fn(string $value): bool => $value !== '');
        if ($filled !== [] && count($filled) !== count($values)) {
            throw new InvalidArgumentException(return_translation('camera_archive_admin_address_invalid'));
        }

        return $values;
    }

    public static function integer(mixed $value, int $min, int $max): ?int
    {
        if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)) {
            return null;
        }
        $int = (int)$value;

        return $int >= $min && $int <= $max ? $int : null;
    }

    public static function encrypt(string $value): string
    {
        if (!defined('CHAT_ENCRYPTION_KEY') || !CHAT_ENCRYPTION_KEY || CHAT_ENCRYPTION_KEY === 'change-this-chat-key-in-production') {
            throw new InvalidArgumentException('В конфигурации CMS нужен установленный ключ шифрования.');
        }

        return ChatCipher::encrypt(base64_encode($value));
    }

    private static function name(mixed $value): string
    {
        $name = trim((string)$value);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new InvalidArgumentException('Укажите название до 190 символов.');
        }

        return $name;
    }
}
