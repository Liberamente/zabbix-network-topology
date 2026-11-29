<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Application-owned physical model profiles. No customer data or guesses.
 * Each entry requires verified identity, documented geometry and exact ifNames.
 * Intentionally empty until real hardware evidence has been reviewed.
 */
final class PhysicalModelCatalog {
    public static function profiles(): array {
        return [];
    }
}
