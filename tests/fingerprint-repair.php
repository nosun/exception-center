<?php

declare(strict_types=1);

use Nosun\ExceptionCenter\Center\FingerprintNormalizer;

// Isolate the repair scenarios from the transport and aggregation suite.
$db->beginTransaction();
$repairIngestor = new \Nosun\ExceptionCenter\Receiving\EventIngestor($db);
$repairAggregator = new \Nosun\ExceptionCenter\Center\DatabaseGroupAggregator($db);
$repairCodec = new \Nosun\ExceptionCenter\Transport\EventCodec();
$makeMissing = static fn (int $suffix = 0, string $site = 'drw') => \Nosun\ExceptionCenter\Data\ExceptionEvent::manual(
    'Illuminate\\Database\\QueryException', 'P2',
    "SQLSTATE[42S22]: Unknown column 'field_builtinbra' in 'field list' (SQL: update `dorriswedding`.`products` set `name` = 'Title', `field_extra{$suffix}` = 'Yes')",
    source: new \Nosun\ExceptionCenter\Data\ExceptionContext('tradeManager', 'tradeManager', $site, 'testing', 'http', 'admin.products.update'),
    category: 'application',
);
foreach ([0, 0, 1, 0, 2, 3] as $n) {
    $missing = $makeMissing($n);
    $repairIngestor->ingest($repairCodec->encode($missing), 'testing');
    $db->table('exception_events')->where('event_id', $missing->eventId)->update(['fingerprint' => hash('sha256', "legacy-{$n}")]);
}
$repairAggregator->aggregate(100);
$repairIds = $db->table('exception_groups')->orderBy('id')->pluck('id')->all();
$primaryId = $repairIds[0];
$db->table('exception_notifications')->insert([
    'group_id' => $repairIds[1], 'channel_code' => 'orca_panshi', 'notification_type' => 'production_exception',
    'dedupe_key' => 'historical-delivery', 'status' => 'sent', 'attempts' => 1,
    'payload_summary_json' => json_encode(['group_id' => $repairIds[1], 'occurrence_count' => 1]),
]);
$notificationHistory = $db->table('exception_notifications')->get()->toJson();
$originalEvents = $db->table('exception_events')->get()->toJson();
$originalGroups = $db->table('exception_groups')->get()->toJson();
$normalizer = new FingerprintNormalizer($db);
$plan = $normalizer->normalize($repairIds);
check($plan['event_count'] === 6 && $plan['changed_events'] === 6 && count($plan['alias_group_ids']) === 3, 'repair previews four groups and six retained events');
check($db->table('exception_events')->get()->toJson() === $originalEvents && $db->table('exception_groups')->get()->toJson() === $originalGroups, 'repair preview performs no writes');
rejects(fn () => $normalizer->normalize($repairIds, true), 'repair requires a reviewed event count');
rejects(fn () => $normalizer->normalize($repairIds, true, 5), 'repair refuses a stale reviewed event count');
$db->table('exception_groups')->where('id', $primaryId)->increment('occurrence_count');
rejects(fn () => $normalizer->normalize($repairIds), 'repair refuses counts that include pruned events');
$db->table('exception_groups')->where('id', $primaryId)->decrement('occurrence_count');
$db->table('exception_notifications')->update(['status' => 'pending']);
rejects(fn () => $normalizer->normalize($repairIds), 'repair refuses outstanding notifications');
$db->table('exception_notifications')->update(['status' => 'sent']);
$foreignEvent = $makeMissing(site: 'drb');
$repairIngestor->ingest($repairCodec->encode($foreignEvent), 'testing');
$repairAggregator->aggregate(100);
$foreignGroupId = $db->table('exception_events')->where('event_id', $foreignEvent->eventId)->value('group_id');
rejects(fn () => $normalizer->normalize([...$repairIds, $foreignGroupId]), 'repair refuses to merge across instances');
$db->table('exception_groups')->where('id', $primaryId)->update(['status' => 'resolved']);
rejects(fn () => $normalizer->normalize($repairIds), 'repair refuses resolved workflow states');
$db->table('exception_groups')->where('id', $primaryId)->update(['status' => 'new']);
$db->statement("CREATE TRIGGER fail_repair BEFORE UPDATE OF fingerprint ON exception_groups BEGIN SELECT RAISE(ABORT, 'test failure'); END");
rejects(fn () => $normalizer->normalize($repairIds, true, 6), 'repair aborts on write failure');
check($db->table('exception_events')->whereIn('group_id', $repairIds)->get()->toJson() === $originalEvents, 'repair rolls event updates back when group updates fail');
$db->statement('DROP TRIGGER fail_repair');
$normalizer->normalize($repairIds, true, 6);
check($db->table('exception_events')->whereIn('group_id', $repairIds)->count() === 6
    && $db->table('exception_events')->where('group_id', $primaryId)->distinct()->count('fingerprint') === 1
    && (int) $db->table('exception_groups')->where('id', $primaryId)->value('occurrence_count') === 6, 'repair conserves six events under a single canonical group');
check($db->table('exception_groups')->whereIn('id', $plan['alias_group_ids'])->where('status', 'ignored')->where('resolution_code', 'fingerprint_merged')->count() === 3
    && $db->table('exception_groups')->whereIn('id', $repairIds)->sum('occurrence_count') === 6, 'repair preserves alias group IDs without double counting');
check($db->table('exception_notifications')->get()->toJson() === $notificationHistory, 'repair preserves delivery receipts, payloads and dedupe keys unchanged');
check($normalizer->normalize($repairIds, true, 6)['changed_events'] === 0, 'repeating an applied repair is idempotent');
$followup = $makeMissing(99);
$followupWire = $repairCodec->encode($followup);
$repairIngestor->ingest($followupWire, 'testing');
$repairAggregator->aggregate(100);
check((int) $db->table('exception_events')->where('event_id', $followup->eventId)->value('group_id') === $primaryId
    && (int) $db->table('exception_groups')->where('id', $primaryId)->value('occurrence_count') === 7, 'a new SQL field list joins the repaired primary group');
check(!$repairIngestor->ingest($followupWire, 'testing'), 'new fingerprint rules preserve event delivery idempotence');
check(\Illuminate\Support\Facades\Artisan::call('exception-center:normalize-fingerprints') === 1, 'repair CLI rejects an unbounded group selection');
$db->rollBack();
