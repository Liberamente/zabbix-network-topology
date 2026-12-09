<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/**
 * Exact identity selection. Profiles are application-owned, validated
 * configuration, never assembled from host names, interface counts or tags
 * supplied by a browser. A sysObjectID alone may identify a product family.
 */
final class PhysicalModelRegistry {
    /** Separate descriptive recognition from physical-profile selection.
     * Partial ENTITY-MIB fields are not silently overridden.
     */
    public static function recognize(array $evidence, array $rules): ?array {
        if (($evidence['conflict'] ?? true) !== false || !is_array($evidence['partial'] ?? null)) return null;
        if (!empty($evidence['incomplete'])) return null;
        $partial = $evidence['partial'];
        $oid = $partial['sysobjectid'] ?? null;
        $descr = $evidence['sysdescr'] ?? null;
        if (!is_string($oid) || !is_string($descr)) return null;
        $matches = [];
        foreach ($rules as $rule) {
            if (ltrim($oid, '.') !== $rule['oid'] || preg_match($rule['pattern'], $descr) !== 1) continue;
            foreach (['vendor','model'] as $field) {
                if (isset($partial[$field]) && strcasecmp($partial[$field], $rule[$field]) !== 0) continue 2;
            }
            $matches[] = ['id'=>$rule['id'],'vendor'=>$rule['vendor'],'model'=>$rule['model'],
                'sysobjectid'=>$rule['oid'],'recognition'=>'snmp_sysdescr',
                'geometry_verified'=>false,'port_mapping_verified'=>false];
            if (isset($rule['device_type'])) $matches[count($matches)-1]['device_type'] = $rule['device_type'];
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function select(array $identity, array $profiles): ?array {
        $vendor = $identity['vendor'] ?? null;
        $model = $identity['model'] ?? null;
        $revision = $identity['revision'] ?? null;
        $oid = $identity['sysobjectid'] ?? null;
        if (!is_string($vendor) || $vendor === '' || !is_string($model) || $model === ''
                || !is_string($revision) || $revision === ''
                || !is_string($oid) || !preg_match('/^\.?[0-9]+(?:\.[0-9]+)+$/D', $oid)) return null;
        $matches = [];
        foreach ($profiles as $profile) {
            if (!is_array($profile) || ($profile['validated'] ?? false) !== true || ($profile['tag_only'] ?? false) === true) continue;
            $p = $profile['identity'] ?? [];
            if (($p['vendor'] ?? null) !== $vendor || ($p['model'] ?? null) !== $model
                    || ($p['revision'] ?? null) !== $revision
                    || !is_string($p['sysobjectid'] ?? null)
                    || ltrim($p['sysobjectid'], '.') !== ltrim($oid, '.')) continue;
            if (!is_string($profile['source'] ?? null) || trim($profile['source']) === '') continue;
            $matches[] = $profile;
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Provisional layouts may opt into exact sysDescr recognition.
     * The same strict partial-identity and port checks still apply.
     */
    private static function provisionalCompatible(array $evidence, array $profile, bool $automatic): bool {
        $identity = $profile['identity'] ?? [];
        if (($profile['tag_only'] ?? false) !== true || ($profile['validated'] ?? false) !== false
                || !is_string($profile['source'] ?? null) || trim($profile['source']) === ''
                || !is_string($identity['sysobjectid'] ?? null)
                || !isset($evidence['partial']['sysobjectid'])) return false;
        $pattern = $profile['automatic_sysdescr_pattern'] ?? null;
        $descr = $evidence['sysdescr'] ?? null;
        if ($automatic || ($descr !== null && $pattern !== null)) {
            if (!is_string($pattern) || !is_string($descr) || preg_match($pattern,$descr) !== 1) return false;
        }
        foreach ($evidence['partial'] as $field=>$value) {
            if (!isset($identity[$field]) || !is_string($value)) return false;
            if ($field === 'sysobjectid') {
                if (ltrim($identity[$field], '.') !== ltrim($value, '.')) return false;
            } elseif ($identity[$field] !== $value) return false;
        }
        return true;
    }

    /** Select only a catalog-owned profile using direct authorized evidence. */
    public static function resolve(array $evidence, array $tags, array $profiles): ?array {
        if (($evidence['conflict'] ?? true) !== false || !is_array($evidence['partial'] ?? null)) return null;
        $ids = [];
        foreach ($tags as $tag) {
            if (($tag['tag'] ?? null) !== 'nt:faceplate') continue;
            $value = $tag['value'] ?? null;
            if (!is_string($value) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $value)) return null;
            $ids[$value] = true;
        }
        if (!$ids) {
            if (!empty($evidence['incomplete'])) return null;
            $profile = self::select($evidence['complete'] ?? [], $profiles);
            if ($profile !== null) return ['profile'=>$profile,'recognition'=>'snmp'];
            $matches = array_values(array_filter($profiles, static fn($p) =>
                is_array($p) && self::provisionalCompatible($evidence,$p,true)));
            return count($matches) === 1 ? ['profile'=>$matches[0],'recognition'=>'snmp_sysdescr'] : null;
        }
        if (count($ids) !== 1) return null;
        $id = (string) array_key_first($ids);
        $matches = array_values(array_filter($profiles, static fn($p) =>
            is_array($p) && ($p['id'] ?? null) === $id));
        if (count($matches) !== 1) return null;
        $profile = $matches[0];
        $identity = $profile['identity'] ?? [];
        if (($profile['tag_only'] ?? false) === true) {
            if (!self::provisionalCompatible($evidence,$profile,false)) return null;
            // Legacy tagged provisional profiles require positive
            // fresh OID evidence. Never pretend that the revision is known.
            if (($profile['validated'] ?? false) !== false
                    || !is_string($profile['source'] ?? null) || trim($profile['source']) === ''
                    || !is_string($identity['sysobjectid'] ?? null)
                    || !preg_match('/^\.?[0-9]+(?:\.[0-9]+)+$/D', $identity['sysobjectid'])
                    || !isset($evidence['partial']['sysobjectid'])) return null;
        } elseif (self::select($identity, $profiles) !== $profile) return null;
        foreach ($evidence['partial'] as $field=>$value) {
            if (!isset($identity[$field]) || !is_string($value)) return null;
            if ($field === 'sysobjectid') {
                if (ltrim($identity[$field], '.') !== ltrim($value, '.')) return null;
            } elseif ($identity[$field] !== $value) return null;
        }
        return ['profile'=>$profile,'recognition'=>'host_tag'];
    }
}
