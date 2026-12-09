<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

require_once __DIR__ . '/PortIdentityResolver.php';

/**
 * Attach scoped topology observations to inventory interfaces.
 * LLDP local port numbers are NOT inherently IF-MIB indexes.
 * No new edge, physical connector, traffic metric or confirmation is created.
 */
final class PortNeighborMap {
    /** Intersect actual rendered host nodes with the already-authorized host scope. */
    public static function visibleGraphHosts(array $nodes, array $scopeHostids): array {
        $scope = array_fill_keys(array_map('strval', $scopeHostids), true);
        $visible = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            if (ctype_digit($id) && isset($scope[$id])) $visible[$id] = true;
        }
        return $visible;
    }

    public static function attach(array $ports, string $hostid, array $visibleHosts,
            array $edges, array $localPortMap = []): array {
        if (!isset($visibleHosts[$hostid])) return [];
        $names = [];
        foreach ($ports as $i => $port) {
            $ports[$i]['neighbors'] = [];
            $name = PortIdentityResolver::normalize((string) ($port['fields']['if_name']['value'] ?? ''));
            if ($name !== '') $names[$name][] = $i;
        }
        foreach ($edges as $edge) {
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if ($from === $to || ($from !== $hostid && $to !== $hostid)
                    || !isset($visibleHosts[$from], $visibleHosts[$to])) continue;
            $neighbor = $from === $hostid ? $to : $from;
            $src = $edge['src'] ?? [];
            if (!is_array($src)) continue;
            $match = (string) ($edge['match'] ?? '');
            if (!empty($edge['stale']) || !empty($edge['_isGhostEdge'])
                    || !empty($edge['_isBundleEdge']) || !empty($edge['_isInternetEdge'])
                    || in_array($match, ['pass_through','pass_through_inferred','wifi'], true)
                    || in_array('wifi', $src, true)) continue;
            if (!array_intersect($src, ['lldp','cdp','fdb','arp'])) continue;
            $label = strtolower(trim((string) ($edge['ports'][$hostid] ?? '')));
            $rawIndex = (string) ($edge['port_idx'][$hostid] ?? '');
            // Reporter index in the legacy graph can be LLDP localPortNum.
            // Resolve it only through the explicit local-port mapping.
            $reporters = array_map('strval', $edge['reporters'] ?? []);
            $lldp = in_array('lldp', $src, true);
            $reporter = in_array($hostid, $reporters, true);
            $mixed = $lldp && in_array('cdp', $src, true);
            $mapped = $lldp && $reporter
                ? strtolower(trim((string) ($localPortMap[$rawIndex] ?? ''))) : '';
            // Mixed reporter evidence has no per-protocol index provenance.
            // A numeric label cannot disambiguate CDP index from LLDP local port.
            if ($mixed && $reporter && ($mapped === '' || $label !== $mapped)) continue;
            if ($mapped !== '') {
                if ($label !== '' && !ctype_digit($label) && $label !== $mapped) continue;
                $label = $mapped;
            }
            // Legacy graph labels can themselves be derived from an assumed
            // LLDP index. Require explicit mapping on an LLDP reporter.
            if ($lldp && !$reporters && $match !== 'lldp_portid') continue;
            if ($lldp && $reporter && $mapped === '' && $match !== 'lldp_portid') continue;
            // Only remote discovery labels may use the shared alias mapping.
            // Reporter-local LLDP evidence keeps its explicit mapping rules.
            // FDB/ARP retain their existing exact-name policy.
            if (!$reporter && array_intersect($src, ['lldp','cdp'])
                    && !array_intersect($src, ['fdb','arp'])) {
                $label = PortIdentityResolver::normalize($label);
                if ($rawIndex !== '' && count($names[$label] ?? []) === 1
                        && (string) ($ports[$names[$label][0]]['ifindex'] ?? '') !== $rawIndex) continue;
            } elseif (count($names[PortIdentityResolver::normalize($label)] ?? []) === 1) {
                $candidate = $names[PortIdentityResolver::normalize($label)][0];
                if (strtolower(trim((string) ($ports[$candidate]['fields']['if_name']['value'] ?? ''))) !== $label) continue;
                $label = PortIdentityResolver::normalize($label);
            }
            // Numeric interface names are valid only with explicit local LLDP mapping.
            if ($label === '' || (ctype_digit($label) && $mapped === '') || count($names[$label] ?? []) !== 1) continue;
            $i = $names[$label][0];
            $verified = ($edge['confirmed'] ?? false) === true
                && (bool) array_intersect($src, ['lldp','cdp'])
                && !array_intersect($src, ['fdb','arp'])
                && $match !== 'lldp_portid';
            $ports[$i]['neighbors'][] = [
                'hostid'=>$neighbor,'edge_id'=>(string) ($edge['id'] ?? ''),
                'sources'=>array_values($src),'match'=>$match,
                'edge_confirmed'=>$verified,
                'graph_confirmed'=>($edge['confirmed'] ?? false) === true,
                'confidence'=>$edge['confidence'] ?? null,
                'port_mapping'=>$mapped !== '' ? 'explicit_lldp_local_name' : 'unique_ifname',
                'shared_port'=>!empty($edge['fdb_shared_port']) || !empty($edge['shared_reporter_port'])
            ];
        }
        return $ports;
    }
}
