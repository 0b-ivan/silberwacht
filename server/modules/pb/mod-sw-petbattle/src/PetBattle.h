/*
 * mod-sw-petbattle – Haustierkampf für German Unity Core.
 *
 * Rundenbasierte Kämpfe kleiner Haustiere. Die Engine (src/engine) rechnet, dieses Modul
 * verbindet sie mit dem Spiel: Daten aus der Welt-DB, account-weite Sammlung, Kampfsitzungen
 * mit echten Kreaturen in der Welt, Trainer-NPCs, Belohnungen und das Addon-Protokoll.
 *
 * Protokoll (Addon-Whisper an sich selbst, LANG_ADDON, Präfix "GPB", Felder mit ^ getrennt):
 * siehe README.md.
 */

#ifndef SW_PETBATTLE_H
#define SW_PETBATTLE_H

#include "engine/PetBattleEngine.h"

#include "Define.h"
#include "ObjectGuid.h"
#include "Position.h"

#include <array>
#include <memory>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

class Creature;
class Player;

namespace SwPetBattle
{
    constexpr char const* PREFIX = "GPB";
    constexpr uint32 PROTOCOL_VERSION = 1;
    constexpr std::size_t MAX_PAYLOAD = 240;

    // ---- Konfiguration ---------------------------------------------------------------------
    struct Config
    {
        bool enable = true;
        uint32 roundTimeoutMs = 30000;
        float xpRate = 1.0f;
        float maxDistance = 30.0f;
        uint8 startQuality = 1;
        bool grantFromCompanions = true;
        bool chatFallback = true;   // ohne Addon: Kampf als Systemnachrichten
        uint32 playbackSpeedPct = 100;
        bool debug = false;
    };
    Config const& Cfg();
    void LoadConfig();

    // ---- Daten aus der Welt-DB -------------------------------------------------------------
    struct AbilityInfo
    {
        uint32 id = 0;
        std::string name;
        std::string description;
        uint8 family = 0;
        uint8 cooldown = 0;
        bool priority = false;
        uint32 visualSpell = 0;
        std::string values;      // für die Beschreibung: "20s,25r" (s = mit Kraft skaliert, r = roh)
        std::string tickValues;  // Wert pro Runde der Aura je Effekt
        bool selfTarget = false; // Optik auf sich selbst statt aufs Ziel
    };

    struct AuraInfo
    {
        uint32 id = 0;
        std::string name;
        std::string description;
        uint32 iconSpell = 0;
    };

    struct SpeciesInfo
    {
        uint32 id = 0;
        uint32 creatureEntry = 0;
        uint32 companionSpell = 0;
        std::string name;
        uint8 family = 0;
    };

    struct TrainerPet
    {
        uint32 species = 0;
        uint8 level = 1;
        uint8 quality = 1;
        uint8 breed = 3;
        uint8 choice = 0;
    };

    struct TrainerInfo
    {
        uint32 entry = 0;
        std::string greeting;
        std::string victory;
        uint32 rewardMoney = 0;
        uint32 rewardItem = 0;
        uint32 rewardItemCount = 1;
        uint8 repeatMoneyPct = 10;
        std::vector<TrainerPet> team;
    };

    struct Data
    {
        PetBattle::Library lib;
        std::unordered_map<uint32, AbilityInfo> abilities;
        std::unordered_map<uint32, AuraInfo> auras;
        std::unordered_map<uint32, SpeciesInfo> species;
        std::array<std::string, PetBattle::FAMILY_COUNT> familyNames;
        std::array<std::string, PetBattle::FAMILY_COUNT> familyPassives;
        std::unordered_map<uint8, std::string> breedNames;
        std::unordered_map<uint32, TrainerInfo> trainers;
        std::unordered_map<uint32, uint32> speciesByCompanionSpell;
        std::vector<uint8> breedIds;
        uint32 version = 0; // Prüfsumme, damit das Addon Definitionen zwischenspeichern kann
    };
    using DataPtr = std::shared_ptr<Data const>;
    DataPtr GetData();
    bool LoadData(std::string* report = nullptr);

    // ---- Sammlung (account-weit) -----------------------------------------------------------
    struct OwnedPet
    {
        uint32 id = 0;
        uint32 species = 0;
        std::string nickname;
        uint8 level = 1;
        uint32 xp = 0;
        uint8 breed = 3;
        uint8 quality = 1;
        uint8 choice = 0;
    };

    struct TrainerRecord
    {
        uint32 wins = 0;
        uint32 firstWin = 0;
        uint32 lastWin = 0;
    };

    struct Collection
    {
        uint32 account = 0;
        std::vector<OwnedPet> pets;
        std::array<uint32, PetBattle::TEAM_SIZE> team{};
        std::unordered_map<uint32, TrainerRecord> trainers;
        OwnedPet* Find(uint32 petId);
        OwnedPet const* Find(uint32 petId) const;
        bool HasSpecies(uint32 species) const;
    };

    namespace Pets
    {
        void InitIds();
        void OnLogin(Player* player);
        void OnLogout(Player* player);
        void OnLearnSpell(Player* player, uint32 spellId);
        Collection* Get(Player* player); // nur im Thread des Spielers verwenden
        OwnedPet* Add(Player* player, uint32 species, uint8 level, uint8 quality, uint8 breed, bool announce);
        bool SetTeamSlot(Player* player, uint8 slot, uint32 petId, std::string* error);
        bool SetChoice(Player* player, uint32 petId, uint8 bits);
        void SavePet(uint32 account, OwnedPet const& pet);
        void SaveTeam(Collection const& c);
        void SaveTrainer(uint32 account, uint32 trainer, TrainerRecord const& rec);
        uint32 XpForLevel(uint8 level);
        // gibt neue Stufe zurück
        uint8 GiveXp(Player* player, OwnedPet& pet, uint32 xp);
        std::string DisplayName(OwnedPet const& pet, Data const& data);
    }

    // ---- Kampfsitzungen --------------------------------------------------------------------
    namespace Battles
    {
        bool StartTrainerBattle(Player* player, Creature* trainer, uint32 trainerEntry, std::string* error);
        bool IsInBattle(Player* player);
        bool IsTrainerBusy(ObjectGuid trainer);
        void SubmitInput(Player* player, PetBattle::Action action, uint32 round);
        void Forfeit(Player* player);
        void Abort(Player* player, char const* reason);
        void Update(Player* player, uint32 diff);
        void SendSync(Player* player);
        std::string Describe(Player* player);
        std::size_t Count();
    }

    // ---- Addon-Protokoll -------------------------------------------------------------------
    namespace Proto
    {
        void Send(Player* player, std::string const& payload);
        void SendDefinitions(Player* player);
        void SendJournal(Player* player);
        void Dispatch(Player* player, std::string_view msg);
        bool HasAddon(Player* player);
        void ForgetAddon(Player* player);
        std::string Clean(std::string const& text); // Trennzeichen aus Texten entfernen
    }

    bool IsBot(Player* player);
    void SysMessage(Player* player, std::string const& text);
}

#endif
