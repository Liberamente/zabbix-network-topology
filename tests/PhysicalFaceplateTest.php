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
check($r['validated'] === true,'validated profile status');
check($r['slots'][0]['ifindex'] === '900','explicit interface reference');
check($r['slots'][1]['ifindex'] === null,'unmonitored slot preserved');
check($r['unmapped_ifindices'] === ['22'],'unmapped VLAN retained');
check(!isset($r['slots'][0]['port']),'no duplicate telemetry or neighbors');
check($inventory === $before,'inventory unchanged');
check(PhysicalFaceplate::project($inventory,PhysicalModelCatalog::profiles()) === null,'unrelated identity generic fallback');
$bad = $inventory; $bad['truncated'] = true;
check(PhysicalFaceplate::project($bad,[$profile]) === null,'truncated inventory rejected');
$bad = $inventory; $bad['device_identity'] = null;
check(PhysicalFaceplate::project($bad,[$profile]) === null,'unknown identity generic fallback');
$bad = $inventory; $bad['ports'][] = array_replace($bad['ports'][0],['ifindex'=>'901']);
check(PhysicalFaceplate::project($bad,[$profile]) === null,'ambiguous interface generic fallback');
$profile['id'] = 'fixture-a';
$tagged = $inventory;
$tagged['device_identity'] = null;
$tagged['device_identity_evidence'] = ['partial'=>['sysobjectid'=>$id['sysobjectid']], 'conflict'=>false,'complete'=>null];
$tagged['faceplate_tags'] = [['tag'=>'nt:faceplate','value'=>'fixture-a']];
$r = PhysicalFaceplate::project($tagged,[$profile]);
check($r !== null && $r['recognition'] === 'host_tag','tag fallback with compatible partial identity');
foreach ([
    [['tag'=>'nt:faceplate','value'=>'unknown']],
    [['tag'=>'nt:faceplate','value'=>'fixture-a'],['tag'=>'nt:faceplate','value'=>'fixture-b']],
    [['tag'=>'nt:faceplate','value'=>'<invalid>']],
    [], null
] as $tags) {
    $bad = $tagged; $bad['faceplate_tags'] = $tags;
    check(PhysicalFaceplate::project($bad,[$profile]) === null,'reject invalid or unavailable tag');
}
$bad = $tagged; $bad['device_identity_evidence']['partial']['model'] = 'Other';
check(PhysicalFaceplate::project($bad,[$profile]) === null,'partial model contradicts tag');
$bad = $tagged; $bad['device_identity_evidence']['conflict'] = true;
check(PhysicalFaceplate::project($bad,[$profile]) === null,'conflicting evidence rejects tag');
$bad = $tagged; $bad['device_identity_evidence'] = ['partial'=>$id,'complete'=>$id,'conflict'=>false]; $bad['faceplate_tags'] = [];
check(PhysicalFaceplate::project($bad,[$profile])['recognition'] === 'snmp','automatic recognition unchanged');
$invalid = $profile; $invalid['validated'] = false;
check(PhysicalFaceplate::project($tagged,[$invalid]) === null,'unvalidated profile rejected');
check(PhysicalFaceplate::project($tagged,[$profile,$profile]) === null,'duplicate profile rejected');

$catalog = PhysicalModelCatalog::profiles();
$cudy = ['device_identity_evidence'=>['partial'=>['sysobjectid'=>'1.3.6.1.4.1.27282.1.1'],'complete'=>null,'conflict'=>false],
    'faceplate_tags'=>[['tag'=>'nt:faceplate','value'=>'cudy-gs2028ps4']],'ports'=>[]];
for ($n = 1; $n <= 28; $n++) {
    $cudy['ports'][] = ['ifindex'=>(string)(200+$n),'kind'=>'ethernet_candidate',
        'fields'=>['if_name'=>['value'=>'GigabitEthernet'.$n],'in_bps'=>['value'=>123]]];
}
for ($n = 1; $n <= 8; $n++) {
    $cudy['ports'][] = ['ifindex'=>(string)(500+$n),'kind'=>'aggregation',
        'fields'=>['if_name'=>['value'=>'LAG'.$n]]];
}
$before = $cudy;
$r = PhysicalFaceplate::project($cudy,$catalog);
check($r !== null && $r['recognition'] === 'host_tag','provisional explicit recognition');
check($r['validated'] === false,'provisional profile status');
check(count($r['slots']) === 28,'28 logical slots');
check(array_count_values(array_column($r['slots'],'connector')) === ['rj45'=>24,'combo'=>4],'connector counts');
check(count(array_unique(array_column($r['slots'],'ifindex'))) === 28,'unique interface references');
check($r['slots'][24]['ifindex'] === '225','exact combo mapping not index order');
check(count($r['unmapped_ifindices']) === 8,'LAGs remain unmapped');
check($cudy === $before && !isset($r['slots'][24]['port']),'no telemetry duplication');
foreach (['missing_tag','missing_oid','wrong_oid','wrong_model','unknown_revision','conflict','missing_port','wrong_name','extra_ethernet','wrong_kind','duplicate_name'] as $case) {
    $bad = $cudy;
    switch ($case) {
        case 'missing_tag': $bad['faceplate_tags'] = []; break;
        case 'missing_oid': $bad['device_identity_evidence']['partial'] = []; break;
        case 'wrong_oid': $bad['device_identity_evidence']['partial']['sysobjectid'] = '1.3.6.1.4.1.32473.1'; break;
        case 'wrong_model': $bad['device_identity_evidence']['partial']['model'] = 'Other'; break;
        case 'unknown_revision': $bad['device_identity_evidence']['partial']['revision'] = 'A'; break;
        case 'conflict': $bad['device_identity_evidence']['conflict'] = true; break;
        case 'missing_port': array_shift($bad['ports']); break;
        case 'wrong_name': $bad['ports'][0]['fields']['if_name']['value'] = 'Other'; break;
        case 'extra_ethernet': $bad['ports'][28]['kind'] = 'ethernet_candidate'; break;
        case 'wrong_kind': $bad['ports'][0]['kind'] = 'aggregation'; break;
        case 'duplicate_name': $bad['ports'][1]['fields']['if_name']['value'] = 'GigabitEthernet1'; break;
    }
    check(PhysicalFaceplate::project($bad,$catalog) === null,'provisional rejects '.$case);
}

$automatic = $cudy;
$automatic['faceplate_tags'] = [];
$automatic['device_identity_evidence']['sysdescr'] = 'GS2028PS4-400W';
$r = PhysicalFaceplate::project($automatic,$catalog);
check($r !== null && $r['recognition'] === 'snmp_sysdescr' && $r['validated'] === false,'automatic provisional Cudy');
check(count($r['slots']) === 28 && count($r['unmapped_ifindices']) === 8,'automatic mapping and LAG preservation');
foreach (['wrong_descr','missing_descr','wrong_oid','missing_port','extra_ethernet','duplicate_name','conflict','unknown_revision'] as $case) {
    $bad = $automatic;
    switch ($case) {
        case 'wrong_descr': $bad['device_identity_evidence']['sysdescr'] = 'Other switch'; break;
        case 'missing_descr': unset($bad['device_identity_evidence']['sysdescr']); break;
        case 'wrong_oid': $bad['device_identity_evidence']['partial']['sysobjectid'] = '1.3.6.1.4.1.32473.1'; break;
        case 'missing_port': array_shift($bad['ports']); break;
        case 'extra_ethernet': $bad['ports'][28]['kind'] = 'ethernet_candidate'; break;
        case 'duplicate_name': $bad['ports'][1]['fields']['if_name']['value'] = 'GigabitEthernet1'; break;
        case 'conflict': $bad['device_identity_evidence']['conflict'] = true; break;
        case 'unknown_revision': $bad['device_identity_evidence']['partial']['revision'] = 'A'; break;
    }
    check(PhysicalFaceplate::project($bad,$catalog) === null,'automatic rejects '.$case);
}
$bad = $cudy;
$bad['device_identity_evidence']['sysdescr'] = 'Other switch';
check(PhysicalFaceplate::project($bad,$catalog) === null,'tag does not override contradictory description');
// CRS309 fixture: intentionally shuffled interfaces and non-sequential indices.
$mikrotik = ['device_identity_evidence'=>[
    'partial'=>['sysobjectid'=>'1.3.6.1.4.1.14988.1'],
    'complete'=>null,'conflict'=>false,'sysdescr'=>'RouterOS CRS309-1G-8S+'],
    'faceplate_tags'=>[], 'ports'=>[
        ['ifindex'=>'110','kind'=>'ethernet_candidate','fields'=>['if_name'=>['value'=>'ether1']]]
    ]];
for ($n = 8; $n >= 1; $n--) {
    $mikrotik['ports'][] = ['ifindex'=>(string)(200+$n),'kind'=>'ethernet_candidate',
        'fields'=>['if_name'=>['value'=>'sfp-sfpplus'.$n]]];
}
$mikrotik['ports'][] = ['ifindex'=>'310','kind'=>'aggregation',
    'fields'=>['if_name'=>['value'=>'bond-fixture']]];
$mikrotik['ports'][] = ['ifindex'=>'311','kind'=>'logical',
    'fields'=>['if_name'=>['value'=>'bridge-fixture']]];
$before = $mikrotik;
$r = PhysicalFaceplate::project($mikrotik,$catalog);
check($r !== null && $r['recognition'] === 'snmp_sysdescr','CRS309 automatic profile');
check($r['validated'] === false && count($r['slots']) === 9,'CRS309 provisional nine ports');
for ($n = 1; $n <= 8; $n++) {
    $slot = $r['slots'][$n-1];
    check($slot['connector'] === 'sfp+' && $slot['row'] === 0 && $slot['column'] === $n-1
        && $slot['ifindex'] === (string)(200+$n),'CRS309 ordered SFP+ '.$n);
}
check($r['slots'][0]['nominal_mbps'] === 10000 && $r['slots'][8]['nominal_mbps'] === 1000,'CRS309 nominal capacities');
check($r['slots'][8]['connector'] === 'rj45' && $r['slots'][8]['ifindex'] === '110','CRS309 RJ45');
check($r['unmapped_ifindices'] === ['310','311'] && $mikrotik === $before,'CRS309 logical interfaces preserved');
$tagged = $mikrotik;
$tagged['faceplate_tags'] = [['tag'=>'nt:faceplate','value'=>'mikrotik-crs309']];
check((PhysicalFaceplate::project($tagged,$catalog)['recognition'] ?? null) === 'host_tag','CRS309 tagged profile');
foreach (['wrong_oid','wrong_descr','missing_port','extra_port','duplicate_name','conflict'] as $case) {
    $bad = $tagged;
    switch ($case) {
        case 'wrong_oid': $bad['device_identity_evidence']['partial']['sysobjectid'] = '1.3.6.1.4.1.32473.1'; break;
        case 'wrong_descr': $bad['device_identity_evidence']['sysdescr'] = 'RouterOS Other'; break;
        case 'missing_port': array_shift($bad['ports']); break;
        case 'extra_port': $bad['ports'][] = ['ifindex'=>'400','kind'=>'ethernet_candidate','fields'=>['if_name'=>['value'=>'other']]]; break;
        case 'duplicate_name': $bad['ports'][1]['fields']['if_name']['value'] = 'ether1'; break;
        case 'conflict': $bad['device_identity_evidence']['conflict'] = true; break;
    }
    check(PhysicalFaceplate::project($bad,$catalog) === null,'CRS309 rejects '.$case);
}

// Multivendor schematic profiles, synthetic data only.
$cases = [
    ['hp-j9729a','1.3.6.1.4.1.11.2.3.7.11.155','HP J9729A 2920-48G-POE+ Switch, revision synthetic',44,4,'combo','',true],
    ['hp-j9775a','1.3.6.1.4.1.11.2.3.7.11.139','HP J9775A 2530-48G Switch, revision synthetic',48,4,'sfp','',false],
    ['aruba-jl261a','1.3.6.1.4.1.11.2.3.7.11.181.24','Aruba JL261A 2930F-24G-PoE+-4SFP Switch, revision synthetic',24,4,'sfp','',false],
    ['aruba-jl262a','1.3.6.1.4.1.11.2.3.7.11.181.25','Aruba JL262A 2930F-48G-PoE+-4SFP Switch, revision synthetic',48,4,'sfp','',false],
    ['zyxel-gs1900-24','1.3.6.1.4.1.890.1.15','GS1900-24',24,2,'sfp','GigabitEthernet',false]
];
foreach ($cases as [$model,$oid,$descr,$copper,$uplinks,$connector,$prefix,$management]) {
    $fixture = ['device_identity_evidence'=>['partial'=>['sysobjectid'=>$oid],
        'complete'=>null,'conflict'=>false,'incomplete'=>true,'sysdescr'=>$descr],
        'faceplate_tags'=>[['tag'=>'nt:faceplate','value'=>$model]],'ports'=>[]];
    for ($n = $copper+$uplinks; $n >= 1; $n--) {
        $fixture['ports'][] = ['ifindex'=>(string)(1000+$n),'kind'=>'ethernet_candidate',
            'fields'=>['if_name'=>['value'=>$prefix.$n]]];
    }
    if ($management) $fixture['ports'][] = ['ifindex'=>'9000','kind'=>'ethernet_candidate',
        'fields'=>['if_name'=>['value'=>'oobm0']]];
    $fixture['ports'][] = ['ifindex'=>'9001','kind'=>'aggregation',
        'fields'=>['if_name'=>['value'=>'lag-fixture']]];
    $before = $fixture;
    $result = PhysicalFaceplate::project($fixture,$catalog);
    check($result !== null && $result['recognition'] === 'host_tag' && !$result['validated'],'tagged '.$model);
    check(count($result['slots']) === $copper+$uplinks+(int)$management,'slot count '.$model);
    for ($n=1; $n<=$copper+$uplinks; $n++) {
        $slot = $result['slots'][$n-1];
        check($slot['ifindex'] === (string)(1000+$n) && $slot['connector'] === ($n<=$copper?'rj45':$connector),'mapping '.$model.' '.$n);
    }
    if ($management) {
        $slot = $result['slots'][$copper+$uplinks];
        check($slot['id']==='OOBM' && $slot['ifindex']==='9000','management separate');
    }
    check($result['unmapped_ifindices']===['9001'] && $fixture===$before,'aggregation retained '.$model);
    $bad=$fixture; $bad['faceplate_tags']=[];
    check(PhysicalFaceplate::project($bad,$catalog)===null,'incomplete automatic blocked '.$model);
    $bad['device_identity_evidence']['incomplete']=false;
    check((PhysicalFaceplate::project($bad,$catalog)['recognition']??null)==='snmp_sysdescr','automatic '.$model);
    $bad=$fixture; array_shift($bad['ports']);
    check(PhysicalFaceplate::project($bad,$catalog)===null,'missing port '.$model);
    $bad=$fixture; $bad['device_identity_evidence']['conflict']=true;
    check(PhysicalFaceplate::project($bad,$catalog)===null,'conflict '.$model);
    $bad=$fixture; $bad['device_identity_evidence']['sysdescr']='Other model';
    check(PhysicalFaceplate::project($bad,$catalog)===null,'wrong description '.$model);
}

// HPE mixed connector profile: exact aliases, no inference from ifIndex.
$hpe = ['device_identity_evidence'=>['partial'=>['sysobjectid'=>'1.3.6.1.4.1.25506.11.1.180'],
    'complete'=>null,'conflict'=>false,'incomplete'=>true,
    'sysdescr'=>"Synthetic software\r\nHPE OfficeConnect 1950-24G-2SFP+-2XGT\r\nSynthetic copyright"],
    'faceplate_tags'=>[['tag'=>'nt:faceplate','value'=>'hpe-jg960a']],'ports'=>[]];
for ($n=28;$n>=1;$n--) {
    $hpe['ports'][]=['ifindex'=>(string)(2000+$n),'kind'=>'ethernet_candidate',
        'fields'=>['if_name'=>['value'=>($n<=24?'GigabitEthernet1/0/':'Ten-GigabitEthernet1/0/').$n]]];
}
$hpe['ports'][]=['ifindex'=>'9001','kind'=>'aggregation','fields'=>['if_name'=>['value'=>'Bridge-Aggregation1']]];
$before=$hpe;
$r=PhysicalFaceplate::project($hpe,$catalog);
check($r!==null && $r['recognition']==='host_tag' && !$r['validated'],'HPE tagged provisional profile');
check(count($r['slots'])===28,'HPE 28 slots');
check($r['slots'][23]['nominal_mbps']===1000 && $r['slots'][24]['nominal_mbps']===10000 && $r['slots'][27]['nominal_mbps']===10000,'HPE nominal capacities include copper 10G');
for ($n=1;$n<=28;$n++) {
    $slot=$r['slots'][$n-1];
    check($slot['ifindex']===(string)(2000+$n) && $slot['connector']===($n===25||$n===26?'sfp+':'rj45'),'HPE mixed mapping '.$n);
}
check($r['unmapped_ifindices']===['9001'] && $hpe===$before,'HPE aggregation retained');
$bad=$hpe; $bad['faceplate_tags']=[];
check(PhysicalFaceplate::project($bad,$catalog)===null,'HPE incomplete automatic rejected');
$bad['device_identity_evidence']['incomplete']=false;
check((PhysicalFaceplate::project($bad,$catalog)['recognition']??null)==='snmp_sysdescr','HPE automatic profile');
$bad=$hpe; array_shift($bad['ports']);
check(PhysicalFaceplate::project($bad,$catalog)===null,'HPE missing uplink');
$bad=$hpe; $bad['ports'][0]['fields']['if_name']['value']='Ten-GigabitEthernet2/0/28';
check(PhysicalFaceplate::project($bad,$catalog)===null,'HPE stack member mismatch');
$bad=$hpe; $bad['device_identity_evidence']['sysdescr']='Other model';
check(PhysicalFaceplate::project($bad,$catalog)===null,'HPE contradictory description');

// Nominal metadata is optional and cannot change telemetry or slot mapping.
$capacityFixture = $mikrotik;
$capacityBefore = $capacityFixture;
$capacityResult = PhysicalFaceplate::project($capacityFixture,$catalog);
check($capacityResult !== null && $capacityResult['slots'][0]['nominal_mbps'] === 10000,'nominal capacity carried to API output');
check($capacityFixture === $capacityBefore,'nominal capacity leaves inventory unchanged');
$invalidCatalog = $catalog;
foreach ($invalidCatalog as &$entry) {
    if ($entry['id'] === 'mikrotik-crs309') $entry['slots'][0]['nominal_mbps'] = '10000';
}
unset($entry);
check(PhysicalFaceplate::project($capacityFixture,$invalidCatalog) === null,'invalid nominal metadata rejected');
echo "PhysicalFaceplateTest PASS\n";
