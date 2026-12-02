<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require_once __DIR__ . '/../topology/FdbParser.php';
require_once __DIR__ . '/../topology/PortInventory.php';
use Modules\NetworkTopology\Topology\PortInventory;
$now = 2000000000;
function sample(string $key, $value, array $extra = []): array {
    return $extra + ['hostid'=>'1','status'=>'0','state'=>'0','type'=>'20','lastclock'=>2000000000,'key_'=>$key,'lastvalue'=>$value,'units'=>preg_match('/^net\.if\.(in|out|speed)\[/', $key) ? 'bps' : ''];
}
function check($actual, $expected): void {
    if ($actual !== $expected) {
        fwrite(STDERR, var_export([$actual,$expected],true));
        exit(1);
    }
}
$rows = PortInventory::build([
    sample('net.if.type[17]',6), sample('net.if.status[ifOperStatus.17]',1),
    sample('net.if.status[ifAdminStatus.17]',2), sample('net.if.in[ifHCInOctets.17]',0),
    sample('net.if.out[17]',100), sample('net.if.out[ifHCOutOctets.17]',200),
    sample('net.if.speed[17]',1000000000), sample('ifName[17]','Gi1/0/5'),
    sample('net.if.type[501]',161), sample('net.if.type[502]',135),
    sample('net.if.type[99]',6,['hostid'=>'2']),
    sample('net.if.type[98]',6,['lastclock'=>$now-901]),
    sample('net.if.type[97]',6,['state'=>'1']),
    sample('net.if.type[96]',6,['type'=>'0']),
    sample('net.if.type[95]',6,['status'=>'1']),
    sample('net.if.type[eth0]',6),
    sample('net.if.in[ifOperStatus.94]',10),
    sample('net.if.speed[17]',4294967295)
], '1', $now);
check(array_column($rows,'ifindex'),['17','501','502']);
check(array_column($rows,'kind'),['ethernet_candidate','aggregation','vlan']);
check($rows[0]['connector_confirmed'],false);
check($rows[0]['position'],null);
check($rows[0]['fields']['in_bps']['value'],0.0);
check(isset($rows[0]['fields']['out_bps']),false);
check($rows[0]['fields']['oper_status']['value'],1);
check($rows[0]['fields']['admin_status']['value'],2);
check($rows[0]['fields']['if_name']['value'],'Gi1/0/5');
check($rows[0]['fields']['speed_bps']['value'],1000000000.0);
check(PortInventory::build([], '1', $now),[]);
$extra = PortInventory::build([
    sample('net.if.type[1]',6,['type'=>'18','snmp_master_verified'=>true]),
    sample('net.if.type[2]',6,['type'=>'18']),
    sample('net.if.in[1]',5,['units'=>'Bps']),
    sample('net.if.in.errors[ifInErrors.1]',4,['preprocessing'=>[['type'=>'10']]]),
    sample('net.if.out.errors[ifOutErrors.1]',100)
], '1', $now);
check(array_column($extra,'ifindex'),['1']);
check(isset($extra[0]['fields']['in_bps']),false);
check($extra[0]['fields']['in_errors_ps']['value'],4.0);
check(isset($extra[0]['fields']['out_errors_ps']),false);
// Counter rates: exact extraction, conversion, heartbeat; zero is a value.
foreach (['in_errors'=>14,'out_errors'=>20,'in_discards'=>13,'out_discards'=>19] as $metric=>$column) {
    [$direction,$suffix] = explode('_',$metric);
    $key = 'net.if.'.$direction.'.'.$suffix.'[if'.ucfirst($direction).ucfirst($suffix).'.17]';
    $oid = '1.3.6.1.2.1.2.2.1.'.$column.'.17';
    $dependent = ['type'=>'18','snmp_master_verified'=>true,
        'snmp_master_oid'=>'walk[1.3.6.1.2.1.2.2.1.'.$column.']',
        'preprocessing'=>[['type'=>'28','params'=>$oid."\n0"],['type'=>'10'],['type'=>'20','params'=>'3m']]];
    $read = static function(array $extra, $value = 0) use ($key,$metric,$now) {
        $rows = PortInventory::build([sample('net.if.type[17]',6),sample($key,$value,$extra)],'1',$now);
        return $rows[0]['fields'][$metric.'_ps']['value'] ?? null;
    };
    check($read($dependent),0.0);
    check($read($dependent,4),4.0);
    check($read(array_replace($dependent,['lastclock'=>$now-901])),null);
    check($read(array_replace($dependent,['snmp_master_verified'=>false])),null);
    check($read(array_replace($dependent,['snmp_master_oid'=>'walk[1.3.6.1.2.1.2.2.1.8]'])),null);
    check($read(array_replace($dependent,['preprocessing'=>[['type'=>'28','params'=>$oid."\n0"],['type'=>'20','params'=>'3m']]])),null);
    check($read(array_replace($dependent,['preprocessing'=>[['type'=>'28','params'=>'1.3.6.1.2.1.2.2.1.'.$column.".18\n0"],['type'=>'10']]])),null);
    check($read($dependent,''),null);
    check($read($dependent,-1),null);
    check($read(['snmp_oid'=>'get['.$oid.']','preprocessing'=>[['type'=>'10'],['type'=>'20','params'=>'3m']]]),0.0);
    check($read(['snmp_oid'=>'get[1.3.6.1.2.1.2.2.1.8.17]','preprocessing'=>[['type'=>'10'],['type'=>'20','params'=>'3m']]]),null);
}
$operWalk = sample('nt.if.operstatus', ".1.3.6.1.2.1.2.2.1.8.17 = INTEGER: 6\n.1.3.6.1.2.1.2.2.1.8.18 = INTEGER: 8");
$rows = PortInventory::build([sample('net.if.type[17]',6),$operWalk],'1',$now);
check($rows[0]['fields']['oper_status']['value'],6);
check(array_column($rows,'ifindex'),['17']);
$rows = PortInventory::build([sample('net.if.type[17]',6),array_replace($operWalk,['hostid'=>'2'])],'1',$now);
check(isset($rows[0]['fields']['oper_status']),false);
$walk = sample('nt.fdb.ifname', '.1.3.6.1.2.1.31.1.1.1.1.17 = STRING: "Gi1/0/5"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.99 = STRING: "Other"');
$named = PortInventory::build([sample('net.if.type[17]',6),$walk],'1',$now);
check(array_column($named,'ifindex'),['17']);
check($named[0]['fields']['if_name']['value'],'Gi1/0/5');
check($named[0]['fields']['if_name']['key'],'nt.fdb.ifname');
$conflict = PortInventory::build([sample('net.if.type[17]',6),sample('ifName[17]','wrong'),$walk],'1',$now);
check(isset($conflict[0]['fields']['if_name']),false);
$stale = PortInventory::build([sample('net.if.type[17]',6),array_replace($walk,['lastclock'=>$now-901])],'1',$now);
check(isset($stale[0]['fields']['if_name']),false);

$static = ['lastclock'=>$now-75600,'delay'=>'1h','preprocessing'=>[['type'=>'20','params'=>'1d']]];
$rows = PortInventory::build([
    sample('net.if.type[17]',6,$static), sample('ifName[17]','Gi1/0/5'),
    sample('net.if.in[17]',100,$static), sample('net.if.status[17]',1,$static)
],'1',$now);
check($rows[0]['kind'],'ethernet_candidate');
check(isset($rows[0]['fields']['in_bps']),false);
check(isset($rows[0]['fields']['oper_status']),false);
foreach (['lastclock'=>$now-93601,'delay'=>'{$POLL}','preprocessing'=>[['type'=>'20','params'=>'{$HEARTBEAT}']],'state'=>'1','status'=>'1'] as $field=>$value) {
    $rows = PortInventory::build([sample('net.if.type[17]',6,array_replace($static,[$field=>$value]))],'1',$now);
    check($rows,[]);
}

// Standard ifHighSpeed pipelines may retain unchanged samples for one hour.
$speed = ['lastclock'=>$now-1800,'delay'=>'5m',
    'snmp_oid'=>'get[1.3.6.1.2.1.31.1.1.1.15.17]',
    'preprocessing'=>[['type'=>'1','params'=>'1000000'],['type'=>'20','params'=>'1h']]];
$baseSpeed = [sample('net.if.type[17]',6)];
$readSpeed = static function(array $extra, $value = 1000000000) use ($baseSpeed,$now) {
    $rows = PortInventory::build(array_merge($baseSpeed,[sample('net.if.speed[ifHighSpeed.17]',$value,$extra)]),'1',$now);
    return $rows[0]['fields']['speed_bps']['value'] ?? null;
};
check($readSpeed($speed),1000000000.0);
check($readSpeed(array_replace($speed,['lastclock'=>$now-4200])),1000000000.0);
check($readSpeed(array_replace($speed,['lastclock'=>$now-4201])),null);
check($readSpeed($speed,0),null);
check($readSpeed($speed,4294967295),null);
foreach (['snmp_oid'=>'get[1.3.6.1.2.1.31.1.1.1.15.18]',
    'delay'=>'{$POLL}','units'=>'Mbps','hostid'=>'2','state'=>'1','status'=>'1',
    'preprocessing'=>[['type'=>'1','params'=>'1000'],['type'=>'20','params'=>'1h']]] as $field=>$value) {
    check($readSpeed(array_replace($speed,[$field=>$value])),null);
}
$dependent = array_replace($speed,['type'=>'18','delay'=>'0','snmp_oid'=>'',
    'snmp_master_verified'=>true,'snmp_master_delay'=>'1m',
    'snmp_master_oid'=>'walk[1.3.6.1.2.1.31.1.1.1.15]',
    'preprocessing'=>array_merge([['type'=>'28','params'=>"1.3.6.1.2.1.31.1.1.1.15.17\n0"]],$speed['preprocessing'])]);
check($readSpeed($dependent,10000000000),10000000000.0);
check($readSpeed(array_replace($dependent,['lastclock'=>$now-3721])),null);
foreach (['snmp_master_verified'=>false,'snmp_master_delay'=>'0',
    'snmp_master_oid'=>'walk[1.3.6.1.2.1.31.1.1.1.14]',
    'preprocessing'=>array_merge([['type'=>'28','params'=>"1.3.6.1.2.1.31.1.1.1.15.18\n0"]],$speed['preprocessing'])] as $field=>$value) {
    check($readSpeed(array_replace($dependent,[$field=>$value])),null);
}
$rows = PortInventory::build(array_merge($baseSpeed,[
    sample('net.if.speed[ifHighSpeed.17]',1000000000,$speed),
    sample('net.if.speed[17]',10000000000),
    sample('net.if.status[17]',1,$speed),
    sample('net.if.in[17]',100,$speed)
]),'1',$now);
check(isset($rows[0]['fields']['speed_bps']),false);
check(isset($rows[0]['fields']['oper_status']),false);
check(isset($rows[0]['fields']['in_bps']),false);

// Synthetic HPE static trunk set: group IDs intentionally differ from labels.
$hpe = [
    sample('net.if.type[11]',6), sample('ifName[11]','11'),
    sample('net.if.type[12]',6), sample('ifName[12]','12'),
    sample('net.if.type[13]',6), sample('ifName[13]','13'),
    sample('net.if.type[14]',6), sample('ifName[14]','14'),
    sample('net.if.type[70]',54), sample('ifName[70]','Trk1'),
    sample('net.if.type[80]',54), sample('ifName[80]','Trk2'),
    sample('net.if.type[90]',54), sample('ifName[90]','Other'),
    sample('nt.hpe.trunk.group',implode("\n",array_map(
        static fn($idx,$gid) => '.1.3.6.1.4.1.11.2.14.11.5.1.7.1.3.1.1.8.'.$idx.' = INTEGER: '.$gid,
        [11,12,13,14],[8,8,9,9]))),
    sample('nt.hpe.trunk.type',implode("\n",array_map(
        static fn($idx) => '.1.3.6.1.4.1.11.2.14.11.5.1.7.1.3.1.1.13.'.$idx.' = INTEGER: 1',
        [11,12,13,14]))),
];
$rows = PortInventory::build($hpe,'1',$now);
check(array_column($rows,'kind'),['ethernet_candidate','ethernet_candidate','ethernet_candidate','ethernet_candidate','aggregation','aggregation','unknown']);
check($rows[4]['aggregation_evidence'],'hpe_static_trunk_set');
check(isset($rows[4]['members']),false);
check($rows[4]['connector_confirmed'],false);
$missing = $hpe;
array_pop($missing);
check(PortInventory::build($missing,'1',$now)[4]['kind'],'unknown');
foreach (['lastclock'=>$now-901,'hostid'=>'2','type'=>'18','state'=>'1'] as $field=>$value) {
    $bad = $hpe;
    $bad[15][$field] = $value;
    check(PortInventory::build($bad,'1',$now)[4]['kind'],'unknown');
}
$bad = $hpe;
$bad[15]['lastvalue'] = str_replace('INTEGER: 1','INTEGER: 4',$bad[15]['lastvalue']);
check(PortInventory::build($bad,'1',$now)[4]['kind'],'unknown');
$bad = $hpe;
$bad[11]['lastvalue'] = 'Trk3';
check(PortInventory::build($bad,'1',$now)[4]['kind'],'unknown');
$bad = $hpe;
$bad[] = $hpe[14];
check(PortInventory::build($bad,'1',$now)[4]['kind'],'unknown');

// Native and dedicated IF-MIB walks use exact OIDs and preserve provenance.
$native = sample('net.if.walk', implode("\n", [
    '.1.3.6.1.2.1.2.2.1.3.17 = INTEGER: 6',
    '.1.3.6.1.2.1.2.2.1.7.17 = INTEGER: 2',
    '.1.3.6.1.2.1.2.2.1.8.17 = INTEGER: 2',
    '.1.3.6.1.2.1.2.2.1.2.17 = STRING: "Synthetic interface"',
    '.1.3.6.1.2.1.31.1.1.1.18.17 = STRING: "Synthetic alias"',
    '.1.3.6.1.2.1.31.1.1.1.1.17 = STRING: "GE17"',
    '.1.3.6.1.2.1.31.1.1.1.6.17 = Counter64: 12345',
    '.1.3.6.1.2.1.2.2.1.3.501 = INTEGER: 161',
    '.1.3.6.1.2.1.2.2.1.7.99 = INTEGER: 7',
    '.1.3.6.1.2.1.2.2.1.2.98 = No Such Instance currently exists at this OID'
]));
$rows = PortInventory::build([$native],'1',$now);
check(array_column($rows,'ifindex'),['17','501']);
check(array_column($rows,'kind'),['ethernet_candidate','aggregation']);
check($rows[0]['fields']['admin_status']['value'],2);
check($rows[0]['fields']['if_alias']['value'],'Synthetic alias');
check($rows[0]['fields']['if_descr']['value'],'Synthetic interface');
check($rows[0]['fields']['if_name']['key'],'net.if.walk');
check(isset($rows[0]['fields']['in_bps']),false);
$dedicated = sample('nt.if.adminstatus', ".1.3.6.1.2.1.2.2.1.7.17 = INTEGER: 1\n.1.3.6.1.2.1.2.2.1.3.99 = INTEGER: 6");
$rows = PortInventory::build([$native,$dedicated],'1',$now);
check(array_column($rows,'ifindex'),['17','501']);
check(isset($rows[0]['fields']['admin_status']),false);
foreach (['hostid'=>'2','lastclock'=>$now-901,'status'=>'1','state'=>'1','type'=>'18'] as $field=>$value) {
    check(PortInventory::build([array_replace($native,[$field=>$value])],'1',$now),[]);
}
// Active ifStack relationships: explicit ifIndex pair, never guessed.
$lagBase = [
    sample('net.if.type[17]',6), sample('net.if.type[18]',6),
    sample('net.if.type[501]',161), sample('net.if.type[502]',161),
    sample('net.if.type[601]',135)
];
$stack = sample('nt.if.stack',implode("\n",[
    '.1.3.6.1.2.1.31.1.2.1.3.501.17 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.501.18 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.601.17 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.501.0 = INTEGER: 1'
]));
$rows = PortInventory::build(array_merge($lagBase,[$stack]),'1',$now);
check($rows[2]['members'],['17','18']);
check($rows[0]['aggregation_ifindex'],'501');
check($rows[0]['membership_evidence']['kind'],'active_ifstack');
check(isset($rows[4]['members']),false);
check($rows[0]['connector_confirmed'],false);
$conflicting = $stack;
$conflicting['lastvalue'] .= "\n.1.3.6.1.2.1.31.1.2.1.3.502.17 = INTEGER: 1";
$rows = PortInventory::build(array_merge($lagBase,[$conflicting]),'1',$now);
check(isset($rows[0]['aggregation_ifindex']),false);
check($rows[2]['members'],['18']);
foreach (['hostid'=>'2','lastclock'=>$now-901,'status'=>'1','state'=>'1','type'=>'18'] as $field=>$value) {
    $rows = PortInventory::build(array_merge($lagBase,[array_replace($stack,[$field=>$value])]),'1',$now);
    check(isset($rows[2]['members']),false);
}
$rows = PortInventory::build(array_merge($lagBase,[$stack,$stack]),'1',$now);
check(isset($rows[2]['members']),false);

// IEEE attached aggregator IDs are scoped to known typed interfaces.
$attached = sample('nt.lag.attached',implode("\n",[
    '.1.2.840.10006.300.43.1.2.1.1.13.17 = INTEGER: 501',
    '.1.2.840.10006.300.43.1.2.1.1.13.18 = INTEGER: 0'
]));
$rows = PortInventory::build(array_merge($lagBase,[$attached]),'1',$now);
check($rows[2]['members'],['17']);
check($rows[0]['aggregation_ifindex'],'501');
check($rows[0]['membership_evidence']['kind'],'ieee_attached');
check(isset($rows[1]['aggregation_ifindex']),false);
$rows = PortInventory::build(array_merge($lagBase,[$stack,$attached]),'1',$now);
check($rows[2]['members'],['17']);
check($rows[0]['membership_evidence']['corroborated_by']['key'],'nt.if.stack');
$disagree = array_replace($attached,['lastvalue'=>str_replace('INTEGER: 501','INTEGER: 502',$attached['lastvalue'])]);
$rows = PortInventory::build(array_merge($lagBase,[$stack,$disagree]),'1',$now);
check(isset($rows[0]['aggregation_ifindex']),false);
check(isset($rows[2]['members']),false);
foreach (['hostid'=>'2','lastclock'=>$now-901,'status'=>'1','state'=>'1','type'=>'18'] as $field=>$value) {
    $rows = PortInventory::build(array_merge($lagBase,[array_replace($attached,[$field=>$value])]),'1',$now);
    check(isset($rows[2]['members']),false);
}
foreach (['0','999','601','17'] as $invalid) {
    $bad = array_replace($attached,['lastvalue'=>str_replace('INTEGER: 501','INTEGER: '.$invalid,$attached['lastvalue'])]);
    $rows = PortInventory::build(array_merge($lagBase,[$bad]),'1',$now);
    check(isset($rows[0]['aggregation_ifindex']),false);
}
$rows = PortInventory::build(array_merge($lagBase,[$attached,$attached]),'1',$now);
check(isset($rows[2]['members']),false);

// Mixed HPE static/IEEE trunks require exact independent member-set correlation.
$mixed = $hpe;
$mixed[8]['lastvalue'] = 161;
$mixed[15]['lastvalue'] = implode("\n",array_map(
    static fn($idx,$type) => '.1.3.6.1.4.1.11.2.14.11.5.1.7.1.3.1.1.13.'.$idx.' = INTEGER: '.$type,
    [11,12,13,14],[4,4,1,1]));
$mixedStack = sample('nt.if.stack',implode("\n",[
    '.1.3.6.1.2.1.31.1.2.1.3.70.11 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.70.12 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.80.13 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.80.14 = INTEGER: 1',
    '.1.3.6.1.2.1.31.1.2.1.3.70.0 = INTEGER: 1'
]));
$rows = PortInventory::build(array_merge($mixed,[$mixedStack]),'1',$now);
check(array_column($rows,'kind'),['ethernet_candidate','ethernet_candidate','ethernet_candidate','ethernet_candidate','aggregation','aggregation','unknown']);
check($rows[4]['members'],['11','12']);
check($rows[5]['members'],['13','14']);
check($rows[5]['aggregation_evidence'],'hpe_static_trunk_set');
check($rows[2]['aggregation_ifindex'],'80');
check($rows[2]['membership_evidence']['kind'],'active_ifstack');
check($rows[5]['connector_confirmed'],false);
check(PortInventory::build($mixed,'1',$now)[5]['kind'],'unknown');
foreach (['hostid'=>'2','lastclock'=>$now-901,'status'=>'1','state'=>'1','type'=>'18'] as $field=>$value) {
    $rows = PortInventory::build(array_merge($mixed,[array_replace($mixedStack,[$field=>$value])]),'1',$now);
    check($rows[5]['kind'],'unknown');
}
foreach ([
    str_replace('.80.14 = INTEGER: 1','.80.14 = INTEGER: 2',$mixedStack['lastvalue']),
    str_replace('.80.14 = INTEGER: 1','.80.12 = INTEGER: 1',$mixedStack['lastvalue']),
    $mixedStack['lastvalue']."\n.1.3.6.1.2.1.31.1.2.1.3.80.13 = INTEGER: 1",
    $mixedStack['lastvalue']."\n.1.3.6.1.2.1.31.1.2.1.3.70.13 = INTEGER: 1"
] as $badStack) {
    $rows = PortInventory::build(array_merge($mixed,[array_replace($mixedStack,['lastvalue'=>$badStack])]),'1',$now);
    check($rows[5]['kind'],'unknown');
}
$rows = PortInventory::build(array_merge($mixed,[$mixedStack,$mixedStack]),'1',$now);
check($rows[5]['kind'],'unknown');
$bad = $mixed;
$bad[15]['lastvalue'] = str_replace('.14 = INTEGER: 1','.14 = INTEGER: 4',$bad[15]['lastvalue']);
check(PortInventory::build(array_merge($bad,[$mixedStack]),'1',$now)[5]['kind'],'unknown');
$bad = $mixed;
array_pop($bad);
check(PortInventory::build(array_merge($bad,[$mixedStack]),'1',$now)[5]['kind'],'unknown');
$bad = $mixed;
$bad[14]['lastclock'] = $now-901;
check(PortInventory::build(array_merge($bad,[$mixedStack]),'1',$now)[5]['kind'],'unknown');

// Standard IF-MIB classification; synthetic values, no physical radio inference.
$wireless = PortInventory::build([
    sample('nt.if.type', ".1.3.6.1.2.1.2.2.1.3.1 = INTEGER: 6\n.1.3.6.1.2.1.2.2.1.3.2 = INTEGER: 71\n.1.3.6.1.2.1.2.2.1.3.3 = INTEGER: 71\n.1.3.6.1.2.1.2.2.1.3.4 = INTEGER: 23\n.1.3.6.1.2.1.2.2.1.3.5 = INTEGER: 1"),
    sample('nt.if.adminstatus', ".1.3.6.1.2.1.2.2.1.7.2 = INTEGER: 1\n.1.3.6.1.2.1.2.2.1.7.3 = INTEGER: 2"),
    sample('nt.if.descr', ".1.3.6.1.2.1.2.2.1.2.2 = STRING: \"fixture-wlan-a\"\n.1.3.6.1.2.1.2.2.1.2.3 = STRING: \"fixture-wlan-b\"")
], '1', $now);
check(array_column($wireless,'kind'),['ethernet_candidate','wireless','wireless','logical','unknown']);
check($wireless[1]['connector_confirmed'],false);
check($wireless[1]['position'],null);
check($wireless[2]['fields']['admin_status']['value'],2);
check($wireless[1]['fields']['if_descr']['value'],'fixture-wlan-a');
check(PortInventory::build([sample('net.if.type[1]',71),sample('net.if.type[1]',6)],'1',$now)[0]['kind'],'unknown');
echo "Port inventory scope, evidence and unknown-value tests PASS\n";
