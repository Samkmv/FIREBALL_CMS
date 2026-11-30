<?php

namespace Fireball\CameraArchive;

use InvalidArgumentException;

final class AdminController
{
    public function index(): string
    {
        $gateway = Gateway::settings();

        return plugin_view('camera-archive', 'admin', [
            'title' => return_translation('camera_archive_title'),
            'gatewayUrl' => (string)($gateway['url'] ?? ''),
            'gatewayConfigured' => !empty($gateway['token']),
            'recorders' => Sources::recorders(),
            'channels' => Sources::channels(),
        ]);
    }

    public function save(): never
    {
        $data = request()->getData();
        if (is_string(request()->post('password'))) {
            $data['password'] = request()->post('password');
        }
        $anchor = '';
        try {
            switch (get_route_param('action')) {
                case 'gateway':
                    Gateway::configure($data);
                    break;
                case 'recorder':
                    $anchor = '#archive-recorder-' . Sources::saveRecorder($data);
                    break;
                case 'channel':
                    $anchor = '#archive-recorder-' . (int)($data['recorder_id'] ?? 0);
                    Sources::saveChannel($data);
                    break;
                case 'test':
                    $id = (int)($data['recorder_id'] ?? 0);
                    $anchor = '#archive-recorder-' . $id;
                    $channel = Sources::integer($data['channel'] ?? '', 1, 4096);
                    if ($channel === null) {
                        throw new InvalidArgumentException('Укажите номер канала для проверки.');
                    }
                    $now = time();
                    $clips = (new Gateway())->list(['site_id' => $id, 'channel' => $channel], $now - 86400, $now);
                    session()->setFlash('success', 'Запрос к регистратору выполнен. Фрагментов за последние сутки: ' . count($clips));
                    response()->redirect(base_href('/admin/camera-archive') . $anchor);
            }
            session()->setFlash('success', 'Настройки архива сохранены.');
        } catch (InvalidArgumentException $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable) {
            session()->setFlash('error', 'Операция не выполнена. Проверьте настройки обработчика, регистратора и канала.');
        }

        response()->redirect(base_href('/admin/camera-archive') . $anchor);
    }
}
