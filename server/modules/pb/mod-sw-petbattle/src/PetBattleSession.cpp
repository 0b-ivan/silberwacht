/*
 * mod-sw-petbattle – Kampfsitzungen in der Welt.
 *
 * Eine Sitzung gehört genau einem Spieler und wird nur in dessen Update (Map-Thread) bewegt.
 * Eingaben aus dem Addon (Welt-Thread, während die Maps ruhen) werden nur vorgemerkt.
 * Ablauf: Intro → Eingabe → Auflösen → Wiedergabe (Ereignisse mit Pausen, Optik an den
 * Kreaturen) → Eingabe … → Ende (Belohnungen, Aufräumen).
 */

#include "PetBattle.h"

#include "Creature.h"
#include "DatabaseEnv.h"
#include "GameTime.h"
#include "Item.h"
#include "Log.h"
#include "Mail.h"
#include "Map.h"
#include "MotionMaster.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Opcodes.h"
#include "Player.h"
#include "Random.h"
#include "Spell.h"
#include "SpellInfo.h"
#include "SpellMgr.h"
#include "StringFormat.h"
#include "TemporarySummon.h"
#include "WorldPacket.h"
#include "WorldSession.h"

#include <atomic>
#include <cmath>
#include <deque>
#include <mutex>
#include <unordered_set>

namespace SwPetBattle
{
    namespace
    {
        using namespace PetBattle;

        enum class Phase : uint8
        {
            Intro,
            Input,
            Playback,
        };

        enum Result : uint8
        {
            RESULT_WIN = 0,
            RESULT_LOSS = 1,
            RESULT_DRAW = 2,
            RESULT_ABORT = 3,
        };

        struct Step
        {
            uint32 delay = 0;
            Event ev;
        };

        struct Session
        {
            uint32 id = 0;
            ObjectGuid player;
            uint32 account = 0;
            ObjectGuid npc;
            uint32 trainerEntry = 0;
            std::string opponentName;
            DataPtr data;
            std::unique_ptr<Battle> battle;
            std::mt19937 rng;
            std::array<ObjectGuid, 2> creatures;
            std::array<uint8, 2> creatureSlot{ 255, 255 };
            std::array<Position, 2> spots;
            Position center;
            uint32 mapId = 0;
            std::array<std::array<int32, TEAM_SIZE>, 2> shownHp{};
            std::array<std::array<std::string, TEAM_SIZE>, 2> names;
            Phase phase = Phase::Intro;
            int32 timer = 1200;
            std::deque<Step> playback;
            bool hasInput = false;
            Action input;
            int32 inputTimeLeft = 0;
            uint32 inputSeq = 0;
            bool forfeit = false;
        };

        std::mutex gLock;
        std::unordered_map<ObjectGuid, std::unique_ptr<Session>> gSessions;
        std::unordered_set<ObjectGuid> gBusyTrainers;
        std::atomic<std::size_t> gCount{ 0 };
        uint32 gNextId = 1;

        Session* Find(Player* player)
        {
            if (!gCount.load() || !player)
                return nullptr;
            std::lock_guard<std::mutex> guard(gLock);
            auto it = gSessions.find(player->GetGUID());
            return it == gSessions.end() ? nullptr : it->second.get();
        }

        Creature* GetCreature(Player* player, ObjectGuid guid)
        {
            return guid ? ObjectAccessor::GetCreature(*player, guid) : nullptr;
        }

        // Optik eines Zaubers abspielen, ohne ihn zu wirken (kein Effekt auf dem Server)
        void SendVisual(Unit* caster, Unit* target, uint32 spellId)
        {
            if (!caster || !target || !spellId)
                return;
            SpellInfo const* info = sSpellMgr->GetSpellInfo(spellId);
            if (!info || info->HasAttribute(SPELL_ATTR0_USES_RANGED_SLOT))
                return;
            WorldPacket data(SMSG_SPELL_GO, 60);
            data << caster->GetPackGUID();
            data << caster->GetPackGUID();
            data << uint8(0);
            data << uint32(spellId);
            data << uint32(CAST_FLAG_UNKNOWN_9 | CAST_FLAG_NO_GCD);
            data << uint32(GameTime::GetGameTimeMS().count());
            data << uint8(1);
            data << target->GetGUID();
            data << uint8(0);
            data << uint32(TARGET_FLAG_UNIT);
            data << target->GetPackGUID();
            caster->SendMessageToSet(&data, true);
        }

        void Despawn(Player* player, ObjectGuid& guid)
        {
            if (Creature* c = GetCreature(player, guid))
                c->DespawnOrUnsummon();
            guid.Clear();
        }

        void SpawnPet(Player* player, Session& s, uint8 side, uint8 slot)
        {
            Despawn(player, s.creatures[side]);
            TeamState const& team = s.battle->Team(side);
            if (slot >= team.pets.size())
                return;
            PetState const& pet = team.pets[slot];
            auto sp = s.data->species.find(pet.setup.speciesId);
            if (sp == s.data->species.end())
                return;
            Position pos = s.spots[side];
            pos.SetOrientation(pos.GetAbsoluteAngle(&s.spots[side ^ 1]));
            // Zeitlimit als Sicherheitsnetz, falls der Spieler die Karte verlässt (sonst räumt das Modul selbst auf)
            TempSummon* c = player->SummonCreature(sp->second.creatureEntry, pos, TEMPSUMMON_TIMED_DESPAWN, 60 * MINUTE * IN_MILLISECONDS);
            if (!c)
                return;
            c->SetReactState(REACT_PASSIVE);
            c->SetFaction(35);
            c->ReplaceAllNpcFlags(UNIT_NPC_FLAG_NONE);
            c->SetImmuneToAll(true);
            c->SetUnitFlag(UNIT_FLAG_NON_ATTACKABLE);
            c->SetLevel(pet.setup.level);
            c->SetMaxHealth(uint32(pet.maxHealth));
            c->SetHealth(uint32(std::max(1, s.shownHp[side][slot])));
            c->GetMotionMaster()->Clear();
            c->GetMotionMaster()->MoveIdle();
            c->StopMoving();
            c->SetFacingTo(pos.GetOrientation());
            if (s.shownHp[side][slot] <= 0)
                c->SetStandState(UNIT_STAND_STATE_DEAD);
            s.creatures[side] = c->GetGUID();
            s.creatureSlot[side] = slot;
        }

        std::string PetLine(Session const& s, uint8 side, uint8 slot)
        {
            PetState const& p = s.battle->Team(side).pets[slot];
            std::string abilities;
            for (uint8 i = 0; i < 3; ++i)
                abilities += (i ? "~" : "") + std::to_string(p.abilities[i]);
            auto sp = s.data->species.find(p.setup.speciesId);
            return Acore::StringFormat("P^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}^{}", side, slot, p.setup.speciesId,
                                       s.names[side][slot], uint32(p.family), p.setup.level, p.setup.quality, p.health,
                                       p.maxHealth, p.power, p.speed,
                                       sp == s.data->species.end() ? 0 : sp->second.companionSpell,
                                       sp == s.data->species.end() ? 0 : sp->second.creatureEntry, abilities,
                                       p.setup.externalId);
        }

        int32 EffectiveSpeedPublic(Session const& s, PetState const& p);

        void SendState(Player* player, Session const& s)
        {
            if (!Proto::HasAddon(player))
                return;
            for (uint8 side = 0; side < 2; ++side)
            {
                TeamState const& team = s.battle->Team(side);
                for (uint8 slot = 0; slot < team.pets.size(); ++slot)
                {
                    PetState const& p = team.pets[slot];
                    std::string auras;
                    for (AuraState const& a : p.auras)
                        auras += (auras.empty() ? "" : ",") +
                                 Acore::StringFormat("{}:{}:{}", a.auraId, a.remaining, a.stacks);
                    Proto::Send(player, Acore::StringFormat("U^{}^{}^{}^{}^{}~{}~{}^{}^{}^{}", side, slot, p.health,
                                                            p.maxHealth, p.cooldowns[0], p.cooldowns[1], p.cooldowns[2],
                                                            auras, team.active, EffectiveSpeedPublic(s, p)));
                }
            }
            Proto::Send(player, Acore::StringFormat("W^{}^{}^{}", s.battle->WeatherAura(), s.battle->WeatherRemaining(),
                                                    s.battle->Round()));
        }

        void SendStart(Player* player, Session const& s)
        {
            if (!Proto::HasAddon(player))
                return;
            Proto::Send(player, Acore::StringFormat("B^{}^{}^{}", s.id, Proto::Clean(s.opponentName), s.battle->Round()));
            for (uint8 side = 0; side < 2; ++side)
                for (uint8 slot = 0; slot < s.battle->Team(side).pets.size(); ++slot)
                    Proto::Send(player, PetLine(s, side, slot));
            SendState(player, s);
        }

        std::string AbilityName(Session const& s, uint32 id)
        {
            auto it = s.data->abilities.find(id);
            return it == s.data->abilities.end() ? "?" : it->second.name;
        }

        std::string AuraName(Session const& s, uint32 id)
        {
            auto it = s.data->auras.find(id);
            return it == s.data->auras.end() ? "?" : it->second.name;
        }

        std::string Who(Session const& s, uint8 side, uint8 slot)
        {
            if (slot >= TEAM_SIZE)
                return "?";
            return (side == 0 ? "|cff88ff88" : "|cffff8888") + s.names[side][slot] + "|r";
        }

        void ChatEvent(Player* player, Session const& s, Event const& e)
        {
            std::string text;
            switch (e.type)
            {
                case EventType::RoundStart:
                    text = Acore::StringFormat("|cffffd100— Runde {} —|r", e.value);
                    break;
                case EventType::AbilityUsed:
                    text = Acore::StringFormat("{} nutzt {}.", Who(s, e.side, e.slot), AbilityName(s, e.id));
                    break;
                case EventType::Damage:
                    text = Acore::StringFormat("   {} erleidet {} Schaden{}{}{}.", Who(s, e.side, e.slot), e.value,
                                               e.flags & HIT_CRIT ? " (kritisch)" : "",
                                               e.flags & HIT_STRONG ? " – sehr effektiv" : "",
                                               e.flags & HIT_WEAK ? " – wenig effektiv" : "");
                    break;
                case EventType::Heal:
                    text = Acore::StringFormat("   {} heilt {}.", Who(s, e.side, e.slot), e.value);
                    break;
                case EventType::Miss:
                    text = Acore::StringFormat("   Verfehlt ({}).", Who(s, e.side, e.slot));
                    break;
                case EventType::AuraApplied:
                    text = Acore::StringFormat("   {}: {}.", Who(s, e.side, e.slot), AuraName(s, e.id));
                    break;
                case EventType::Death:
                    text = Acore::StringFormat("{} ist besiegt!", Who(s, e.side, e.slot));
                    break;
                case EventType::Revive:
                    text = Acore::StringFormat("{} steht wieder auf!", Who(s, e.side, e.slot));
                    break;
                case EventType::Swap:
                    text = Acore::StringFormat("{} kommt in den Kampf.", Who(s, e.side, e.slot));
                    break;
                case EventType::Weather:
                    text = e.id ? Acore::StringFormat("Wetter: {}.", AuraName(s, e.id)) : "Das Wetter klart auf.";
                    break;
                case EventType::Stunned:
                    text = Acore::StringFormat("{} ist betäubt.", Who(s, e.side, e.slot));
                    break;
                case EventType::Blocked:
                    text = Acore::StringFormat("   {} wehrt den Angriff ab.", Who(s, e.side, e.slot));
                    break;
                default:
                    return;
            }
            SysMessage(player, text);
        }

        uint32 Scale(Session const& s, uint32 ms)
        {
            (void)s;
            return ms * 100 / std::max<uint32>(1, Cfg().playbackSpeedPct);
        }

        void BuildPlayback(Session& s)
        {
            EventType prev = EventType::RoundStart;
            for (Event const& e : s.battle->Events())
            {
                uint32 delay = 200;
                switch (e.type)
                {
                    case EventType::RoundStart: delay = 0; break;
                    case EventType::AbilityUsed: delay = 600; break;
                    case EventType::Damage:
                    case EventType::Heal:
                    case EventType::Miss:
                    case EventType::Blocked:
                    case EventType::Absorbed:
                    case EventType::Dodge:
                        delay = prev == EventType::AbilityUsed ? 750 : ((e.flags & HIT_TICK) ? 450 : 250);
                        break;
                    case EventType::Death: delay = 500; break;
                    case EventType::Revive: delay = 500; break;
                    case EventType::Swap: delay = 700; break;
                    case EventType::Weather: delay = 300; break;
                    case EventType::Stunned: delay = 500; break;
                    case EventType::BattleEnd: delay = 900; break;
                    default: delay = 200; break;
                }
                s.playback.push_back({ Scale(s, delay), e });
                prev = e.type;
            }
        }

        void PlayStep(Player* player, Session& s, Event const& e)
        {
            if (Proto::HasAddon(player))
                Proto::Send(player, Acore::StringFormat("E^{}^{}^{}^{}^{}^{}^{}^{}", uint32(e.type), e.side, e.slot,
                                                        e.value, e.id, e.flags, e.targetSide, e.targetSlot));
            else if (Cfg().chatFallback)
                ChatEvent(player, s, e);

            auto creatureFor = [&](uint8 side, uint8 slot) -> Creature* {
                if (side > 1 || s.creatureSlot[side] != slot)
                    return nullptr;
                return GetCreature(player, s.creatures[side]);
            };
            auto setHp = [&](uint8 side, uint8 slot, int32 hp) {
                if (side > 1 || slot >= TEAM_SIZE)
                    return;
                s.shownHp[side][slot] = hp;
                if (Creature* c = creatureFor(side, slot))
                    c->SetHealth(uint32(std::max(1, hp)));
            };

            switch (e.type)
            {
                case EventType::AbilityUsed:
                {
                    Creature* caster = creatureFor(e.side, e.slot);
                    auto ab = s.data->abilities.find(e.id);
                    if (caster && ab != s.data->abilities.end())
                    {
                        Creature* target = ab->second.selfTarget ? caster : creatureFor(e.targetSide, e.targetSlot);
                        SendVisual(caster, target ? target : caster, ab->second.visualSpell);
                        caster->HandleEmoteCommand(ab->second.selfTarget ? EMOTE_ONESHOT_SPELL_CAST
                                                                         : EMOTE_ONESHOT_ATTACK_UNARMED);
                    }
                    break;
                }
                case EventType::Damage:
                    if (e.slot < TEAM_SIZE)
                    {
                        setHp(e.side, e.slot, s.shownHp[e.side][e.slot] - e.value);
                        if (Creature* c = creatureFor(e.side, e.slot))
                            c->HandleEmoteCommand(EMOTE_ONESHOT_WOUND);
                    }
                    break;
                case EventType::Heal:
                    if (e.slot < TEAM_SIZE)
                        setHp(e.side, e.slot, s.shownHp[e.side][e.slot] + e.value);
                    break;
                case EventType::Revive:
                    setHp(e.side, e.slot, e.value);
                    if (Creature* c = creatureFor(e.side, e.slot))
                        c->SetStandState(UNIT_STAND_STATE_STAND);
                    break;
                case EventType::Death:
                    setHp(e.side, e.slot, 0);
                    if (Creature* c = creatureFor(e.side, e.slot))
                        c->SetStandState(UNIT_STAND_STATE_DEAD);
                    break;
                case EventType::Swap:
                    if (e.side <= 1)
                        SpawnPet(player, s, e.side, e.slot);
                    break;
                default:
                    break;
            }
        }

        void SendInputPrompt(Player* player, Session& s)
        {
            Battle const& b = *s.battle;
            uint8 mode = 0;
            if (b.Team(0).mustSwap)
                mode = 1;
            else if (b.Team(1).mustSwap)
                mode = 2;
            else if (!b.NeedsAction(0))
                mode = 3; // mehrrundige Fähigkeit läuft
            if (Proto::HasAddon(player))
            {
                Proto::Send(player, Acore::StringFormat("I^{}^{}^{}^{}^{}", s.inputSeq, mode, s.inputTimeLeft / 1000,
                                                        b.Team(0).active, b.Team(1).active));
                return;
            }
            if (!Cfg().chatFallback || mode >= 2)
                return;
            TeamState const& team = b.Team(0);
            if (mode == 1)
            {
                std::string options;
                for (uint8 i = 0; i < team.pets.size(); ++i)
                    if (b.CanSwapTo(0, i))
                        options += Acore::StringFormat(" {}) {} ({}/{})", i + 1, s.names[0][i], team.pets[i].health,
                                                       team.pets[i].maxHealth);
                SysMessage(player, "|cffffd100Wähle dein nächstes Haustier:|r" + options + " – .petbattle swap <Nr>");
                return;
            }
            PetState const& p = team.Active();
            PetState const& enemy = b.Team(1).Active();
            std::string line = Acore::StringFormat("|cffffd100{} ({}/{}) gegen {} ({}/{}):|r", s.names[0][team.active],
                                                   p.health, p.maxHealth, s.names[1][b.Team(1).active], enemy.health,
                                                   enemy.maxHealth);
            for (uint8 i = 0; i < 3; ++i)
            {
                if (!p.abilities[i])
                    continue;
                line += Acore::StringFormat(" {}) {}", i + 1, AbilityName(s, p.abilities[i]));
                if (p.cooldowns[i])
                    line += Acore::StringFormat(" [{}]", p.cooldowns[i]);
            }
            SysMessage(player, line);
            SysMessage(player, ".petbattle use <1-3> | swap <1-3> | pass | forfeit");
        }

        void BeginInput(Player* player, Session& s)
        {
            s.phase = Phase::Input;
            s.hasInput = false;
            ++s.inputSeq;
            s.inputTimeLeft = int32(Cfg().roundTimeoutMs);
            SendInputPrompt(player, s);
        }

        void RemoveSession(Player* player, Session& s)
        {
            Despawn(player, s.creatures[0]);
            Despawn(player, s.creatures[1]);
            player->SetControlled(false, UNIT_STATE_ROOT);
            std::lock_guard<std::mutex> guard(gLock);
            gBusyTrainers.erase(s.npc);
            gSessions.erase(player->GetGUID());
            gCount = gSessions.size();
        }

        void GiveItem(Player* player, uint32 itemId, uint32 count, uint32 senderEntry)
        {
            ItemPosCountVec dest;
            if (player->CanStoreNewItem(NULL_BAG, NULL_SLOT, dest, itemId, count) == EQUIP_ERR_OK)
            {
                if (Item* item = player->StoreNewItem(dest, itemId, true))
                    player->SendNewItem(item, count, true, false);
                return;
            }
            CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
            MailDraft draft("Belohnung: Haustierkampf", "Eure Taschen waren voll – hier ist Eure Belohnung.");
            if (Item* item = Item::CreateItem(itemId, count, player))
            {
                item->SaveToDB(trans);
                draft.AddItem(item);
            }
            draft.SendMailTo(trans, MailReceiver(player), MailSender(MAIL_CREATURE, senderEntry));
            CharacterDatabase.CommitTransaction(trans);
            SysMessage(player, "|cff66ccffHaustierkampf:|r Deine Taschen sind voll – die Belohnung kommt per Post.");
        }

        std::string ReplaceName(std::string text, Player* player)
        {
            std::size_t pos;
            while ((pos = text.find("$N")) != std::string::npos)
                text.replace(pos, 2, player->GetName());
            while ((pos = text.find("$n")) != std::string::npos)
                text.replace(pos, 2, player->GetName());
            return text;
        }

        void EndBattle(Player* player, Session& s, Result result, char const* reason)
        {
            DataPtr data = s.data;
            Creature* npc = GetCreature(player, s.npc);
            uint32 money = 0, item = 0, itemCount = 0;
            std::string xpList;

            Collection* c = Pets::Get(player);
            if (result == RESULT_WIN && c)
            {
                // Erfahrung für alle beteiligten Haustiere
                TeamState const& enemy = s.battle->Team(1);
                float enemyLevel = 0.0f;
                for (PetState const& p : enemy.pets)
                    enemyLevel += p.setup.level;
                enemyLevel /= std::max<std::size_t>(1, enemy.pets.size());
                for (PetState const& p : s.battle->Team(0).pets)
                {
                    OwnedPet* owned = c->Find(uint32(p.setup.externalId));
                    if (!owned || !p.participated)
                        continue;
                    float const diff = enemyLevel - owned->level;
                    float const mod = std::clamp(1.0f + 0.1f * diff, 0.4f, 2.0f);
                    uint32 const xp = uint32(std::lround((enemyLevel + 9.0f) * 4.0f * mod * Cfg().xpRate));
                    uint8 const oldLevel = owned->level;
                    uint8 const newLevel = Pets::GiveXp(player, *owned, xp);
                    xpList += (xpList.empty() ? "" : ",") +
                              Acore::StringFormat("{}:{}:{}:{}:{}:{}", owned->id, owned->species, oldLevel, newLevel, xp,
                                                  newLevel >= PET_MAX_LEVEL ? 0 : Pets::XpForLevel(newLevel));
                    if (newLevel > oldLevel)
                        SysMessage(player, Acore::StringFormat("|cff66ccffHaustierkampf:|r {} erreicht Stufe {}!",
                                                               Pets::DisplayName(*owned, *data), newLevel));
                }

                if (s.trainerEntry)
                    if (auto t = data->trainers.find(s.trainerEntry); t != data->trainers.end())
                    {
                        TrainerRecord& rec = c->trainers[s.trainerEntry];
                        bool const first = rec.firstWin == 0;
                        uint32 const now = uint32(GameTime::GetGameTime().count());
                        ++rec.wins;
                        if (first)
                            rec.firstWin = now;
                        rec.lastWin = now;
                        Pets::SaveTrainer(c->account, s.trainerEntry, rec);
                        money = first ? t->second.rewardMoney : t->second.rewardMoney * t->second.repeatMoneyPct / 100;
                        if (money)
                            player->ModifyMoney(int32(money));
                        if (first && t->second.rewardItem)
                        {
                            item = t->second.rewardItem;
                            itemCount = t->second.rewardItemCount;
                            GiveItem(player, item, itemCount, s.trainerEntry);
                        }
                        if (npc && !t->second.victory.empty())
                            npc->Whisper(ReplaceName(t->second.victory, player), LANG_UNIVERSAL, player);
                    }
            }
            else if (result == RESULT_LOSS && npc)
                npc->Whisper(ReplaceName("Nicht schlecht, $N. Trainiere deine Haustiere und komm wieder!", player),
                             LANG_UNIVERSAL, player);

            if (Proto::HasAddon(player))
                Proto::Send(player, Acore::StringFormat("X^{}^{}^{}^{}^{}", uint32(result), money, item, xpList,
                                                        reason ? reason : ""));
            static char const* RESULT_TEXT[] = { "Sieg!", "Niederlage.", "Unentschieden.", "Kampf abgebrochen." };
            std::string summary = Acore::StringFormat("|cff66ccffHaustierkampf:|r {}", RESULT_TEXT[result]);
            if (reason && *reason)
                summary += Acore::StringFormat(" ({})", reason);
            if (money)
                summary += Acore::StringFormat(" Belohnung: {}g {}s {}k.", money / 10000, (money / 100) % 100, money % 100);
            SysMessage(player, summary);

            if (Cfg().debug)
                LOG_INFO("module", "mod-sw-petbattle: Kampf {} von {} endet mit {} nach {} Runden", s.id,
                         player->GetName(), uint32(result), s.battle->Round());

            RemoveSession(player, s);
            if (Proto::HasAddon(player))
                Proto::SendJournal(player);
        }

        int32 EffectiveSpeedPublic(Session const& s, PetState const& p)
        {
            return s.battle->EffectiveSpeed(p);
        }

        char const* CheckAbort(Player* player, Session const& s)
        {
            if (!player->IsAlive())
                return "du bist gestorben";
            if (player->IsInCombat())
                return "du wurdest angegriffen";
            if (player->GetMapId() != s.mapId || player->GetExactDist2d(s.center.GetPositionX(), s.center.GetPositionY()) >
                                                     Cfg().maxDistance)
                return "du hast dich zu weit entfernt";
            if (s.npc)
            {
                Creature* npc = GetCreature(player, s.npc);
                if (!npc || !npc->IsAlive())
                    return "der Trainer ist fort";
            }
            return nullptr;
        }
    }

    namespace Battles
    {
        std::size_t Count() { return gCount.load(); }

        bool IsInBattle(Player* player) { return Find(player) != nullptr; }

        bool IsTrainerBusy(ObjectGuid trainer)
        {
            std::lock_guard<std::mutex> guard(gLock);
            return gBusyTrainers.count(trainer) != 0;
        }

        bool StartTrainerBattle(Player* player, Creature* npc, uint32 trainerEntry, std::string* error)
        {
            auto fail = [&](std::string const& text) {
                if (error)
                    *error = text;
                return false;
            };
            if (!Cfg().enable)
                return fail("Haustierkämpfe sind derzeit abgeschaltet.");
            if (IsBot(player))
                return fail("Bots kämpfen (noch) nicht.");
            if (Find(player))
                return fail("Du kämpfst bereits.");
            if (!player->IsAlive() || player->IsInCombat())
                return fail("Nicht jetzt – du bist im Kampf oder tot.");
            if (player->GetVehicle() || player->IsFlying() || player->IsInFlight() || player->InBattleground() ||
                player->InArena())
                return fail("Hier kannst du keinen Haustierkampf beginnen.");
            if (npc && IsTrainerBusy(npc->GetGUID()))
                return fail(npc->GetName() + " kämpft gerade mit jemand anderem.");

            DataPtr data = GetData();
            auto t = data->trainers.find(trainerEntry);
            if (t == data->trainers.end() || t->second.team.empty())
                return fail("Dieser Trainer hat kein Team.");
            Collection* c = Pets::Get(player);
            if (!c)
                return fail("Deine Sammlung ist noch nicht geladen.");

            TeamSetup mine, theirs;
            std::array<std::string, TEAM_SIZE> myNames, theirNames;
            for (uint32 id : c->team)
                if (OwnedPet const* p = id ? c->Find(id) : nullptr)
                    if (data->lib.Species(p->species))
                    {
                        myNames[mine.size()] = Pets::DisplayName(*p, *data);
                        mine.push_back(PetSetup{ p->id, p->species, p->level, p->quality, p->breed, p->choice, -1 });
                    }
            if (mine.empty())
                return fail("Du hast keine Kampfhaustiere in deinem Team. Öffne /haustiere oder nutze .petbattle team.");
            for (TrainerPet const& tp : t->second.team)
            {
                theirNames[theirs.size()] = data->species.at(tp.species).name;
                theirs.push_back(PetSetup{ 0, tp.species, tp.level, tp.quality, tp.breed, tp.choice, -1 });
            }

            auto s = std::make_unique<Session>();
            s->player = player->GetGUID();
            s->account = c->account;
            s->trainerEntry = trainerEntry;
            s->data = data;
            s->rng.seed(urand(1, 0x7FFFFFFF));
            s->battle = std::make_unique<Battle>(data->lib, mine, theirs, s->rng());
            s->names[0] = myNames;
            s->names[1] = theirNames;
            s->opponentName = npc ? npc->GetName() : "Testtrainer";
            s->mapId = player->GetMapId();
            for (uint8 side = 0; side < 2; ++side)
            {
                TeamState const& team = s->battle->Team(side);
                for (uint8 i = 0; i < team.pets.size(); ++i)
                    s->shownHp[side][i] = team.pets[i].health;
            }

            // Kampfplatz: zwischen Spieler und Trainer, die Haustiere stehen sich quer gegenüber
            Position const p = player->GetPosition();
            Position other = npc ? npc->GetPosition()
                                 : Position(p.GetPositionX() + 6.0f * std::cos(p.GetOrientation()),
                                            p.GetPositionY() + 6.0f * std::sin(p.GetOrientation()), p.GetPositionZ());
            float const dir = p.GetAbsoluteAngle(&other);
            float const dist = std::max(4.0f, p.GetExactDist2d(&other));
            float const cx = p.GetPositionX() + std::cos(dir) * dist / 2.0f;
            float const cy = p.GetPositionY() + std::sin(dir) * dist / 2.0f;
            s->center.Relocate(cx, cy, p.GetPositionZ());
            float const perp = dir + float(M_PI) / 2.0f;
            for (uint8 side = 0; side < 2; ++side)
            {
                float const sign = side == 0 ? 1.0f : -1.0f;
                float x = cx + std::cos(perp) * 3.0f * sign;
                float y = cy + std::sin(perp) * 3.0f * sign;
                float z = player->GetMap()->GetHeight(player->GetPhaseMask(), x, y, p.GetPositionZ() + 3.0f, true, 10.0f);
                if (z <= INVALID_HEIGHT || std::fabs(z - p.GetPositionZ()) > 6.0f)
                    z = p.GetPositionZ();
                s->spots[side].Relocate(x, y, z + 0.1f);
            }

            if (player->IsMounted())
            {
                player->Dismount();
                player->RemoveAurasByType(SPELL_AURA_MOUNTED);
            }
            if (Creature* critter = GetCreature(player, player->GetCritterGUID()))
                if (TempSummon* summon = critter->ToTempSummon())
                    summon->UnSummon();
            player->StopMoving();
            player->SetControlled(true, UNIT_STATE_ROOT);
            if (npc)
            {
                npc->StopMoving();
                npc->SetFacingTo(npc->GetAbsoluteAngle(&s->center));
                s->npc = npc->GetGUID();
            }

            Session* raw = s.get();
            {
                std::lock_guard<std::mutex> guard(gLock);
                s->id = gNextId++;
                if (s->npc)
                    gBusyTrainers.insert(s->npc);
                gSessions[player->GetGUID()] = std::move(s);
                gCount = gSessions.size();
            }

            SpawnPet(player, *raw, 0, raw->battle->Team(0).active);
            SpawnPet(player, *raw, 1, raw->battle->Team(1).active);
            SendStart(player, *raw);
            if (!Proto::HasAddon(player) && Cfg().chatFallback)
                SysMessage(player, Acore::StringFormat(
                    "|cff66ccffHaustierkampf gegen {}!|r Ohne Addon steuerst du mit .petbattle use/swap/pass/forfeit.",
                    raw->opponentName));
            if (Cfg().debug)
                LOG_INFO("module", "mod-sw-petbattle: Kampf {} – {} gegen Trainer {}", raw->id, player->GetName(),
                         trainerEntry);
            return true;
        }

        void SubmitInput(Player* player, Action action, uint32 round)
        {
            Session* s = Find(player);
            if (!s)
                return;
            if (action.type == ActionType::Forfeit)
            {
                s->forfeit = true;
                return;
            }
            if (s->phase != Phase::Input || (round && round != s->inputSeq))
                return;
            s->input = action;
            s->hasInput = true;
        }

        void Forfeit(Player* player)
        {
            if (Session* s = Find(player))
                s->forfeit = true;
        }

        void Abort(Player* player, char const* reason)
        {
            if (Session* s = Find(player))
                EndBattle(player, *s, RESULT_ABORT, reason);
        }

        void SendSync(Player* player)
        {
            Session* s = Find(player);
            if (!s)
                return;
            SendStart(player, *s);
            if (s->phase == Phase::Input)
                SendInputPrompt(player, *s);
        }

        std::string Describe(Player* player)
        {
            Session* s = Find(player);
            if (!s)
                return "Kein laufender Haustierkampf.";
            return Acore::StringFormat("Kampf {} gegen {}, Runde {}, Phase {}", s->id, s->opponentName, s->battle->Round(),
                                       uint32(s->phase));
        }

        void Update(Player* player, uint32 diff)
        {
            Session* s = Find(player);
            if (!s)
                return;

            if (char const* reason = CheckAbort(player, *s))
            {
                EndBattle(player, *s, RESULT_ABORT, reason);
                return;
            }

            if (s->forfeit && !s->battle->Finished())
            {
                s->forfeit = false;
                s->battle->Forfeit(0);
                s->playback.clear();
                BuildPlayback(*s);
                s->phase = Phase::Playback;
                s->timer = 0;
            }

            switch (s->phase)
            {
                case Phase::Intro:
                    s->timer -= int32(diff);
                    if (s->timer <= 0)
                        BeginInput(player, *s);
                    break;

                case Phase::Input:
                {
                    Battle& b = *s->battle;
                    if (b.NeedsAction(1))
                        if (!b.Submit(1, ChooseAction(b, 1, s->rng)))
                            b.Submit(1, Action{ ActionType::Pass, 0 });
                    if (b.NeedsAction(0))
                    {
                        if (s->hasInput)
                        {
                            s->hasInput = false;
                            if (!b.Submit(0, s->input))
                            {
                                if (Proto::HasAddon(player))
                                    Proto::Send(player, "ERR^Das geht gerade nicht.");
                                else
                                    SysMessage(player, "Das geht gerade nicht.");
                            }
                        }
                        else
                        {
                            s->inputTimeLeft -= int32(diff);
                            if (s->inputTimeLeft <= 0)
                            {
                                // Zeit abgelaufen: passen (oder beim Ersetzen das beste Haustier wählen)
                                Action auto_ = b.Team(0).mustSwap ? ChooseAction(b, 0, s->rng) : Action{ ActionType::Pass, 0 };
                                if (!b.Submit(0, auto_))
                                    b.Submit(0, Action{ ActionType::Pass, 0 });
                            }
                        }
                    }
                    if (b.ReadyToResolve())
                    {
                        b.Resolve();
                        BuildPlayback(*s);
                        s->phase = Phase::Playback;
                        s->timer = 0;
                    }
                    break;
                }

                case Phase::Playback:
                {
                    s->timer -= int32(diff);
                    while (s->timer <= 0 && !s->playback.empty())
                    {
                        Step const step = s->playback.front();
                        s->playback.pop_front();
                        PlayStep(player, *s, step.ev);
                        if (!s->playback.empty())
                            s->timer += int32(s->playback.front().delay);
                        else
                            s->timer += int32(Scale(*s, 500));
                    }
                    if (s->timer <= 0 && s->playback.empty())
                    {
                        SendState(player, *s);
                        if (s->battle->Finished())
                        {
                            int const w = s->battle->Winner();
                            EndBattle(player, *s, w == 0 ? RESULT_WIN : (w == 1 ? RESULT_LOSS : RESULT_DRAW), nullptr);
                            return;
                        }
                        BeginInput(player, *s);
                    }
                    break;
                }
            }
        }
    }
}
