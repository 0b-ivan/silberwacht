/*
 * mod-sw-petbattle – Konfiguration und Daten aus der Welt-DB.
 */

#include "PetBattle.h"

#include "Config.h"
#include "DatabaseEnv.h"
#include "Log.h"
#include "ObjectMgr.h"
#include "QueryResult.h"
#include "StringFormat.h"

#include <algorithm>
#include <mutex>

namespace SwPetBattle
{
    namespace
    {
        Config gConfig;
        std::mutex gDataLock;
        DataPtr gData = std::make_shared<Data>();

        uint32 Fnv(std::string const& s, uint32 h = 2166136261u)
        {
            for (unsigned char c : s)
            {
                h ^= c;
                h *= 16777619u;
            }
            return h;
        }
    }

    Config const& Cfg() { return gConfig; }

    void LoadConfig()
    {
        Config c;
        c.enable = sConfigMgr->GetOption<bool>("PetBattle.Enable", true);
        c.roundTimeoutMs = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("PetBattle.RoundTimeout", 30), 10, 300) * 1000;
        c.xpRate = std::clamp(sConfigMgr->GetOption<float>("PetBattle.XpRate", 1.0f), 0.0f, 100.0f);
        c.maxDistance = std::clamp(sConfigMgr->GetOption<float>("PetBattle.MaxDistance", 30.0f), 10.0f, 200.0f);
        c.startQuality = uint8(std::min<uint32>(sConfigMgr->GetOption<uint32>("PetBattle.StartQuality", 1), 4));
        c.grantFromCompanions = sConfigMgr->GetOption<bool>("PetBattle.GrantFromCompanions", true);
        c.chatFallback = sConfigMgr->GetOption<bool>("PetBattle.ChatFallback", true);
        c.playbackSpeedPct = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("PetBattle.PlaybackSpeed", 100), 25, 400);
        c.debug = sConfigMgr->GetOption<bool>("PetBattle.Debug", false);
        gConfig = c;
    }

    DataPtr GetData()
    {
        std::lock_guard<std::mutex> guard(gDataLock);
        return gData;
    }

    bool LoadData(std::string* report)
    {
        using namespace PetBattle;
        auto data = std::make_shared<Data>();
        data->lib.SetDefaultFamilyMatrix();
        std::string fingerprint;

        if (QueryResult r = WorldDatabase.Query("SELECT id, name, strong_vs, weak_vs, passive FROM petbattle_family"))
            do
            {
                Field* f = r->Fetch();
                uint8 const id = f[0].Get<uint8>();
                if (id >= FAMILY_COUNT)
                    continue;
                data->familyNames[id] = Proto::Clean(f[1].Get<std::string>());
                data->lib.strong[id] = f[2].Get<uint8>();
                data->lib.weak[id] = f[3].Get<uint8>();
                data->familyPassives[id] = Proto::Clean(f[4].Get<std::string>());
                fingerprint += data->familyNames[id] + data->familyPassives[id];
            } while (r->NextRow());

        if (QueryResult r = WorldDatabase.Query(
                "SELECT id, name, description, icon_spell, duration, max_stacks, flags, mod_damage_done, mod_damage_taken, "
                "mod_healing_taken, mod_speed, mod_accuracy, mod_dodge, mod_crit, tick_type, tick_points, block_count, "
                "shield_points, weather_family, weather_pct, expire_damage FROM petbattle_aura"))
            do
            {
                Field* f = r->Fetch();
                AuraDef a;
                a.id = f[0].Get<uint32>();
                a.duration = f[4].Get<uint8>();
                a.maxStacks = f[5].Get<uint8>();
                a.flags = f[6].Get<uint32>();
                a.modDamageDone = f[7].Get<int16>();
                a.modDamageTaken = f[8].Get<int16>();
                a.modHealingTaken = f[9].Get<int16>();
                a.modSpeed = f[10].Get<int16>();
                a.modAccuracy = f[11].Get<int16>();
                a.modDodge = f[12].Get<int16>();
                a.modCrit = f[13].Get<int16>();
                a.tick = TickType(f[14].Get<uint8>());
                a.tickPoints = f[15].Get<int32>();
                a.blockCount = f[16].Get<uint8>();
                a.shieldPoints = f[17].Get<int32>();
                a.weatherFamily = Family(f[18].Get<uint8>());
                a.weatherPct = f[19].Get<int16>();
                a.expireDamage = f[20].Get<int32>();
                data->lib.auras[a.id] = a;

                AuraInfo info;
                info.id = a.id;
                info.name = Proto::Clean(f[1].Get<std::string>());
                info.description = Proto::Clean(f[2].Get<std::string>());
                info.iconSpell = f[3].Get<uint32>();
                fingerprint += info.name + info.description + std::to_string(info.iconSpell);
                data->auras[a.id] = std::move(info);
            } while (r->NextRow());

        if (QueryResult r = WorldDatabase.Query(
                "SELECT id, name, family, cooldown, priority, visual_spell, description FROM petbattle_ability"))
            do
            {
                Field* f = r->Fetch();
                AbilityDef a;
                a.id = f[0].Get<uint32>();
                a.family = Family(std::min<uint8>(f[2].Get<uint8>(), FAMILY_COUNT - 1));
                a.cooldown = f[3].Get<uint8>();
                a.priority = f[4].Get<uint8>() != 0;
                data->lib.abilities[a.id] = a;

                AbilityInfo info;
                info.id = a.id;
                info.name = Proto::Clean(f[1].Get<std::string>());
                info.family = a.family;
                info.cooldown = a.cooldown;
                info.priority = a.priority;
                info.visualSpell = f[5].Get<uint32>();
                info.description = Proto::Clean(f[6].Get<std::string>());
                data->abilities[a.id] = std::move(info);
            } while (r->NextRow());

        uint32 effects = 0;
        if (QueryResult r = WorldDatabase.Query(
                "SELECT ability, turn, idx, type, target, points, accuracy, chance, aura, duration, cond_type, cond_value, "
                "hits, flags FROM petbattle_ability_effect ORDER BY ability, turn, idx"))
            do
            {
                Field* f = r->Fetch();
                auto it = data->lib.abilities.find(f[0].Get<uint32>());
                if (it == data->lib.abilities.end())
                    continue;
                uint8 const turn = f[1].Get<uint8>();
                if (turn > 9)
                    continue;
                if (it->second.turns.size() <= turn)
                    it->second.turns.resize(turn + 1);
                EffectDef e;
                e.type = EffectType(f[3].Get<uint8>());
                e.target = Target(f[4].Get<uint8>());
                e.points = f[5].Get<int32>();
                e.accuracy = f[6].Get<uint8>();
                e.chance = f[7].Get<uint8>();
                e.auraId = f[8].Get<uint32>();
                e.duration = f[9].Get<uint8>();
                e.cond = PetBattle::Condition(f[10].Get<uint8>());
                e.condValue = f[11].Get<int32>();
                e.hits = f[12].Get<uint8>();
                e.flags = f[13].Get<uint8>();
                it->second.turns[turn].push_back(e);
                ++effects;
            } while (r->NextRow());

        // Werte für die Beschreibungen (das Addon skaliert sie mit der Kraft des Haustiers)
        for (auto& [id, info] : data->abilities)
        {
            AbilityDef const& def = data->lib.abilities[id];
            std::string values, ticks;
            bool first = true;
            for (auto const& turn : def.turns)
                for (EffectDef const& e : turn)
                {
                    if (first)
                    {
                        info.selfTarget = e.target == Target::Self || e.target == Target::OwnTeam ||
                                          e.type == EffectType::SetWeather;
                        first = false;
                    }
                    std::string v = "0r";
                    if (e.type == EffectType::Damage || e.type == EffectType::Heal || e.type == EffectType::DamageExecute)
                        v = std::to_string(e.points) + "s";
                    else if (e.type == EffectType::DamagePct || e.type == EffectType::HealPct ||
                             e.type == EffectType::SelfDamagePct)
                        v = std::to_string(e.points) + "r";
                    std::string t = "0r";
                    if (AuraDef const* a = data->lib.Aura(e.auraId))
                    {
                        if (a->tick == TickType::Damage || a->tick == TickType::Heal)
                            t = std::to_string(a->tickPoints) + "s";
                        else if (a->tick == TickType::DamagePct || a->tick == TickType::HealPct)
                            t = std::to_string(a->tickPoints) + "r";
                        else if (a->shieldPoints)
                            t = std::to_string(a->shieldPoints) + "s";
                        else if (a->expireDamage)
                            t = std::to_string(a->expireDamage) + "s";
                    }
                    values += (values.empty() ? "" : ",") + v;
                    ticks += (ticks.empty() ? "" : ",") + t;
                }
            info.values = values;
            info.tickValues = ticks;
            fingerprint += info.name + info.description + values + ticks + std::to_string(info.visualSpell) +
                           std::to_string(info.cooldown);
        }

        if (QueryResult r = WorldDatabase.Query(
                "SELECT id, creature_entry, companion_spell, name, family, base_health, base_power, base_speed, ability1, "
                "ability2, ability3, ability4, ability5, ability6 FROM petbattle_species"))
            do
            {
                Field* f = r->Fetch();
                SpeciesDef s;
                s.id = f[0].Get<uint32>();
                s.family = Family(std::min<uint8>(f[4].Get<uint8>(), FAMILY_COUNT - 1));
                s.baseHealth = f[5].Get<float>();
                s.basePower = f[6].Get<float>();
                s.baseSpeed = f[7].Get<float>();
                for (uint8 i = 0; i < 6; ++i)
                {
                    s.abilities[i] = f[8 + i].Get<uint32>();
                    if (s.abilities[i] && !data->lib.Ability(s.abilities[i]))
                        s.abilities[i] = 0;
                }
                uint32 const entry = f[1].Get<uint32>();
                if (!sObjectMgr->GetCreatureTemplate(entry))
                    continue;
                data->lib.species[s.id] = s;

                SpeciesInfo info;
                info.id = s.id;
                info.creatureEntry = entry;
                info.companionSpell = f[2].Get<uint32>();
                info.name = Proto::Clean(f[3].Get<std::string>());
                info.family = s.family;
                if (info.companionSpell)
                    data->speciesByCompanionSpell.emplace(info.companionSpell, s.id);
                data->species[s.id] = std::move(info);
            } while (r->NextRow());

        if (QueryResult r = WorldDatabase.Query("SELECT id, name, health, power, speed FROM petbattle_breed"))
            do
            {
                Field* f = r->Fetch();
                BreedDef b;
                b.id = f[0].Get<uint8>();
                b.health = f[2].Get<float>();
                b.power = f[3].Get<float>();
                b.speed = f[4].Get<float>();
                data->lib.breeds[b.id] = b;
                data->breedNames[b.id] = Proto::Clean(f[1].Get<std::string>());
                data->breedIds.push_back(b.id);
            } while (r->NextRow());
        if (data->breedIds.empty())
        {
            data->lib.breeds[3] = BreedDef{ 3, 0.5f, 0.5f, 0.5f };
            data->breedNames[3] = "Ausgewogen";
            data->breedIds.push_back(3);
        }

        if (QueryResult r = WorldDatabase.Query(
                "SELECT entry, greeting, victory, reward_money, reward_item, reward_item_count, repeat_money_pct "
                "FROM petbattle_trainer"))
            do
            {
                Field* f = r->Fetch();
                TrainerInfo t;
                t.entry = f[0].Get<uint32>();
                t.greeting = f[1].Get<std::string>();
                t.victory = f[2].Get<std::string>();
                t.rewardMoney = f[3].Get<uint32>();
                t.rewardItem = f[4].Get<uint32>();
                t.rewardItemCount = std::max<uint32>(1, f[5].Get<uint32>());
                t.repeatMoneyPct = f[6].Get<uint8>();
                if (t.rewardItem && !sObjectMgr->GetItemTemplate(t.rewardItem))
                    t.rewardItem = 0;
                data->trainers[t.entry] = std::move(t);
            } while (r->NextRow());

        if (QueryResult r = WorldDatabase.Query(
                "SELECT entry, slot, species, level, quality, breed, ability_choice FROM petbattle_trainer_pet ORDER BY entry, slot"))
            do
            {
                Field* f = r->Fetch();
                auto it = data->trainers.find(f[0].Get<uint32>());
                if (it == data->trainers.end() || it->second.team.size() >= TEAM_SIZE)
                    continue;
                TrainerPet p;
                p.species = f[2].Get<uint32>();
                p.level = std::clamp<uint8>(f[3].Get<uint8>(), 1, PET_MAX_LEVEL);
                p.quality = std::min<uint8>(f[4].Get<uint8>(), 4);
                p.breed = f[5].Get<uint8>();
                p.choice = f[6].Get<uint8>();
                if (data->lib.Species(p.species))
                    it->second.team.push_back(p);
            } while (r->NextRow());

        for (auto const& [id, s] : data->species)
            fingerprint += std::to_string(id) + s.name;
        data->version = Fnv(fingerprint) & 0x7FFFFFFF;

        std::string const summary = Acore::StringFormat(
            "mod-sw-petbattle: {} Arten, {} Fähigkeiten ({} Effekte), {} Auren, {} Trainer, {} Zuchtvarianten",
            data->species.size(), data->abilities.size(), effects, data->auras.size(), data->trainers.size(),
            data->breedIds.size());
        LOG_INFO("module", "{}", summary);
        if (report)
            *report = summary;

        bool const ok = !data->species.empty() && !data->abilities.empty();
        {
            std::lock_guard<std::mutex> guard(gDataLock);
            gData = data;
        }
        return ok;
    }
}
