<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/**
 * Conservative HPE CONFIG-MIB adapter, used only to classify *transit*
 * FDB copies. It does not publish physical or logical edges.
 *
 * A particular TrkN label is accepted only when ALL local static trunk
 * groups have complete, reciprocally observed member pairs and the entire
 * set of local Trk labels accounts for exactly those groups. No numeric
 * TrkN <-> hpSwitchPortTrunkGroup offset is guessed.
 *
 * All inputs are already restricted to one authorized group/proxy.
 */
final class HpeStaticTrunkEvidence
{
    private const MAX_AGE = 900;
    private const GROUP_OID = '1.3.6.1.4.1.11.2.14.11.5.1.7.1.3.1.1.8.';
    private const TYPE_OID  = '1.3.6.1.4.1.11.2.14.11.5.1.7.1.3.1.1.13.';

    /**
     * @param array $trunkItems  Scoped nt.hpe.trunk.group/.type item rows
     * @param array $ifNames     switch hostid => ifIndex => ifName
     * @param array $peerPorts   "switch|localport" => "peer|peerport";
     *                           only from reciprocal LLDP/CDP switch edges
     * @return array<string,true> Verified logical transit places switch|trkN
     */
    public static function verifiedPlaces(
        array $trunkItems, array $ifNames, array $peerPorts, int $now
    ): array {
        if (!$trunkItems || !$ifNames || !$peerPorts) {
            return [];
        }
        $walks = [];
        foreach ($trunkItems as $item) {
            $hid = (string) ($item['hostid'] ?? '');
            $key = (string) ($item['key_'] ?? '');
            if (!isset($ifNames[$hid])
                    || !in_array($key, ['nt.hpe.trunk.group', 'nt.hpe.trunk.type'], true)
                    || !self::fresh($item, $now)) {
                continue;
            }
            if (isset($walks[$hid][$key])) {
                // More than one fresh source with the same key is ambiguous.
                $walks[$hid]['ambiguous'] = true;
                continue;
            }
            $walks[$hid][$key] = (string) ($item['lastvalue'] ?? '');
        }

        $groupsBySwitch = [];
        $labelsBySwitch = [];
        foreach ($walks as $sw => $walk) {
            if (!empty($walk['ambiguous'])
                    || !isset($walk['nt.hpe.trunk.group'], $walk['nt.hpe.trunk.type'])) {
                continue;
            }
            $groups = self::column($walk['nt.hpe.trunk.group'], self::GROUP_OID);
            $types = self::column($walk['nt.hpe.trunk.type'], self::TYPE_OID);
            if ($groups === null || $types === null || !$groups) {
                continue;
            }
            $physicalGroups = [];
            $invalid = false;
            foreach ($groups as $ifIndex => $groupId) {
                if ($groupId === 0) {
                    continue;
                }
                // trunk(1) is HPE CONFIG-MIB's STATIC trunk type.
                if ($groupId < 1 || ($types[$ifIndex] ?? null) !== 1
                        || !isset($ifNames[$sw][$ifIndex])) {
                    $invalid = true;
                    break;
                }
                $name = trim((string) $ifNames[$sw][$ifIndex]);
                if ($name === '' || preg_match('/^Trk[1-9][0-9]*$/iD', $name)) {
                    $invalid = true;
                    break;
                }
                $physicalGroups[$groupId][self::place((string) $sw, $name)] = true;
            }
            if ($invalid || !$physicalGroups || count($physicalGroups) > 32) {
                continue;
            }

            // All configured logical trunk names must be accounted for.
            // Never infer group 2 => Trk1 from numbering alone.
            $trks = [];
            foreach ($ifNames[$sw] as $name) {
                $label = trim((string) $name);
                if (preg_match('/^Trk([1-9][0-9]*)$/iD', $label, $m)) {
                    $canonical = 'trk' . (int) $m[1];
                    if (isset($trks[$canonical])) {
                        $invalid = true;
                        break;
                    }
                    $trks[$canonical] = true;
                }
            }
            if ($invalid || count($trks) !== count($physicalGroups)) {
                continue;
            }
            for ($n = 1; $n <= count($physicalGroups); $n++) {
                if (!isset($trks['trk' . $n])) {
                    $invalid = true;
                    break;
                }
            }
            if ($invalid) {
                continue;
            }

            $candidateGroups = [];
            foreach ($physicalGroups as $gid => $members) {
                if (count($members) < 2 || count($members) > 64) {
                    $invalid = true;
                    break;
                }
                $remote = [];
                $peers = [];
                foreach (array_keys($members) as $place) {
                    $other = $peerPorts[$place] ?? null;
                    if (!is_string($other) || $other === '') {
                        $invalid = true;
                        break;
                    }
                    $remote[$other] = true;
                    $peers[explode('|', $other, 2)[0]] = true;
                }
                if ($invalid || count($peers) !== 1 || count($remote) !== count($members)) {
                    $invalid = true;
                    break;
                }
                $candidateGroups[(string) $gid] = [
                    'members' => $members,
                    'remote' => $remote,
                    'remote_switch' => (string) array_key_first($peers),
                ];
            }
            if (!$invalid) {
                $groupsBySwitch[(string) $sw] = $candidateGroups;
                $labelsBySwitch[(string) $sw] = $trks;
            }
        }

        // A group is trusted only if the remote switch exposes an EXACT
        // counterpart group with the same reciprocal member set.
        $trusted = [];
        foreach ($groupsBySwitch as $sw => $groups) {
            // PHP coerces numeric hostid array keys to integers.
            $sw = (string) $sw;
            $ok = true;
            foreach ($groups as $group) {
                $otherGroups = $groupsBySwitch[$group['remote_switch']] ?? [];
                $matches = 0;
                foreach ($otherGroups as $otherGroup) {
                    if ($otherGroup['remote_switch'] !== $sw) {
                        continue;
                    }
                    if (count($otherGroup['members']) === count($group['remote'])
                            && array_diff_key($group['remote'], $otherGroup['members']) === []) {
                        $matches++;
                    }
                }
                if ($matches !== 1) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            foreach (array_keys($labelsBySwitch[$sw]) as $label) {
                $trusted[self::place($sw, $label)] = true;
            }
        }
        return $trusted;
    }

    /**
     * Classify the complete local set of static trunk interfaces for inventory.
     * This is not a group-to-label mapping or proof of a physical cable.
     */
    public static function inventoryLabels(array $items, array $ports, string $hostid, int $now): array
    {
        $walks = [];
        foreach ($items as $item) {
            $key = (string) ($item['key_'] ?? '');
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || (string) ($item['type'] ?? '') !== '20'
                    || !in_array($key, ['nt.hpe.trunk.group','nt.hpe.trunk.type'], true)
                    || !self::fresh($item, $now)) continue;
            if (isset($walks[$key])) return [];
            $walks[$key] = (string) ($item['lastvalue'] ?? '');
        }
        if (!isset($walks['nt.hpe.trunk.group'], $walks['nt.hpe.trunk.type'])) return [];
        $groups = self::column($walks['nt.hpe.trunk.group'], self::GROUP_OID);
        $types = self::column($walks['nt.hpe.trunk.type'], self::TYPE_OID);
        if (!$groups || !$types || array_diff_key($groups,$types) || array_diff_key($types,$groups)) return [];
        // Mixed static/IEEE configurations need exact local ifStack correlation.
        // Keep the existing homogeneous static-set path unchanged.
        foreach ($ports as $port) {
            $name = trim((string) ($port['fields']['if_name']['value'] ?? ''));
            if (preg_match('/^Trk[1-9][0-9]*$/iD', $name)
                    && ($port['fields']['if_type']['value'] ?? null) === 161) {
                return self::mixedInventoryLabels($items, $ports, $hostid, $now, $groups, $types);
            }
        }
        $byIndex = [];
        $names = [];
        $labels = [];
        foreach ($ports as $port) {
            $idx = (string) ($port['ifindex'] ?? '');
            $name = strtolower(trim((string) ($port['fields']['if_name']['value'] ?? '')));
            if ($idx === '' || isset($byIndex[$idx])) return [];
            $byIndex[$idx] = $port;
            if ($name !== '') $names[$name][] = $idx;
            if (preg_match('/^trk([1-9][0-9]*)$/D', $name, $m)) {
                if (isset($labels[$name]) || ($port['fields']['if_type']['value'] ?? null) !== 54) return [];
                $labels[$name] = $idx;
            }
        }
        $members = [];
        foreach ($groups as $idx => $gid) {
            if ($gid === 0) continue;
            $port = $byIndex[$idx] ?? [];
            $name = strtolower(trim((string) ($port['fields']['if_name']['value'] ?? '')));
            if ($gid < 1 || $gid > 65535 || ($types[$idx] ?? null) !== 1
                    || ($port['kind'] ?? '') !== 'ethernet_candidate'
                    || $name === '' || count($names[$name] ?? []) !== 1
                    || preg_match('/^trk[1-9][0-9]*$/D',$name)) return [];
            $members[$gid][] = $idx;
        }
        if (!$members || count($members) > 32 || count($labels) !== count($members)) return [];
        foreach ($members as $group) {
            if (count($group) < 2 || count($group) > 64) return [];
        }
        for ($n = 1; $n <= count($members); $n++) {
            if (!isset($labels['trk'.$n])) return [];
        }
        return array_fill_keys(array_values($labels), true);
    }

    /** Match static and IEEE groups by exact active member sets, never by ID offset. */
    private static function mixedInventoryLabels(
        array $items, array $ports, string $hostid, int $now, array $groups, array $types
    ): array {
        $byIndex = [];
        $names = [];
        $labels = [];
        $hasStatic = false;
        foreach ($ports as $port) {
            $idx = (string) ($port['ifindex'] ?? '');
            $name = strtolower(trim((string) ($port['fields']['if_name']['value'] ?? '')));
            if (!preg_match('/^[1-9][0-9]*$/D', $idx) || isset($byIndex[$idx])) return [];
            $byIndex[$idx] = $port;
            if ($name !== '') $names[$name][] = $idx;
            if (preg_match('/^trk[1-9][0-9]*$/D', $name)) {
                $type = $port['fields']['if_type']['value'] ?? null;
                if (isset($labels[$name]) || !in_array($type, [54,161], true)) return [];
                $labels[$name] = $idx;
                if ($type === 54) $hasStatic = true;
            }
        }
        if (!$hasStatic || count($labels) < 2 || count($labels) > 32) return [];
        $members = [];
        $groupTypes = [];
        foreach ($groups as $idx => $gid) {
            if ($gid === 0) continue;
            $port = $byIndex[$idx] ?? [];
            $name = strtolower(trim((string) ($port['fields']['if_name']['value'] ?? '')));
            $type = $types[$idx] ?? null;
            if ($gid < 1 || $gid > 65535 || !in_array($type,[1,4],true)
                    || ($port['kind'] ?? '') !== 'ethernet_candidate'
                    || $name === '' || count($names[$name] ?? []) !== 1
                    || preg_match('/^trk[1-9][0-9]*$/D',$name)) return [];
            if (isset($groupTypes[$gid]) && $groupTypes[$gid] !== $type) return [];
            $groupTypes[$gid] = $type;
            $members[$gid][(string) $idx] = true;
        }
        if (count($members) !== count($labels)) return [];
        foreach ($members as $set) {
            if (count($set) < 2 || count($set) > 64) return [];
        }
        $walk = null;
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') !== $hostid
                    || ($item['key_'] ?? '') !== 'nt.if.stack'
                    || (string) ($item['type'] ?? '') !== '20'
                    || !self::fresh($item,$now)) continue;
            if ($walk !== null) return [];
            $walk = (string) ($item['lastvalue'] ?? '');
        }
        if ($walk === null || $walk === '') return [];
        $parents = array_fill_keys(array_values($labels), true);
        $sets = [];
        $seen = [];
        $owners = [];
        foreach (FdbParser::lines($walk) as [$oid,$value]) {
            if (!preg_match('/^\.?1\.3\.6\.1\.2\.1\.31\.1\.2\.1\.3\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D',$oid,$m)) return [];
            $higher = $m[1]; $lower = $m[2];
            if ($higher === '0' || $lower === '0') continue;
            if (!isset($parents[$higher])) {
                // A competing known IEEE aggregator makes the member ambiguous.
                if (trim((string) $value) === '1'
                        && ($byIndex[$higher]['fields']['if_type']['value'] ?? null) === 161
                        && ($byIndex[$lower]['kind'] ?? '') === 'ethernet_candidate') {
                    $owners[$lower][$higher] = true;
                }
                continue;
            }
            if (isset($seen[$higher][$lower])) return [];
            $seen[$higher][$lower] = true;
            if (trim((string) $value) !== '1') continue;
            if ($higher === $lower || ($byIndex[$lower]['kind'] ?? '') !== 'ethernet_candidate') return [];
            $sets[$higher][$lower] = true;
            $owners[$lower][$higher] = true;
        }
        $used = [];
        $result = [];
        foreach ($labels as $idx) {
            $set = $sets[$idx] ?? [];
            if (!$set) return [];
            foreach ($set as $lower => $_) {
                if (count($owners[$lower] ?? []) !== 1) return [];
            }
            $type = $byIndex[$idx]['fields']['if_type']['value'];
            $matches = [];
            foreach ($members as $gid => $group) {
                if ($groupTypes[$gid] !== ($type === 54 ? 1 : 4)) continue;
                if (count($set) === count($group) && !array_diff_key($set,$group)) $matches[] = $gid;
            }
            if (count($matches) !== 1 || isset($used[$matches[0]])) return [];
            $used[$matches[0]] = true;
            if ($type === 54) $result[$idx] = true;
        }
        return count($used) === count($members) ? $result : [];
    }

    private static function column(string $walk, string $oidPrefix): ?array
    {
        $result = [];
        foreach (FdbParser::lines($walk) as [$oid, $value]) {
            $oid = ltrim(trim((string) $oid), '.');
            if (!str_starts_with($oid, $oidPrefix)) {
                return null;
            }
            $idx = substr($oid, strlen($oidPrefix));
            if (!ctype_digit($idx) || !ctype_digit((string) $value)
                    || isset($result[(string) $idx])) {
                return null;
            }
            $result[(string) $idx] = (int) $value;
        }
        return $result;
    }

    private static function place(string $sw, string $port): string
    {
        return $sw . '|' . strtolower(trim($port));
    }

    private static function fresh(array $item, int $now): bool
    {
        $ts = (int) ($item['lastclock'] ?? 0);
        return (string) ($item['status'] ?? '0') === '0'
            && (string) ($item['state'] ?? '0') === '0'
            && $ts > 0 && $ts <= $now + 60 && $now - $ts <= self::MAX_AGE;
    }
}
