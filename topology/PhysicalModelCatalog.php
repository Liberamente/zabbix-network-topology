<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Application-owned physical profiles; provisional layouts require explicit opt-in. */
final class PhysicalModelCatalog {
    public static function profiles(): array {
        // Schematic layout only; exact front-panel placement and revision
        // are pending field verification. Port names are exact IF-MIB aliases.
        $slots = [];
        for ($n = 1; $n <= 28; $n++) {
            $slots[] = ['id'=>(string) $n,
                'connector'=>$n <= 24 ? 'rj45' : 'combo',
                'row'=>($n - 1) % 2, 'column'=>intdiv($n - 1, 2),
                'if_names'=>['GigabitEthernet' . $n]];
        }
        return [[
            'id'=>'cudy-gs2028ps4','tag_only'=>true,'validated'=>false,
            'identity'=>['vendor'=>'Cudy','model'=>'GS2028PS4',
                'sysobjectid'=>'1.3.6.1.4.1.27282.1.1'],
            'source'=>'Provisional schematic (not exact physical placement); https://www.cudy.com/products/gs2028ps4-2-0',
            'slots'=>$slots
        ]];
    }
}
