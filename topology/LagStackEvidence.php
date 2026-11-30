<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

require_once __DIR__ . '/FdbParser.php';
require_once __DIR__ . '/ItemFreshness.php';

/** Active IF-MIB stack relationships, restricted to known aggregation interfaces
 * and Ethernet candidates on the same host. Not physical cable evidence.
 * This adapter does not infer a LAG from arbitrary stacked interfaces.
 */
final class LagStackEvidence {
    public static function apply(array $items, array $ports, string $hostid, int $now, int $maxAge = 900): array {
        $walk = null;
        $clock = 0;
        $ieee = null;
        $ieeeClock = 0;
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || !in_array($item['key_'] ?? '', ['nt.if.stack','nt.lag.attached'], true)
                    || (string) ($item['type'] ?? '') !== '20'
                    || (string) ($item['status'] ?? '') !== '0'
                    || (string) ($item['state'] ?? '') !== '0'
                    || !ItemFreshness::accepts($item,$now,$maxAge)) continue;
            if ($item['key_'] === 'nt.lag.attached') {
                if ($ieee !== null) return $ports;
                $ieee = (string) ($item['lastvalue'] ?? '');
                $ieeeClock = (int) $item['lastclock'];
                continue;
            }
            if ($walk !== null) return $ports;
            $walk = (string) ($item['lastvalue'] ?? '');
            $clock = (int) $item['lastclock'];
        }
        if (($walk === null || $walk === '') && ($ieee === null || $ieee === '')) return $ports;
        $indices = [];
        foreach ($ports as $i => $p) {
            $idx = (string) ($p['ifindex'] ?? '');
            if (isset($indices[$idx])) return $ports;
            $indices[$idx] = $i;
        }
        $relations = [];
        foreach (FdbParser::lines($walk ?? '') as [$oid,$value]) {
            if (!preg_match('/^\.?1\.3\.6\.1\.2\.1\.31\.1\.2\.1\.3\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D',$oid,$m)) continue;
            [$unused,$higher,$lower] = $m;
            if ($higher === '0' || $lower === '0' || $higher === $lower) continue;
            if (!isset($indices[$higher],$indices[$lower])) continue;
            $parent = $ports[$indices[$higher]];
            $member = $ports[$indices[$lower]];
            if (($parent['kind'] ?? '') !== 'aggregation'
                    || ($member['kind'] ?? '') !== 'ethernet_candidate') continue;
            // Do not accept duplicate/conflicting entries for the same pair.
            $relations[$lower][$higher][] = trim($value);
        }
        $attached = [];
        foreach (FdbParser::lines($ieee ?? '') as [$oid,$value]) {
            if (!preg_match('/^\.?1\.2\.840\.10006\.300\.43\.1\.2\.1\.1\.13\.([1-9][0-9]*)$/D',$oid,$m)) continue;
            $attached[$m[1]][] = trim($value);
        }
        foreach ($indices as $lower => $m) {
            if (($ports[$m]['kind'] ?? '') !== 'ethernet_candidate') continue;
            $parents = $relations[$lower] ?? [];
            $higher = null;
            $source = null;
            if ($parents) {
                if (count($parents) !== 1) continue;
                $candidate = array_key_first($parents);
                if ($parents[$candidate] !== ['1']) continue;
                $higher = (string) $candidate;
                $source = ['key'=>'nt.if.stack','clock'=>$clock,'kind'=>'active_ifstack'];
            }
            if (isset($attached[$lower])) {
                $values = $attached[$lower];
                if (count($values) !== 1 || !preg_match('/^[1-9][0-9]*$/D',$values[0])) continue;
                $candidate = $values[0];
                if (!isset($indices[$candidate]) || ($ports[$indices[$candidate]]['fields']['if_type']['value'] ?? null) !== 161) continue;
                if ($higher !== null && $higher !== $candidate) continue;
                $higher = $candidate;
                $source = ['key'=>'nt.lag.attached','clock'=>$ieeeClock,'kind'=>'ieee_attached'];
                if ($parents) $source['corroborated_by'] = ['key'=>'nt.if.stack','clock'=>$clock];
            }
            if ($higher === null || $higher === (string) $lower) continue;
            $p = $indices[$higher];
            $ports[$p]['members'][] = (string) $lower;
            $ports[$p]['membership_evidence'] = $source;
            $ports[$p]['member_evidence'][(string) $lower] = $source;
            $ports[$m]['aggregation_ifindex'] = $higher;
            $ports[$m]['membership_evidence'] = $source;
        }
        foreach ($ports as &$port) {
            if (isset($port['members'])) usort($port['members'],'strnatcmp');
        }
        unset($port);
        return $ports;
    }
}
