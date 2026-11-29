<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Bounded freshness for static SNMP evidence with explicit heartbeat. */
final class ItemFreshness {
    private const MAX_STATIC_AGE = 172800;

    private static function seconds($value): ?int {
        if (!is_string($value) || !preg_match('/^([1-9][0-9]{0,5})([smhdw]?)$/D', $value, $m)) return null;
        $seconds = (int) $m[1] * ([''=>1,'s'=>1,'m'=>60,'h'=>3600,'d'=>86400,'w'=>604800][$m[2]]);
        return $seconds <= self::MAX_STATIC_AGE ? $seconds : null;
    }

    public static function accepts(array $item, int $now, int $maxAge = 900, bool $static = false): bool {
        $clock = (int) ($item['lastclock'] ?? 0);
        if ($clock <= 0 || $clock > $now + 60) return false;
        $age = $now - $clock;
        if ($age <= $maxAge) return true;
        if (!$static) return false;
        $steps = $item['preprocessing'] ?? [];
        // Only a sole discard-unchanged-with-heartbeat step is understood.
        if (!is_array($steps) || count($steps) !== 1 || (string) ($steps[0]['type'] ?? '') !== '20') return false;
        $heartbeat = self::seconds($steps[0]['params'] ?? null);
        $delay = self::seconds($item['delay'] ?? null);
        if ($heartbeat === null || $delay === null) return false;
        return $age <= min(self::MAX_STATIC_AGE, $heartbeat + 2 * $delay);
    }
}
