<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Optional physical view of the existing authorized inventory. */
final class PhysicalFaceplate {
    public static function project(array $inventory, array $profiles): ?array {
        if (!empty($inventory['error']) || !empty($inventory['truncated'])
                || !is_array($inventory['device_identity'] ?? null)
                || !is_array($inventory['ports'] ?? null)) return null;
        $profile = PhysicalModelRegistry::select($inventory['device_identity'], $profiles);
        if ($profile === null) return null;
        $layout = PhysicalPortLayout::project($inventory['ports'], $profile);
        if ($layout === null) return null;
        // Return slot references, not duplicate telemetry or neighbor records.
        $slots = [];
        foreach ($layout['slots'] as $slot) {
            $port = $slot['port'];
            unset($slot['port']);
            $slot['ifindex'] = $port === null ? null : $port['ifindex'];
            $slots[] = $slot;
        }
        return ['identity'=>$inventory['device_identity'],
            'source'=>$profile['source'],'slots'=>$slots,
            'unmapped_ifindices'=>array_column($layout['unmapped'],'ifindex')];
    }
}
