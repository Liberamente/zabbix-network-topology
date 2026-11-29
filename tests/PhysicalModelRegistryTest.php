<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);
require_once __DIR__ . '/../topology/PhysicalModelRegistry.php';
use Modules\NetworkTopology\Topology\PhysicalModelRegistry;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$id = ['vendor'=>'Synthetic','model'=>'Fixture-24','revision'=>'A',
    'sysobjectid'=>'.1.3.6.1.4.1.32473.1'];
$p = ['identity'=>$id,'validated'=>true,'source'=>'Synthetic fixture only','slots'=>[]];
check(PhysicalModelRegistry::select($id,[$p]) === $p,'exact match');
foreach (array_keys($id) as $key) {
    $missing = $id; unset($missing[$key]);
    check(PhysicalModelRegistry::select($missing,[$p]) === null,'missing '.$key);
    $wrong = $id; $wrong[$key] = 'different';
    check(PhysicalModelRegistry::select($wrong,[$p]) === null,'wrong '.$key);
}
$normalized = $id; $normalized['sysobjectid'] = ltrim($id['sysobjectid'],'.');
check(PhysicalModelRegistry::select($normalized,[$p]) === $p,'leading dot');
check(PhysicalModelRegistry::select($id,[$p,$p]) === null,'ambiguous profiles');
$invalid = $p; $invalid['validated'] = false;
check(PhysicalModelRegistry::select($id,[$invalid]) === null,'not validated');
$invalid = $p; $invalid['source'] = '';
check(PhysicalModelRegistry::select($id,[$invalid]) === null,'no source');
check(PhysicalModelRegistry::select($id,[]) === null,'empty catalog');
echo "PhysicalModelRegistryTest PASS\n";
