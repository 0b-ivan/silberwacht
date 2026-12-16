/*
 * mod-sw-petbattle – account-weite Sammlung der Kampfhaustiere.
 *
 * Die Sammlung eines Accounts liegt im Speicher, solange ein Charakter des Accounts online ist
 * (ein Account hat höchstens eine Sitzung). Änderungen gehen sofort asynchron in die DB.
 */

#include "PetBattle.h"

#include "Chat.h"
#include "DatabaseEnv.h"
#include "GameTime.h"
#include "Log.h"
#include "Player.h"
#include "QueryResult.h"
#include "Random.h"
#include "StringFormat.h"
#include "WorldSession.h"

#include <algorithm>
#include <atomic>
#include <mutex>

namespace SwPetBattle
{
    namespace
    {
        std::mutex gLock;
        std::unordered_map<uint32, std::unique_ptr<Collection>> gCollections;
        std::atomic<uint32> gNextId{ 1 };

        uint32 AccountOf(Player* player)
        {
            return player && player->GetSession() ? player->GetSession()->GetAccountId() : 0;
        }

        // freie Teamplätze mit den stärksten Haustieren füllen, die noch nicht im Team sind
        void AutoFillTeam(Collection& c)
        {
            std::vector<OwnedPet const*> sorted;
            for (OwnedPet const& p : c.pets)
                if (std::find(c.team.begin(), c.team.end(), p.id) == c.team.end())
                    sorted.push_back(&p);
            std::sort(sorted.begin(), sorted.end(), [](OwnedPet const* a, OwnedPet const* b) {
                return a->level != b->level ? a->level > b->level : a->id < b->id;
            });
            bool changed = false;
            std::size_t next = 0;
            for (uint32& slot : c.team)
                if (!slot && next < sorted.size())
                {
                    slot = sorted[next++]->id;
                    changed = true;
                }
            if (changed)
                Pets::SaveTeam(c);
        }
    }

    OwnedPet* Collection::Find(uint32 petId)
    {
        for (OwnedPet& p : pets)
            if (p.id == petId)
                return &p;
        return nullptr;
    }

    OwnedPet const* Collection::Find(uint32 petId) const
    {
        for (OwnedPet const& p : pets)
            if (p.id == petId)
                return &p;
        return nullptr;
    }

    bool Collection::HasSpecies(uint32 species) const
    {
        return std::any_of(pets.begin(), pets.end(), [species](OwnedPet const& p) { return p.species == species; });
    }

    bool IsBot(Player* player)
    {
        return !player || !player->GetSession() || player->GetSession()->IsHeadless();
    }

    void SysMessage(Player* player, std::string const& text)
    {
        if (player && player->GetSession())
            ChatHandler(player->GetSession()).SendSysMessage(text);
    }

    namespace Pets
    {
        void InitIds()
        {
            uint32 next = 1;
            if (QueryResult r = CharacterDatabase.Query("SELECT MAX(id) FROM character_battlepet"))
                next = r->Fetch()[0].Get<uint32>() + 1;
            gNextId = std::max<uint32>(next, gNextId.load());
        }

        Collection* Get(Player* player)
        {
            uint32 const account = AccountOf(player);
            std::lock_guard<std::mutex> guard(gLock);
            auto it = gCollections.find(account);
            return it == gCollections.end() ? nullptr : it->second.get();
        }

        void OnLogin(Player* player)
        {
            uint32 const account = AccountOf(player);
            if (!account)
                return;
            auto c = std::make_unique<Collection>();
            c->account = account;

            if (QueryResult r = CharacterDatabase.Query(
                    "SELECT id, species, nickname, level, xp, breed, quality, ability_choice FROM character_battlepet "
                    "WHERE account = {} ORDER BY id", account))
                do
                {
                    Field* f = r->Fetch();
                    OwnedPet p;
                    p.id = f[0].Get<uint32>();
                    p.species = f[1].Get<uint32>();
                    p.nickname = Proto::Clean(f[2].Get<std::string>());
                    p.level = std::clamp<uint8>(f[3].Get<uint8>(), 1, PetBattle::PET_MAX_LEVEL);
                    p.xp = f[4].Get<uint32>();
                    p.breed = f[5].Get<uint8>();
                    p.quality = std::min<uint8>(f[6].Get<uint8>(), 4);
                    p.choice = f[7].Get<uint8>();
                    c->pets.push_back(std::move(p));
                } while (r->NextRow());

            if (QueryResult r = CharacterDatabase.Query(
                    "SELECT slot, pet FROM character_battlepet_team WHERE account = {}", account))
                do
                {
                    Field* f = r->Fetch();
                    uint8 const slot = f[0].Get<uint8>();
                    uint32 const pet = f[1].Get<uint32>();
                    if (slot < c->team.size() && c->Find(pet))
                        c->team[slot] = pet;
                } while (r->NextRow());

            if (QueryResult r = CharacterDatabase.Query(
                    "SELECT trainer, wins, first_win, last_win FROM character_battlepet_trainer WHERE account = {}", account))
                do
                {
                    Field* f = r->Fetch();
                    TrainerRecord rec{ f[1].Get<uint32>(), f[2].Get<uint32>(), f[3].Get<uint32>() };
                    c->trainers[f[0].Get<uint32>()] = rec;
                } while (r->NextRow());

            {
                std::lock_guard<std::mutex> guard(gLock);
                gCollections[account] = std::move(c);
            }

            // bekannte Haustiere werden zu Kampfhaustieren
            if (Cfg().grantFromCompanions)
            {
                DataPtr data = GetData();
                uint32 granted = 0;
                for (auto const& [spell, species] : data->speciesByCompanionSpell)
                {
                    Collection* col = Get(player);
                    if (col && !col->HasSpecies(species) && player->HasSpell(spell))
                        if (Add(player, species, 1, Cfg().startQuality, 0, false))
                            ++granted;
                }
                if (granted)
                    SysMessage(player, Acore::StringFormat(
                        "|cff66ccffHaustierkampf:|r {} deiner Haustiere können jetzt kämpfen. Tippe /haustiere oder sprich mit einem Haustiertrainer.",
                        granted));
            }
            if (Collection* col = Get(player))
                AutoFillTeam(*col);
        }

        void OnLogout(Player* player)
        {
            uint32 const account = AccountOf(player);
            std::lock_guard<std::mutex> guard(gLock);
            gCollections.erase(account);
        }

        void OnLearnSpell(Player* player, uint32 spellId)
        {
            if (!Cfg().grantFromCompanions)
                return;
            DataPtr data = GetData();
            auto it = data->speciesByCompanionSpell.find(spellId);
            if (it == data->speciesByCompanionSpell.end())
                return;
            Collection* c = Get(player);
            if (!c || c->HasSpecies(it->second))
                return;
            Add(player, it->second, 1, Cfg().startQuality, 0, true);
        }

        OwnedPet* Add(Player* player, uint32 species, uint8 level, uint8 quality, uint8 breed, bool announce)
        {
            Collection* c = Get(player);
            DataPtr data = GetData();
            auto sp = data->species.find(species);
            if (!c || sp == data->species.end())
                return nullptr;
            OwnedPet p;
            p.id = gNextId++;
            p.species = species;
            p.level = std::clamp<uint8>(level, 1, PetBattle::PET_MAX_LEVEL);
            p.quality = std::min<uint8>(quality, 4);
            p.breed = breed && data->lib.Breed(breed) ? breed : data->breedIds[urand(0, uint32(data->breedIds.size() - 1))];
            c->pets.push_back(p);
            SavePet(c->account, p);
            AutoFillTeam(*c);
            if (announce)
                SysMessage(player, Acore::StringFormat("|cff66ccffHaustierkampf:|r {} ist jetzt ein Kampfhaustier.",
                                                       sp->second.name));
            if (Proto::HasAddon(player))
                Proto::SendJournal(player);
            return &c->pets.back();
        }

        bool SetTeamSlot(Player* player, uint8 slot, uint32 petId, std::string* error)
        {
            Collection* c = Get(player);
            if (!c || slot >= c->team.size())
                return false;
            if (Battles::IsInBattle(player))
            {
                if (error)
                    *error = "Während eines Kampfes kannst du dein Team nicht ändern.";
                return false;
            }
            if (petId && !c->Find(petId))
            {
                if (error)
                    *error = "Dieses Haustier gehört dir nicht.";
                return false;
            }
            // ein Haustier nur einmal im Team: alten Platz tauschen
            for (uint8 i = 0; i < c->team.size(); ++i)
                if (i != slot && petId && c->team[i] == petId)
                    c->team[i] = c->team[slot];
            c->team[slot] = petId;
            SaveTeam(*c);
            return true;
        }

        bool SetChoice(Player* player, uint32 petId, uint8 bits)
        {
            Collection* c = Get(player);
            OwnedPet* p = c ? c->Find(petId) : nullptr;
            if (!p || Battles::IsInBattle(player))
                return false;
            p->choice = bits & 7;
            SavePet(c->account, *p);
            return true;
        }

        void SavePet(uint32 account, OwnedPet const& pet)
        {
            std::string nick = pet.nickname;
            CharacterDatabase.EscapeString(nick);
            CharacterDatabase.Execute(
                "REPLACE INTO character_battlepet (id, account, species, nickname, level, xp, breed, quality, ability_choice, "
                "flags, created) VALUES ({}, {}, {}, '{}', {}, {}, {}, {}, {}, 0, {})",
                pet.id, account, pet.species, nick, pet.level, pet.xp, pet.breed, pet.quality, pet.choice,
                uint32(GameTime::GetGameTime().count()));
        }

        void SaveTeam(Collection const& c)
        {
            CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
            trans->Append("DELETE FROM character_battlepet_team WHERE account = {}", c.account);
            for (uint8 i = 0; i < c.team.size(); ++i)
                if (c.team[i])
                    trans->Append("INSERT INTO character_battlepet_team (account, slot, pet) VALUES ({}, {}, {})", c.account,
                                  i, c.team[i]);
            CharacterDatabase.CommitTransaction(trans);
        }

        void SaveTrainer(uint32 account, uint32 trainer, TrainerRecord const& rec)
        {
            CharacterDatabase.Execute(
                "REPLACE INTO character_battlepet_trainer (account, trainer, wins, first_win, last_win) VALUES ({}, {}, {}, {}, {})",
                account, trainer, rec.wins, rec.firstWin, rec.lastWin);
        }

        uint32 XpForLevel(uint8 level)
        {
            return 50 + 30u * level;
        }

        uint8 GiveXp(Player* player, OwnedPet& pet, uint32 xp)
        {
            if (pet.level >= PetBattle::PET_MAX_LEVEL || !xp)
                return pet.level;
            pet.xp += xp;
            while (pet.level < PetBattle::PET_MAX_LEVEL && pet.xp >= XpForLevel(pet.level))
            {
                pet.xp -= XpForLevel(pet.level);
                ++pet.level;
            }
            if (pet.level >= PetBattle::PET_MAX_LEVEL)
                pet.xp = 0;
            if (Collection* c = Get(player))
                SavePet(c->account, pet);
            return pet.level;
        }

        std::string DisplayName(OwnedPet const& pet, Data const& data)
        {
            if (!pet.nickname.empty())
                return pet.nickname;
            auto it = data.species.find(pet.species);
            return it == data.species.end() ? "Haustier" : it->second.name;
        }
    }
}
