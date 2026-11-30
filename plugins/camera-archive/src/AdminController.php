<?php

namespace Fireball\CameraArchive;

use FBL\Pagination;
use InvalidArgumentException;

final class AdminController
{
    private const URL = '/admin/camera-archive';

    public function index(): string
    {
        $cameras = get_route_param('section') === 'cameras';
        $recorders = array_column(Sources::recorders(), null, 'id');
        $recorderId = $cameras ? Sources::integer(request()->get('recorder'), 1, PHP_INT_MAX) : null;
        $query = request()->get('search');
        $search = is_string($query) ? mb_substr(trim($query), 0, 190) : '';
        $terms = preg_split('/[\s,]+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $rows = [];
        foreach ($cameras ? Sources::channels() : $recorders as $row) {
            $recorder = $cameras ? $recorders[$row['recorder_id']] : $row;
            if ($cameras && $recorderId !== null && $recorderId !== (int)$recorder['id']) {
                continue;
            }
            $row['address'] = Sources::address($row) ?: Sources::address($recorder);
            $row['resource_id'] = (int)($row['local_archive_id'] ?? $row['id']);
            $row['recorder_name'] = $recorder['name'];
            $row['status'] = match (true) {
                empty($row['enabled']) => 'disabled',
                empty($recorder['enabled']) => 'recorder_disabled',
                default => 'enabled',
            };
            $row['status_label'] = return_translation('camera_archive_admin_' . $row['status']);
            $text = mb_strtolower(implode(' ', [$row['resource_id'], $row['name'], $row['address'],
                $cameras ? $recorder['name'] . ' ' . $row['channel'] : $row['host'] . ' ' . $row['sdk_port'],
                $row['status_label'],
            ]));
            foreach ($terms as $term) {
                if (!str_contains($text, $term)) {
                    continue 2;
                }
            }
            $rows[] = $row;
        }

        $perPage = 25;
        $total = count($rows);
        $pagination = new Pagination($total, $perPage);

        return $this->page($cameras ? 'cameras' : 'recorders', 'table', [
            'rows' => array_slice($rows, $pagination->getOffset(), $perPage),
            'pagination' => $total > $perPage ? $pagination->getHtml() : null,
            'total' => $total,
            'search' => $search,
            'recorderId' => $recorderId,
            'recorderFilter' => $cameras && $recorderId !== null ? ($recorders[$recorderId]['name'] ?? '') : '',
            'hasRecorders' => $recorders !== [],
        ]);
    }

    public function editor(): string
    {
        $section = get_route_param('section');
        $cameras = $section === 'cameras';
        $id = (int)get_route_param('id');
        $recorders = array_column(Sources::recorders(), null, 'id');
        $entry = $id === 0 ? [] : ($cameras ? Sources::channel($id) : ($recorders[$id] ?? null));
        if ($entry === null) {
            abort();
        }

        $old = session()->getFlash('camera_archive_form_' . $section . '_' . $id, []);
        $entry = array_replace($entry, $old);
        $recorderId = (int)($entry['recorder_id'] ?? Sources::integer(request()->get('recorder'), 1, PHP_INT_MAX));
        $recordersForForm = $id > 0 && $cameras ? array_intersect_key($recorders, [$recorderId => true]) : $recorders;

        return $this->page($section, $cameras ? 'camera-form' : 'recorder-form', [
            'id' => $id,
            'entry' => $entry,
            'recorders' => $recordersForForm,
            'recorderId' => $recorderId,
        ]);
    }

    public function settings(): string
    {
        $gateway = Gateway::settings();

        return $this->page('settings', 'settings', [
            'gatewayUrl' => (string)($gateway['url'] ?? ''),
            'gatewayConfigured' => !empty($gateway['token']),
        ]);
    }

    private function page(string $section, string $panel, array $data): string
    {
        return plugin_view('camera-archive', 'admin', $data + [
            'section' => $section,
            'panel' => $panel,
            'adminUrl' => base_href(self::URL),
        ]);
    }

    public function save(): never
    {
        $data = request()->getData();
        if (is_string(request()->post('password'))) {
            $data['password'] = request()->post('password');
        }
        $action = get_route_param('action');
        $id = (int)($data['id'] ?? 0);
        $recorderId = (int)($data['recorder_id'] ?? 0);
        $form = null;
        $next = '/settings';
        if ($action === 'recorder' || $action === 'channel') {
            $section = $action === 'recorder' ? 'recorders' : 'cameras';
            $form = '/' . $section . '/' . ($id > 0 ? $id : 'new');
            $next = $action === 'recorder' ? '' : '/cameras';
        } elseif ($action === 'test') {
            $next = $recorderId > 0 ? '/recorders/' . $recorderId : '';
        }

        $error = null;
        try {
            switch ($action) {
                case 'gateway':
                    Gateway::configure($data);
                    break;
                case 'recorder':
                    Sources::saveRecorder($data);
                    break;
                case 'channel':
                    Sources::saveChannel($data);
                    break;
                case 'test':
                    $channel = Sources::integer($data['channel'] ?? '', 1, 4096);
                    if ($channel === null) {
                        throw new InvalidArgumentException(return_translation('camera_archive_admin_test_channel_required'));
                    }
                    $now = time();
                    $clips = (new Gateway())->list(['site_id' => $recorderId, 'channel' => $channel], $now - 86400, $now);
                    session()->setFlash('success', sprintf(return_translation('camera_archive_admin_test_success'), count($clips)));
                    response()->redirect(base_href(self::URL . $next));
            }
            session()->setFlash('success', return_translation('camera_archive_admin_saved'));
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (\Throwable) {
            $error = return_translation($action === 'test' ? 'camera_archive_admin_test_error' : 'camera_archive_admin_save_error');
        }

        if ($error !== null) {
            session()->setFlash('error', $error);
            if ($form !== null) {
                $old = array_intersect_key($data, Sources::ADDRESS_FIELDS + array_flip([
                    'name', 'source_type', 'host', 'sdk_port', 'timezone', 'username', 'channel', 'local_archive_id',
                ]));
                $old = array_map(static fn(mixed $value): string => is_scalar($value) ? (string)$value : '', $old);
                $old['enabled'] = !empty($data['enabled']);
                if ($action === 'channel' && $id === 0) {
                    $old['recorder_id'] = $recorderId;
                }
                session()->setFlash('camera_archive_form_' . $section . '_' . max(0, $id), $old);
                $next = $form;
            }
        }

        response()->redirect(base_href(self::URL . $next));
    }
}
