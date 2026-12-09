<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types = 1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Modules\\NetworkTopology\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $parts = explode('\\', substr($class, strlen($prefix)));
    $file = array_pop($parts);
    $path = dirname(__DIR__) . '/' . implode('/', array_map('strtolower', $parts)) . '/' . $file . '.php';
    if (is_file($path)) require $path;
});

// CI image may not ship mbstring. All synthetic test port names are ASCII.
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int { return strlen($s); }
    function mb_substr(string $s, int $start, ?int $length = null): string {
        return substr($s, $start, $length);
    }
}

use Modules\NetworkTopology\Topology\AutoFdbEdges;

$failed = 0;
function t(string $label, $got, $want): void {
    global $failed;
    $ok = $got === $want;
    if (!$ok) $failed++;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . ' got=' . var_export($got, true)
         . ' want=' . var_export($want, true) . "\n";
}

$now = 1792354000;
$hosts = [
    '11' => ['host' => 'sw15', 'name' => 'Synthetic switch 1', 'proxyid' => '100', 'inventory'=>[], 'interfaces'=>[]],
    '12' => ['host' => 'sw16', 'name' => 'Synthetic switch 2', 'proxyid' => '100', 'inventory'=>[], 'interfaces'=>[]],
    '13' => ['host' => 'storage', 'name' => 'NAS', 'proxyid' => '100', 'inventory'=>[],
        'interfaces'=>[['ip'=>'192.0.2.8']],
        'tags' => [['tag'=>'nt:lldp','value'=>'02:10:20:30:40:50']]],
];
function row($host, $key, $value, $ts=null): array {
    global $now;
    return ['hostid'=>(string)$host, 'key_'=>$key, 'lastvalue'=>$value,
            'lastclock'=>$ts ?? $now - 30, 'status'=>'0','state'=>'0'];
}
function fdb($mac, $port, $vlan=1): string {
    $oct = array_map('hexdec', explode(':', strtolower($mac)));
    return '.1.3.6.1.2.1.17.7.1.2.2.1.2.' . $vlan . '.' . implode('.', $oct) . ' = INTEGER: ' . $port . "\n";
}
function sourceRows(): array {
    $mac='02:10:20:30:40:50';
    $out=[];
    foreach (['11'=>24,'12'=>3] as $hid=>$port) {
        $out[] = row($hid, 'nt.fdb.dot1q', fdb($mac,$port));
        $out[] = row($hid, 'nt.fdb.baseport',
            '.1.3.6.1.2.1.17.1.4.1.2.' . $port . ' = INTEGER: ' . $port);
        $out[] = row($hid, 'nt.fdb.ifname',
            '.1.3.6.1.2.1.31.1.1.1.1.' . $port . ' = STRING: "GigabitEthernet' . $port . '"');
    }
    return $out;
}
$caps=[
    row('11','lldpRemSysCapEnabled[0.24.10]','20 00'),
    row('12','lldpRemSysCapEnabled[0.24.20]','20 00'),
];
function runCase($hosts,$rows,$caps,$edges=[],$manual=[],$metrics=[],$ifTypes=[],$pilot=null,$freshEdges=[]): array {
    global $now;
    $diagnostics = null;
    return AutoFdbEdges::append($hosts,$rows,$caps,$edges,$manual,$metrics,
        $now,$diagnostics,$ifTypes,$pilot,$freshEdges);
}

$got = runCase($hosts, sourceRows(), $caps);
t('NAS: one inferred edge', count($got), 1);
t('NAS: switch is .16', (string)($got[0]['from'] ?? ''), '12');
t('NAS: target NAS', (string)($got[0]['to'] ?? ''), '13');
t('NAS: port GE3', $got[0]['ports']['12'] ?? null, 'GigabitEthernet3');
t('NAS: source FDB', $got[0]['src'] ?? null, ['fdb']);
t('NAS: unconfirmed inference', $got[0]['confirmed'] ?? null, false);
t('NAS: from original VLAN', $got[0]['vlan'] ?? null, 1);

// Synthetic switch behavior: the neighbor capabilities are 14 00 (no Bridge
// bit), but the physical switch-to-switch LLDP edge identifies GE24 as uplink.
$syntheticCaps = [
    row('11','lldpRemSysCapEnabled[0.24.10]','14 00'),
    row('12','lldpRemSysCapEnabled[0.24.20]','14 00'),
];
$switchLink = [['id'=>'lldp_switches','from'=>'11','to'=>'12','src'=>['lldp'],
    'ports'=>['11'=>'GigabitEthernet24','12'=>'GigabitEthernet24'],
    'port_idx'=>['11'=>'24','12'=>'24']]];
$syntheticEdges=runCase($hosts,sourceRows(),$syntheticCaps,$switchLink);
t('Synthetic switch caps 14 00: edge added',count($syntheticEdges),2);
t('Synthetic switch caps: NAS attached to switch .16',
    (string)($syntheticEdges[1]['from'] ?? ''),'12');
t('Synthetic switch caps: NAS on GE3',
    $syntheticEdges[1]['ports']['12'] ?? null,'GigabitEthernet3');
// Regression: real Synthetic switch LLDP reports numeric port labels ("24"),
// while FDB resolves the same ifIndex to "GigabitEthernet24".
$switchLinkNumeric = $switchLink;
$switchLinkNumeric[0]['ports'] = ['11'=>'24', '12'=>'24'];

$syntheticNumeric = runCase($hosts, sourceRows(), $syntheticCaps, $switchLinkNumeric);

t('Synthetic switch numeric LLDP: NAS edge created',
    count($syntheticNumeric), 2);
t('Synthetic switch numeric LLDP: NAS on GE3',
    $syntheticNumeric[1]['ports']['12'] ?? null, 'GigabitEthernet3');

t('Synthetic switch caps without LLDP switch edge: no guess',
    count(runCase($hosts,sourceRows(),$syntheticCaps)),0);

$manual=['13'=>['host'=>'sw16','port'=>'GigabitEthernet3']];
t('Manual tag: override wins', count(runCase($hosts,sourceRows(),$caps,[], $manual)), 0);
$existing=[['id'=>'lldp1','from'=>'12','to'=>'13','src'=>['lldp'],
    'ports'=>['12'=>'GigabitEthernet3']]];
t('LLDP: no duplicate', count(runCase($hosts,sourceRows(),$caps,$existing)), 1);

$stale=sourceRows();
foreach($stale as &$r) $r['lastclock']=$now-1000;
unset($r);
t('Stale walks: no edge', count(runCase($hosts,$stale,$caps)), 0);
t('Missing capabilities: no guess', count(runCase($hosts,sourceRows(),[])),0);
$second=sourceRows();
$second[]=row('12','nt.fdb.dot1d',
    '.1.3.6.1.2.1.17.4.3.1.2.2.16.32.48.64.80 = INTEGER: 4');
$second[]=row('12','nt.fdb.baseport',
    '.1.3.6.1.2.1.17.1.4.1.2.3 = INTEGER: 3' . "\n" .
    '.1.3.6.1.2.1.17.1.4.1.2.4 = INTEGER: 4', $now-1);
$second[]=row('12','nt.fdb.ifname',
    '.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "GigabitEthernet3"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.4 = STRING: "GigabitEthernet4"', $now-1);
t('Same MAC on two access ports: ambiguous', count(runCase($hosts,$second,$caps)),0);

$duplicate=$hosts;
$duplicate['14']=['host'=>'storage2','name'=>'Duplicate','proxyid'=>'100',
    'inventory'=>['macaddress_a'=>'02:10:20:30:40:50'], 'interfaces'=>[]];
t('Duplicate MAC identities: no edge',count(runCase($duplicate,sourceRows(),$caps)),0);
$alien=$hosts;
$alien['13']['proxyid']='200';
t('Different proxy: no cross-client edge',count(runCase($alien,sourceRows(),$caps)),0);
$inventory=$hosts;
$inventory['13']['tags']=[];
$inventory['13']['inventory']=['macaddress_a'=>'02:10:20:30:40:50'];
t('Inventory MAC without tag',count(runCase($inventory,sourceRows(),$caps)),1);
$badname=$hosts;
$badname['13']['tags']=[['tag'=>'nt:lldp','value'=>'Synthetic switch B']];
t('LLDP name not parsed as MAC',count(runCase($badname,sourceRows(),$caps)),0);

// ARP fallback, still constrained to same proxy and unique IP.
$arp=$hosts;
$arp['13']['tags']=[];
$arp['14']=['host'=>'router','name'=>'Router', 'proxyid'=>'100','interfaces'=>[]];
$rows=sourceRows();
$rows[]=row('14','nt.arp',
    '.1.3.6.1.2.1.4.22.1.2.1.192.0.2.8 = Hex-STRING: 02 10 20 30 40 50');
t('ARP auto MAC discovery (same proxy)',count(runCase($arp,$rows,$caps)),1);
$arp['15']=['host'=>'dupip','name'=>'Duplicate IP', 'proxyid'=>'100',
    'interfaces'=>[['ip'=>'192.0.2.8']]];
t('Ambiguous IP: no ARP inference',count(runCase($arp,$rows,$caps)),0);

// Ruckus ZoneDirector AP identity: its AP MAC/IP table can identify managed
// access points even when the gateway ARP table has not learned their IP.
$zdHosts=$hosts;
$zdHosts['13']['tags']=[];
$zdHosts['13']['interfaces']=[['ip'=>'192.0.2.8']];
$zdHosts['14']=['host'=>'zd','name'=>'ZoneDirector','proxyid'=>'100',
    'inventory'=>[],'interfaces'=>[]];
$zdRows=sourceRows();
$zdRows[]=row('14','nt.wifi.zd.ap.1',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.1.6.2.16.32.48.64.80 = Hex-STRING: 02 10 20 30 40 50');
$zdRows[]=row('14','nt.wifi.zd.ap.10',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.10.6.2.16.32.48.64.80 = IpAddress: 192.0.2.8');
$zdRows[]=row('14','nt.wifi.zd.ap.3',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.3.6.2.16.32.48.64.80 = INTEGER: 1');
t('ZoneDirector mapping resolves host MAC',
    AutoFdbEdges::macsByHost($zdHosts, [], $now, array_slice($zdRows, -3))['13'] ?? [],
    ['02:10:20:30:40:50'=>true]);
t('Ruckus ZoneDirector AP identity (same proxy)',count(runCase($zdHosts,$zdRows,$caps)),1);
$zdRows[]=row('14','nt.wifi.zd.ap.1',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.1.6.2.16.32.48.64.81 = Hex-STRING: 02 10 20 30 40 51');
$zdRows[]=row('14','nt.wifi.zd.ap.10',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.10.6.2.16.32.48.64.81 = IpAddress: 192.0.2.8');
$zdRows[]=row('14','nt.wifi.zd.ap.3',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.3.6.2.16.32.48.64.81 = INTEGER: 0');
t('Inactive duplicate Ruckus AP MAC is ignored',count(runCase($zdHosts,$zdRows,$caps)),1);
$zdRows[]=row('14','nt.wifi.zd.ap.3',
    '.1.3.6.1.4.1.25053.1.2.2.1.1.2.1.1.3.6.2.16.32.48.64.81 = INTEGER: 1');
t('Two active Ruckus AP MACs on one IP stay ambiguous',
    count(runCase($zdHosts,$zdRows,$caps)),0);

// Never synthesize a new edge when a switch does not classify its port.
$partialCaps=[$caps[0]];
t('Unclassified reporting switch: no edge',count(runCase($hosts,sourceRows(),$partialCaps)),0);

// HPE/Aruba aggregated trunks have a logical FDB ifName such as Trk1;
// the existing LLDP inter-switch edges know physical member 45/46.
// A learned MAC on Trk1 must never turn into a false access cable.
$lagHosts = $hosts;
$lagHosts['14'] = ['host'=>'extra','name'=>'Extra device','proxyid'=>'100',
    'inventory'=>['macaddress_a'=>'02:10:20:30:40:55'], 'interfaces'=>[]];
$lagRows = sourceRows();
$lagRows[] = row('12','nt.fdb.dot1q',
    fdb('02:10:20:30:40:50', 3) . fdb('02:10:20:30:40:55', 532), $now-1);
$lagRows[] = row('12','nt.fdb.baseport',
    '.1.3.6.1.2.1.17.1.4.1.2.3 = INTEGER: 3' . "\n" .
    '.1.3.6.1.2.1.17.1.4.1.2.532 = INTEGER: 532', $now-1);
$lagRows[] = row('12','nt.fdb.ifname',
    '.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "GigabitEthernet3"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.532 = STRING: "Trk1"', $now-1);
$lagResult = runCase($lagHosts,$lagRows,$caps);
t('Logical HPE Trk1 FDB is NOT an access link',count($lagResult),1);
t('Only physical access port survives aggregate filtering',
    $lagResult[0]['ports']['12'] ?? null, 'GigabitEthernet3');

// IF-MIB classification must suppress logical interfaces without relying
// on vendor-specific names such as "peer". The same unchanged FDB data
// remains usable when the interface is genuinely Ethernet (ifType 6).
$typeRows = $lagRows;
foreach ($typeRows as &$typeRow) {
    if ($typeRow['hostid'] === '12' && $typeRow['key_'] === 'nt.fdb.ifname'
            && strpos($typeRow['lastvalue'], '"Trk1"') !== false) {
        $typeRow['lastvalue'] = str_replace('"Trk1"', '"peer"', $typeRow['lastvalue']);
    }
}
unset($typeRow);
t('Unknown peer name without type retains baseline inference',
    count(runCase($lagHosts,$typeRows,$caps)),2);
$lagTypes = [row('12','net.if.type[ifType.532]','161')];
t('IF-MIB type 161 LAG suppresses false FDB peer access edge',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],$lagTypes)),1);
t('IF-MIB type 209 bridge suppresses false FDB peer access edge',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [row('12','net.if.type[ifType.532]','209')])),1);
t('IF-MIB type 6 physical Ethernet retains FDB inference',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [row('12','net.if.type[ifType.532]','6')])),2);
t('IF-MIB on different host never suppresses visible switch port',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [row('11','net.if.type[ifType.532]','161')])),2);
t('Stale IF-MIB type never changes baseline FDB inference',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [row('12','net.if.type[ifType.532]','161',$now-200000)])),2);
t('Disabled IF-MIB item never changes baseline inference',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [array_replace(row('12','net.if.type[ifType.532]','161'),
            ['status'=>'1'])])),2);
t('Unrelated item key cannot classify IF-MIB',
    count(runCase($lagHosts,$typeRows,$caps,[],[],[],
        [row('12','other.if.type[ifType.532]','161')])),2);
t('IF-MIB filtering keeps FDB edges strictly inferred',
    array_map(static fn($e) => [$e['confirmed'], $e['src']],
        runCase($lagHosts,$typeRows,$caps,[],[],[],$lagTypes)),
    [[false,['fdb']]]);

// If two distinct monitored MACs share one switch access port, show two
// INFERRED associations with an explicit shared-port warning. Do not guess
// whether an IP phone, unmanaged switch or wireless AP lies between them.
$sharedHosts = $hosts;
$sharedHosts['14'] = ['host'=>'extra','name'=>'Additional endpoint','proxyid'=>'100',
    'inventory'=>['macaddress_a'=>'02:10:20:30:40:51'], 'interfaces'=>[]];
$sharedRows=sourceRows();
$sharedRows[]=row('12','nt.fdb.dot1q',
    fdb('02:10:20:30:40:50',3) . fdb('02:10:20:30:40:51',3), $now-1);
$sharedResult=runCase($sharedHosts,$sharedRows,$caps);
t('Two MACs on shared physical port both appear as inferred',count($sharedResult),2);
t('Shared port annotated for both inferred edges',
    count(array_filter($sharedResult, static fn($e) => $e['fdb_shared_port'] ?? false)),2);

$withMetrics = runCase($hosts,sourceRows(),$caps,[],[],[
    'port_names'=>['12'=>['3'=>'GigabitEthernet3']],
    'port_traffic'=>['12'=>['3'=>['in'=>2400,'out'=>1800]]],
]);
t('Measured switch port counters do not become individual MAC traffic',
    $withMetrics[0]['port_metrics'] ?? 'missing', []);

// A host with an existing parent edge is not genuinely disconnected;
// normal controller attaches FDB only after parent/containment edges.
$withParent = [['id'=>'hosts_1','from'=>'12','to'=>'13','_type'=>'hosts']];
t('Containment edge prevents redundant FDB link',
    count(runCase($hosts,sourceRows(),$caps,$withParent)),1);

// The other MAC need not belong to a monitored Zabbix host. It may be
// a phone, WLAN station or unmanaged bridge: the port is still shared.
$unmonitored = sourceRows();
$unmonitored[] = row('12', 'nt.fdb.dot1q',
    fdb('02:10:20:30:40:50', 3) . fdb('02:10:20:30:40:58', 3), $now-1);
$onlyKnown = runCase($hosts, $unmonitored, $caps);
t('One known endpoint remains mapped with unknown second MAC',
    count($onlyKnown), 1);
t('Unmonitored MAC on the same port still marks shared inference',
    $onlyKnown[0]['fdb_shared_port'] ?? null, true);

// Five-switch cascade: upstream MAC copies are transit, never extra cables.
$cascadeHosts = [];
$cascadeRows = [];
$cascadeEdges = [];
for ($n = 1; $n <= 5; $n++) {
    $id = (string) (100 + $n);
    $cascadeHosts[$id] = ['host'=>'cascade' . $n, 'proxyid'=>'100', 'interfaces'=>[]];
    $port = $n === 5 ? 3 : 24;
    $cascadeRows[] = row($id, 'nt.fdb.dot1q', fdb('02:10:20:30:40:50', $port));
    $cascadeRows[] = row($id, 'nt.fdb.baseport',
        '.1.3.6.1.2.1.17.1.4.1.2.' . $port . ' = INTEGER: ' . $port);
    $cascadeRows[] = row($id, 'nt.fdb.ifname',
        '.1.3.6.1.2.1.31.1.1.1.1.' . $port . ' = STRING: "GE' . $port . '"');
    if ($n < 5) $cascadeEdges[] = ['id'=>'cascade_' . $n,
        'from'=>$id, 'to'=>(string)(101 + $n), 'src'=>['lldp'],
        'ports'=>[$id=>'GE24', (string)(101 + $n)=>'GE23'],
        'port_idx'=>[$id=>'24', (string)(101 + $n)=>'23']];
}
$cascadeHosts['13'] = $hosts['13'];
$cascadeCaps = [row('105', 'lldpRemSysCapEnabled[0.23.1]', '20 00')];
$cascade = runCase($cascadeHosts, $cascadeRows, $cascadeCaps, $cascadeEdges);
t('Five switches: preserve all four original links', array_slice($cascade, 0, 4), $cascadeEdges);
t('Five switches: missing transit caps with explicit LLDP ports adds one inference', count($cascade), 5);
t('Five switches: access belongs only to final switch', (string)($cascade[4]['from'] ?? ''), '105');
$diagnostics = [];
$missingLink = array_slice($cascadeEdges, 1);
$result = AutoFdbEdges::append($cascadeHosts, $cascadeRows, $cascadeCaps,
    $missingLink, [], [], $now, $diagnostics);
t('Five switches: unexplained upstream copy blocks inference', $result, $missingLink);
t('Five switches: unknown port rejection explained', $diagnostics['rejected']['unclassified_switch'] ?? 0, 1);
foreach (['cdp', 'wifi', 'fdb', 'manual'] as $source) {
    $links = $cascadeEdges;
    foreach ($links as &$link) $link['src'] = [$source];
    unset($link);
    $result = runCase($cascadeHosts, $cascadeRows, $cascadeCaps, $links);
    t('Five switches: source ' . $source . ' transit eligibility', count($result), $source === 'cdp' ? 5 : 4);
}
$noAccessCaps = runCase($cascadeHosts, $cascadeRows, [], $cascadeEdges);
t('Five switches: known transit never classifies final access switch', $noAccessCaps, $cascadeEdges);
$outsideScope = $cascadeHosts;
unset($outsideScope['105']);
t('Five switches: outside selected hosts cannot create edge',
    runCase($outsideScope, $cascadeRows, $cascadeCaps, $cascadeEdges), $cascadeEdges);
$otherProxy = $cascadeHosts;
$otherProxy['104']['proxyid'] = '200';
t('Five switches: cross-proxy link cannot classify transit',
    runCase($otherProxy, $cascadeRows, $cascadeCaps, $cascadeEdges), $cascadeEdges);

$multiHosts = $cascadeHosts;
$multiHosts['14'] = ['host'=>'cascade-client2', 'proxyid'=>'100',
    'inventory'=>['macaddress_a'=>'02:10:20:30:40:51']];
$multiRows = $cascadeRows;
foreach ($multiRows as &$r) {
    if ($r['key_'] === 'nt.fdb.dot1q') {
        $r['lastvalue'] .= fdb('02:10:20:30:40:51', $r['hostid'] === '105' ? 3 : 24);
    }
}
unset($r);
$multi = runCase($multiHosts, $multiRows, $cascadeCaps, $cascadeEdges);
t('Five switches: two MACs along cascade produce two inferred edges only', count($multi), 6);
t('Five switches: shared-port inference preserves unknown cable metrics',
    array_map(static fn($e) => [$e['confirmed'], $e['port_metrics'], $e['fdb_shared_port']],
        array_slice($multi, 4)), [[false, [], true], [false, [], true]]);
$diagnostics = [];
AutoFdbEdges::append($cascadeHosts, $cascadeRows, $cascadeCaps,
    $cascadeEdges, [], [], $now, $diagnostics);
t('Five switches: four documented transit copies counted', $diagnostics['transit_copies_ignored'], 4);
t('Five switches: one addition counted', $diagnostics['added'], 1);


 // P8: an endpoint on a switch without local LLDP, with scoped upstream evidence.
$p8Hosts = $hosts;
$p8Hosts['13']['tags'] = [];
$p8Hosts['14'] = ['host'=>'proxy-fixture','proxyid'=>'100','interfaces'=>[]];
$p8Rows = sourceRows();
$p8Rows[] = row('12','nt.fdb.ifname',
    '.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "GigabitEthernet3"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.24 = STRING: "GigabitEthernet24"', $now-1);
$p8Snapshot = ['schema_version'=>1,'generated_at'=>$now-30,'local_interfaces'=>[],
    'neighbors'=>[['ip'=>'192.0.2.8','mac'=>'02:10:20:30:40:50',
        'interface'=>'lan0','state'=>['STALE']]]];
$p8Rows[] = row('14','nt.neighbors.snapshot',json_encode($p8Snapshot));
$p8Link = $switchLink;
$p8Link[0]['ports']['12']='g24';
unset($p8Link[0]['port_idx']['12']);
$p8Caps = [$caps[0]];
$p8Result = runCase($p8Hosts,$p8Rows,$p8Caps,$p8Link,[],[],[],'100',$p8Link);
t('P8: snapshot plus upstream LLDP identifies terminal',count($p8Result),2);
t('P8: terminal switch and port',[(string)($p8Result[1]['from']??''),
    $p8Result[1]['ports']['12']??null],['12','GigabitEthernet3']);
t('P8: strictly inferred',[$p8Result[1]['confirmed']??null,$p8Result[1]['src']??null],[false,['fdb']]);
t('P8: no upstream capabilities, no inference',count(runCase($p8Hosts,$p8Rows,[],$p8Link,[],[],[],'100',$p8Link)),1);
t('P8: no upstream link, no inference',count(runCase($p8Hosts,$p8Rows,$p8Caps,[],[],[],[],'100')),0);
t('P8: unique alias',AutoFdbEdges::resolveTransitLabel('g24',['24'=>'GigabitEthernet24']),'GigabitEthernet24');
t('P8: ambiguous alias',AutoFdbEdges::resolveTransitLabel('g24',['24'=>'GigabitEthernet24','25'=>'Gi24']),null);
t('P8: numeric alias not guessed',AutoFdbEdges::resolveTransitLabel('24',['24'=>'GigabitEthernet24']),null);
$p8Alien=$p8Hosts;
$p8Alien['14']['proxyid']='200';
t('P8: snapshot from another proxy ignored',count(runCase($p8Alien,$p8Rows,$p8Caps,$p8Link,[],[],[],'100',$p8Link)),1);
$p8Hidden=$p8Hosts;
unset($p8Hidden['14']);
t('P8: snapshot from invisible host ignored',count(runCase($p8Hidden,$p8Rows,$p8Caps,$p8Link,[],[],[],'100',$p8Link)),1);
$p8Stale=$p8Rows;
$p8Snapshot['generated_at']=$now-2000;
$p8Stale[count($p8Stale)-1]['lastvalue']=json_encode($p8Snapshot);
t('P8: old snapshot ignored even with fresh item clock',count(runCase($p8Hosts,$p8Stale,$p8Caps,$p8Link,[],[],[],'100',$p8Link)),1);
$p8Conflict=$p8Rows;
$p8Conflict[]=row('11','nt.arp',
    '.1.3.6.1.2.1.4.22.1.2.1.192.0.2.8 = Hex-STRING: 02 10 20 30 40 51');
t('P8: conflicting SNMP and proxy ARP ignored',count(runCase($p8Hosts,$p8Conflict,$p8Caps,$p8Link,[],[],[],'100',$p8Link)),1);

t('P8: default off preserves baseline',count(runCase($p8Hosts,$p8Rows,$p8Caps,$p8Link)),1);
t('P8: wrong pilot proxy preserves baseline',count(runCase($p8Hosts,$p8Rows,$p8Caps,$p8Link,[],[],[],'200')),1);

t('P8: historical graph alone cannot authorize terminal inference',
    count(runCase($p8Hosts,$p8Rows,$p8Caps,$p8Link,[],[],[],'100')),1);
$p8Broken = $p8Link;
$p8Broken[0]['ports']['12']='g3';
$p8Broken[0]['port_idx']['12']='24';
t('P8: conflicting remote label and ifIndex rejected',
    count(runCase($p8Hosts,$p8Rows,$p8Caps,$p8Link,[],[],[],'100',$p8Broken)),1);

// Numeric local IF-MIB names are valid only with explicit consistent index.
$numericRows = $p8Rows;
$numericRows[] = row('11','nt.fdb.ifname',
    '.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "3"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.24 = STRING: "24"', $now-1);
$numericLink = $p8Link;
$numericLink[0]['ports']['11']='24';
$numericLink[0]['port_idx']['11']='24';
$numericResult = runCase($p8Hosts,$numericRows,$p8Caps,$numericLink,[],[],[],'100',$numericLink);
t('P8: indexed numeric IF-MIB transit reconciles terminal',count($numericResult),2);
t('P8: indexed numeric transit preserves inferred terminal port',
    [(string)($numericResult[1]['from']??''),$numericResult[1]['ports']['12']??null,
     $numericResult[1]['confirmed']??null],['12','GigabitEthernet3',false]);
$numericMissing=$numericLink;
unset($numericMissing[0]['port_idx']['11']);
t('P8: bare numeric name cannot authorize transit',
    count(runCase($p8Hosts,$numericRows,$p8Caps,$numericLink,[],[],[],'100',$numericMissing)),1);
$numericConflict=$numericLink;
$numericConflict[0]['ports']['11']='3';
t('P8: conflicting numeric label rejected',
    count(runCase($p8Hosts,$numericRows,$p8Caps,$numericLink,[],[],[],'100',$numericConflict)),1);
$numericDuplicate=$numericRows;
$numericDuplicate[]=row('11','nt.fdb.ifname',
    '.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "24"' . "\n" .
    '.1.3.6.1.2.1.31.1.1.1.1.24 = STRING: "24"', $now);
t('P8: duplicate numeric ifName rejected',
    count(runCase($p8Hosts,$numericDuplicate,$p8Caps,$numericLink,[],[],[],'100',$numericLink)),1);

// A designated proxy collector may identify its own LAN, not arbitrary hosts.
$lanHosts = $p8Hosts;
unset($lanHosts['13']);
$lanHosts['14']['interfaces'] = [['ip'=>'127.0.0.1']];
$lanHosts['14']['tags'] = [['tag'=>'categoria','value'=>'proxy','automatic'=>'0']];
$lanHosts['14']['parentTemplates'] = [
    ['name'=>'Network Topology - Proxy Neighbors by Zabbix agent active']];
$lanSnapshot = ['schema_version'=>1,'generated_at'=>$now-30,
    'local_interfaces'=>[['ip'=>'192.0.2.9','mac'=>'02:10:20:30:40:50','interface'=>'lan0']],
    'neighbors'=>[]];
$lanRow = row('14','nt.neighbors.snapshot',json_encode($lanSnapshot))
    + ['type'=>'7','templateid'=>'900'];
$lanRows = array_slice($p8Rows,0,-1);
$lanRows[] = $lanRow;
$lanResult = runCase($lanHosts,$lanRows,$p8Caps,$p8Link,[],[],[],'100',$p8Link);
t('P8 LAN: authorized loopback reporter gets one inferred edge',count($lanResult),2);
t('P8 LAN: terminal identity and evidence',
    [(string)($lanResult[1]['to']??''),(string)($lanResult[1]['from']??''),
    $lanResult[1]['ports']['12']??null,$lanResult[1]['confirmed']??null],
    ['14','12','GigabitEthernet3',false]);
$lanIdentity = static fn($h,$r,$p='100') =>
    AutoFdbEdges::macsByHost($h,$r,$now,[],$p)['14']??[];
t('P8 LAN: default off',$lanIdentity($lanHosts,[$lanRow],null),[]);
t('P8 LAN: other pilot proxy',$lanIdentity($lanHosts,[$lanRow],'200'),[]);
$badHosts=$lanHosts;
$badHosts['14']['tags']=[];
t('P8 LAN: untagged reporter',$lanIdentity($badHosts,[$lanRow]),[]);
$badHosts=$lanHosts;
$badHosts['14']['tags'][0]['automatic']='1';
t('P8 LAN: automatic tag rejected',$lanIdentity($badHosts,[$lanRow]),[]);
$badHosts=$lanHosts;
$badHosts['14']['parentTemplates']=[];
t('P8 LAN: missing collector template',$lanIdentity($badHosts,[$lanRow]),[]);
$badHosts=$lanHosts;
$badHosts['15']=$lanHosts['14'];
t('P8 LAN: duplicate designated reporter',$lanIdentity($badHosts,[$lanRow]),[]);
$badHosts=$lanHosts;
$badHosts['15']=['proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.9']]];
t('P8 LAN: IP already owned',$lanIdentity($badHosts,[$lanRow]),[]);
$badHosts=$lanHosts;
$badHosts['15']=['proxyid'=>'100','inventory'=>['macaddress_a'=>'02:10:20:30:40:50']];
t('P8 LAN: MAC already owned',$lanIdentity($badHosts,[$lanRow]),[]);
$badRow=$lanRow;
$badRow['templateid']='0';
t('P8 LAN: non-inherited item',$lanIdentity($lanHosts,[$badRow]),[]);
$badRow=$lanRow;
$badRow['type']='0';
t('P8 LAN: non-active item',$lanIdentity($lanHosts,[$badRow]),[]);
$badRow=$lanRow;
$badRow['lastclock']=$now-2000;
t('P8 LAN: stale snapshot',$lanIdentity($lanHosts,[$badRow]),[]);
$conflictRow=row('11','nt.arp',
    '.1.3.6.1.2.1.4.22.1.2.1.192.0.2.9 = Hex-STRING: 02 10 20 30 40 51');
t('P8 LAN: conflicting ARP',$lanIdentity($lanHosts,[$lanRow,$conflictRow]),[]);
$badHosts=$lanHosts;
$badHosts['14']['inventory']=['macaddress_a'=>'02:10:20:30:40:51'];
t('P8 LAN: preserve conflicting existing identity',
    $lanIdentity($badHosts,[$lanRow]),['02:10:20:30:40:51'=>true]);
$multiLan=$lanSnapshot;
$multiLan['local_interfaces'][]=['ip'=>'192.0.2.10','mac'=>'02:10:20:30:40:51','interface'=>'lan1'];
$badRow=$lanRow;
$badRow['lastvalue']=json_encode($multiLan);
t('P8 LAN: multiple local interfaces deferred',$lanIdentity($lanHosts,[$badRow]),[]);
t('P8 LAN: duplicate snapshot rejected',$lanIdentity($lanHosts,[$lanRow,$lanRow]),[]);

// VRRP identities are virtual, but their observed FDB occupancy is retained.
$virtualHosts = [
    '11'=>['proxyid'=>'100','interfaces'=>[]],
    '13'=>['proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.8']],
        'tags'=>[['tag'=>'nt:lldp','value'=>'00:00:5E:00:01:99']],
        'inventory'=>['macaddress_a'=>'0000.5e00.0299']]
];
t('P8 VRRP: virtual tags and inventory are not physical identities',
    AutoFdbEdges::macsByHost($virtualHosts,[],$now),[]);
$virtualArp = row('11','nt.arp',
    '.1.3.6.1.2.1.4.22.1.2.1.192.0.2.8 = Hex-STRING: 00 00 5E 00 01 99');
t('P8 VRRP: virtual ARP rejected',
    AutoFdbEdges::macsByHost($virtualHosts,[$virtualArp],$now),[]);
$physicalArp = row('11','nt.arp',
    '.1.3.6.1.2.1.4.22.1.2.1.192.0.2.8 = Hex-STRING: 02 10 20 30 40 50');
t('P8 VRRP: virtual and physical ARP conflict remains ambiguous',
    AutoFdbEdges::macsByHost($virtualHosts,[$virtualArp,$physicalArp],$now),[]);
t('P8 VRRP: unrelated physical ARP accepted',
    AutoFdbEdges::macsByHost($virtualHosts,[$physicalArp],$now)['13']??[],
    ['02:10:20:30:40:50'=>true]);
$virtualSnapshot=$lanSnapshot;
$virtualSnapshot['local_interfaces'][0]['mac']='00:00:5e:00:01:99';
$virtualRow=$lanRow;
$virtualRow['lastvalue']=json_encode($virtualSnapshot);
t('P8 VRRP: local virtual identity rejected',$lanIdentity($lanHosts,[$virtualRow]),[]);
$virtualNeighbor=$p8Snapshot;
$virtualNeighbor['generated_at']=$now-30;
$virtualNeighbor['neighbors'][0]['mac']='00:00:5e:00:01:99';
$virtualNeighborRow=row('14','nt.neighbors.snapshot',json_encode($virtualNeighbor));
t('P8 VRRP: snapshot virtual neighbor rejected',
    AutoFdbEdges::macsByHost($p8Hosts,[$virtualNeighborRow],$now)['13']??[],[]);
$virtualOccupancy=sourceRows();
$virtualOccupancy[]=row('12','nt.fdb.dot1q',
    fdb('02:10:20:30:40:50',3).fdb('00:00:5e:00:01:99',3),$now-1);
$virtualShared=runCase($hosts,$virtualOccupancy,$caps);
t('P8 VRRP: virtual FDB occupancy keeps access port shared',
    $virtualShared[0]['fdb_shared_port']??null,true);

// IP-MIB: full IPv4 index and coherent reporter, never IPv6 suffix matching.
$ipHosts=$hosts;
$ipHosts['13']['tags']=[];
$ipHosts['13']['inventory']=[];
$ipRows=[];
foreach (['physaddress'=>[4,'Hex-STRING: 02 10 20 30 40 50'],'type'=>[6,'INTEGER: 3'],'state'=>[7,'INTEGER: 1']] as $name=>$col) {
    $ipRows[]=row('11','nt.arp.ipmib.'.$name,
        '.1.3.6.1.2.1.4.35.1.'.$col[0].'.7.1.4.192.0.2.8 = '.$col[1])
        + ['type'=>'20','status'=>'0','state'=>'0'];
}
$ipIdentity=static fn($r,$p='100',$h=null)=>AutoFdbEdges::macsByHost($h??$ipHosts,$r,$now,[],$p)['13']??[];
t('P8 IP-MIB complete dynamic IPv4',$ipIdentity($ipRows),['02:10:20:30:40:50'=>true]);
t('P8 IP-MIB pilot default off',$ipIdentity($ipRows,null),[]);
t('P8 IP-MIB wrong proxy',$ipIdentity($ipRows,'200'),[]);
t('P8 IP-MIB missing state',$ipIdentity(array_slice($ipRows,0,2)),[]);
$bad=$ipRows;$bad[2]['lastvalue']=str_replace('INTEGER: 1','INTEGER: 7',$bad[2]['lastvalue']);
t('P8 IP-MIB incomplete neighbor',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[1]['lastvalue']=str_replace('INTEGER: 3','INTEGER: 5',$bad[1]['lastvalue']);
t('P8 IP-MIB local entry not remote endpoint',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[2]['hostid']='12';
t('P8 IP-MIB mixed reporters rejected',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[2]['lastclock']=$now-2000;
t('P8 IP-MIB stale column rejected',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[0]['state']='1';
t('P8 IP-MIB unsupported column rejected',$ipIdentity($bad),[]);
$bad=$ipRows;foreach($bad as &$r)$r['lastvalue']=str_replace('.7.1.4.192.0.2.8','.7.2.16.0.0.0.0.0.0.0.0.0.0.0.0.192.0.2.8',$r['lastvalue']);unset($r);
t('P8 IP-MIB IPv6 suffix never mapped to IPv4',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[2]['lastvalue']=str_replace('.7.1.4.192.0.2.8','.8.1.4.192.0.2.8',$bad[2]['lastvalue']);
t('P8 IP-MIB mixed interface rejected',$ipIdentity($bad),[]);
$bad=$ipRows;$bad[0]['lastvalue']=str_replace('02 10 20 30 40 50','00 00 5E 00 01 99',$bad[0]['lastvalue']);
t('P8 IP-MIB VRRP not identity',$ipIdentity($bad),[]);
$legacy=row('11','nt.arp','.1.3.6.1.2.1.4.22.1.2.7.192.0.2.8 = Hex-STRING: 02 10 20 30 40 51');
t('P8 IP-MIB legacy conflict',$ipIdentity(array_merge($ipRows,[$legacy])),[]);
$dupe=$ipHosts;$dupe['14']=['proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.8']]];
t('P8 IP-MIB duplicate host IP',$ipIdentity($ipRows,'100',$dupe),[]);

// Time coherence boundaries for independently polled columns.
$skew=$ipRows;$skew[2]['lastclock']=$skew[0]['lastclock']-360;
t('P8 IP-MIB clock skew 360 accepted',$ipIdentity($skew),['02:10:20:30:40:50'=>true]);
$skew[2]['lastclock']--;
t('P8 IP-MIB clock skew 361 rejected',$ipIdentity($skew),[]);
$duplicate=$ipRows[2];$duplicate['lastclock']--;
t('P8 IP-MIB ambiguous sample clock rejected',$ipIdentity(array_merge($ipRows,[$duplicate])),[]);

if ($failed) {
    fwrite(STDERR,"FAILURES: $failed\n");
    exit(1);
}
echo "All Auto FDB edge tests passed.\n";
