<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
foreach (['PhysicalModelRegistry','PhysicalPortLayout','PhysicalModelCatalog','PhysicalFaceplate'] as $class) {
    require_once __DIR__ . '/../topology/' . $class . '.php';
}
use Modules\NetworkTopology\Topology\PhysicalFaceplate;
use Modules\NetworkTopology\Topology\PhysicalModelCatalog;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$id = ['vendor'=>'Synthetic','model'=>'Fixture','revision'=>'A','sysobjectid'=>'1.3.6.1.4.1.32473.1'];
$profile = ['identity'=>$id,'validated'=>true,'source'=>'Synthetic fixture only','slots'=>[
    ['id'=>'1','connector'=>'rj45','row'=>0,'column'=>0,'if_names'=>['GE1']],
    ['id'=>'2','connector'=>'sfp','row'=>0,'column'=>1,'if_names'=>['XE1']]
]];
$inventory = ['device_identity'=>$id,'ports'=>[
    ['ifindex'=>'900','kind'=>'ethernet_candidate','fields'=>['if_name'=>['value'=>'GE1'],'in_bps'=>['value'=>0]],'neighbors'=>[['hostid'=>'42','sources'=>['fdb'],'edge_confirmed'=>false]]],
    ['ifindex'=>'22','kind'=>'vlan','fields'=>['if_name'=>['value'=>'Vlan22']]]
]];
$before = $inventory;
$r = PhysicalFaceplate::project($inventory,[$profile]);
check($r !== null,'valid model projected');
check($r['slots'][0]['ifindex'] === '900','explicit interface reference');
check($r['slots'][1]['ifindex'] === null,'unmonitored slot preserved');
check($r['unmapped_ifindices'] === ['22'],'unmapped VLAN retained');
check(!isset($r['slots'][0]['port']),'no duplicate telemetry or neighbors');
check($inventory === $before,'inventory unchanged');
check(PhysicalFaceplate::project($inventory,PhysicalModelCatalog::profiles()) === null,'empty runtime catalog generic fallback');
$bad = $inventory; $bad['truncated'] = true;
check(PhysicalFaceplate::project($bad,[$profile]) === null,'truncated inventory rejected');
$bad = $inventory; $bad['device_identity'] = null;
check(PhysicalFaceplate::project($bad,[$profile]) === null,'unknown identity generic fallback');
$bad = $inventory; $bad['ports'][] = array_replace($bad['ports'][0],['ifindex'=>'901']);
check(PhysicalFaceplate::project($bad,[$profile]) === null,'ambiguous interface generic fallback');
echo "PhysicalFaceplateTest PASS\n";
