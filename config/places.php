<?php

/*
| Names of places that places:sync cannot find out by itself, and a starting list for the time before its first run.
|
| New star systems, planets, moons, cities and stations need no change here: the command learns them from the
| Star Citizen Wiki API every night (App\Services\Places\PlaceCatalog). Add a line only when the site shows a wrong
| name, or a code where a name should be; kills that are already stored follow within a quarter of an hour.
|
| Names were checked against that API (/api/locations, game version 4.10.3) and the station pages of
| starcitizen.tools on 17 December 2026.
*/

return [

    /*
    | Corrections. They win over everything the site learns.
    */

    // Stations: the game's files give them a name but no code, so nobody else knows that these belong together.
    // Found anywhere in a code between underscores: "ContestedZone_RR_P3_LEO", "RR_P2_L4_CLINIC".
    'stations' => [
        'Stanton' => [
            'area18' => 'Area18',
            'grimhex' => 'Grim HEX',
            'rr_hur_leo' => 'Everus Harbor',
            'rr_cru_leo' => 'Seraphim Station',
            'rr_arc_leo' => 'Baijini Point',
            'rr_mic_leo' => 'Port Tressler',
            'rr_hur_l1' => 'HUR-L1 Green Glade Station',
            'rr_hur_l2' => 'HUR-L2 Faithful Dream Station',
            'rr_hur_l3' => 'HUR-L3 Thundering Express Station',
            'rr_hur_l4' => 'HUR-L4 Melodic Fields Station',
            'rr_hur_l5' => 'HUR-L5 High Course Station',
            'rr_cru_l1' => 'CRU-L1 Ambitious Dream Station',
            'rr_cru_l4' => 'CRU-L4 Shallow Fields Station',
            'rr_cru_l5' => 'CRU-L5 Beautiful Glen Station',
            'rr_arc_l1' => 'ARC-L1 Wide Forest Station',
            'rr_arc_l2' => 'ARC-L2 Lively Pathway Station',
            'rr_arc_l3' => 'ARC-L3 Modern Express Station',
            'rr_arc_l4' => 'ARC-L4 Faint Glen Station',
            'rr_arc_l5' => 'ARC-L5 Yellow Core Station',
            'rr_mic_l1' => 'MIC-L1 Shallow Frontier Station',
            'rr_mic_l2' => 'MIC-L2 Long Forest Station',
            'rr_mic_l3' => 'MIC-L3 Endless Odyssey Station',
            'rr_mic_l4' => 'MIC-L4 Red Crossroads Station',
            'rr_mic_l5' => 'MIC-L5 Modern Icarus Station',
        ],
        'Pyro' => [
            'rr_p1_l2' => 'PYAM-FARSTAT-1-2',
            'rr_p1_l3' => 'PYAM-FARSTAT-1-3',
            'rr_p1_l5' => 'PYAM-FARSTAT-1-5',
            'rr_p2_leo' => 'PYAM-FARSTAT-2-0',
            'rr_p2_l3' => 'PYAM-FARSTAT-2-3',
            'rr_p2_l4' => 'Checkmate',
            'rr_p3_leo' => 'Orbituary',
            'rr_p3_l1' => 'Starlight Service Station',
            'rr_p3_l3' => 'Patch City',
            'rr_p3_l5' => 'PYAM-FARSTAT-3-5',
            'rr_p5_l1' => 'PYAM-FARSTAT-5-1',
            'rr_p5_l2' => 'Gaslight',
            'rr_p5_l3' => 'PYAM-FARSTAT-5-3',
            'rr_p5_l4' => "Rod's Fuel 'N Supplies",
            'rr_p5_l5' => "Rat's Nest",
            'rr_p6_leo' => 'Ruin Station',
            'rr_p6_l2' => 'PYAM-FARSTAT-6-2',
            'rr_p6_l3' => 'Endgame',
            'rr_p6_l4' => 'Dudley & Daughters',
            'rr_p6_l5' => 'Megumi Refueling',
        ],
    ],

    // Planets and moons the API names wrongly, in the form of the list "known" below.
    'corrections' => [
        'Stanton' => [
            // The API also has an abandoned planet "Green" with this code.
            'stanton4' => 'microTech',
        ],
    ],

    // The planets in the codes of rest stops: RR_HUR_L1 is at Hurston, RR_P3_LEO at Bloom.
    'rest_stop_bodies' => [
        'HUR' => 'stanton1',
        'CRU' => 'stanton2',
        'ARC' => 'stanton3',
        'MIC' => 'stanton4',
        'P1' => 'pyro1',
        'P2' => 'pyro2',
        'P3' => 'pyro3',
        'P4' => 'pyro4',
        'P5' => 'pyro5',
        'P6' => 'pyro6',
    ],

    // Two gateways still carry the name of the system they were first planned to lead to.
    'gateways' => [
        'StantonMagnus' => 'Nyx',
        'NyxCastra' => 'Stanton',
    ],

    /*
    | What the game had when this was written, for the first minutes of a new installation and for days on which the
    | API is down. What places:sync learned wins over it.
    */

    // Star systems by their names in codes. "Manfred" is what the game's files call Nyx.
    'systems' => [
        'stanton' => 'Stanton',
        'pyro' => 'Pyro',
        'nyx' => 'Nyx',
        'manfred' => 'Nyx',
        'magnus' => 'Magnus',
        'terra' => 'Terra',
        'castra' => 'Castra',
    ],

    // Planets, moons and cities: "OOC_Stanton_2b_Daymar" and "Stanton2b_..." are both stanton2b.
    'known' => [
        'Stanton' => [
            'stanton1' => 'Hurston',
            'stanton1a' => 'Arial',
            'stanton1b' => 'Aberdeen',
            'stanton1c' => 'Magda',
            'stanton1d' => 'Ita',
            'stanton2' => 'Crusader',
            'stanton2a' => 'Cellin',
            'stanton2b' => 'Daymar',
            'stanton2c' => 'Yela',
            'stanton3' => 'ArcCorp',
            'stanton3a' => 'Lyria',
            'stanton3b' => 'Wala',
            'stanton4a' => 'Calliope',
            'stanton4b' => 'Clio',
            'stanton4c' => 'Euterpe',
            'lorville' => 'Lorville',
            'newbabbage' => 'New Babbage',
            'orison' => 'Orison',
        ],
        'Pyro' => [
            'pyro1' => 'Pyro I',
            'pyro2' => 'Monox',
            'pyro3' => 'Bloom',
            'pyro4' => 'Pyro IV',
            'pyro5' => 'Pyro V',
            'pyro5a' => 'Ignis',
            'pyro5b' => 'Vatra',
            'pyro5c' => 'Adir',
            'pyro5d' => 'Fairo',
            'pyro5e' => 'Fuego',
            'pyro5f' => 'Vuur',
            'pyro6' => 'Terminus',
        ],
        'Nyx' => [
            'nyx1' => 'Nyx I',
            'nyx2' => 'Nyx II',
            'nyx3' => 'Nyx III',
            'levski' => 'Levski',
        ],
    ],

    /*
    | Entries of the API that places:sync leaves out: the stand-ins for places without a real name yet, such as
    | "<= UNINITIALIZED =>", "WIP Refinery_0001", "R R P1 L4", "Pyro2 M Trdp 01", "Glaciem 001" or "Asteroid Cluster Base Pyro".
    */
    'ignored_names' => [
        '/^<=|_|^WIP\b/',
        '/\b[A-Z] [A-Z]\b/',
        '/^[A-Z][a-z]+\d[a-z]? /',
        '/ (00\d|0\d)$/',
        '/^Asteroid (Base|Cluster)/',
        '/ Mission Location$/',
    ],

];
