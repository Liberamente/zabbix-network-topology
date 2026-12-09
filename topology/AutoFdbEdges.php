<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Conservative, opt-in FDB edges. No Zabbix API or SNMP access in this class.
declare(strict_types = 1);

namespace Modules\NetworkTopology\Topology;

require_once __DIR__ . '/PortIdentityResolver.php';

/**
 * Infer links only when a scoped host has a known MAC and exactly one fresh,
 * LLDP-classified access port. Manual/LLDP links take precedence.
 *
 * Inputs are API item rows that the controller already scoped to visible hosts;
 * no global item queries, writes, or cross-proxy matching take place here.
 */
final class AutoFdbEdges {
    private const MAX_AGE = 900;            // 5-minute FDB poll, allow 15 minutes
    private const MAX_LLDP_AGE = 14400;     // LLDP discovery can run every 3 hours
    private const MAX_IFTYPE_AGE = 172800;  // Stable IF-MIB type, tolerate daily polling
    private const MAX_NEW_EDGES = 500;      // bound payload and PHP memory
    private const KEYS = [
        'nt.fdb.dot1d' => 'dot1d',
        'nt.fdb.dot1q' => 'dot1q',
        'nt.fdb.baseport' => 'baseport',
        'nt.fdb.ifname' => 'ifname',
    ];

    /**
     * @param array $hosts          Visible Zabbix hosts keyed by hostid
     * @param array $walkItems      FDB walk item.get rows plus optional nt.arp
     * @param array $capItems       lldpRemSysCapEnabled item.get rows
     * @param array $edges          Existing LLDP/manual uplink edges
     * @param array $manualUplinks  Parsed nt:uplink hostid map
     * @param array $metrics        MetricExtractor output
     * @param array|null $diagnostics Optional aggregate decision counters;
     *        counts are observations/decisions, not unique rejected hosts.
     * @param array $ifTypeItems Scoped net.if.type[ifType.N] items from FDB-source hosts
     */
    public static function append(array $hosts, array $walkItems, array $capItems,
            array $edges, array $manualUplinks, array $metrics, int $now,
            ?array &$diagnostics = null, array $ifTypeItems = [],
            ?string $neighborPilotProxy = null, array $neighborFreshEdges = []): array {
        $diagnostics = ['added' => 0, 'transit_copies_ignored' => 0, 'rejected' => [],
            'complete_fdb_sources' => 0, 'parsed_hits' => 0, 'fresh_cap_items' => 0,
            'classified_switches' => 0, 'fresh_transit_switches' => 0,
            'arp_items' => 0, 'identified_hosts' => 0];
        $walks = [];
        $arpRows = [];
        $ruckusApRows = [];
        foreach ($walkItems as $it) {
            $hid = (string) ($it['hostid'] ?? '');
            $key = (string) ($it['key_'] ?? '');
            $ts = (int) ($it['lastclock'] ?? 0);
            if (!isset($hosts[$hid]) || !self::fresh($ts, $now)
                    || (string) ($it['status'] ?? '0') !== '0'
                    || (string) ($it['state'] ?? '0') !== '0') {
                continue;
            }
            $value = (string) ($it['lastvalue'] ?? '');
            if ($value === '') {
                continue;
            }
            if (($key === 'nt.neighbors.snapshot' || in_array($key, ['nt.arp.ipmib.physaddress', 'nt.arp.ipmib.type', 'nt.arp.ipmib.state'], true)) &&
                    ($neighborPilotProxy === null || (string) ($hosts[$hid]['proxyid'] ?? '0') !== $neighborPilotProxy)) {
                continue;
            }
            if (in_array($key, ['nt.arp', 'nt.neighbors.snapshot', 'nt.arp.ipmib.physaddress', 'nt.arp.ipmib.type', 'nt.arp.ipmib.state'], true)) {
                $arpRows[] = $it;
            } elseif (in_array($key, [
                'nt.wifi.zd.ap.1', 'nt.wifi.zd.ap.3', 'nt.wifi.zd.ap.10'
            ], true)) {
                $ruckusApRows[] = $it;
            } elseif (isset(self::KEYS[$key])) {
                $role = self::KEYS[$key];
                if (!isset($walks[$hid][$role]) || $ts > $walks[$hid][$role]['ts']) {
                    $walks[$hid][$role] = ['ts' => $ts, 'value' => $value];
                }
            }
        }

        $byHost = [];
        $ifNames = [];
        foreach ($walks as $hid => $w) {
            // No numeric-port guesses: both bridge-port translation and ifName
            // must have been collected recently.
            if (empty($w['baseport']) || empty($w['ifname'])
                    || (empty($w['dot1q']) && empty($w['dot1d']))) {
                continue;
            }
            $ifNames[(string) $hid] = FdbParser::ifNames($w['ifname']['value']);
            $byHost[$hid] = [
                'dot1d' => $w['dot1d']['value'] ?? '',
                'dot1q' => $w['dot1q']['value'] ?? '',
                'baseport' => $w['baseport']['value'],
                'ifname' => $w['ifname']['value'],
                'ts' => max($w['dot1d']['ts'] ?? 0, $w['dot1q']['ts'] ?? 0),
            ];
        }
        $diagnostics['complete_fdb_sources'] = count($byHost);
        $diagnostics['arp_items'] = count($arpRows);
        if (!$byHost) {
            self::reject($diagnostics, 'no_fresh_complete_fdb');
            return $edges;
        }
        $hits = FdbParser::parseHostMap($byHost);
        $diagnostics['parsed_hits'] = count($hits);
        if (!$hits) {
            self::reject($diagnostics, 'no_parsed_fdb_hit');
            return $edges;
        }

        $caps = [];
        foreach ($capItems as $it) {
            $hid = (string) ($it['hostid'] ?? '');
            if (!isset($byHost[$hid])
                    || !self::fresh((int) ($it['lastclock'] ?? 0), $now, self::MAX_LLDP_AGE)
                    || (string) ($it['status'] ?? '0') !== '0'
                    || (string) ($it['state'] ?? '0') !== '0') {
                continue;
            }
            $caps[] = ['hostid' => $hid, 'key_' => (string) ($it['key_'] ?? ''),
                       'value' => (string) ($it['lastvalue'] ?? '')];
        }
        $lldp = LldpEdgeBuilder::uplinkPortsByCaps($caps, $ifNames);
        // Unlike interactive Finder, automatic edges NEVER use the >=5 MAC
        // count heuristic. Unknown switch uplinks must not become 'access'.
        $ports = $lldp['ports'];
        $known = $lldp['known'];
        $diagnostics['fresh_cap_items'] = count($caps);
        $diagnostics['classified_switches'] = count($known);

        $transitPeers = [];
        // Preserve the legacy exclusion map. New aliases and peer evidence
        // come only from the independently rebuilt fresh discovery graph.
        $freshPorts = [];
        foreach ($neighborFreshEdges as $edge) {
            $src = (string) ($edge['from'] ?? '');
            $dst = (string) ($edge['to'] ?? '');
            $sources = $edge['src'] ?? [];
            if ($neighborPilotProxy === null || !isset($byHost[$src], $byHost[$dst])
                    || $src === $dst || !self::sameProxy($hosts[$src], $hosts[$dst])
                    || (string) ($hosts[$src]['proxyid'] ?? '0') !== $neighborPilotProxy
                    || !is_array($sources)
                    || (!in_array('lldp', $sources, true) && !in_array('cdp', $sources, true))) continue;
            $resolvedEnds = [];
            foreach ([$src, $dst] as $hid) {
                $label = (string) ($edge['ports'][$hid] ?? '');
                $idx = (string) ($edge['port_idx'][$hid] ?? '');
                $resolved = self::resolveTransitLabel($label, $ifNames[$hid] ?? []);
                if ($idx !== '' && isset($ifNames[$hid][$idx])) {
                    $indexed = (string) $ifNames[$hid][$idx];
                    if ($resolved !== null && $resolved !== $indexed) continue;
                    if ($label !== '' && !ctype_digit($label) && $resolved === null) continue;
                    // A numeric ifName is valid when explicitly indexed.
                    // Never interpret a bare numeric remote label as an index.
                    if (ctype_digit($indexed)) {
                        if ($label !== '' && $label !== $indexed) continue;
                        $matches = array_filter($ifNames[$hid],
                            static fn($name): bool => (string) $name === $indexed);
                        $resolved = count($matches) === 1 ? $indexed : null;
                    } elseif (ctype_digit($label)) {
                        // A numeric label conflicting with an indexed textual
                        // name requires independent evidence, not a guess.
                        $resolved = null;
                    } else {
                        $resolved = self::resolveTransitLabel($indexed, $ifNames[$hid]);
                    }
                }
                if ($resolved !== null) $resolvedEnds[$hid] = $resolved;
            }
            if (!isset($resolvedEnds[$src], $resolvedEnds[$dst])) continue;
            foreach ([$src, $dst] as $hid) {
                $peer = $hid === $src ? $dst : $src;
                $port = $resolvedEnds[$hid];
                $transitPeers[$hid][$port][$peer] = true;
                $freshPorts[$hid][$port] = true;
            }
        }
        // All current LLDP switch-to-switch edges are uplinks as well, even
        // when a neighbor's capability bits were incomplete.
        foreach ($edges as $edge) {
            $src = (string) ($edge['from'] ?? '');
            $dst = (string) ($edge['to'] ?? '');
            $sources = is_array($edge['src'] ?? null) ? $edge['src'] : [];
            if (!isset($byHost[$src], $byHost[$dst]) || $src === $dst
                    || !self::sameProxy($hosts[$src], $hosts[$dst])
                    || in_array($edge['_type'] ?? '', ['hosts', 'manual'], true)
                    || (!in_array('lldp', $sources, true)
                        && !in_array('cdp', $sources, true))) {
                continue;
            }
            foreach ([$src, $dst] as $hid) {
                $peer = $hid === $src ? $dst : $src;
                // Preserve the LLDP label and also resolve the local ifIndex.
                $label = (string) ($edge['ports'][$hid] ?? '');
                if ($label !== '') {
                    $ports[$hid][$label] = true;

                }

                $idx = (string) ($edge['port_idx'][$hid] ?? '');
                if ($idx !== '' && isset($ifNames[$hid][$idx])) {
                    $canonical = $ifNames[$hid][$idx];
                    $ports[$hid][$canonical] = true;

                }
            }
        }

        $diagnostics['fresh_transit_switches'] = count($transitPeers);
        foreach ($freshPorts as $hid => $labels) {
            foreach ($labels as $label => $_) $ports[$hid][$label] = true;
        }

        // IF-MIB types are independent of vendor-specific port naming.
        // Build only from fresh, visible FDB switch rows and a matching
        // ifIndex -> ifName map. Unknown or stale types retain the existing
        // conservative name-based fallback.
        $logicalPorts = self::logicalPortsByIfType(
            $ifTypeItems, $ifNames, $byHost, $now
        );
        $byMac = [];
        $learnedOnPort = [];
        foreach ($hits as $hit) {
            // Some switch vendors expose every aggregate as an IF-MIB
            // logical interface (e.g. HPE Trk1). LLDP knows its PHYSICAL
            // member ports, while the FDB records the logical Trk1. Never
            // mistake the unpaired aggregate label for an access port.
            $source = (string) ($hit['hostid'] ?? '');
            $port = (string) ($hit['port'] ?? '');
            if (self::isAggregatePort($port)
                    || isset($logicalPorts[$source][$port])) {
                self::reject($diagnostics, 'aggregate_port');
                continue;
            }
            $byMac[$hit['mac']][] = $hit;
            // Count distinct learned MACs, including devices not monitored
            // as Zabbix hosts. A single monitored client behind a phone/AP
            // can still be on a shared physical switch access port.
            $portKey = (string) $hit['hostid'] . '|' . (string) $hit['port'];
            $learnedOnPort[$portKey][(string) $hit['mac']] = true;
        }
        $localDiag = [];
        $localAccepted = [];
        $identity = self::macsByHost($hosts, $arpRows, $now, $ruckusApRows, $neighborPilotProxy, $localDiag, $localAccepted);
        if ($neighborPilotProxy !== null) $diagnostics['local_identity'] = $localDiag;
        $diagnostics['identified_hosts'] = count(array_filter($identity));
        foreach ($hosts as $hid => $_host) {
            if (empty($identity[$hid])) self::reject($diagnostics, 'no_mac_identity');
        }
        $macOwners = [];
        foreach ($identity as $hid => $macs) {
            foreach ($macs as $mac => $_) {
                $macOwners[$mac][$hid] = true;
            }
        }

        $alreadyLinked = [];
        foreach ($edges as $edge) {
            $alreadyLinked[(string) ($edge['from'] ?? '')] = true;
            $alreadyLinked[(string) ($edge['to'] ?? '')] = true;
        }
        $new = 0;
        foreach ($identity as $hid => $macs) {
            $hid = (string) $hid;
            if (isset($manualUplinks[$hid]) || isset($alreadyLinked[$hid])) {
                self::reject($diagnostics, 'existing_or_manual_link');
                if (isset($localAccepted[$hid])) $diagnostics['local_identity']['existing_edge']++;
                continue;  // Keep every existing LLDP and manual connection.
            }
            $candidates = [];
            $ambiguous = false;
            foreach ($macs as $mac => $_) {
                if (count($macOwners[$mac]) !== 1 || empty($byMac[$mac])) {
                    self::reject($diagnostics, count($macOwners[$mac]) !== 1
                        ? 'duplicate_mac_identity' : 'no_eligible_fdb_hit');
                    continue;
                }
                // Search within this topology only, and only through the same
                // nonzero proxy. Prevent MAC reuse across managed clients.
                $validHits = [];
                $observed = [];
                foreach ($byMac[$mac] as $hit) {
                    $sw = (string) $hit['hostid'];
                    if (self::sameProxy($hosts[$hid], $hosts[$sw] ?? [])) {
                        $observed[$sw][(string) $hit['port']] = true;
                    }
                }
                $endpointKnown = $known;
                foreach ($byMac[$mac] as $hit) {
                    $sw = (string) $hit['hostid'];
                    if (!self::sameProxy($hosts[$hid], $hosts[$sw] ?? [])) {
                        self::reject($diagnostics, 'proxy_mismatch');
                        continue;
                    }
                    // Exact transit evidence is local to this port. It must
                    // neither require nor confer switch-wide LLDP coverage.
                    if (isset($ports[$sw][$hit['port']])) {
                        $diagnostics['transit_copies_ignored']++;
                        continue;
                    }
                    if (!isset($known[$sw])) {
                        // Only an endpoint-specific terminal candidate, never
                        // switch-wide access classification. Require a known
                        // neighbor whose observation points back to this switch.
                        $supported = false;
                        if ($neighborPilotProxy === null || (string) ($hosts[$sw]['proxyid'] ?? '0') !== $neighborPilotProxy) {
                            self::reject($diagnostics, 'unclassified_switch');
                            $ambiguous = true;
                            break;
                        }
                        foreach ($observed as $upstream => $seenPorts) {
                            if ((string) $upstream === $sw || !isset($known[$upstream])) continue;
                            foreach ($seenPorts as $seenPort => $_seen) {
                                $peers = $transitPeers[$upstream][$seenPort] ?? [];
                                if (count($peers) !== 1 || !isset($peers[$sw])) continue;
                                foreach ($transitPeers[$sw] ?? [] as $backPort => $backPeers) {
                                    if ((string) $backPort !== (string) $hit['port']
                                            && count($backPeers) === 1 && isset($backPeers[$upstream])) {
                                        $supported = true;
                                    }
                                }
                            }
                        }
                        if (!$supported) {
                            self::reject($diagnostics, 'unclassified_switch');
                            $ambiguous = true;
                            break;
                        }
                        $endpointKnown[$sw] = true;
                    }
                    $validHits[] = $hit;
                }
                if ($ambiguous || !$validHits) {
                    continue;
                }
                $res = FdbResolver::locate($mac, $validHits, $ports, $endpointKnown);
                if ($res['status'] !== 'access' || count($res['access']) !== 1) {
                    self::reject($diagnostics, $res['status']);
                    if ($res['status'] === 'ambiguous') {
                        $ambiguous = true;
                    }
                    continue;
                }
                $a = $res['access'][0];
                $candidates[(string) $a['hostid'] . '|' . $a['port']] = $a;
            }
            if ($ambiguous || count($candidates) !== 1) {
                self::reject($diagnostics, $ambiguous ? 'ambiguous_endpoint'
                    : (count($candidates) > 1 ? 'multiple_access_candidates' : 'no_access_candidate'));
                continue;
            }
            $a = reset($candidates);
            $switch = (string) $a['hostid'];
            if ($hid === $switch || !isset($hosts[$switch])) {
                continue;
            }
            $uplink = [$hid => [
                'host' => (string) ($hosts[$switch]['host'] ?? ''),
                'port' => (string) $a['port'],
            ]];
            $updated = LldpEdgeBuilder::uplinkEdges($hosts, $uplink, $edges,
                $metrics['port_traffic'] ?? [], $metrics['port_speed'] ?? [],
                $metrics['port_errors'] ?? [], $metrics['port_discards'] ?? [],
                $metrics['port_names'] ?? []);
            if (count($updated) !== count($edges) + 1) {
                self::reject($diagnostics, 'edge_builder_declined');
                continue;
            }
            $i = count($updated) - 1;
            $updated[$i]['id'] = 'fdb_' . $switch . '_' . $hid;
            $updated[$i]['iface'] = 'nt:fdb';
            $updated[$i]['src'] = ['fdb'];
            $updated[$i]['match'] = 'fdb';
            $updated[$i]['confidence'] = 60; // inferred; never "confirmed"
            $updated[$i]['confirmed'] = false;
            // A learned destination can be behind a phone, VM host, AP or
            // unmanaged switch. Metrics of its switch port do NOT describe
            // the individual device or direct cable. Keep them unknown.
            $updated[$i]['port_metrics'] = [];
            $updated[$i]['last_seen'] = (int) $a['ts'];
            $updated[$i]['vlan'] = $a['vlan'];
            $edges = $updated;
            $alreadyLinked[$hid] = true;
            $diagnostics['added']++;
            if (isset($localAccepted[$hid])) $diagnostics['local_identity']['fdb_added']++;
            if (++$new >= self::MAX_NEW_EDGES) {
                break;
            }
        }
        // Multiple destinations learned on one physical switch port are
        // common (e.g. IP phone with downstream PC). Flag, never assume
        // direct cabling or silently discard either monitored endpoint.
        $occupancy = [];
        foreach ($edges as $e) {
            if (($e['match'] ?? '') !== 'fdb') continue;
            $sw = (string) ($e['from'] ?? '');
            $port = (string) ($e['ports'][$sw] ?? '');
            if ($port !== '') {
                $key = $sw . '|' . $port;
                $occupancy[$key] = ($occupancy[$key] ?? 0) + 1;
            }
        }
        foreach ($edges as &$e) {
            if (($e['match'] ?? '') !== 'fdb') continue;
            $sw = (string) ($e['from'] ?? '');
            $port = (string) ($e['ports'][$sw] ?? '');
            $key = $sw . '|' . $port;
            $e['fdb_shared_port'] = ($occupancy[$key] ?? 0) > 1
                || count($learnedOnPort[$key] ?? []) > 1;
        }
        unset($e);
        return $edges;
    }

    /**
     * Identify logical ports by IF-MIB type, without trusting arbitrary names.
     * IEEE 802.3ad LAG (161) and transparent bridge (209) cannot be inferred
     * to be a single physical switch access port from an FDB hit alone.
     * Type 6 is Ethernet and must not be suppressed merely for fan-out MACs.
     *
     * Only scoped FDB-source hosts, fresh supported item keys and a matching
     * ifIndex-to-ifName observation can contribute to this filter.
     */
    /** Resolve explicit GigabitEthernet aliases against the whole IF-MIB map. */
    public static function resolveTransitLabel(string $label, array $names): ?string {
        return PortIdentityResolver::uniqueName($label, $names);
    }

    private static function logicalPortsByIfType(
            array $typeItems, array $ifNames, array $byHost, int $now): array {
        $excluded = [];
        foreach ($typeItems as $item) {
            $hid = (string) ($item['hostid'] ?? '');
            if (!isset($byHost[$hid], $ifNames[$hid])
                    || (string) ($item['status'] ?? '0') !== '0'
                    || (string) ($item['state'] ?? '0') !== '0'
                    || !self::fresh((int) ($item['lastclock'] ?? 0),
                        $now, self::MAX_IFTYPE_AGE)) {
                continue;
            }
            $key = (string) ($item['key_'] ?? '');
            if (preg_match('/^net\.if\.type\[ifType\.([0-9]+)\]$/D', $key, $m) !== 1) {
                continue;
            }
            $type = trim((string) ($item['lastvalue'] ?? ''));
            if ($type !== '161' && $type !== '209') {
                continue;
            }
            $port = (string) ($ifNames[$hid][$m[1]] ?? '');
            if ($port !== '') {
                $excluded[$hid][$port] = true;
            }
        }
        return $excluded;
    }

    /** Aggregate reason counters only: no host identities or raw observations. */
    private static function reject(array &$diagnostics, string $reason): void {
        $diagnostics['rejected'][$reason] = ($diagnostics['rejected'][$reason] ?? 0) + 1;
    }

    private static function isAggregatePort(string $port): bool {
        return preg_match('/^(?:Trk\d+|LAG\d+|Po\d+|Port[- ]?channel\d+|'
            . 'Bond\d+|ae\d+|Eth[- ]?Trunk\d+|Bridge\d+|'
            . 'Bridge[- ]?Aggregation[ -]?\d+|client-bond\d+)$/i',
            trim($port)) === 1;
    }

    private static function fresh(int $ts, int $now, int $ttl = self::MAX_AGE): bool {
        return $ts > 0 && $ts <= $now + 60 && $now - $ts <= $ttl;
    }

    private static function sameProxy(array $host, array $switch): bool {
        $a = (string) ($host['proxyid'] ?? '0');
        $b = (string) ($switch['proxyid'] ?? '0');
        return $a !== '0' && $b !== '0' && $a === $b;
    }

    /** Shared MAC identity for FDB and Wi-Fi: tags, inventory, scoped router ARP. */
    public static function macsByHost(array $hosts, array $arpRows, int $now,
            array $ruckusApRows = [], ?string $localIdentityProxy = null,
            ?array &$localDiag = null, ?array &$localAccepted = null): array {
        $localDiag = array_fill_keys(['reporters','template_ok','snapshot_items','item_ok','snapshot_valid','local_entries','ip_conflict','existing_mac_conflict','arp_conflict','mac_conflict','accepted','existing_edge','fdb_added'], 0);
        $localAccepted = [];
        $result = [];
        $ips = [];
        foreach ($hosts as $id => $host) {
            $hid = (string) $id;
            foreach (($host['tags'] ?? []) as $tag) {
                if (($tag['tag'] ?? '') === 'nt:lldp') {
                    foreach (self::parseMacs((string) ($tag['value'] ?? '')) as $mac) {
                        $result[$hid][$mac] = true;
                    }
                }
            }
            foreach (['macaddress_a', 'macaddress_b'] as $field) {
                foreach (self::parseMacs((string) ($host['inventory'][$field] ?? '')) as $mac) {
                    $result[$hid][$mac] = true;
                }
            }
            $proxy = (string) ($host['proxyid'] ?? '0');
            if ($proxy === '0') {
                continue;
            }
            foreach (($host['interfaces'] ?? []) as $iface) {
                $ip = (string) ($iface['ip'] ?? '');
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $ips[$proxy][$ip][$hid] = true;
                }
            }
        }
        // Local identity is opt-in and bound to a unique administratively
        // designated collector in the selected proxy and visible host scope.
        $localClaims = [];
        if ($localIdentityProxy !== null && $localIdentityProxy !== '' && $localIdentityProxy !== '0') {
            $reporters = [];
            foreach ($hosts as $id => $host) {
                if ((string) ($host['proxyid'] ?? '0') !== $localIdentityProxy) continue;
                foreach ($host['tags'] ?? [] as $tag) {
                    if (($tag['tag'] ?? '') === 'categoria'
                            && ($tag['value'] ?? '') === 'proxy'
                            && (string) ($tag['automatic'] ?? '') === '0') {
                        $reporters[(string) $id] = $host;
                    }
                }
            }
            $localDiag['reporters'] = count($reporters);
            if (count($reporters) === 1) {
                $owner = (string) array_key_first($reporters);
                $reporter = $reporters[$owner];
                $templates = array_column($reporter['parentTemplates'] ?? [], 'name');
                $snapshots = array_values(array_filter($arpRows, static fn($r) =>
                    (string) ($r['hostid'] ?? '') === $owner
                    && ($r['key_'] ?? '') === 'nt.neighbors.snapshot'));
                $localDiag['template_ok'] = (int) in_array('Network Topology - Proxy Neighbors by Zabbix agent active', $templates, true);
                $localDiag['snapshot_items'] = count($snapshots);
                if (in_array('Network Topology - Proxy Neighbors by Zabbix agent active', $templates, true)
                        && count($snapshots) === 1) {
                    $row = $snapshots[0];
                    if ((string) ($row['type'] ?? '') === '7'
                            && preg_match('/^[1-9][0-9]*$/D', (string) ($row['templateid'] ?? ''))
                            && (string) ($row['status'] ?? '') === '0'
                            && (string) ($row['state'] ?? '') === '0'
                            && self::fresh((int) ($row['lastclock'] ?? 0), $now)) {
                        $localDiag['item_ok']++;
                        $snapshot = self::neighborSnapshot($row, $now);
                        $localDiag['snapshot_valid'] = (int) ($snapshot !== null);
                        $entries = $snapshot['local_interfaces'] ?? [];
                        $localDiag['local_entries'] = count($entries);
                        // Multiple LAN identities are deferred until their
                        // independent attachment semantics can be validated.
                        if (count($entries) === 1) {
                            $ip = $entries[0]['ip'];
                            $mac = $entries[0]['mac'];
                            $owners = $ips[$localIdentityProxy][$ip] ?? [];
                            if ($owners && (count($owners) !== 1 || !isset($owners[$owner]))) $localDiag['ip_conflict']++;
                            if (!empty($result[$owner]) && (!isset($result[$owner][$mac]) || count($result[$owner]) !== 1)) $localDiag['existing_mac_conflict']++;
                            if ((!$owners || (count($owners) === 1 && isset($owners[$owner])))
                                    && (empty($result[$owner]) || isset($result[$owner][$mac]) && count($result[$owner]) === 1)) {
                                $localClaims[$localIdentityProxy][$ip] = ['hostid'=>$owner,'mac'=>$mac];
                                $ips[$localIdentityProxy][$ip][$owner] = true;
                            }
                        }
                    }
                }
            }
        }
        $macsByIp = [];
        foreach ($localClaims as $proxy => $claims) {
            foreach ($claims as $ip => $claim) $macsByIp[$proxy][$ip][$claim['mac']] = true;
        }
        // Join all three columns by reporter and complete InetAddress index.
        // Never feed IP-MIB rows into the legacy suffix-only parser.
        $ipmib = [];
        foreach ($arpRows as $row) {
            $key = (string) ($row['key_'] ?? '');
            $column = ['nt.arp.ipmib.physaddress'=>4,'nt.arp.ipmib.type'=>6,'nt.arp.ipmib.state'=>7][$key] ?? null;
            if ($column === null) continue;
            $router = (string) ($row['hostid'] ?? '');
            $proxy = (string) ($hosts[$router]['proxyid'] ?? '0');
            if ($localIdentityProxy === null || $proxy === '0' || $proxy !== $localIdentityProxy
                    || (string) ($row['type'] ?? '') !== '20'
                    || (string) ($row['status'] ?? '') !== '0'
                    || (string) ($row['state'] ?? '') !== '0'
                    || !self::fresh((int) ($row['lastclock'] ?? 0), $now)) continue;
            $raw = (string) ($row['lastvalue'] ?? '');
            if (strlen($raw) > 1048576) continue;
            foreach (FdbParser::lines($raw) as [$oid,$value]) {
                $prefix = '1.3.6.1.2.1.4.35.1.' . $column . '.';
                $oid = ltrim($oid, '.');
                if (strpos($oid, $prefix) !== 0) continue;
                $index = substr($oid, strlen($prefix));
                if (!preg_match('/^([1-9][0-9]{0,9})\.1\.4\.([0-9]{1,3}(?:\.[0-9]{1,3}){3})$/D', $index, $m)) continue;
                $ip = $m[2];
                if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
                        || !isset($ips[$proxy][$ip]) || count($ips[$proxy][$ip]) !== 1) continue;
                $first = (int) explode('.', $ip)[0];
                if ($first === 0 || $first === 127 || $first >= 224 || strpos($ip,'169.254.') === 0) continue;
                $ipmib[$router][$index]['ip'] = $ip;
                $ipmib[$router][$index][$column][$value] = true;
                $ipmib[$router][$index]['clocks'][$column][(int) $row['lastclock']] = true;
            }
        }
        foreach ($ipmib as $router => $entries) {
            $proxy = (string) $hosts[$router]['proxyid'];
            foreach ($entries as $entry) {
                if (count($entry[4] ?? []) !== 1 || count($entry[6] ?? []) !== 1
                        || count($entry[7] ?? []) !== 1) continue;
                $clocks = [];
                foreach ([4,6,7] as $column) {
                    if (count($entry['clocks'][$column] ?? []) !== 1) continue 2;
                    $clocks[] = (int) array_key_first($entry['clocks'][$column]);
                }
                // Three independent five-minute walks may straddle a poll.
                // Reject samples spanning more than one poll plus jitter.
                if (max($clocks) - min($clocks) > 360) continue;
                // dynamic/static; reachable/stale/delay/probe.
                if (!in_array((string) array_key_first($entry[6]), ['3','4'],true)
                        || !in_array((string) array_key_first($entry[7]), ['1','2','3','4'],true)) continue;
                $macs = self::parseMacs((string) array_key_first($entry[4]));
                if (count($macs) === 1) $macsByIp[$proxy][$entry['ip']][$macs[0]] = true;
            }
        }
        foreach ($arpRows as $row) {
            if (in_array(($row['key_'] ?? ''), ['nt.arp.ipmib.physaddress', 'nt.arp.ipmib.type', 'nt.arp.ipmib.state'], true)) continue;
            $router = (string) ($row['hostid'] ?? '');
            $proxy = (string) ($hosts[$router]['proxyid'] ?? '0');
            if ($proxy === '0' || $proxy === '' || !self::fresh((int) ($row['lastclock'] ?? 0), $now)
                    || (string) ($row['status'] ?? '0') !== '0'
                    || (string) ($row['state'] ?? '0') !== '0') {
                continue;
            }
            if (($row['key_'] ?? '') === 'nt.neighbors.snapshot') {
                $snapshot = self::neighborSnapshot($row, $now);
                if ($snapshot === null) continue;
                foreach ($snapshot['neighbors'] as $entry) {
                    $ip = $entry['ip'];
                    if (isset($ips[$proxy][$ip]) && count($ips[$proxy][$ip]) === 1) {
                        $macsByIp[$proxy][$ip][$entry['mac']] = true;
                    }
                }
                // Local interface claims are handled separately from neighbor ARP.
                continue;
            }
            foreach (FdbParser::lines((string) ($row['lastvalue'] ?? '')) as [$oid, $val]) {
                $octets = FdbParser::lastN($oid, 4);
                if ($octets === null || max($octets) > 255) {
                    continue;
                }
                $ip = implode('.', $octets);
                if (!isset($ips[$proxy][$ip]) || count($ips[$proxy][$ip]) !== 1) {
                    continue;
                }
                $mac = self::parseMacs($val);
                if (count($mac) !== 1) {
                    continue;
                }
                $macsByIp[$proxy][$ip][$mac[0]] = true;
            }
        }

        // Ruckus ZoneDirector exposes AP MAC/IP pairs in nt.wifi.zd.ap.1/.10.
        // Use these as endpoint identities (never as wireless-client links).
        // A duplicate IP with multiple AP MACs stays ambiguous and is ignored.
        $zd = [];
        foreach ($ruckusApRows as $row) {
            $controller = (string) ($row['hostid'] ?? '');
            $proxy = (string) ($hosts[$controller]['proxyid'] ?? '0');
            $key = (string) ($row['key_'] ?? '');
            if ($proxy === '0' || !self::fresh((int) ($row['lastclock'] ?? 0), $now)
                    || (string) ($row['status'] ?? '0') !== '0'
                    || (string) ($row['state'] ?? '0') !== '0') {
                continue;
            }
            foreach (FdbParser::lines((string) ($row['lastvalue'] ?? '')) as [$oid, $val]) {
                // ZoneDirector AP identity table: index ends in six MAC octets;
                // the preceding .6 is the string length and is deliberately ignored.
                $octets = FdbParser::lastN($oid, 6);
                if ($octets === null || max($octets) > 255) continue;
                $mac = FdbResolver::normalizeMac(implode(':', array_map(
                    static fn(int $part): string => str_pad(dechex($part), 2, '0', STR_PAD_LEFT),
                    $octets)));
                if ($mac === null || $mac === '00:00:00:00:00:00'
                        || $mac === 'ff:ff:ff:ff:ff:ff'
                        || (hexdec(substr($mac, 0, 2)) & 1) !== 0) continue;
                if ($key === 'nt.wifi.zd.ap.1') {
                    $reported = self::parseMacs($val);
                    if (count($reported) === 1 && $reported[0] === $mac) {
                        $zd[$proxy][$mac]['confirmed'] = true;
                    }
                } elseif ($key === 'nt.wifi.zd.ap.10'
                        && preg_match('/(?:IpAddress:\s*)?(\d{1,3}(?:\.\d{1,3}){3})/', $val, $m)
                        && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $zd[$proxy][$mac]['ip'] = $m[1];
                } elseif ($key === 'nt.wifi.zd.ap.3' && ($val === '0' || $val === '1')) {
                    $zd[$proxy][$mac]['active'] = $val === '1';
                }
            }
        }
        foreach ($zd as $proxy => $entries) {
            foreach ($entries as $mac => $entry) {
                $ip = (string) ($entry['ip'] ?? '');
                if ($ip !== '' && !empty($entry['confirmed']) && !empty($entry['active'])
                        && isset($ips[$proxy][$ip]) && count($ips[$proxy][$ip]) === 1) {
                    $macsByIp[$proxy][$ip][$mac] = true;
                }
            }
        }
        foreach ($macsByIp as $proxy => $ipRows) {
            foreach ($ipRows as $ip => $macs) {
                if (count($macs) !== 1) {
                    continue; // Conflicting ARP reporters: do not guess.
                }
                if (isset($localClaims[$proxy][$ip])) continue;
                $hid = (string) array_key_first($ips[$proxy][$ip]);
                $result[$hid][(string) array_key_first($macs)] = true;
            }
        }
        // VRRP addresses identify a redundant virtual router, not one physical host.
        // Keep them in ARP conflict sets and raw FDB port observations.
        foreach ($result as $hid => $identities) {
            foreach ($identities as $mac => $_) {
                if (self::isVrrpMac($mac)) unset($result[$hid][$mac]);
            }
            if (!$result[$hid]) unset($result[$hid]);
        }
        foreach ($localClaims as $proxy => $claims) {
            foreach ($claims as $ip => $claim) {
                $hid = $claim['hostid'];
                $mac = $claim['mac'];
                if (self::isVrrpMac($mac)) continue;
                if (count($macsByIp[$proxy][$ip] ?? []) !== 1) { $localDiag['arp_conflict']++; continue; }
                if (!empty($result[$hid]) && (count($result[$hid]) !== 1 || !isset($result[$hid][$mac]))) { $localDiag['existing_mac_conflict']++; continue; }
                foreach ($result as $other => $identities) {
                    if ((string) $other !== $hid && isset($identities[$mac])) { $localDiag['mac_conflict']++; continue 2; }
                }
                $result[$hid][$mac] = true;
                $localDiag['accepted']++;
                $localAccepted[$hid] = true;
            }
        }
        return $result;
    }

    /** Validate bounded, fresh, typed collector data; no global lookups. */
    private static function neighborSnapshot(array $row, int $now): ?array {
        $raw = $row['lastvalue'] ?? '';
        if (!is_string($raw) || strlen($raw) > 65536) return null;
        $data = json_decode($raw, true, 16);
        if (!is_array($data) || ($data['schema_version'] ?? null) !== 1
                || !is_int($data['generated_at'] ?? null)
                || !self::fresh($data['generated_at'], $now)
                || abs($data['generated_at'] - (int) ($row['lastclock'] ?? 0)) > 300) return null;
        $out = ['neighbors' => [], 'local_interfaces' => []];
        foreach ($out as $key => $_) {
            if (!is_array($data[$key] ?? null) || count($data[$key]) > 4096) return null;
            foreach ($data[$key] as $entry) {
                if (!is_array($entry) || !is_string($entry['ip'] ?? null)
                        || !filter_var($entry['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                        || !is_string($entry['mac'] ?? null)
                        || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/iD', $entry['mac'])
                        || !is_string($entry['interface'] ?? null)
                        || !preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/D', $entry['interface'])) continue;
                $macs = self::parseMacs($entry['mac']);
                if (count($macs) !== 1) continue;
                $first = (int) explode('.', $entry['ip'])[0];
                if ($first === 0 || $first === 127 || $first >= 224
                        || strpos($entry['ip'], '169.254.') === 0) continue;
                if ($key === 'neighbors') {
                    $states = $entry['state'] ?? null;
                    if (!is_array($states) || !$states) continue;
                    foreach ($states as $state) {
                        if (!is_string($state) || !in_array($state,
                            ['REACHABLE', 'STALE', 'DELAY', 'PROBE', 'PERMANENT'], true)) continue 2;
                    }
                }
                $out[$key][] = ['ip' => $entry['ip'], 'mac' => $macs[0]];
            }
        }
        return $out;
    }

    /** RFC 9568 virtual router MAC prefixes (IPv4 and IPv6). */
    private static function isVrrpMac(string $mac): bool {
        return preg_match('/^00:00:5e:00:0[12]:[0-9a-f]{2}$/D', $mac) === 1;
    }

    /** Parse MACs only from explicit MAC-shaped tokens, never ordinary LLDP names. */
    private static function parseMacs(string $value): array {
        $out = [];
        if (preg_match_all('/(?<![0-9a-f])(?:[0-9a-f]{2}[:\s-]){5}[0-9a-f]{2}(?![0-9a-f])|(?<![0-9a-f])[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}(?![0-9a-f])|(?<![0-9a-f])[0-9a-f]{12}(?![0-9a-f])/i', $value, $m)) {
            foreach ($m[0] as $raw) {
                $norm = FdbResolver::normalizeMac($raw);
                if ($norm !== null && $norm !== '00:00:00:00:00:00'
                        && $norm !== 'ff:ff:ff:ff:ff:ff'
                        && (hexdec(substr($norm, 0, 2)) & 1) === 0) {
                    $out[$norm] = true;
                }
            }
        }
        return array_keys($out);
    }
}
