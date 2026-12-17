<?php

use App\Services\Kills\NpcNames;

it('recognizes the characters and guns of the game', function (string $name): void {
    expect(NpcNames::matches($name))->toBeTrue();
})->with([
    'nobody' => 'none',
    'unknown' => 'Unknown',
    'pirate pilot' => 'PU_Pilots-Human-Criminal-Pilot_Light_01',
    'ground enemy' => 'PU_Human_Enemy_GroundCombat_NPC_Sample',
    'worker' => 'PU_Human-Headhunter-Worker-Sample',
    'any PU name' => 'PU_Sample',
    'AI' => 'AI_Sample',
    'unmanned module' => 'AIModule_Unmanned_PU_Advocacy_Sample',
    'NPC in front' => 'NPC_Sample',
    'NPC in the middle' => 'Sample_NPC_Guard',
    'human archetype' => 'Test-Human-Guard',
    'citizen' => 'Citizen-42',
    'entity number at the end' => 'Sample_Guard_100000',
    'long entity number at the end' => 'Sample_100000000001',
    'turret' => 'Sample_Turret_Remote',
    'turret in lower case' => 'sample_turret',
    'point defence' => 'TEST_PDC_Gun',
    'Nine Tails' => 'NineTails_Sample',
    'XenoThreat' => 'xenothreat_sample',
    'Crusader security' => 'Crusader_Sample',
    'ArcCorp security' => 'ArcCorp_Sample',
    'Hurston security' => 'Hurston_Sample',
]);

it('leaves players alone', function (string $name): void {
    expect(NpcNames::matches($name))->toBeFalse();
})->with([
    'Sample_Vex', 'Test-Maru', 'Example_Orrin', 'PUddle', 'Aida', 'AI', 'NPCs', 'Noneother', 'Unknown_Pilot',
    'Human-Torch', 'Citizen-Kane', 'Citizen42', 'Pilot_2954', 'Pilot_12345', 'Pilot100000000', 'Crusaders', 'Hurstonian',
]);
