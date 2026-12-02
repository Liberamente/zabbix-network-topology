<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

require_once __DIR__ . '/ItemFreshness.php';

/**
 * Read identity only from fresh, direct SNMP items with explicit numeric OIDs.
 * ENTITY-MIB values must belong to one unambiguous chassis (class 3).
 * No host-name, inventory text or ifIndex heuristics. sysDescr is kept
 * separately from complete chassis identity.
 */
final class PhysicalDeviceIdentity {
    public static function collect(array $items, string $hostid, int $now, int $maxAge = 900): ?array {
        $evidence = self::evidence($items, $hostid, $now, $maxAge);
        return $evidence['conflict'] ? null : $evidence['complete'];
    }

    /** Keep partial and conflicting evidence distinct from absence. */
    public static function evidence(array $items, string $hostid, int $now, int $maxAge = 900): array {
        $objects = [];
        $descriptions = [];
        $entities = [];
        $columns = [5=>'class', 8=>'revision', 12=>'vendor', 13=>'model'];
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || (string) ($item['type'] ?? '') !== '20'
                    || (string) ($item['status'] ?? '') !== '0'
                    || (string) ($item['state'] ?? '') !== '0') continue;
            $clock = (int) ($item['lastclock'] ?? 0);
            if (!ItemFreshness::accepts($item, $now, $maxAge, true)) continue;
            $oid = (string) ($item['snmp_oid'] ?? '');
            if (preg_match('/^get\[(\.?[0-9]+(?:\.[0-9]+)+)\]$/D', $oid, $wrapped)) {
                $oid = $wrapped[1];
            }
            $oid = ltrim($oid, '.');
            $value = $item['lastvalue'] ?? null;
            if (!is_string($value) && !is_int($value)) continue;
            $value = trim((string) $value);
            if ($value === '' || strlen($value) > 256) continue;
            if ($oid === '1.3.6.1.2.1.1.1.0') {
                $descriptions[$value] = true;
            } elseif ($oid === '1.3.6.1.2.1.1.2.0') {
                $value = ltrim($value, '.');
                if (preg_match('/^[0-9]+(?:\.[0-9]+)+$/D', $value)) $objects[$value] = true;
            } elseif (preg_match('/^1\.3\.6\.1\.2\.1\.47\.1\.1\.1\.1\.(5|8|12|13)\.([1-9][0-9]*)$/D', $oid, $m)) {
                $entities[$m[2]][$columns[(int) $m[1]]][$value] = true;
            }
        }
        $partial = [];
        $conflict = count($objects) > 1 || count($descriptions) > 1;
        if (count($objects) === 1) $partial['sysobjectid'] = (string) array_key_first($objects);
        $chassis = [];
        $incomplete = false;
        foreach ($entities as $fields) {
            if (isset($fields['class'][3])) {
                if (count($fields['class']) !== 1) $conflict = true;
                $chassis[] = $fields;
            } elseif (!isset($fields['class'])) {
                // Unclassified entity evidence cannot establish chassis identity.
                // Unknown entity class is not a contradictory chassis identity.
                if (isset($fields['vendor']) || isset($fields['model']) || isset($fields['revision'])) $incomplete = true;
            }
        }
        if (count($chassis) > 1) $conflict = true;
        if (count($chassis) === 1) {
            foreach (['vendor','model','revision'] as $field) {
                $values = $chassis[0][$field] ?? [];
                if (count($values) > 1) $conflict = true;
                if (count($values) === 1) $partial[$field] = (string) array_key_first($values);
            }
        }
        return ['partial'=>$partial, 'conflict'=>$conflict, 'incomplete'=>$incomplete,
            'sysdescr'=>count($descriptions) === 1 ? (string) array_key_first($descriptions) : null,
            'complete'=>!$conflict && !$incomplete && count($partial) === 4 ? $partial : null];
    }
}
