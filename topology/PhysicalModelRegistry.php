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
            if (!is_array($profile) || ($profile['validated'] ?? false) !== true) continue;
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
}
