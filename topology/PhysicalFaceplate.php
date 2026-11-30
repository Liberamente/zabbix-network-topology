<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Optional physical view of the existing authorized inventory. */
final class PhysicalFaceplate {
    public static function project(array $inventory, array $profiles): ?array {
        if (!empty($inventory['error']) || !empty($inventory['truncated'])
                || !is_array($inventory['ports'] ?? null)) return null;
        if (array_key_exists('device_identity_evidence', $inventory)) {
            if (!is_array($inventory['device_identity_evidence'])
                    || !is_array($inventory['faceplate_tags'] ?? null)) return null;
            $selection = PhysicalModelRegistry::resolve($inventory['device_identity_evidence'],
                $inventory['faceplate_tags'], $profiles);
        } else {
            // Compatibility for callers with complete identity only.
            $profile = PhysicalModelRegistry::select($inventory['device_identity'] ?? [], $profiles);
            $selection = $profile === null ? null : ['profile'=>$profile,'recognition'=>'snmp'];
        }
        if ($selection === null) return null;
        $profile = $selection['profile'];
        $layout = PhysicalPortLayout::project($inventory['ports'], $profile);
        if ($layout === null) return null;
        if (($profile['tag_only'] ?? false) === true) {
            // Require every expected interface and reject extra Ethernet
            // candidates rather than guessing compatibility.
            foreach ($layout['slots'] as $slot) {
                if ($slot['port'] === null) return null;
            }
            foreach ($layout['unmapped'] as $port) {
                if (($port['kind'] ?? null) === 'ethernet_candidate') return null;
            }
        }
        // Return slot references, not duplicate telemetry or neighbor records.
        $slots = [];
        foreach ($layout['slots'] as $slot) {
            $port = $slot['port'];
            unset($slot['port']);
            $slot['ifindex'] = $port === null ? null : $port['ifindex'];
            $slots[] = $slot;
        }
        return ['identity'=>$profile['identity'],
            'recognition'=>$selection['recognition'],
            'validated'=>($profile['validated'] ?? false) === true,
            'source'=>$profile['source'],'slots'=>$slots,
            'unmapped_ifindices'=>array_column($layout['unmapped'],'ifindex')];
    }
}
