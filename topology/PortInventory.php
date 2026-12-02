<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

require_once __DIR__ . '/ItemFreshness.php';
require_once __DIR__ . '/FdbParser.php';
require_once __DIR__ . '/HpeStaticTrunkEvidence.php';
require_once __DIR__ . '/LagStackEvidence.php';

/**
 * Read-only inventory of explicitly indexed IF-MIB items.
 * An Ethernet ifType is not proof of a physical connector or its position.
 * Callers must supply visibility-scoped items and host ID.
 */
final class PortInventory {
    /** Only explicit standard OIDs; never interpret raw counters as rates. */
    private const WALK_COLUMNS = [
        '1.3.6.1.2.1.2.2.1.2'=>['if_descr','nt.if.descr'],
        '1.3.6.1.2.1.2.2.1.3'=>['if_type','nt.if.type'],
        '1.3.6.1.2.1.2.2.1.7'=>['admin_status','nt.if.adminstatus'],
        '1.3.6.1.2.1.2.2.1.8'=>['oper_status','nt.if.operstatus'],
        '1.3.6.1.2.1.31.1.1.1.1'=>['if_name','nt.if.name'],
        '1.3.6.1.2.1.31.1.1.1.18'=>['if_alias','nt.if.alias']
    ];

    private static function readWalk(string $key, string $value, int $clock, array &$ports): bool {
        if ($key !== 'net.if.walk' && !in_array($key, array_column(self::WALK_COLUMNS,1), true)) return false;
        foreach (FdbParser::lines($value) as [$oid,$raw]) {
            if (!preg_match('/^\.?([0-9.]+)\.([1-9][0-9]*)$/D', $oid, $m)) continue;
            $column = self::WALK_COLUMNS[$m[1]] ?? null;
            if ($column === null || ($key !== 'net.if.walk' && $key !== $column[1])) continue;
            $field = $column[0];
            $v = trim($raw);
            if ($v === '' || preg_match('/^(No Such (Object|Instance)|End of Mib View|No more variables)/i', $v)) continue;
            if (in_array($field, ['if_type','admin_status','oper_status'], true)) {
                if (!preg_match('/^[1-9][0-9]*$/D', $v)) continue;
                $max = ['if_type'=>2147483647,'admin_status'=>3,'oper_status'=>7][$field];
                if ((float) $v > $max) continue;
                $v = (int) $v;
            }
            $ports[$m[2]][$field][] = ['value'=>$v,'clock'=>$clock,'key'=>$key];
        }
        return true;
    }

    /** Accept only an explicit per-second conversion, optionally followed by
     * heartbeat. For dependent items, prove the exact IF-MIB extraction
     * and its visible SNMP master. Do not extend the normal freshness limit.
     */
    private static function isCounterRate(array $item, string $kind, string $suffix, string $idx): bool {
        $steps = $item['preprocessing'] ?? [];
        if (!is_array($steps)) return false;
        $column = ['in_errors'=>14,'out_errors'=>20,'in_discards'=>13,'out_discards'=>19][$kind.'_'.$suffix] ?? null;
        if ($column === null) return false;
        $base = '1.3.6.1.2.1.2.2.1.'.$column;
        $oid = $base.'.'.$idx;
        $type = (string) ($item['type'] ?? '');
        if ($type === '18') {
            if (($item['snmp_master_verified'] ?? false) !== true
                    || (string) ($steps[0]['type'] ?? '') !== '28'
                    || !in_array($steps[0]['params'] ?? '', [$oid."\n0",'.'.$oid."\n0"], true)) return false;
            $master = $item['snmp_master_oid'] ?? '';
            if (!is_string($master) || !preg_match('/^walk\[([0-9.,]+)\]$/D', $master, $walk)
                    || !in_array($base, array_map(static fn($v)=>ltrim($v,'.'), explode(',',$walk[1])), true)) return false;
            array_shift($steps);
        } elseif ($type !== '20') return false;
        if (count($steps) === 2) {
            if ((string) ($steps[1]['type'] ?? '') !== '20'
                    || !preg_match('/^[1-9][0-9]{0,5}[smhdw]?$/D', (string) ($steps[1]['params'] ?? ''))) return false;
            if ($type === '20' && !in_array($item['snmp_oid'] ?? '', [$oid,'.'.$oid,'get['.$oid.']','get[.'.$oid.']'],true)) return false;
            array_pop($steps);
        }
        return count($steps) === 1 && (string) ($steps[0]['type'] ?? '') === '10';
    }

    public static function build(array $items, string $hostid, int $now, int $maxAge = 900): array {
        $ports = [];
        $walkNames = [];
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || (string) ($item['status'] ?? '') !== '0'
                    || (string) ($item['state'] ?? '') !== '0'
                    || !((string) ($item['type'] ?? '') === '20'
                        || ((string) ($item['type'] ?? '') === '18'
                            && ($item['snmp_master_verified'] ?? false) === true))) continue;
            $clock = (int) ($item['lastclock'] ?? 0);
            if (!ItemFreshness::accepts($item, $now, $maxAge,
                    preg_match('/^net\\.if\\.type\\[(?:ifType\\.)?[1-9]\\d*\\]$/D', (string) ($item['key_'] ?? '')) === 1)
                    && !ItemFreshness::acceptsHighSpeed($item,$now,$maxAge)) continue;
            $key = (string) ($item['key_'] ?? '');
            $value = $item['lastvalue'] ?? null;
            if ($value === null || $value === '') continue;
            if ((string) $item['type'] === '20' && self::readWalk($key, (string) $value, $clock, $ports)) continue;
            if ($key === 'nt.fdb.ifname' && (string) $item['type'] === '20') {
                foreach (FdbParser::lines((string) $value) as [$oid,$label]) {
                    if (!preg_match('/^\.?1\.3\.6\.1\.2\.1\.31\.1\.1\.1\.1\.([1-9][0-9]*)$/D', $oid, $m)) continue;
                    $label = trim($label);
                    if ($label === '') continue;
                    $walkNames[$m[1]][] = ['value'=>$label,'clock'=>$clock,'key'=>$key];
                }
                continue;
            }
            $field = null;
            $idx = '';
            if (preg_match('/^net\.if\.(in|out|speed|status|type|adminstatus)(?:\.(errors|discards))?\[(?:(if[A-Za-z]+)\.)?([1-9]\d*)\]$/D', $key, $m)) {
                $idx = $m[4];
                $kind = $m[1];
                $suffix = $m[2];
                $oid = $m[3];
                $allowed = [
                    'in' => ['','ifInOctets','ifHCInOctets'],
                    'out' => ['','ifOutOctets','ifHCOutOctets'],
                    'speed' => ['','ifSpeed','ifHighSpeed'],
                    'status' => ['','ifOperStatus','ifAdminStatus'],
                    'adminstatus' => ['','ifAdminStatus'],
                    'type' => ['','ifType']
                ];
                if ($suffix !== '') {
                    if (!in_array($kind, ['in','out'], true)) continue;
                    $expected = 'if' . ucfirst($kind) . ucfirst($suffix);
                    if ($oid !== '' && $oid !== $expected) continue;
                    $field = $kind . '_' . $suffix . '_ps';
                } else {
                    if (!in_array($oid, $allowed[$kind], true)) continue;
                    $field = [
                        'in'=>'in_bps','out'=>'out_bps','speed'=>'speed_bps',
                        'status'=>$oid === 'ifAdminStatus' ? 'admin_status' : 'oper_status',
                        'adminstatus'=>'admin_status','type'=>'if_type'
                    ][$kind];
                }
            } elseif (preg_match('/^if(Name|Descr|Alias)[.\[]([1-9]\d*)\]?$/D', $key, $m)) {
                $field = ['Name'=>'if_name','Descr'=>'if_descr','Alias'=>'if_alias'][$m[1]];
                $idx = $m[2];
                $value = trim((string) $value);
            }
            if ($field === null) continue;
            $units = (string) ($item['units'] ?? '');
            if (in_array($field, ['in_bps','out_bps','speed_bps'], true)
                    && $units !== 'bps') continue;
            if (str_ends_with($field, '_ps')) {
                // Zabbix preprocessing 10 = change per second. A raw
                // cumulative counter must never be labelled as a rate.
                $steps = $item['preprocessing'] ?? [];
                if (!self::isCounterRate($item, $kind, $suffix, $idx)) continue;
            }
            if (!in_array($field, ['if_name','if_descr','if_alias'], true)) {
                if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) continue;
                $value = (float) $value;
                if (in_array($field, ['if_type','admin_status','oper_status'], true)) {
                    $max = ['if_type'=>2147483647,'admin_status'=>3,'oper_status'=>7][$field];
                    if ($value < 1 || $value > $max || floor($value) !== $value) continue;
                    $value = (int) $value;
                }
                if ($field === 'speed_bps' && ($value === 4294967295.0 || $value === 0.0)) continue;
            }
            $ports[$idx][$field][] = ['value'=>$value,'clock'=>$clock,'key'=>$key];
        }
        // Enrich only interfaces already identified by indexed items.
        // Conflicting direct and walk labels fail closed, not arbitrary fallback.
        foreach ($ports as $idx => &$fields) {
            if (isset($walkNames[$idx])) {
                $fields['if_name'] = array_merge($fields['if_name'] ?? [], $walkNames[$idx]);
            }
        }
        unset($fields);
        $out = [];
        foreach ($ports as $idx => $fields) {
            $row = ['ifindex'=>(string) $idx,'connector_confirmed'=>false,'position'=>null,'fields'=>[]];
            foreach ($fields as $field => $samples) {
                // Duplicate conflicting sources are unknown, not summed.
                $first = $samples[0]['value'];
                foreach ($samples as $sample) {
                    if ($sample['value'] !== $first) continue 2;
                }
                usort($samples, static fn($a,$b) => $b['clock'] <=> $a['clock'] ?: strcmp($a['key'],$b['key']));
                $row['fields'][$field] = $samples[0];
            }
            $type = $row['fields']['if_type']['value'] ?? null;
            $row['kind'] = match ($type) {
                6, 62, 69, 117 => 'ethernet_candidate',
                161 => 'aggregation',
                135, 136 => 'vlan',
                71 => 'wireless', // IEEE 802.11 interface, not a physical radio.
                23, 24, 53, 131, 209 => 'logical',
                default => 'unknown'
            };
            $out[] = $row;
        }
        usort($out, static fn($a,$b) => strnatcmp($a['ifindex'],$b['ifindex']));
        // Set-level vendor evidence does not establish individual group membership.
        $hpe = HpeStaticTrunkEvidence::inventoryLabels($items, $out, $hostid, $now);
        foreach ($out as &$row) {
            if (isset($hpe[$row['ifindex']])) {
                $row['kind'] = 'aggregation';
                $row['aggregation_evidence'] = 'hpe_static_trunk_set';
            }
        }
        unset($row);
        return LagStackEvidence::apply($items,$out,$hostid,$now,$maxAge);
    }
}
