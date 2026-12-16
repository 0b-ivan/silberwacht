/*
 * mod-sw-petbattle – Skripte: Spieler-Hooks, Welt-Hooks, Trainer-NPC und Befehle.
 */

#include "PetBattle.h"

#include "Chat.h"
#include "ChatCommand.h"
#include "Creature.h"
#include "GossipDef.h"
#include "Log.h"
#include "Player.h"
#include "ScriptMgr.h"
#include "ScriptedGossip.h"
#include "StringFormat.h"

using namespace Acore::ChatCommands;

namespace SwPetBattle
{
    namespace
    {
        constexpr uint32 GOSSIP_SENDER = 1;
        enum TrainerAction : uint32
        {
            ACTION_FIGHT = 1,
            ACTION_TEAM = 2,
            ACTION_CLOSE = 3,
        };

        class PetBattlePlayerScript : public PlayerScript
        {
        public:
            PetBattlePlayerScript() : PlayerScript("mod_sw_petbattle_player",
                {
                    PLAYERHOOK_CAN_PLAYER_USE_PRIVATE_CHAT,
                    PLAYERHOOK_ON_LOGIN,
                    PLAYERHOOK_ON_BEFORE_LOGOUT,
                    PLAYERHOOK_ON_LOGOUT,
                    PLAYERHOOK_ON_UPDATE,
                    PLAYERHOOK_ON_LEARN_SPELL,
                }) { }

            bool OnPlayerCanUseChat(Player* player, uint32 /*type*/, uint32 lang, std::string& msg, Player* receiver) override
            {
                if (lang != LANG_ADDON || !receiver || receiver != player)
                    return true;
                std::string const prefixTab = std::string(PREFIX) + "\t";
                if (msg.compare(0, prefixTab.size(), prefixTab) != 0)
                    return true;
                if (!Cfg().enable)
                {
                    Proto::Send(player, "OFF");
                    return false;
                }
                Proto::Dispatch(player, std::string_view(msg).substr(prefixTab.size()));
                return false;
            }

            void OnPlayerLogin(Player* player) override
            {
                if (!Cfg().enable || IsBot(player))
                    return;
                Pets::OnLogin(player);
            }

            void OnPlayerBeforeLogout(Player* player) override
            {
                if (IsBot(player))
                    return;
                Battles::Abort(player, "abgemeldet");
            }

            void OnPlayerLogout(Player* player) override
            {
                if (IsBot(player))
                    return;
                Pets::OnLogout(player);
                Proto::ForgetAddon(player);
            }

            void OnPlayerUpdate(Player* player, uint32 diff) override
            {
                if (Battles::Count())
                    Battles::Update(player, diff);
            }

            void OnPlayerLearnSpell(Player* player, uint32 spellId) override
            {
                if (!Cfg().enable || IsBot(player))
                    return;
                Pets::OnLearnSpell(player, spellId);
            }
        };

        class PetBattleWorldScript : public WorldScript
        {
        public:
            PetBattleWorldScript() : WorldScript("mod_sw_petbattle_world",
                {
                    WORLDHOOK_ON_AFTER_CONFIG_LOAD,
                    WORLDHOOK_ON_STARTUP,
                }) { }

            void OnAfterConfigLoad(bool /*reload*/) override
            {
                LoadConfig();
            }

            void OnStartup() override
            {
                LoadData();
                Pets::InitIds();
            }
        };

        class npc_sw_petbattle_trainer : public CreatureScript
        {
        public:
            npc_sw_petbattle_trainer() : CreatureScript("npc_sw_petbattle_trainer") { }

            bool OnGossipHello(Player* player, Creature* creature) override
            {
                ClearGossipMenuFor(player);
                if (!Cfg().enable)
                {
                    SendGossipMenuFor(player, creature->GetEntry(), creature);
                    return true;
                }
                AddGossipItemFor(player, GOSSIP_ICON_BATTLE, "Ich fordere dich zu einem Haustierkampf heraus!",
                                 GOSSIP_SENDER, ACTION_FIGHT);
                AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Zeig mir mein Haustier-Team.", GOSSIP_SENDER, ACTION_TEAM);
                AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Auf Wiedersehen.", GOSSIP_SENDER, ACTION_CLOSE);
                SendGossipMenuFor(player, creature->GetEntry(), creature);
                return true;
            }

            bool OnGossipSelect(Player* player, Creature* creature, uint32 /*sender*/, uint32 action) override
            {
                CloseGossipMenuFor(player);
                switch (action)
                {
                    case ACTION_FIGHT:
                    {
                        std::string error;
                        if (!Battles::StartTrainerBattle(player, creature, creature->GetEntry(), &error))
                            creature->Whisper(error, LANG_UNIVERSAL, player);
                        break;
                    }
                    case ACTION_TEAM:
                        ShowTeam(player);
                        break;
                    default:
                        break;
                }
                return true;
            }

            static void ShowTeam(Player* player)
            {
                Collection* c = Pets::Get(player);
                DataPtr data = GetData();
                if (!c || c->pets.empty())
                {
                    SysMessage(player, "|cff66ccffHaustierkampf:|r Du hast noch keine Kampfhaustiere. Lerne ein Haustier (Haustier-Gegenstand benutzen), dann kann es kämpfen.");
                    return;
                }
                SysMessage(player, "|cff66ccffDein Team:|r");
                for (uint8 i = 0; i < c->team.size(); ++i)
                {
                    OwnedPet const* p = c->team[i] ? c->Find(c->team[i]) : nullptr;
                    if (!p)
                    {
                        SysMessage(player, Acore::StringFormat("  {}: (leer)", i + 1));
                        continue;
                    }
                    auto sp = data->species.find(p->species);
                    SysMessage(player, Acore::StringFormat("  {}: {} – Stufe {}, {}", i + 1, Pets::DisplayName(*p, *data),
                                                           p->level,
                                                           sp == data->species.end() ? "" : data->familyNames[sp->second.family]));
                }
                SysMessage(player, "Team ändern: /haustiere (Addon) oder .petbattle list und .petbattle team <Nr> <Nr> <Nr>");
            }
        };

        class PetBattleCommandScript : public CommandScript
        {
        public:
            PetBattleCommandScript() : CommandScript("mod_sw_petbattle_commands") { }

            ChatCommandTable GetCommands() const override
            {
                static ChatCommandTable petbattle =
                {
                    { "reload",  HandleReload,  SEC_ADMINISTRATOR, Console::Yes },
                    { "add",     HandleAdd,     SEC_GAMEMASTER,    Console::No },
                    { "fight",   HandleFight,   SEC_GAMEMASTER,    Console::No },
                    { "list",    HandleList,    SEC_PLAYER,        Console::No },
                    { "team",    HandleTeam,    SEC_PLAYER,        Console::No },
                    { "use",     HandleUse,     SEC_PLAYER,        Console::No },
                    { "swap",    HandleSwap,    SEC_PLAYER,        Console::No },
                    { "pass",    HandlePass,    SEC_PLAYER,        Console::No },
                    { "forfeit", HandleForfeit, SEC_PLAYER,        Console::No },
                    { "info",    HandleInfo,    SEC_PLAYER,        Console::No },
                };
                static ChatCommandTable root =
                {
                    { "petbattle", petbattle },
                };
                return root;
            }

            static bool HandleReload(ChatHandler* handler)
            {
                std::string report;
                LoadConfig();
                LoadData(&report);
                handler->SendSysMessage(report);
                return true;
            }

            static bool HandleAdd(ChatHandler* handler, uint32 species, Optional<uint8> level, Optional<uint8> quality)
            {
                Player* player = handler->GetPlayer();
                OwnedPet* p = Pets::Add(player, species, level.value_or(1), quality.value_or(1), 0, true);
                if (!p)
                {
                    handler->SendSysMessage("Unbekannte Art oder Sammlung nicht geladen.");
                    return true;
                }
                handler->PSendSysMessage("Haustier {} (Art {}) hinzugefügt.", p->id, species);
                return true;
            }

            static bool HandleFight(ChatHandler* handler, uint32 trainerEntry)
            {
                Player* player = handler->GetPlayer();
                Creature* target = handler->getSelectedCreature();
                std::string error;
                if (!Battles::StartTrainerBattle(player, target, trainerEntry, &error))
                    handler->SendSysMessage(error);
                return true;
            }

            static bool HandleList(ChatHandler* handler)
            {
                Player* player = handler->GetPlayer();
                Collection* c = Pets::Get(player);
                DataPtr data = GetData();
                if (!c || c->pets.empty())
                {
                    handler->SendSysMessage("Du hast noch keine Kampfhaustiere.");
                    return true;
                }
                for (OwnedPet const& p : c->pets)
                {
                    auto sp = data->species.find(p.species);
                    bool inTeam = std::find(c->team.begin(), c->team.end(), p.id) != c->team.end();
                    static char const* QUALITY[] = { "Schlecht", "Gewöhnlich", "Selten", "Episch", "Legendär" };
                    handler->PSendSysMessage("{}{}: {} – Stufe {} ({}, {})", inTeam ? "* " : "", p.id,
                                             Pets::DisplayName(p, *data), p.level,
                                             sp == data->species.end() ? "" : data->familyNames[sp->second.family],
                                             QUALITY[std::min<uint8>(p.quality, 4)]);
                }
                handler->SendSysMessage("* = im Team. Team setzen: .petbattle team <Nr> [Nr] [Nr]");
                return true;
            }

            static bool HandleTeam(ChatHandler* handler, uint32 a, Optional<uint32> b, Optional<uint32> c)
            {
                Player* player = handler->GetPlayer();
                std::array<uint32, 3> ids = { a, b.value_or(0), c.value_or(0) };
                std::string error;
                for (uint8 i = 0; i < 3; ++i)
                    if (!Pets::SetTeamSlot(player, i, ids[i], &error))
                    {
                        handler->SendSysMessage(error.empty() ? "Team konnte nicht gesetzt werden." : error);
                        return true;
                    }
                handler->SendSysMessage("Team gespeichert.");
                if (Proto::HasAddon(player))
                    Proto::SendJournal(player);
                return true;
            }

            static bool HandleUse(ChatHandler* handler, uint8 slot)
            {
                if (slot < 1 || slot > 3)
                    return false;
                Battles::SubmitInput(handler->GetPlayer(), { PetBattle::ActionType::Ability, uint8(slot - 1) }, 0);
                return true;
            }

            static bool HandleSwap(ChatHandler* handler, uint8 slot)
            {
                if (slot < 1 || slot > 3)
                    return false;
                Battles::SubmitInput(handler->GetPlayer(), { PetBattle::ActionType::Swap, uint8(slot - 1) }, 0);
                return true;
            }

            static bool HandlePass(ChatHandler* handler)
            {
                Battles::SubmitInput(handler->GetPlayer(), { PetBattle::ActionType::Pass, 0 }, 0);
                return true;
            }

            static bool HandleForfeit(ChatHandler* handler)
            {
                Battles::Forfeit(handler->GetPlayer());
                return true;
            }

            static bool HandleInfo(ChatHandler* handler)
            {
                handler->SendSysMessage(Battles::Describe(handler->GetPlayer()));
                return true;
            }
        };
    }
}

void AddSwPetBattleScripts()
{
    new SwPetBattle::PetBattlePlayerScript();
    new SwPetBattle::PetBattleWorldScript();
    new SwPetBattle::npc_sw_petbattle_trainer();
    new SwPetBattle::PetBattleCommandScript();
}
