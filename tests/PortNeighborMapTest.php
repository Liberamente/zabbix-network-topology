<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require __DIR__ . '/../topology/PortNeighborMap.php';
use Modules\NetworkTopology\Topology\PortNeighborMap;
function check($a,$b): void {
    if ($a !== $b) { fwrite(STDERR,var_export([$a,$b],true)); exit(1); }
}
$ports = [
    ['ifindex'=>'17','fields'=>['if_name'=>['value'=>'Gi1/0/5']]],
    ['ifindex'=>'501','fields'=>['if_name'=>['value'=>'Gi1/0/7']]]
];
$hosts = ['1'=>[], '2'=>[], '3'=>[]];
$edge = ['id'=>'e1','from'=>'1','to'=>'2','src'=>['lldp'],'reporters'=>['1'],
    'ports'=>['1'=>'Gi1/0/5'],'port_idx'=>['1'=>'501'],'confirmed'=>true,'confidence'=>100];
$map = PortNeighborMap::attach($ports,'1',$hosts,[$edge],['501'=>'Gi1/0/5']);
check($map[0]['neighbors'][0]['hostid'],'2');
check($map[0]['neighbors'][0]['edge_confirmed'],true);
check($map[1]['neighbors'],[]);
$none = PortNeighborMap::attach($ports,'1',$hosts,[$edge]);
check($none[0]['neighbors'],[]);
$wrong = PortNeighborMap::attach($ports,'1',$hosts,[$edge],['501'=>'Gi1/0/7']);
check($wrong[1]['neighbors'],[]);
$fdb = array_replace($edge,['id'=>'e2','to'=>'3','src'=>['fdb'],'confirmed'=>false,'confidence'=>60]);
$map = PortNeighborMap::attach($ports,'1',$hosts,[$edge,$fdb],['501'=>'Gi1/0/5']);
check(count($map[0]['neighbors']),2);
check($map[0]['neighbors'][1]['edge_confirmed'],false);
check($map[0]['neighbors'][1]['confidence'],60);
foreach ([
    array_replace($edge,['to'=>'999']),
    array_replace($edge,['stale'=>true]),
    array_replace($edge,['match'=>'pass_through_inferred']),
    array_replace($edge,['src'=>['wifi']])
] as $bad) {
    $map = PortNeighborMap::attach($ports,'1',$hosts,[$bad],['501'=>'Gi1/0/5']);
    check($map[0]['neighbors'],[]);
}
check(PortNeighborMap::attach($ports,'999',$hosts,[$edge]),[]);
$visible = PortNeighborMap::visibleGraphHosts(
    [['id'=>'1'],['id'=>'2'],['id'=>'999'],['id'=>'ghost_1']], ['1','2','3']);
check($visible,[1=>true,2=>true]);
$mixed = array_replace($edge,['src'=>['lldp','cdp']]);
$map = PortNeighborMap::attach($ports,'1',$hosts,[$mixed],['501'=>'Gi1/0/5']);
check($map[0]['neighbors'][0]['edge_confirmed'],true);
$mixed['ports']['1'] = '501';
$map = PortNeighborMap::attach($ports,'1',$hosts,[$mixed],['501'=>'Gi1/0/5']);
check($map[0]['neighbors'],[]);
$remote = array_replace($edge,['reporters'=>['2']]);
$map = PortNeighborMap::attach($ports,'1',$hosts,[$remote],['501'=>'Gi1/0/7']);
check($map[0]['neighbors'][0]['port_mapping'],'unique_ifname');
$unknownReporter = array_replace($edge,['reporters'=>[]]);
$map = PortNeighborMap::attach($ports,'1',$hosts,[$unknownReporter],['501'=>'Gi1/0/5']);
check($map[0]['neighbors'],[]);
$numeric = [['ifindex'=>'17','fields'=>['if_name'=>['value'=>'23']]]];
$numericEdge = $edge;
$numericEdge['ports']['1'] = '501';
$mappedNumeric = PortNeighborMap::attach($numeric,'1',$hosts,[$numericEdge],['501'=>'23']);
check($mappedNumeric[0]['neighbors'][0]['port_mapping'],'explicit_lldp_local_name');
check(PortNeighborMap::attach($numeric,'1',$hosts,[$numericEdge])[0]['neighbors'],[]);
$numericEdge['src'] = ['fdb'];
$numericEdge['ports']['1'] = '23';
check(PortNeighborMap::attach($numeric,'1',$hosts,[$numericEdge],['501'=>'23'])[0]['neighbors'],[]);
// Remote discovery aliases must resolve uniquely, never by numeric suffix.
$remotePorts = [
    ['ifindex'=>'24','fields'=>['if_name'=>['value'=>'GigabitEthernet24']]],
    ['ifindex'=>'51','fields'=>['if_name'=>['value'=>'GigabitEthernet51']]]
];
$remoteAlias = ['id'=>'alias','from'=>'2','to'=>'1','src'=>['lldp','cdp'],
    'reporters'=>['2'],'ports'=>['1'=>'g24'],'confirmed'=>false,'confidence'=>75];
$result = PortNeighborMap::attach($remotePorts,'1',$hosts,[$remoteAlias]);
check($result[0]['neighbors'][0]['hostid'],'2');
check($result[0]['neighbors'][0]['sources'],['lldp','cdp']);
check($result[0]['neighbors'][0]['confidence'],75);
check($result[0]['neighbors'][0]['edge_confirmed'],false);
check($result[1]['neighbors'],[]);
$remoteAlias['ports']['1']='g51';
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$remoteAlias])[1]['neighbors'][0]['hostid'],'2');
$remoteAlias['ports']['1']='g24';
$duplicate=$remotePorts;
$duplicate[]=['ifindex'=>'99','fields'=>['if_name'=>['value'=>'Gi24']]];
check(PortNeighborMap::attach($duplicate,'1',$hosts,[$remoteAlias])[0]['neighbors'],[]);
$conflict=$remoteAlias;
$conflict['port_idx']['1']='51';
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$conflict])[0]['neighbors'],[]);
$unknown=$remoteAlias;
$unknown['ports']['1']='24';
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$unknown])[0]['neighbors'],[]);
$unknown['ports']['1']='g25';
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$unknown])[0]['neighbors'],[]);
check(PortNeighborMap::attach($remotePorts,'1',['1'=>true],[$remoteAlias])[0]['neighbors'],[]);
$local=$remoteAlias;
$local['reporters']=['1'];
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$local])[0]['neighbors'],[]);
$inferred=$remoteAlias;
$inferred['src']=['fdb'];
check(PortNeighborMap::attach($remotePorts,'1',$hosts,[$inferred])[0]['neighbors'],[]);
$stacked=[['ifindex'=>'17','fields'=>['if_name'=>['value'=>'GigabitEthernet1/0/5']]]];
$remoteAlias['ports']['1']='Gi1/0/5';
check(PortNeighborMap::attach($stacked,'1',$hosts,[$remoteAlias])[0]['neighbors'][0]['hostid'],'2');
echo "Port neighbor scope and mapping regressions PASS\n";
