<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require_once __DIR__ . '/../topology/PhysicalDeviceIdentity.php';
use Modules\NetworkTopology\Topology\PhysicalDeviceIdentity;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$now = 1800000000;
function sample(string $oid, string $value): array {
    global $now;
    return ['hostid'=>'100','type'=>'20','status'=>'0','state'=>'0',
        'lastclock'=>$now,'snmp_oid'=>$oid,'lastvalue'=>$value];
}
$prefix = '1.3.6.1.2.1.47.1.1.1.1.';
$items = [
    sample('.1.3.6.1.2.1.1.2.0','.1.3.6.1.4.1.32473.1'),
    sample($prefix.'5.10','3'),
    sample($prefix.'8.10','A'),
    sample($prefix.'12.10','Synthetic'),
    sample($prefix.'13.10','Fixture-24'),
    sample($prefix.'5.20','10'),
    sample($prefix.'13.20','Not a chassis')
];
$expected = ['sysobjectid'=>'1.3.6.1.4.1.32473.1',
    'vendor'=>'Synthetic','model'=>'Fixture-24','revision'=>'A'];
check(PhysicalDeviceIdentity::collect($items,'100',$now) === $expected,'exact chassis identity');
foreach (['hostid'=>'999','type'=>'18','status'=>'1','state'=>'1','lastclock'=>$now-901,
        'snmp_oid'=>'unverified.oid','lastvalue'=>''] as $field=>$value) {
    $bad = $items; $bad[4][$field] = $value;
    check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'reject '.$field);
}
$bad = $items; $bad[] = sample($prefix.'13.10','Other');
check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'conflicting model');
$bad = $items; $bad[] = sample($prefix.'5.20','3');
check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'conflicting class');
$bad = $items; $bad[] = sample($prefix.'5.30','3');
check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'multiple chassis');
$bad = $items; $bad[] = sample('.1.3.6.1.2.1.1.2.0','1.3.6.1.4.1.32473.2');
check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'conflicting object IDs');
$bad = $items; $bad[4]['lastclock'] = $now+61;
check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'future sample');
check(PhysicalDeviceIdentity::collect(array_reverse($items),'100',$now) === $expected,'order independence');
$wrapped = array_map(static function (array $item): array {
    $item['snmp_oid'] = 'get[' . $item['snmp_oid'] . ']';
    return $item;
}, $items);
check(PhysicalDeviceIdentity::collect($wrapped,'100',$now) === $expected,'numeric get wrapper');
foreach (['walk[1.3.6.1.2.1.1.2.0]','get[1.3.6.1.2.1.1.2.0,1.3.6.1.2.1.1.1.0]','get[sysObjectID.0]'] as $oid) {
    $bad = $wrapped; $bad[0]['snmp_oid'] = $oid;
    check(PhysicalDeviceIdentity::collect($bad,'100',$now) === null,'reject non-exact OID '.$oid);
}
$e = PhysicalDeviceIdentity::evidence([$items[0]],'100',$now);
check(!$e['conflict'] && $e['complete'] === null && $e['partial']['sysobjectid'] === $expected['sysobjectid'],'partial sysobjectid retained');
$e = PhysicalDeviceIdentity::evidence([],'100',$now);
check(!$e['conflict'] && $e['partial'] === [] && $e['complete'] === null,'absent identity distinct');
$bad = $items; $bad[] = sample($prefix.'13.10','Other');
check(PhysicalDeviceIdentity::evidence($bad,'100',$now)['conflict'],'conflicting model retained');
$bad = [$items[0],$items[4]];
$e = PhysicalDeviceIdentity::evidence($bad,'100',$now);
check(!$e['conflict'] && $e['incomplete'] && $e['complete'] === null,'unclassified identity stays incomplete, not contradictory');

$static = $items;
$static[0] = array_replace($static[0],['lastclock'=>$now-36000,'delay'=>'15m','preprocessing'=>[['type'=>'20','params'=>'12h']]]);
check(PhysicalDeviceIdentity::collect($static,'100',$now) === $expected,'heartbeat retains static identity');
$static[0]['lastclock'] = $now-45001;
check(PhysicalDeviceIdentity::collect($static,'100',$now) === null,'expired heartbeat identity');

$descr = sample('get[1.3.6.1.2.1.1.1.0]','Synthetic switch');
$e = PhysicalDeviceIdentity::evidence([$items[0],$descr],'100',$now);
check($e['sysdescr'] === 'Synthetic switch' && !$e['conflict'] && $e['complete'] === null,'description separate from chassis');
$stale = array_replace($descr,['lastclock'=>$now-901]);
check(PhysicalDeviceIdentity::evidence([$items[0],$stale],'100',$now)['sysdescr'] === null,'stale description rejected');
$other = array_replace($descr,['lastvalue'=>'Other switch']);
check(PhysicalDeviceIdentity::evidence([$items[0],$descr,$other],'100',$now)['conflict'],'conflicting descriptions rejected');
echo "PhysicalDeviceIdentityTest PASS\n";
