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

    /** IF-MIB ifHighSpeed, stored in bps by the standard Zabbix pipeline.
     * Only the exact extraction/scaling/heartbeat chain is eligible for
     * an extended age; the stored sample is never scaled again.
     */
    public static function acceptsHighSpeed(array $item, int $now, int $maxAge = 900): bool {
        if (self::accepts($item, $now, $maxAge)) return true;
        if (($item['units'] ?? '') !== 'bps'
                || !preg_match('/^net\\.if\\.speed\\[ifHighSpeed\\.([1-9][0-9]*)\\]$/D',
                    (string) ($item['key_'] ?? ''), $m)) return false;
        $oid = '1.3.6.1.2.1.31.1.1.1.15.' . $m[1];
        $steps = $item['preprocessing'] ?? [];
        if (!is_array($steps)) return false;
        $type = (string) ($item['type'] ?? '');
        $delay = $item['delay'] ?? null;
        if ($type === '20') {
            if (count($steps) !== 2
                    || !in_array($item['snmp_oid'] ?? '', [$oid,'.'.$oid,'get['.$oid.']','get[.'.$oid.']'],true)) return false;
        } elseif ($type === '18') {
            if (($item['snmp_master_verified'] ?? false) !== true || count($steps) !== 3
                    || (string) ($steps[0]['type'] ?? '') !== '28'
                    || !in_array($steps[0]['params'] ?? '', [$oid."\n0",'.'.$oid."\n0"],true)) return false;
            $master = $item['snmp_master_oid'] ?? '';
            if (!is_string($master) || !preg_match('/^walk\\[([0-9.,]+)\\]$/D',$master,$walk)
                    || !in_array('1.3.6.1.2.1.31.1.1.1.15',
                        array_map(static fn($v)=>ltrim($v,'.'),explode(',',$walk[1])),true)) return false;
            $delay = $item['snmp_master_delay'] ?? null;
            array_shift($steps);
        } else return false;
        if ((string) ($steps[0]['type'] ?? '') !== '1' || ($steps[0]['params'] ?? null) !== '1000000'
                || (string) ($steps[1]['type'] ?? '') !== '20') return false;
        $heartbeat = self::seconds($steps[1]['params'] ?? null);
        $interval = self::seconds($delay);
        $clock = (int) ($item['lastclock'] ?? 0);
        if ($heartbeat === null || $interval === null || $clock <= 0 || $clock > $now + 60) return false;
        return $now - $clock <= min(self::MAX_STATIC_AGE, $heartbeat + 2 * $interval);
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
