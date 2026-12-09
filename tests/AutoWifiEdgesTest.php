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

use Modules\NetworkTopology\Topology\AutoWifiEdges;

$now = 1792406000;
$failed = 0;
function expect(string $name, $actual, $want): void {
    global $failed;
    if ($actual !== $want) {
        $failed++;
        echo '[FAIL] ' . $name . ': ' . var_export($actual, true)
            . ' want ' . var_export($want, true) . "\n";
    } else {
        echo '[PASS] ' . $name . "\n";
    }
}
function item(string $hid, string $key, string $value, int $offset = -30): array {
    global $now;
    return ['hostid'=>$hid, 'key_'=>$key, 'lastclock'=>$now + $offset,
        'lastvalue'=>$value, 'state'=>'0', 'status'=>'0'];
}
function wifi(string $mac, int $radio=3, int $signal=-60): string {
    $octets = array_map('hexdec', explode(':', $mac));
    return '.1.3.6.1.4.1.14988.1.1.1.2.1.3.' . implode('.', $octets)
        . '.' . $radio . ' = INTEGER: ' . $signal . "\n";
}
function arp(string $ip, string $mac): string {
    return '.1.3.6.1.2.1.4.22.1.2.9.' . $ip
        . ' = Hex-STRING: ' . implode(' ', explode(':', strtoupper($mac))) . "\n";
}
function runWifi(array $hosts, array $wifiRows, array $arpRows, array $edges=[], array $manual=[]): array {
    global $now;
    return AutoWifiEdges::append($hosts,$wifiRows,$arpRows,$edges,$manual,$now);
}
$mac='02:aa:bb:cc:dd:01'; // actual locally-administered Wi-Fi MAC format
$hosts=[
    '20'=>['host'=>'ap1','name'=>'Test AP','proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.4']]],
    '21'=>['host'=>'client','name'=>'Client','proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.147']], 'tags'=>[], 'inventory'=>[]],
    '22'=>['host'=>'router','name'=>'Router','proxyid'=>'100','interfaces'=>[['ip'=>'192.0.2.1']]],
    '23'=>['host'=>'switch','name'=>'Switch','proxyid'=>'100','interfaces'=>[]],
];
$w=[item('20','nt.wifi.clients',wifi($mac,3,-67))];
$a=[item('22','nt.arp',arp('192.0.2.147',$mac))];
$existing=[['id'=>'lldp1','from'=>'23','to'=>'20','src'=>['lldp']]];
$out=runWifi($hosts,$w,$a,$existing);
expect('LLDP AP-to-switch retained; Wi-Fi client added',count($out),2);
expect('Wi-Fi AP hostid',(string)($out[1]['from']??''),'20');
expect('Wi-Fi client hostid',(string)($out[1]['to']??''),'21');
expect('Wi-Fi src as array',$out[1]['src']??null,['wifi']);
expect('Wi-Fi type',$out[1]['iface']??null,'nt:wifi');
expect('Radio index',$out[1]['port_idx']['20']??null,'3');
expect('RSSI',$out[1]['signal_dbm']??null,-67);
expect('Not a confirmed wired cable',$out[1]['confirmed']??null,false);

expect('Existing cable wins',count(runWifi($hosts,$w,$a,[['from'=>'23','to'=>'21']])),1);
expect('Manual uplink wins',count(runWifi($hosts,$w,$a,[],['21'=>['host'=>'switch','port'=>'1']])),0);

$twice=$hosts;
$twice['24']=['host'=>'other','name'=>'Other','proxyid'=>'100',
    'interfaces'=>[['ip'=>'192.0.2.199']],'tags'=>[['tag'=>'nt:lldp','value'=>$mac]]];
expect('Duplicate MAC owner rejected',count(runWifi($twice,$w,$a)),0);
$cross=$hosts; $cross['21']['proxyid']='200';
expect('Different proxy rejected',count(runWifi($cross,$w,$a)),0);
$twowifi=$hosts;
$twowifi['25']=['host'=>'ap2','name'=>'AP2','proxyid'=>'100','interfaces'=>[]];
$roaming=[...$w,item('25','nt.wifi.clients',wifi($mac,8))];
expect('Simultaneous AP reports rejected',count(runWifi($twowifi,$roaming,$a)),0);
expect('Same AP multiple radios rejected',count(runWifi($hosts,[item('20','nt.wifi.clients',wifi($mac,3).wifi($mac,9))],$a)),0);
expect('Stale Wi-Fi ignored',count(runWifi($hosts,[item('20','nt.wifi.clients',wifi($mac),-190)],$a)),0);
expect('Stale ARP ignored',count(runWifi($hosts,$w,[item('22','nt.arp',arp('192.0.2.147',$mac),-901)])),0);
expect('Unsupported Wi-Fi ignored',count(runWifi($hosts,[array_replace($w[0],['state'=>'1'])],$a)),0);
expect('Unsupported ARP ignored',count(runWifi($hosts,$w,[array_replace($a[0],['state'=>'1'])])),0);
expect('Other OID ignored',count(runWifi($hosts,[item('20','nt.wifi.clients',str_replace('.1.3.6.1.4.1.14988.1.1.1.2.1.3', '.1.3.6.1.4.1.14988.1.1.1.2.1.99',wifi($mac)))],$a)),0);
expect('Malformed client OID ignored',count(runWifi($hosts,[item('20','nt.wifi.clients','.1.3.6.1.4.1.14988.1.1.1.2.1.3.999.1.2.3.4.5.3 = INTEGER: -42')],$a)),0);
$explicit=$hosts;
$explicit['21']['tags']=[['tag'=>'nt:lldp','value'=>$mac]];
expect('Identity from tag without ARP',count(runWifi($explicit,$w,[])),1);
$ambiguousIP=$hosts;
$ambiguousIP['24']=['host'=>'dupip','name'=>'Duplicate IP','proxyid'=>'100',
    'interfaces'=>[['ip'=>'192.0.2.147']]];
expect('Duplicate host IP rejected',count(runWifi($ambiguousIP,$w,$a)),0);
$badWifi=$w;
$badWifi[0]['lastvalue'] = wifi('01:00:5e:00:00:01');
expect('Multicast MAC ignored',count(runWifi($hosts,$badWifi,$a)),0);
expect('Unknown device not invented',count(runWifi($hosts,[item('20','nt.wifi.clients',wifi('02:aa:bb:cc:dd:ee'))],$a)),0);


$snapshot = ['schema_version'=>1,'generated_at'=>$now-30,'local_interfaces'=>[],
    'neighbors'=>[['ip'=>'192.0.2.147','mac'=>$mac,'interface'=>'lan0','state'=>['STALE']]]];
$proxyRows = [item('22','nt.neighbors.snapshot',json_encode($snapshot))];
$proxyWifi = runWifi($hosts,$w,$proxyRows,$existing);
expect('P8 proxy identity preserves Wi-Fi priority',count($proxyWifi),2);
expect('P8 proxy identity yields wireless association',$proxyWifi[1]['src']??null,['wifi']);
expect('P8 conflicting ARP sources rejected',count(runWifi($hosts,$w,
    array_merge($proxyRows,[item('22','nt.arp',arp('192.0.2.147','02:aa:bb:cc:dd:02'))]))),0);
$foreign=$hosts; $foreign['22']['proxyid']='200';
expect('P8 foreign proxy snapshot ignored',count(runWifi($foreign,$w,$proxyRows)),0);
$snapshot['generated_at']=$now-1800;
expect('P8 stale embedded snapshot ignored',count(runWifi($hosts,$w,
    [item('22','nt.neighbors.snapshot',json_encode($snapshot))])),0);

// IP-MIB-only endpoint identity, with no tag or legacy ARP.
$ipmib=[];
foreach (['physaddress'=>[4,'Hex-STRING: 02 AA BB CC DD 01'],'type'=>[6,'INTEGER: 3'],'state'=>[7,'INTEGER: 1']] as $name=>$col) {
    $ipmib[]=item('22','nt.arp.ipmib.'.$name,
        '.1.3.6.1.2.1.4.35.1.'.$col[0].'.9.1.4.192.0.2.147 = '.$col[1]) + ['type'=>'20'];
}
$wifiPilot=static fn($rows,$pilot='100',$h=null)=>AutoWifiEdges::append($h??$hosts,$w,$rows,$existing,[],$now,$pilot);
$ipWifi=$wifiPilot($ipmib);
expect('P8 IP-MIB Wi-Fi client added',count($ipWifi),2);
expect('P8 IP-MIB Wi-Fi source',$ipWifi[1]['src']??null,['wifi']);
expect('P8 IP-MIB Wi-Fi target',(string)($ipWifi[1]['to']??''),'21');
expect('P8 IP-MIB Wi-Fi not confirmed cable',$ipWifi[1]['confirmed']??null,false);
expect('P8 IP-MIB Wi-Fi pilot off',count($wifiPilot($ipmib,null)),1);
expect('P8 IP-MIB Wi-Fi wrong proxy',count($wifiPilot($ipmib,'200')),1);
expect('P8 IP-MIB Wi-Fi missing column',count($wifiPilot(array_slice($ipmib,0,2))),1);
$skew=$ipmib;$skew[2]['lastclock']-=361;
expect('P8 IP-MIB Wi-Fi incoherent clocks',count($wifiPilot($skew)),1);
expect('P8 IP-MIB Wi-Fi conflicting legacy ARP',count($wifiPilot(array_merge($ipmib,[item('22','nt.arp',arp('192.0.2.147','02:aa:bb:cc:dd:02'))]))),1);
$foreign=$hosts;$foreign['22']['proxyid']='200';
expect('P8 IP-MIB Wi-Fi foreign reporter',count($wifiPilot($ipmib,'100',$foreign)),1);
$wiredRows=$ipmib;
$wiredRows[]=item('23','nt.fdb.dot1q','.1.3.6.1.2.1.17.7.1.2.2.1.2.1.2.170.187.204.221.1 = INTEGER: 3');
$wiredRows[]=item('23','nt.fdb.baseport','.1.3.6.1.2.1.17.1.4.1.2.3 = INTEGER: 3');
$wiredRows[]=item('23','nt.fdb.ifname','.1.3.6.1.2.1.31.1.1.1.1.3 = STRING: "GigabitEthernet3"');
$caps=[item('23','lldpRemSysCapEnabled[0.3.1]','20 00')];
$diag=null;
$both=\Modules\NetworkTopology\Topology\AutoFdbEdges::append($hosts,$wiredRows,$caps,$ipWifi,[],[],$now,$diag,[],'100');
expect('P8 IP-MIB Wi-Fi prevents duplicate wired FDB edge',count($both),2);

if ($failed) exit(1);
echo "All Auto Wi-Fi edge tests passed.\n";
