<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/**
 * Read identity only from fresh, direct SNMP items with explicit numeric OIDs.
 * ENTITY-MIB values must belong to one unambiguous chassis (class 3).
 * No host-name, sysDescr, inventory text or ifIndex heuristics.
 */
final class PhysicalDeviceIdentity {
    public static function collect(array $items, string $hostid, int $now, int $maxAge = 900): ?array {
        $objects = [];
        $entities = [];
        $columns = [5=>'class', 8=>'revision', 12=>'vendor', 13=>'model'];
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || (string) ($item['type'] ?? '') !== '20'
                    || (string) ($item['status'] ?? '') !== '0'
                    || (string) ($item['state'] ?? '') !== '0') continue;
            $clock = (int) ($item['lastclock'] ?? 0);
            if ($clock <= 0 || $clock > $now + 60 || $now - $clock > $maxAge) continue;
            $oid = (string) ($item['snmp_oid'] ?? '');
            if (preg_match('/^get\[(\.?[0-9]+(?:\.[0-9]+)+)\]$/D', $oid, $wrapped)) {
                $oid = $wrapped[1];
            }
            $oid = ltrim($oid, '.');
            $value = $item['lastvalue'] ?? null;
            if (!is_string($value) && !is_int($value)) continue;
            $value = trim((string) $value);
            if ($value === '' || strlen($value) > 256) continue;
            if ($oid === '1.3.6.1.2.1.1.2.0') {
                $value = ltrim($value, '.');
                if (preg_match('/^[0-9]+(?:\.[0-9]+)+$/D', $value)) $objects[$value] = true;
            } elseif (preg_match('/^1\.3\.6\.1\.2\.1\.47\.1\.1\.1\.1\.(5|8|12|13)\.([1-9][0-9]*)$/D', $oid, $m)) {
                $entities[$m[2]][$columns[(int) $m[1]]][$value] = true;
            }
        }
        if (count($objects) !== 1) return null;
        $chassis = [];
        foreach ($entities as $fields) {
            if (!isset($fields['class'][3])) continue;
            if (count($fields['class']) !== 1) return null;
            $chassis[] = $fields;
        }
        if (count($chassis) !== 1) return null;
        $identity = ['sysobjectid'=>(string) array_key_first($objects)];
        foreach (['vendor','model','revision'] as $field) {
            if (count($chassis[0][$field] ?? []) !== 1) return null;
            $identity[$field] = (string) array_key_first($chassis[0][$field]);
        }
        return $identity;
    }
}
