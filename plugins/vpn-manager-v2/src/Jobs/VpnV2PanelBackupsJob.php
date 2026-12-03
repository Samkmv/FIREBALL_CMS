<?php

namespace Fireball\VpnManagerV2\Jobs;

use Fireball\VpnManagerV2\Repositories\PanelBackupScheduleRepository;
use Fireball\VpnManagerV2\Services\PanelBackupService;

final class VpnV2PanelBackupsJob
{
    public function __construct(private readonly ?PanelBackupService $backups = null)
    {
    }

    public function handle(): array
    {
        $schedules = new PanelBackupScheduleRepository();
        $backups = $this->backups ?? new PanelBackupService();
        $summary = ['completed' => 0, 'failed' => 0];
        foreach ($schedules->due() as $schedule) {
            $startedAt = date('Y-m-d H:i:s');
            if (!$schedules->reserve($schedule, $startedAt)) {
                continue;
            }
            $id = (int)$schedule['server_id'];
            try {
                $backups->create($id, null, scheduledAt: $startedAt);
                $schedules->finish($id, $startedAt, true);
                $summary['completed']++;
            } catch (\Exception) {
                $schedules->finish($id, $startedAt, false);
                $summary['failed']++;
            }
        }
        return $summary;
    }
}
