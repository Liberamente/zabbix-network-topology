<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Modules\NetworkTopology\Topology;

/** Application-owned physical profiles; provisional layouts require explicit compatible evidence. */
final class PhysicalModelCatalog {
    /** Identification rules only: no assertion of physical geometry. */
    public static function identityRules(): array {
        return [
            ['id'=>'cudy-gs2028ps4','device_type'=>'switch','vendor'=>'Cudy','model'=>'GS2028PS4-400W','oid'=>'1.3.6.1.4.1.27282.1.1','pattern'=>'~^GS2028PS4-400W$~iD'],
            ['id'=>'hp-j9726a','device_type'=>'switch','vendor'=>'HP','model'=>'J9726A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.152','pattern'=>'~^HP J9726A 2920-24G Switch(?:,|$)~i'],
            ['id'=>'hp-j9728a','device_type'=>'switch','vendor'=>'HP','model'=>'J9728A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.154','pattern'=>'~^HP J9728A 2920-48G Switch(?:,|$)~i'],
            ['id'=>'netgear-gs728tpv2','device_type'=>'switch','vendor'=>'NETGEAR','model'=>'GS728TPv2','oid'=>'1.3.6.1.4.1.4526.100.4.48','pattern'=>'~^NETGEAR 24-Port Gigabit PoE[+] Smart Managed Pro Switch with 4 SFP Ports [(]GS728TPv2[)](?:,|$)~i'],
            ['id'=>'netgear-gs752tpp','device_type'=>'switch','vendor'=>'NETGEAR','model'=>'GS752TPP','oid'=>'1.3.6.1.4.1.4526.100.4.51','pattern'=>'~^NETGEAR 48-Port Gigabit PoE[+] Smart Managed Pro Switch with 4 SFP Ports [(]GS752TPP[)](?:,|$)~i'],
            ['id'=>'hp-j9729a','device_type'=>'switch','vendor'=>'HP','model'=>'J9729A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.155','pattern'=>'~^HP J9729A 2920-48G-POE[+] Switch(?:,|$)~i'],
            ['id'=>'hp-j9775a','device_type'=>'switch','vendor'=>'HP','model'=>'J9775A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.139','pattern'=>'~^HP J9775A 2530-48G Switch(?:,|$)~i'],
            ['id'=>'mikrotik-crs309','device_type'=>'switch','vendor'=>'MikroTik','model'=>'CRS309-1G-8S+','oid'=>'1.3.6.1.4.1.14988.1','pattern'=>'~^RouterOS CRS309-1G-8S[+]$~iD'],
            // Descriptive identity only; renamed interfaces and hardware variants
            // must not be used to infer connector positions.
            ['id'=>'mikrotik-ccr1009-7g-1c','vendor'=>'MikroTik','model'=>'CCR1009-7G-1C','oid'=>'1.3.6.1.4.1.14988.1','pattern'=>'~^RouterOS CCR1009-7G-1C(?: [0-9]+(?:\\.[0-9]+){1,2}(?:(?:beta|rc)[0-9]+)?(?: \\((?:stable|long-term|testing|development)\\))?)?$~iD'],
            ['id'=>'mikrotik-rbwapg-5hact2hnd','vendor'=>'MikroTik','model'=>'RBwAPG-5HacT2HnD','oid'=>'1.3.6.1.4.1.14988.1','pattern'=>'~^RouterOS RBwAPG-5HacT2HnD(?: [0-9]+(?:\\.[0-9]+){1,2}(?:(?:beta|rc)[0-9]+)?(?: \\((?:stable|long-term|testing|development)\\))?)?$~iD'],
            ['id'=>'hpe-jg960a','device_type'=>'switch','vendor'=>'HPE','model'=>'OfficeConnect 1950-24G-2SFP+-2XGT','oid'=>'1.3.6.1.4.1.25506.11.1.180','pattern'=>'~^HPE OfficeConnect 1950-24G-2SFP[+]-2XGT\\r?$~im'],
            ['id'=>'zyxel-gs1900-24','device_type'=>'switch','vendor'=>'Zyxel','model'=>'GS1900-24','oid'=>'1.3.6.1.4.1.890.1.15','pattern'=>'~^GS1900-24$~iD'],
            ['id'=>'zyxel-gs1920-48','device_type'=>'switch','vendor'=>'Zyxel','model'=>'GS1920-48','oid'=>'1.3.6.1.4.1.890.1.15','pattern'=>'~^GS1920-48$~iD'],
            ['id'=>'aruba-jl261a','device_type'=>'switch','vendor'=>'Aruba','model'=>'JL261A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.181.24','pattern'=>'~^Aruba JL261A 2930F-24G-PoE[+]-4SFP Switch(?:,|$)~i'],
            ['id'=>'aruba-jl262a','device_type'=>'switch','vendor'=>'Aruba','model'=>'JL262A','oid'=>'1.3.6.1.4.1.11.2.3.7.11.181.25','pattern'=>'~^Aruba JL262A 2930F-48G-PoE[+]-4SFP Switch(?:,|$)~i']
        ];
    }

    public static function profiles(): array {
        // Schematic layout only; exact front-panel placement and revision
        // are pending field verification. Port names are exact IF-MIB aliases.
        $slots = [];
        for ($n = 1; $n <= 28; $n++) {
            $slots[] = ['id'=>(string) $n,
                'connector'=>$n <= 24 ? 'rj45' : 'combo',
                'row'=>($n - 1) % 2, 'column'=>intdiv($n - 1, 2),
                'if_names'=>['GigabitEthernet' . $n]];
        }
        $cudy = [
            'id'=>'cudy-gs2028ps4','tag_only'=>true,'validated'=>false,
            'automatic_sysdescr_pattern'=>'~^GS2028PS4-400W$~iD',
            'identity'=>['vendor'=>'Cudy','model'=>'GS2028PS4',
                'sysobjectid'=>'1.3.6.1.4.1.27282.1.1'],
            'source'=>'Provisional schematic (not exact physical placement); https://www.cudy.com/products/gs2028ps4-2-0',
            'slots'=>$slots
        ];
        $mikrotik = [];
        for ($n = 1; $n <= 8; $n++) {
            $mikrotik[] = ['id'=>(string) $n, 'connector'=>'sfp+',
                'row'=>0, 'column'=>$n - 1, 'if_names'=>['sfp-sfpplus' . $n]];
        }
        $mikrotik[] = ['id'=>'ether1', 'connector'=>'rj45',
            'row'=>0, 'column'=>8, 'if_names'=>['ether1']];
        $profiles = [$cudy, [
            'id'=>'mikrotik-crs309','tag_only'=>true,'validated'=>false,
            'automatic_sysdescr_pattern'=>'~^RouterOS CRS309-1G-8S[+]$~iD',
            'identity'=>['vendor'=>'MikroTik','model'=>'CRS309-1G-8S+',
                'sysobjectid'=>'1.3.6.1.4.1.14988.1'],
            'source'=>'Provisional data connector layout; https://mikrotik.com/product/crs309_1g_8s_in',
            'slots'=>$mikrotik
        ]];
        // Connector counts and exact interface aliases; row/column coordinates
        // are schematic until each hardware revision is field-validated.
        $definitions = [
            'hp-j9726a'=>[20, 4, 'combo', '', true],
            'hp-j9728a'=>[44, 4, 'combo', '', true],
            'netgear-gs728tpv2'=>[24, 4, 'sfp', 'GigabitEthernet', false],
            'netgear-gs752tpp'=>[48, 4, 'sfp', 'GigabitEthernet', false],
            'hp-j9729a'=>[44, 4, 'combo', '', true],
            'hp-j9775a'=>[48, 4, 'sfp', '', false],
            'aruba-jl261a'=>[24, 4, 'sfp', '', false],
            'aruba-jl262a'=>[48, 4, 'sfp', '', false],
            'zyxel-gs1900-24'=>[24, 2, 'sfp', 'GigabitEthernet', false]
        ];
        foreach (self::identityRules() as $rule) {
            if (!isset($definitions[$rule['id']])) continue;
            [$copper, $uplinks, $uplinkKind, $prefix, $management] = $definitions[$rule['id']];
            $slots = [];
            for ($n = 1; $n <= $copper + $uplinks; $n++) {
                $slots[] = ['id'=>(string) $n,
                    'connector'=>$n <= $copper ? 'rj45' : $uplinkKind,
                    'row'=>($n - 1) % 2, 'column'=>intdiv($n - 1, 2),
                    'if_names'=>[$prefix . $n]];
            }
            if ($management) {
                $slots[] = ['id'=>'OOBM','connector'=>'rj45','row'=>0,
                    'column'=>intdiv($copper + $uplinks, 2) + 1,
                    'if_names'=>['oobm0']];
            }
            $sources = [
                'hp-j9726a'=>'HPE Aruba 2920 QuickSpecs c04111401; provisional schematic, 20 copper + 4 combo + OOBM; rear modules excluded',
                'hp-j9728a'=>'HPE Aruba 2920 QuickSpecs c04111401; provisional schematic, 44 copper + 4 combo + OOBM; rear modules excluded',
                'netgear-gs728tpv2'=>'https://www.netgear.com/images/datasheet/switches/GS728TPv2_GS728TPPv2_GS752TPv2_GS752TPP.pdf ; provisional schematic, 24 copper + 4 dedicated SFP',
                'netgear-gs752tpp'=>'https://www.netgear.com/images/datasheet/switches/GS728TPv2_GS728TPPv2_GS752TPv2_GS752TPP.pdf ; provisional schematic, 48 copper + 4 dedicated SFP'
            ];
            $profiles[] = [
                'id'=>$rule['id'],'tag_only'=>true,'validated'=>false,
                'automatic_sysdescr_pattern'=>$rule['pattern'],
                'identity'=>['vendor'=>$rule['vendor'],'model'=>$rule['model'],
                    'sysobjectid'=>$rule['oid']],
                'source'=>$sources[$rule['id']] ?? 'Provisional schematic; manufacturer model specifications and explicit IF-MIB aliases; exact placement pending verification',
                'slots'=>$slots
            ];
        }
        // HPE 1950 JG960A: 25-26 SFP+, 27-28 1/10GBASE-T.
        // HPE Getting Started Guide 5998-8110, figure 33; HPE community
        // JG960A trunk configuration confirms SFP+ interface names 25/26.
        $slots = [];
        for ($n = 1; $n <= 24; $n++) {
            $slots[] = ['id'=>(string)$n,'connector'=>'rj45',
                'row'=>($n-1)%2,'column'=>intdiv($n-1,2),
                'if_names'=>['GigabitEthernet1/0/'.$n]];
        }
        for ($n = 25; $n <= 28; $n++) {
            $slots[] = ['id'=>(string)$n,'connector'=>$n<=26?'sfp+':'rj45',
                'row'=>1,'column'=>$n-13,
                'if_names'=>['Ten-GigabitEthernet1/0/'.$n]];
        }
        foreach (self::identityRules() as $rule) {
            if ($rule['id'] !== 'hpe-jg960a') continue;
            $profiles[] = ['id'=>$rule['id'],'tag_only'=>true,'validated'=>false,
                'automatic_sysdescr_pattern'=>$rule['pattern'],
                'identity'=>['vendor'=>$rule['vendor'],'model'=>$rule['model'],
                    'sysobjectid'=>$rule['oid']],
                'source'=>'Provisional schematic; HPE Getting Started Guide 5998-8110 figure 33; https://community.networking.hpe.com/discussion/hp-1950-24g-jg960a-switch-setting-trunks',
                'slots'=>$slots];
        }
        // Nominal maximum per connector, independent of IF-MIB link speed.
        foreach ($profiles as &$profile) {
            foreach ($profile['slots'] as &$slot) {
                // OOBM capacity is intentionally unspecified pending verification.
                if ($slot['id'] === 'OOBM') continue;
                $slot['nominal_mbps'] = ($slot['connector'] === 'sfp+'
                    || ($profile['id'] === 'hpe-jg960a' && in_array($slot['id'], ['27','28'], true))) ? 10000 : 1000;
            }
            unset($slot);
        }
        unset($profile);
        return $profiles;
    }
}
