<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require_once __DIR__ . '/../topology/PhysicalPortLayout.php';
use Modules\NetworkTopology\Topology\PhysicalPortLayout;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function port(string $idx, string $name, string $kind = 'ethernet_candidate'): array {
    return ['ifindex'=>$idx,'kind'=>$kind,'connector_confirmed'=>false,
        'fields'=>['if_name'=>['value'=>$name],'in_bps'=>['value'=>0]],
        'neighbors'=>[['hostid'=>'42','sources'=>['fdb'],'edge_confirmed'=>false]]];
}
$profile = ['slots'=>[
    ['id'=>'1','connector'=>'rj45','row'=>0,'column'=>0,'if_names'=>['GE1']],
    ['id'=>'2','connector'=>'rj45','row'=>1,'column'=>0,'if_names'=>['GE2']],
    ['id'=>'S1','connector'=>'sfp+','row'=>0,'column'=>1,'if_names'=>['XE1']]
]];
$a = port('900','GE1');
$b = port('17','XE1');
$c = port('2','Vlan2','vlan');
$r = PhysicalPortLayout::project([$b,$c,$a],$profile);
check($r !== null,'valid projection');
check($r['slots'][0]['port'] === $a,'exact name, unchanged evidence and zero');
check($r['slots'][1]['port'] === null,'missing slot remains empty');
check($r['slots'][2]['port'] === $b,'explicit optical slot');
check($r['unmapped'] === [$c],'logical interface preserved');
check(PhysicalPortLayout::project([$a,port('901','GE1')],$profile) === null,'duplicate name');
check(PhysicalPortLayout::project([$a,port('900','XE1')],$profile) === null,'duplicate index');
check(PhysicalPortLayout::project([port('1','GE1','vlan')],$profile) === null,'logical collision');
$r = PhysicalPortLayout::project([port('1','unknown')],$profile);
check($r['slots'][0]['port'] === null && count($r['unmapped']) === 1,'no ifIndex fallback');
$bad = $profile;
$bad['slots'][1]['if_names'] = ['GE1'];
check(PhysicalPortLayout::project([],$bad) === null,'duplicate alias');
$bad = $profile;
$bad['slots'][1]['row'] = 0;
check(PhysicalPortLayout::project([],$bad) === null,'duplicate position');
check(PhysicalPortLayout::project([],[]) === null,'no profile');
$combo = ['slots'=>[
    ['id'=>'25','connector'=>'combo','row'=>0,'column'=>0,'if_names'=>['GE25']]
]];
$p = port('900','GE25');
$r = PhysicalPortLayout::project([$p],$combo);
check($r !== null && count($r['slots']) === 1,'combo is one logical slot');
check($r['slots'][0]['connector'] === 'combo' && $r['slots'][0]['port'] === $p,'combo retains original telemetry and evidence');
check(PhysicalPortLayout::project([$p,port('901','GE25')],$combo) === null,'combo rejects duplicate interface');
$bad = $combo; $bad['slots'][] = ['id'=>'25-sfp','connector'=>'sfp','row'=>1,'column'=>0,'if_names'=>['GE25']];
check(PhysicalPortLayout::project([$p],$bad) === null,'combo cannot duplicate logical interface across connectors');
echo "PhysicalPortLayoutTest PASS\n";
