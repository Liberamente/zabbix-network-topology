<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Normalize explicit names only; never infer ifIndex from a numeric suffix. */
final class PortIdentityResolver {
    public static function normalize(string $value): string {
        $value = strtolower(trim($value));
        if (preg_match('/^(?:g|gi|gigabitethernet)([0-9]+(?:\/[0-9]+)*)$/D', $value, $m)) {
            return 'gigabitethernet' . $m[1];
        }
        return $value;
    }

    /** Return the original name only when the canonical match is unique. */
    public static function uniqueName(string $label, array $names): ?string {
        $wanted = self::normalize($label);
        if ($wanted === '' || ctype_digit($wanted)) return null;
        $matches = [];
        foreach ($names as $idx => $name) {
            if (self::normalize((string) $name) === $wanted) {
                $matches[(string) $idx] = (string) $name;
            }
        }
        return count($matches) === 1 ? reset($matches) : null;
    }
}
