<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/**
 * Pure projection of an authorized inventory onto an explicitly selected,
 * validated model profile. No discovery, API calls or numerical inference.
 * A profile must be selected by a trusted caller using verified identity.
 */
final class PhysicalPortLayout {
    public static function project(array $ports, array $profile): ?array {
        $slots = $profile['slots'] ?? null;
        if (!is_array($slots) || !$slots || count($slots) > 96) return null;
        $names = [];
        $ids = [];
        $positions = [];
        $result = [];
        foreach ($slots as $slot) {
            if (!is_array($slot)) return null;
            $id = $slot['id'] ?? null;
            $kind = $slot['connector'] ?? null;
            $row = $slot['row'] ?? null;
            $col = $slot['column'] ?? null;
            $aliases = $slot['if_names'] ?? null;
            $nominal = $slot['nominal_mbps'] ?? null;
            if ($nominal !== null && (!is_int($nominal) || !in_array($nominal,[10,100,1000,2500,5000,10000,25000,40000,50000,100000,200000,400000,800000],true))) return null;
            if (!is_string($id) || $id === '' || isset($ids[$id])
                    || !in_array($kind, ['rj45','sfp','sfp+','combo'], true)
                    || !is_int($row) || !is_int($col)
                    || $row < 0 || $row > 7 || $col < 0 || $col > 95
                    || isset($positions[$row . ':' . $col])
                    || !is_array($aliases) || !$aliases) return null;
            $ids[$id] = true;
            $positions[$row . ':' . $col] = true;
            foreach ($aliases as $alias) {
                if (!is_string($alias) || $alias === '' || trim($alias) !== $alias
                        || isset($names[$alias])) return null;
                $names[$alias] = $id;
            }
            $result[$id] = ['id'=>$id,'connector'=>$kind,'row'=>$row,
                'column'=>$col,'port'=>null];
            if ($nominal !== null) $result[$id]['nominal_mbps'] = $nominal;
        }
        $unmapped = [];
        $indices = [];
        foreach ($ports as $port) {
            if (!is_array($port)) return null;
            $idx = $port['ifindex'] ?? null;
            if (!is_string($idx) || !preg_match('/^[1-9][0-9]*$/D', $idx)
                    || isset($indices[$idx])) return null;
            $indices[$idx] = true;
            $name = $port['fields']['if_name']['value'] ?? null;
            if (!is_string($name) || !isset($names[$name])) {
                $unmapped[] = $port;
                continue;
            }
            // Even an exact name cannot promote a logical/unknown interface.
            if (($port['kind'] ?? null) !== 'ethernet_candidate') return null;
            $id = $names[$name];
            if ($result[$id]['port'] !== null) return null;
            $result[$id]['port'] = $port;
        }
        return ['slots'=>array_values($result),'unmapped'=>$unmapped];
    }
}
