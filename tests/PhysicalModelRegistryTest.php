<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require_once __DIR__ . '/../topology/PhysicalModelRegistry.php';
use Modules\NetworkTopology\Topology\PhysicalModelRegistry;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$id = ['vendor'=>'Synthetic','model'=>'Fixture-24','revision'=>'A',
    'sysobjectid'=>'.1.3.6.1.4.1.32473.1'];
$p = ['identity'=>$id,'validated'=>true,'source'=>'Synthetic fixture only','slots'=>[]];
check(PhysicalModelRegistry::select($id,[$p]) === $p,'exact match');
foreach (array_keys($id) as $key) {
    $missing = $id; unset($missing[$key]);
    check(PhysicalModelRegistry::select($missing,[$p]) === null,'missing '.$key);
    $wrong = $id; $wrong[$key] = 'different';
    check(PhysicalModelRegistry::select($wrong,[$p]) === null,'wrong '.$key);
}
$normalized = $id; $normalized['sysobjectid'] = ltrim($id['sysobjectid'],'.');
check(PhysicalModelRegistry::select($normalized,[$p]) === $p,'leading dot');
check(PhysicalModelRegistry::select($id,[$p,$p]) === null,'ambiguous profiles');
$invalid = $p; $invalid['validated'] = false;
check(PhysicalModelRegistry::select($id,[$invalid]) === null,'not validated');
$invalid = $p; $invalid['source'] = '';
check(PhysicalModelRegistry::select($id,[$invalid]) === null,'no source');
check(PhysicalModelRegistry::select($id,[]) === null,'empty catalog');
require_once __DIR__ . '/../topology/PhysicalModelCatalog.php';
$rules = \Modules\NetworkTopology\Topology\PhysicalModelCatalog::identityRules();
$cases = [
    ['cudy-gs2028ps4','1.3.6.1.4.1.27282.1.1','GS2028PS4-400W'],
    ['hp-j9729a','1.3.6.1.4.1.11.2.3.7.11.155','HP J9729A 2920-48G-POE+ Switch, revision synthetic'],
    ['hp-j9775a','1.3.6.1.4.1.11.2.3.7.11.139','HP J9775A 2530-48G Switch, revision synthetic'],
    ['mikrotik-crs309','1.3.6.1.4.1.14988.1','RouterOS CRS309-1G-8S+'],
    ['mikrotik-ccr1009-7g-1c','1.3.6.1.4.1.14988.1','RouterOS CCR1009-7G-1C'],
    ['mikrotik-ccr1009-7g-1c','1.3.6.1.4.1.14988.1','RouterOS CCR1009-7G-1C 7.99.1 (stable)'],
    ['mikrotik-rbwapg-5hact2hnd','1.3.6.1.4.1.14988.1','RouterOS RBwAPG-5HacT2HnD'],
    ['mikrotik-rbwapg-5hact2hnd','1.3.6.1.4.1.14988.1','RouterOS RBwAPG-5HacT2HnD 6.99.1 (long-term)'],
    ['hpe-jg960a','1.3.6.1.4.1.25506.11.1.180',"Synthetic software\r\nHPE OfficeConnect 1950-24G-2SFP+-2XGT\r\nSynthetic copyright"],
    ['zyxel-gs1900-24','1.3.6.1.4.1.890.1.15','GS1900-24'],
    ['zyxel-gs1920-48','1.3.6.1.4.1.890.1.15','GS1920-48'],
    ['aruba-jl261a','1.3.6.1.4.1.11.2.3.7.11.181.24','Aruba JL261A 2930F-24G-PoE+-4SFP Switch, revision synthetic'],
    ['aruba-jl262a','1.3.6.1.4.1.11.2.3.7.11.181.25','Aruba JL262A 2930F-48G-PoE+-4SFP Switch, revision synthetic']
];
foreach ($cases as [$expected,$oid,$descr]) {
    $e = ['conflict'=>false,'partial'=>['sysobjectid'=>$oid],'sysdescr'=>$descr];
    $r = PhysicalModelRegistry::recognize($e,$rules);
    check(($r['id'] ?? null) === $expected,'recognize '.$expected);
    check($r['geometry_verified'] === false && $r['port_mapping_verified'] === false,'no geometry assertion');
    foreach (['conflict','wrong_oid','wrong_descr','wrong_model'] as $case) {
        $bad = $e;
        if ($case === 'conflict') $bad['conflict'] = true;
        if ($case === 'wrong_oid') $bad['partial']['sysobjectid'] = '1.3.6.1.4.1.32473.1';
        if ($case === 'wrong_descr') $bad['sysdescr'] = 'Unknown switch';
        if ($case === 'wrong_model') $bad['partial']['model'] = 'Different';
        check(PhysicalModelRegistry::recognize($bad,$rules) === null,'reject '.$case);
    }
}
$catalog = \Modules\NetworkTopology\Topology\PhysicalModelCatalog::profiles();
// The common RouterOS enterprise OID alone cannot distinguish models.
foreach (['RouterOS CCR1009-7G-1C-1S+','RouterOS CCR1009-7G-1C-PC',
    'RouterOS RBwAPG-5HacT2HnD-other','RouterOS CCR1009-7G-1C unknown',
    'RouterOS CCR1009-7G-1C 7.99.1 (unknown)', 'RouterOS'] as $descr) {
    $fixture = ['conflict'=>false,'partial'=>['sysobjectid'=>'1.3.6.1.4.1.14988.1'],'sysdescr'=>$descr];
    check(PhysicalModelRegistry::recognize($fixture,$rules) === null,'reject ambiguous variant '.$descr);
}
foreach (['RouterOS CCR1009-7G-1C','RouterOS RBwAPG-5HacT2HnD'] as $descr) {
    $fixture = ['conflict'=>false,'partial'=>['sysobjectid'=>'1.3.6.1.4.1.14988.1'],'sysdescr'=>$descr];
    check(PhysicalModelRegistry::resolve($fixture,[],$catalog) === null,'recognition does not create physical layout');
    $fixture['partial']['vendor'] = 'Synthetic';
    check(PhysicalModelRegistry::recognize($fixture,$rules) === null,'reject contradictory vendor');
}
$e = ['conflict'=>false,'incomplete'=>true,'complete'=>null,
    'partial'=>['sysobjectid'=>'1.3.6.1.4.1.14988.1'],'sysdescr'=>'RouterOS CRS309-1G-8S+'];
$tags = [['tag'=>'nt:faceplate','value'=>'mikrotik-crs309']];
check(PhysicalModelRegistry::recognize($e,$rules) === null,'incomplete automatic recognition unchanged');
check(PhysicalModelRegistry::resolve($e,[],$catalog) === null,'incomplete automatic profile unchanged');
check((PhysicalModelRegistry::resolve($e,$tags,$catalog)['recognition'] ?? null) === 'host_tag','administrative tag accepts incomplete class');
$bad = $e; $bad['conflict'] = true;
check(PhysicalModelRegistry::resolve($bad,$tags,$catalog) === null,'tag rejects true conflict');
$bad = $e; $bad['sysdescr'] = 'RouterOS Other';
check(PhysicalModelRegistry::resolve($bad,$tags,$catalog) === null,'tag rejects contradictory description');
$bad = $e; $bad['partial']['sysobjectid'] = '1.3.6.1.4.1.32473.1';
check(PhysicalModelRegistry::resolve($bad,$tags,$catalog) === null,'tag rejects incompatible OID');
require_once __DIR__ . '/../topology/PhysicalPortLayout.php';
$models = [
    ['hp-j9726a','1.3.6.1.4.1.11.2.3.7.11.152','HP J9726A 2920-24G Switch, revision synthetic',20,4,0,true,''],
    ['hp-j9728a','1.3.6.1.4.1.11.2.3.7.11.154','HP J9728A 2920-48G Switch, revision synthetic',44,4,0,true,''],
    ['netgear-gs728tpv2','1.3.6.1.4.1.4526.100.4.48','NETGEAR 24-Port Gigabit PoE+ Smart Managed Pro Switch with 4 SFP Ports (GS728TPv2), Software Version synthetic',24,0,4,false,'GigabitEthernet'],
    ['netgear-gs752tpp','1.3.6.1.4.1.4526.100.4.51','NETGEAR 48-Port Gigabit PoE+ Smart Managed Pro Switch with 4 SFP Ports (GS752TPP), Software Version synthetic',48,0,4,false,'GigabitEthernet']
];
foreach ($models as [$modelId,$oid,$descr,$copper,$combo,$sfp,$oobm,$prefix]) {
    $fixture=['conflict'=>false,'partial'=>['sysobjectid'=>'.'.$oid],'sysdescr'=>$descr];
    check((PhysicalModelRegistry::recognize($fixture,$rules)['id']??null)===$modelId,'P8 recognition '.$modelId);
    $selection=PhysicalModelRegistry::resolve($fixture,[],$catalog);
    check(($selection['profile']['id']??null)===$modelId,'P8 automatic profile '.$modelId);
    $p=$selection['profile'];
    check($p['validated']===false,'P8 provisional geometry');
    $counts=array_count_values(array_column($p['slots'],'connector'));
    check(($counts['rj45']??0)===$copper+(int)$oobm,'P8 copper count');
    check(($counts['combo']??0)===$combo && ($counts['sfp']??0)===$sfp,'P8 optical and combo counts');
    $ports=[];
    foreach ($p['slots'] as $i=>$slot) {
        $name=$slot['id']==='OOBM'?'oobm0':$prefix.$slot['id'];
        check($slot['if_names']===[$name],'P8 exact IF-MIB alias');
        $ports[]=['ifindex'=>(string)(900+$i),'kind'=>'ethernet_candidate','fields'=>['if_name'=>['value'=>$name]],'neighbors'=>[['hostid'=>'42','sources'=>['fdb'],'edge_confirmed'=>false]]];
    }
    $ports[]=['ifindex'=>'10000','kind'=>'lag','fields'=>['if_name'=>['value'=>'LAG1']]];
    $projection=\Modules\NetworkTopology\Topology\PhysicalPortLayout::project($ports,$p);
    check($projection!==null && count($projection['slots'])===$copper+$combo+$sfp+(int)$oobm,'P8 projected slot count');
    check($projection['slots'][0]['port']===$ports[0],'P8 preserves neighbor evidence');
    check($projection['unmapped']===[end($ports)],'P8 logical port preserved');
    $bad=$fixture;$bad['sysdescr']='Unknown switch';
    check(PhysicalModelRegistry::resolve($bad,[],$catalog)===null,'P8 reject wrong description');
    $bad=$fixture;$bad['partial']['sysobjectid']='1.3.6.1.4.1.32473.1';
    check(PhysicalModelRegistry::resolve($bad,[],$catalog)===null,'P8 reject wrong OID');
    $bad=$fixture;$bad['conflict']=true;
    check(PhysicalModelRegistry::resolve($bad,[],$catalog)===null,'P8 reject conflicting identity');
}
echo "PhysicalModelRegistryTest PASS\n";
