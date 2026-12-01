<?php
// No database or external requests: verify factual client identity selection.
require dirname(__DIR__) . '/src/Services/RemoteClientCredentialService.php';
require dirname(__DIR__) . '/src/Services/ConfigurationSyncService.php';
$service = new Fireball\VpnManagerV2\Services\ConfigurationSyncService();
$match = new ReflectionMethod($service, 'match');
$index = new ReflectionMethod($service, 'indexRemoteClients');
$lookup = static fn(array $node, array $remotes): array => $match->invoke($service, $node, $index->invoke($service, $remotes));
$node = ['client_uuid' => 'local-uuid', 'client_email' => 'local-owner', 'remote_client_name' => '',
    'remote_client_id' => '123', 'client_sub_id' => 'shared-subscription', 'inbound_id' => 1];
$remote = static fn(string $uuid, string $name, string $id = '123'): array => [
    'inbound' => ['id' => 1], 'identity' => ['uuid' => $uuid, 'name' => $name,
        'remote_client_id' => $id, 'sub_id' => 'shared-subscription']];
$assert = static function (bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } };
$unrelated = $remote('other-uuid', 'other-owner');
$result = $lookup($node, [$unrelated]);
$assert($result['remote'] === null && !$result['conflict'], 'Reused numeric id or shared subscription id bound a different client');
$actual = $remote('local-uuid', 'local-owner', '456');
$result = $lookup($node, [$unrelated, $actual]);
$assert($result['remote'] === $actual && !$result['conflict'], 'Actual credential and email lost to a reused REST id');
$result = $lookup($node, [$actual, $actual]);
$assert($result['remote'] === null && $result['conflict'] === 'ambiguous_match', 'Duplicate identities were not flagged');
$changedCredential = $remote('new-uuid', 'local-owner', '456');
$result = $lookup($node, [$unrelated, $changedCredential]);
$assert($result['remote'] === $changedCredential, 'A stable email cannot reconcile an explicitly changed panel credential');
$confirmed = array_replace($node, ['last_seen_remote_at' => '2026-12-01 00:00:00']);
$result = $lookup($confirmed, [$changedCredential]);
$assert($result['remote'] === null && $result['conflict'] === 'credential_mismatch',
    'An untrusted client with a reused email replaced a confirmed credential');
$result = $lookup($confirmed, [$changedCredential, $actual]);
$assert($result['remote'] === $actual && $result['conflict'] === null, 'Credential mismatch hid the confirmed identity');
$result = $lookup(array_replace($node, ['sync_status' => 'replacement_pending']), [$changedCredential]);
$assert($result['remote'] === null && $result['conflict'] === 'credential_mismatch',
    'Recovery matched an existing client with a different credential');
$differentSubId = $actual;
$differentSubId['identity']['sub_id'] = 'other-subscription';
$result = $lookup($confirmed, [$differentSubId]);
$assert($result['remote'] === null && $result['conflict'] === 'client_sub_id_mismatch',
    'The remote inventory overwrote a confirmed subId');
echo "PASS configuration client identities: bootstrap, confirmed credentials and ambiguity\n";
