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
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || ($item['key_'] ?? '') !== 'nt.if.stack'
                    || (string) ($item['type'] ?? '') !== '20'
                    || (string) ($item['status'] ?? '') !== '0'
                    || (string) ($item['state'] ?? '') !== '0'
                    || !ItemFreshness::accepts($item,$now,$maxAge)) continue;
            if ($walk !== null) return $ports;
            $walk = (string) ($item['lastvalue'] ?? '');
            $clock = (int) $item['lastclock'];
        }
        if ($walk === null || $walk === '') return $ports;
        $indices = [];
        foreach ($ports as $i => $p) {
            $idx = (string) ($p['ifindex'] ?? '');
            if (isset($indices[$idx])) return $ports;
            $indices[$idx] = $i;
        }
        $relations = [];
        foreach (FdbParser::lines($walk) as [$oid,$value]) {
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
        foreach ($relations as $lower => $parents) {
            if (count($parents) !== 1) continue;
            $higher = array_key_first($parents);
            if ($parents[$higher] !== ['1']) continue;
            $p = $indices[$higher];
            $m = $indices[$lower];
            $ports[$p]['members'][] = (string) $lower;
            $ports[$p]['membership_evidence'] = ['key'=>'nt.if.stack','clock'=>$clock,'kind'=>'active_ifstack'];
            $ports[$m]['aggregation_ifindex'] = (string) $higher;
            $ports[$m]['membership_evidence'] = ['key'=>'nt.if.stack','clock'=>$clock,'kind'=>'active_ifstack'];
        }
        foreach ($ports as &$port) {
            if (isset($port['members'])) usort($port['members'],'strnatcmp');
        }
        unset($port);
        return $ports;
    }
}
