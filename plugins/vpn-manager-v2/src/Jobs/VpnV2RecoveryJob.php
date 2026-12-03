<?php

namespace Fireball\VpnManagerV2\Jobs;

use Fireball\VpnManagerV2\Services\RemoteOperationProcessor;

final class VpnV2RecoveryJob
{
    public function handle(): array
    {
        return (new RemoteOperationProcessor())->processDue(5, ['recover_server_batch']);
    }
}
