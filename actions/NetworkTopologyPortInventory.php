<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Actions;

use API;
use Modules\NetworkTopology\Topology\PortInventory;
use Modules\NetworkTopology\Topology\PhysicalDeviceIdentity;
use Modules\NetworkTopology\Topology\PhysicalModelRegistry;
use Modules\NetworkTopology\Topology\PhysicalModelCatalog;
use Modules\NetworkTopology\Topology\LldpPortIdIdentity;

/** On-demand, read-only interface inventory for one visible monitored host. */
class NetworkTopologyPortInventory extends NetworkTopologyController {
    private const MAX_ITEMS = 5000;

    protected function init(): void {
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        if (!$this->requireAjax()) return false;
        if (!$this->validateInput([
            'hostid' => 'required|id',
            'groupids' => 'required|array_id'
        ])) {
            $this->jsonResponse(['error'=>'Invalid input']);
            return false;
        }
        return true;
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() >= USER_TYPE_ZABBIX_USER;
    }

    protected function doAction(): void {
        if (!$this->throttle('port_inventory', 10, 10)) return;
        $hostid = (string) $this->getInput('hostid');
        $groups = array_values(array_unique(array_map('strval', $this->getInput('groupids', []))));
        if (!$groups || count($groups) > 100) {
            $this->jsonResponse(['error'=>'Invalid group scope']);
            return;
        }
        $allowed = API::HostGroup()->get([
            'output'=>['groupid'], 'groupids'=>$groups, 'preservekeys'=>true
        ]);
        if (!is_array($allowed) || count($allowed) !== count($groups)) {
            $this->jsonResponse(['error'=>'Host not found or not accessible']);
            return;
        }
        $hosts = API::Host()->get([
            'output'=>['hostid'], 'hostids'=>[$hostid],
            'groupids'=>$groups, 'monitored_hosts'=>true
        ]);
        if (!is_array($hosts) || count($hosts) !== 1
                || (string) ($hosts[0]['hostid'] ?? '') !== $hostid) {
            $this->jsonResponse(['error'=>'Host not found or not accessible']);
            return;
        }
        $this->jsonResponse(self::collectForScopedHost($hostid));
    }

    /** Internal reader. Caller must first authorize the exact monitored host. */
    public static function collectForScopedHost(string $hostid): array {
        $items = API::Item()->get([
            'output'=>['hostid','key_','type','status','state','lastvalue','lastclock','delay','units','master_itemid','itemid','snmp_oid'],
            'selectPreprocessing'=>['type','params'],
            'hostids'=>[$hostid], 'monitored'=>true,
            'filter'=>['type'=>[20,18]],
            'search'=>['key_'=>['net.if.','ifName','ifDescr','ifAlias','nt.fdb.ifname','nt.if.','nt.lag.attached','nt.hpe.trunk.group','nt.hpe.trunk.type','nt.lldp.local.portid','nt.lldp.local.portdesc','nt.lldp.local.portidsubtype','system.objectid','sysObjectID','system.descr','sysDescr','entPhysicalClass','entPhysicalHardwareRev','entPhysicalMfgName','entPhysicalModelName','nt.entity.','system.hw.model','system.hw.version']],
            'searchByAny'=>true, 'startSearch'=>true,
            'limit'=>self::MAX_ITEMS + 1
        ]);
        if (!is_array($items)) {
            return ['error'=>'Interface data unavailable'];
        }
        // Never represent a partial inventory as a complete switch.
        if (count($items) > self::MAX_ITEMS) {
            return ['error'=>'Interface inventory exceeds limit','truncated'=>true];
        }
        // A dependent item is accepted only with a visible, enabled,
        // supported SNMP master on the same host. Nested/unknown masters
        // are deliberately excluded until their complete chain is proven.
        $masterIds = [];
        foreach ($items as $item) {
            if ((string) ($item['hostid'] ?? '') === $hostid
                    && (string) ($item['type'] ?? '') === '18'
                    && preg_match('/^[1-9][0-9]*$/D', (string) ($item['master_itemid'] ?? ''))) {
                $masterIds[(string) $item['master_itemid']] = true;
            }
        }
        $verified = [];
        if ($masterIds) {
            $masters = API::Item()->get([
                'output'=>['itemid','hostid','type','status','state','delay','snmp_oid'],
                'hostids'=>[$hostid], 'itemids'=>array_keys($masterIds),
                'filter'=>['type'=>[20]], 'monitored'=>true
            ]);
            if (is_array($masters)) {
                foreach ($masters as $master) {
                    $id = (string) ($master['itemid'] ?? '');
                    if (isset($masterIds[$id])
                            && (string) ($master['hostid'] ?? '') === $hostid
                            && (string) ($master['type'] ?? '') === '20'
                            && (string) ($master['status'] ?? '') === '0'
                            && (string) ($master['state'] ?? '') === '0') $verified[$id] = $master;
                }
            }
        }
        foreach ($items as &$item) {
            $master = $verified[(string) ($item['master_itemid'] ?? '')] ?? null;
            $item['snmp_master_verified'] = $master !== null;
            $item['snmp_master_delay'] = $master['delay'] ?? null;
            $item['snmp_master_oid'] = $master['snmp_oid'] ?? null;
        }
        unset($item);
        $now = time();
        $localItems = array_filter($items, static fn($item) =>
            (string) ($item['type'] ?? '') === '20'
            && in_array($item['key_'] ?? '', [
                'nt.fdb.ifname','nt.lldp.local.portid',
                'nt.lldp.local.portdesc','nt.lldp.local.portidsubtype'
            ], true));
        $evidence = PhysicalDeviceIdentity::evidence($items, $hostid, $now);
        $tagHosts = API::Host()->get([
            'output'=>['hostid'], 'hostids'=>[$hostid],
            'monitored_hosts'=>true, 'selectTags'=>['tag','value']
        ]);
        $tags = null;
        if (is_array($tagHosts) && count($tagHosts) === 1
                && (string) ($tagHosts[0]['hostid'] ?? '') === $hostid
                && is_array($tagHosts[0]['tags'] ?? null)) {
            $tags = array_values(array_filter($tagHosts[0]['tags'], static fn($tag) =>
                is_array($tag) && ($tag['tag'] ?? null) === 'nt:faceplate'));
        }
        $localMap = LldpPortIdIdentity::localPortMap([$hostid=>[]], $localItems, $now, true);
        return [
            'api_version'=>self::API_VERSION,'hostid'=>$hostid,
            'generated_at'=>$now,'max_age_seconds'=>900,
            'truncated'=>false,'ports'=>PortInventory::build($items,$hostid,$now),
            'device_identity'=>$evidence['complete'],
            'recognized_model'=>PhysicalModelRegistry::recognize($evidence, PhysicalModelCatalog::identityRules()),
            'device_identity_evidence'=>$evidence,
            'faceplate_tags'=>$tags,
            'lldp_local_port_map'=>(object) ($localMap[$hostid] ?? [])
        ];
    }
}
