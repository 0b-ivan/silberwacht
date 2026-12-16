-- 110 Kreaturen-Vorlagen, bei denen die Repack-Welt-DB die KI-Zuweisung verloren hat
-- (AIName und ScriptName leer), obwohl AzerothCore (Basis + Updates bis 2026-10-22,
-- gleicher Stand wie diese DB) dort SmartAI bzw. ein C++-Script vorsieht und die
-- smart_scripts-Zeilen in dieser DB vollständig vorhanden sind. Gefunden am 2026-11-10
-- beim Abgleich gegen eine Referenz-DB aus dem Core-Quellcode (siehe Fauler Peon, 10556).
-- Idempotent: setzt nur, wo beide Felder leer sind.
SET NAMES utf8mb4;
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=2621 AND AIName='' AND ScriptName=''; -- Hammerfall Guardian
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=3501 AND AIName='' AND ScriptName=''; -- Horde Guard
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=3862 AND AIName='' AND ScriptName=''; -- Slavering Worg
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=9541 AND AIName='' AND ScriptName=''; -- Blackbreath Crony
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=10415 AND AIName='' AND ScriptName=''; -- Ash'ari Crystal
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=10541 AND AIName='' AND ScriptName=''; -- Krakle's Thermometer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=14121 AND AIName='' AND ScriptName=''; -- Deeprun Diver
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=14901 AND AIName='' AND ScriptName=''; -- Peon
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=15214 AND AIName='' AND ScriptName=''; -- Invisible Stalker
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=15655 AND AIName='' AND ScriptName=''; -- Rotlimb Cannibal
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16516 AND AIName='' AND ScriptName=''; -- Volatile Mutation
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16580 AND AIName='' AND ScriptName=''; -- Thrallmar Grunt
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16582 AND AIName='' AND ScriptName=''; -- Thrallmar Marksman
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16831 AND AIName='' AND ScriptName=''; -- Nethergarde Infantry
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16864 AND AIName='' AND ScriptName=''; -- Stormwind Infantry
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16896 AND AIName='' AND ScriptName=''; -- Honor Hold Archer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=16976 AND AIName='' AND ScriptName=''; -- Ghostly Denizen
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=17855 AND AIName='' AND ScriptName=''; -- Expedition Warden
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=17886 AND AIName='' AND ScriptName=''; -- [DND]Sunhawk Portal Controller
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=17931 AND AIName='' AND ScriptName=''; -- Alliance Peasant
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=17984 AND AIName='' AND ScriptName=''; -- Power Source Invisible Bunny
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18147 AND AIName='' AND ScriptName=''; -- Silvermoon Ranger
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18152 AND AIName='' AND ScriptName=''; -- Baby Murloc
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18292 AND AIName='' AND ScriptName=''; -- Bleeding Hollow Refugee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18293 AND AIName='' AND ScriptName=''; -- Sunspring Post Refugee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18296 AND AIName='' AND ScriptName=''; -- Sunspring Post Orphan
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=18657 AND AIName='' AND ScriptName=''; -- Tarren Mill Fisherman
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19005 AND AIName='' AND ScriptName=''; -- Wrath Master
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19384 AND AIName='' AND ScriptName=''; -- Wildhammer Scout
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19481 AND AIName='' AND ScriptName=''; -- Archmage Vargoth
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19610 AND AIName='' AND ScriptName=''; -- Irradiated Worker
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19737 AND AIName='' AND ScriptName=''; -- Engineering Crewmember
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=19918 AND AIName='' AND ScriptName=''; -- Time Watcher
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=20428 AND AIName='' AND ScriptName=''; -- Hillsbrad Citizen
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=20429 AND AIName='' AND ScriptName=''; -- Hillsbrad Citizen
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=20430 AND AIName='' AND ScriptName=''; -- Hillsbrad Citizen
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=20608 AND AIName='' AND ScriptName=''; -- Ya-six Spell Generator
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=20857 AND AIName='' AND ScriptName=''; -- Arcatraz Defender
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21029 AND AIName='' AND ScriptName=''; -- Captured Water Spirit
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21245 AND AIName='' AND ScriptName=''; -- Bonechewer Marauder
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21420 AND AIName='' AND ScriptName=''; -- Corrupt Water Totem
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21703 AND AIName='' AND ScriptName=''; -- Corrupt Fire Totem
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21704 AND AIName='' AND ScriptName=''; -- Corrupt Earth Totem
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21705 AND AIName='' AND ScriptName=''; -- Corrupt Air Totem
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21815 AND AIName='' AND ScriptName=''; -- Cleric of Karabor
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=21967 AND AIName='' AND ScriptName=''; -- Auchenai Death-Spirit
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=22317 AND AIName='' AND ScriptName=''; -- Netherwing Drake Escape Dummy
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23033 AND AIName='' AND ScriptName=''; -- Invisible Stalker (Floating)
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23147 AND AIName='' AND ScriptName=''; -- Shadowmoon Grunt
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23656 AND AIName='' AND ScriptName=''; -- Dragonflayer Rune-Seer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23718 AND AIName='' AND ScriptName=''; -- Mack
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23745 AND AIName='' AND ScriptName=''; -- Garg
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23748 AND AIName='' AND ScriptName=''; -- Kurzel
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23761 AND AIName='' AND ScriptName=''; -- Prigmon
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23762 AND AIName='' AND ScriptName=''; -- Brend
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23764 AND AIName='' AND ScriptName=''; -- Marge
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23766 AND AIName='' AND ScriptName=''; -- Morgom
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23793 AND AIName='' AND ScriptName=''; -- North Fleet Soldier
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=23858 AND AIName='' AND ScriptName=''; -- Donna Brascoe
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=24081 AND AIName='' AND ScriptName=''; -- Assistant Apothecary
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=24116 AND AIName='' AND ScriptName=''; -- Winterskorn Scout
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=24142 AND AIName='' AND ScriptName=''; -- Camp Winterhoof Wind Rider
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=24921 AND AIName='' AND ScriptName=''; -- Cosmetic Trigger - LAB
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=24959 AND AIName='' AND ScriptName=''; -- Generic Quest Trigger - LAB
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25134 AND AIName='' AND ScriptName=''; -- Shattered Sun Trainee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25135 AND AIName='' AND ScriptName=''; -- Shattered Sun Trainee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25136 AND AIName='' AND ScriptName=''; -- Shattered Sun Trainee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25137 AND AIName='' AND ScriptName=''; -- Shattered Sun Trainee
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25171 AND AIName='' AND ScriptName=''; -- Invisible Stalker (Scale x0.5)
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25234 AND AIName='' AND ScriptName=''; -- Stormfleet Deckhand
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25253 AND AIName='' AND ScriptName=''; -- Valiance Keep Footman
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25317 AND AIName='' AND ScriptName=''; -- Civilian Recruit
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25422 AND AIName='' AND ScriptName=''; -- Mystical Webbing
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25496 AND AIName='' AND ScriptName=''; -- Kvaldir Mist Lord
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=25582 AND AIName='' AND ScriptName=''; -- Scourged Flamespitter
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=26115 AND AIName='' AND ScriptName=''; -- Darkfallen Bloodbearer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=26298 AND AIName='' AND ScriptName=''; -- ELM General Purpose Bunny (scale x0.01) Large
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=26437 AND AIName='' AND ScriptName=''; -- Taunka Soldier
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=26645 AND AIName='' AND ScriptName=''; -- Fizzcrank Engineering Crew
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=26785 AND AIName='' AND ScriptName=''; -- Directional Rune
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=27047 AND AIName='' AND ScriptName=''; -- Invisible Stalker (Floating Only)
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=27270 AND AIName='' AND ScriptName=''; -- Rotting Storm Giant
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28332 AND AIName='' AND ScriptName=''; -- Generic Trigger LAB (Large AOI)
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28383 AND AIName='' AND ScriptName=''; -- Acherus Necromancer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28492 AND AIName='' AND ScriptName=''; -- Drak'Tharon - Drakuru Event Invisman 00
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28600 AND AIName='' AND ScriptName=''; -- Heb'Drakkar Headhunter
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28617 AND AIName='' AND ScriptName=''; -- Drakuramas Teleport Bunny 01
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28717 AND AIName='' AND ScriptName=''; -- Overlord Drakuru
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=28801 AND AIName='' AND ScriptName=''; -- Argent Stand Defender
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=29193 AND AIName='' AND ScriptName=''; -- Scarlet Deserter
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=29427 AND AIName='' AND ScriptName=''; -- Captive Vrykul
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=29434 AND AIName='' AND ScriptName=''; -- Injured Goblin Miner
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=29549 AND AIName='' AND ScriptName=''; -- Brunnhildar Riding Bear
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=29555 AND AIName='' AND ScriptName=''; -- Goblin Sapper
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=30058 AND AIName='' AND ScriptName=''; -- Warden of the Chamber
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=30246 AND AIName='' AND ScriptName=''; -- Dun Niffelem Spear Chain Bunny (Phase 2)
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=31400 AND AIName='' AND ScriptName=''; -- Azure Front Channel Stalker
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=33626 AND AIName='' AND ScriptName=''; -- Hired Engineer
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=33662 AND AIName='' AND ScriptName=''; -- Kirin Tor Battle-Mage
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=33672 AND AIName='' AND ScriptName=''; -- Kirin Tor Mage
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=33779 AND AIName='' AND ScriptName=''; -- Ulduar Shield Bunny
UPDATE creature_template SET AIName='', ScriptName='npc_experience' WHERE entry=35364 AND AIName='' AND ScriptName=''; -- Slahtz
UPDATE creature_template SET AIName='', ScriptName='npc_experience' WHERE entry=35365 AND AIName='' AND ScriptName=''; -- Behsten
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=35475 AND AIName='' AND ScriptName=''; -- Visiting Warlock
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=36656 AND AIName='' AND ScriptName=''; -- Silver Covenant Sentinel
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=36657 AND AIName='' AND ScriptName=''; -- Sunreaver War Mage
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=36888 AND AIName='' AND ScriptName=''; -- Rescued Alliance Slave
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=36889 AND AIName='' AND ScriptName=''; -- Rescued Horde Slave
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=37965 AND AIName='' AND ScriptName=''; -- Argent Commander
UPDATE creature_template SET AIName='SmartAI', ScriptName='' WHERE entry=38493 AND AIName='' AND ScriptName=''; -- Argent Crusader
