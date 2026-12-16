/*
 * mod-bot-hire – Söldner beim NPC gegen Gold anheuern, ausrüsten und entlassen.
 *
 * Ersetzt im Playerbots-Realm den NPCBots-„Bot-Geber“ aus dem Repack: dieselbe Kreatur
 * (creature_template 70000, ScriptName script_bot_giver) bekommt hier ihr Verhalten.
 * Die Söldner sind die AddClass-Bots von mod-playerbots (wie .playerbots bot addclass),
 * nur gegen Gold und per Dialog statt per Chatbefehl.
 */

#include "CharacterCache.h"
#include "Chat.h"
#include "Config.h"
#include "Containers.h"
#include "Creature.h"
#include "GossipDef.h"
#include "Group.h"
#include "ObjectAccessor.h"
#include "Player.h"
#include "PlayerbotAI.h"
#include "PlayerbotAIConfig.h"
#include "PlayerbotFactory.h"
#include "PlayerbotMgr.h"
#include "Playerbots.h"
#include "RandomPlayerbotMgr.h"
#include "ScriptMgr.h"
#include "ScriptedGossip.h"
#include "World.h"

#include <algorithm>
#include <ctime>
#include <string>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace
{
    constexpr uint32 NPC_TEXT_HIRE = 7100000;  // data/sql/db-world: Begrüßungstext des Söldnermeisters

    // Gossip-Sender
    constexpr uint32 S_MAIN = 1;
    constexpr uint32 S_HIRE = 2;     // action = Klassen-ID
    constexpr uint32 S_BOT = 3;      // action = GUID-Counter des Söldners
    constexpr uint32 S_GEAR = 10;    // sender = S_GEAR + Item-Qualität, action = GUID-Counter
    constexpr uint32 S_DISMISS = 20; // action = GUID-Counter

    enum MainActions : uint32
    {
        A_HIRE_MENU = 1,
        A_LIST = 2,
        A_CLOSE = 3,
        A_BACK = 4,
    };

    struct Config
    {
        bool enable = true;
        uint32 costPerLevelSq = 100; // Kupfer × Stufe²: Stufe 10 = 1 g, Stufe 60 = 36 g
        uint32 gearMulUncommon = 1;
        uint32 gearMulRare = 3;
        uint32 gearMulEpic = 10;
        uint32 maxHired = 4;
    } cfg;

    struct ClassInfo
    {
        uint8 id;
        char const* name;
    };

    ClassInfo const CLASSES[] = {
        {CLASS_WARRIOR, "Krieger"}, {CLASS_PALADIN, "Paladin"}, {CLASS_HUNTER, "Jäger"},
        {CLASS_ROGUE, "Schurke"},   {CLASS_PRIEST, "Priester"}, {CLASS_DEATH_KNIGHT, "Todesritter"},
        {CLASS_SHAMAN, "Schamane"}, {CLASS_MAGE, "Magier"},     {CLASS_WARLOCK, "Hexenmeister"},
        {CLASS_DRUID, "Druide"},
    };

    char const* ClassName(uint8 cls)
    {
        for (ClassInfo const& c : CLASSES)
            if (c.id == cls)
                return c.name;
        return "?";
    }

    // Gerade angeheuerte Charaktere: Login läuft asynchron, ein Doppelklick soll nicht denselben nehmen
    std::unordered_map<ObjectGuid::LowType, time_t> pendingHires;
    // Läuft für diesen Söldner gerade eine Neuausrüstung?
    std::unordered_set<ObjectGuid::LowType> gearing;

    std::string Money(uint32 copper)
    {
        uint32 g = copper / 10000, s = (copper / 100) % 100, c = copper % 100;
        std::string out;
        if (g)
            out += std::to_string(g) + "g ";
        if (s || g)
            out += std::to_string(s) + "s ";
        out += std::to_string(c) + "c";
        return out;
    }

    uint32 HireCost(Player* player)
    {
        uint32 lvl = player->GetLevel();
        return lvl * lvl * cfg.costPerLevelSq;
    }

    uint32 GearCost(Player* player, uint32 quality)
    {
        uint32 mul = quality == ITEM_QUALITY_EPIC ? cfg.gearMulEpic
                   : quality == ITEM_QUALITY_RARE ? cfg.gearMulRare
                                                  : cfg.gearMulUncommon;
        return HireCost(player) * mul;
    }

    void Tell(Player* player, std::string const& msg)
    {
        ChatHandler(player->GetSession()).SendSysMessage("|cff60a9e4[Söldnermeister]|r " + msg);
    }

    std::vector<Player*> HiredBots(Player* player)
    {
        std::vector<Player*> out;
        PlayerbotMgr* mgr = GET_PLAYERBOT_MGR(player);
        if (!mgr)
            return out;
        for (auto it = mgr->GetPlayerBotsBegin(); it != mgr->GetPlayerBotsEnd(); ++it)
            if (Player* bot = it->second)
                if (sRandomPlayerbotMgr.IsAddclassBot(bot->GetGUID().GetCounter()))
                    out.push_back(bot);
        return out;
    }

    Player* FindHired(Player* player, ObjectGuid::LowType low)
    {
        for (Player* bot : HiredBots(player))
            if (bot->GetGUID().GetCounter() == low)
                return bot;
        return nullptr;
    }

    bool ClassAvailable(Player* player, uint8 cls)
    {
        if (cls != CLASS_DEATH_KNIGHT)
            return true;
        return sWorld->getIntConfig(CONFIG_EXPANSION) >= 2 &&
               player->GetLevel() >= sWorld->getIntConfig(CONFIG_START_HEROIC_PLAYER_LEVEL);
    }

    // Wie .playerbots bot addclass: freier Charakter derselben Fraktion und Klasse aus dem AddClass-Pool
    ObjectGuid PickCandidate(Player* player, uint8 cls)
    {
        bool alliance = player->GetTeamId(true) == TEAM_ALLIANCE;
        auto pool = sRandomPlayerbotMgr.addclassCache.find(RandomPlayerbotMgr::GetTeamClassIdx(alliance, cls));
        if (pool == sRandomPlayerbotMgr.addclassCache.end())
            return ObjectGuid::Empty;

        time_t now = time(nullptr);
        for (auto it = pendingHires.begin(); it != pendingHires.end();)
            it = (now - it->second > 60) ? pendingHires.erase(it) : std::next(it);

        std::vector<ObjectGuid> candidates(pool->second.begin(), pool->second.end());
        Acore::Containers::RandomShuffle(candidates);
        for (ObjectGuid const& guid : candidates)
        {
            if (pendingHires.contains(guid.GetCounter()))
                continue;
            if (ObjectAccessor::FindConnectedPlayer(guid))
                continue;
            if (sCharacterCache->GetCharacterGuildIdByGuid(guid))
                continue;
            return guid;
        }
        return ObjectGuid::Empty;
    }

    void ShowMain(Player* player, Creature* creature)
    {
        ClearGossipMenuFor(player);
        AddGossipItemFor(player, GOSSIP_ICON_BATTLE, "Ich möchte einen Söldner anheuern.", S_MAIN, A_HIRE_MENU);
        size_t hired = HiredBots(player).size();
        if (hired)
            AddGossipItemFor(player, GOSSIP_ICON_TRAINER,
                             "Meine Söldner (" + std::to_string(hired) + ")", S_MAIN, A_LIST);
        AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Auf Wiedersehen.", S_MAIN, A_CLOSE);
        SendGossipMenuFor(player, NPC_TEXT_HIRE, creature);
    }

    void ShowHire(Player* player, Creature* creature)
    {
        ClearGossipMenuFor(player);
        uint32 cost = HireCost(player);
        for (ClassInfo const& c : CLASSES)
        {
            // nur Klassen mit freiem Söldner dieser Fraktion anbieten (Pool hat z. B. keine Allianz-Schamanen)
            if (!ClassAvailable(player, c.id) || PickCandidate(player, c.id).IsEmpty())
                continue;
            std::string text = std::string(c.name) + " anheuern – " + Money(cost);
            AddGossipItemFor(player, GOSSIP_ICON_MONEY_BAG, text, S_HIRE, c.id,
                             std::string("Einen ") + c.name + " anheuern?", cost, false);
        }
        AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Zurück", S_MAIN, A_BACK);
        SendGossipMenuFor(player, NPC_TEXT_HIRE, creature);
    }

    void ShowList(Player* player, Creature* creature)
    {
        ClearGossipMenuFor(player);
        for (Player* bot : HiredBots(player))
        {
            std::string text = bot->GetName() + " – Stufe " + std::to_string(bot->GetLevel()) + " " +
                               ClassName(bot->getClass());
            AddGossipItemFor(player, GOSSIP_ICON_TALK, text, S_BOT, bot->GetGUID().GetCounter());
        }
        AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Zurück", S_MAIN, A_BACK);
        SendGossipMenuFor(player, NPC_TEXT_HIRE, creature);
    }

    void ShowBot(Player* player, Creature* creature, Player* bot)
    {
        ClearGossipMenuFor(player);
        uint32 low = bot->GetGUID().GetCounter();
        struct Tier { uint32 quality; char const* label; };
        Tier const tiers[] = {{ITEM_QUALITY_UNCOMMON, "|cff1eff00ungewöhnliche|r"},
                              {ITEM_QUALITY_RARE, "|cff0070ddseltene|r"},
                              {ITEM_QUALITY_EPIC, "|cffa335eeepische|r"}};
        for (Tier const& t : tiers)
        {
            uint32 cost = GearCost(player, t.quality);
            AddGossipItemFor(player, GOSSIP_ICON_MONEY_BAG,
                             std::string("Neu ausrüsten: ") + t.label + " Ausrüstung – " + Money(cost),
                             S_GEAR + t.quality, low,
                             bot->GetName() + " komplett neu ausrüsten? Die alte Ausrüstung wird ersetzt.", cost, false);
        }
        AddGossipItemFor(player, GOSSIP_ICON_INTERACT_1, bot->GetName() + " entlassen", S_DISMISS, low,
                         bot->GetName() + " entlassen? Das Gold gibt es nicht zurück.", 0, false);
        AddGossipItemFor(player, GOSSIP_ICON_CHAT, "Zurück", S_MAIN, A_LIST);
        SendGossipMenuFor(player, NPC_TEXT_HIRE, creature);
    }

    void Hire(Player* player, uint8 cls)
    {
        if (!ClassAvailable(player, cls))
            return;
        PlayerbotMgr* mgr = GET_PLAYERBOT_MGR(player);
        if (!mgr)
        {
            Tell(player, "Söldner sind gerade nicht verfügbar.");
            return;
        }
        if (HiredBots(player).size() >= cfg.maxHired)
        {
            Tell(player, "Mehr als " + std::to_string(cfg.maxHired) + " Söldner gleichzeitig gebe ich dir nicht.");
            return;
        }
        if (mgr->GetPlayerbotsCount() >= uint32(sPlayerbotAIConfig.MaxAddedBots))
        {
            Tell(player, "Du führst schon zu viele Bots an.");
            return;
        }
        uint32 cost = HireCost(player);
        if (!player->HasEnoughMoney(cost))
        {
            Tell(player, "Dafür reicht dein Gold nicht (" + Money(cost) + ").");
            return;
        }
        ObjectGuid guid = PickCandidate(player, cls);
        if (guid.IsEmpty())
        {
            Tell(player, std::string("Gerade ist kein ") + ClassName(cls) + " frei. Versuch es später noch einmal.");
            return;
        }
        player->ModifyMoney(-int32(cost));
        pendingHires[guid.GetCounter()] = time(nullptr);
        mgr->AddPlayerBot(guid, player->GetSession()->GetAccountId());
        std::string name;
        sCharacterCache->GetCharacterNameByGuid(guid, name);
        Tell(player, name + " (" + ClassName(cls) + ") folgt dir für " + Money(cost) + ".");
    }

    void Gear(Player* player, Player* bot, uint32 quality)
    {
        if (player->IsInCombat() || bot->IsInCombat())
        {
            Tell(player, "Nicht während eines Kampfes.");
            return;
        }
        uint32 low = bot->GetGUID().GetCounter();
        if (gearing.contains(low))
            return;
        uint32 cost = GearCost(player, quality);
        if (!player->HasEnoughMoney(cost))
        {
            Tell(player, "Dafür reicht dein Gold nicht (" + Money(cost) + ").");
            return;
        }
        player->ModifyMoney(-int32(cost));
        gearing.insert(low);
        // wie '.playerbots bot init=green|blue|epic': Ausrüstung, Talente und Zauber auf Stufe des Spielers
        PlayerbotFactory factory(bot, player->GetLevel(), quality);
        factory.Randomize(false);
        gearing.erase(low);
        Tell(player, bot->GetName() + " ist neu ausgerüstet.");
    }

    void Dismiss(Player* player, Player* bot)
    {
        if (PlayerbotMgr* mgr = GET_PLAYERBOT_MGR(player))
        {
            std::string name = bot->GetName();
            // Ausloggen allein lässt den Söldner als Offline-Mitglied in der Gruppe (KeepAltsInGroup):
            // er belegt dann weiter einen Platz, obwohl er "weiterzieht".
            if (Group* group = bot->GetGroup())
                group->RemoveMember(bot->GetGUID(), GROUP_REMOVEMETHOD_LEAVE);
            mgr->LogoutPlayerBot(bot->GetGUID());
            Tell(player, name + " zieht weiter.");
        }
    }
}

class BotHireWorld : public WorldScript
{
public:
    BotHireWorld() : WorldScript("BotHireWorld", {WORLDHOOK_ON_AFTER_CONFIG_LOAD, WORLDHOOK_ON_STARTUP}) { }

    // Playerbots füllt den AddClass-Cache (die Söldner-Kandidaten) in RandomPlayerbotMgr::Init nur bei
    // Playerbots.AddClassCommand = 1. Unsere Bezahlpflicht setzt 0 – ohne Cache fände PickCandidate nie
    // einen Söldner ("Gerade ist kein … frei"). Init läuft in OnBeforeWorldInitialized, also vor OnStartup.
    void OnStartup() override
    {
        if (!cfg.enable || !sPlayerbotAIConfig.Enabled || sPlayerbotAIConfig.AddClassCommand)
            return;
        if (!sRandomPlayerbotMgr.addclassCache.empty())
            return;
        sRandomPlayerbotMgr.PrepareAddclassCache();
        size_t n = 0;
        for (auto const& [idx, guids] : sRandomPlayerbotMgr.addclassCache)
            n += guids.size();
        LOG_INFO("module", "mod-bot-hire: {} Söldner-Kandidaten geladen (AddClass-Cache, AddClassCommand = 0)", n);
    }

    void OnAfterConfigLoad(bool /*reload*/) override
    {
        cfg.enable = sConfigMgr->GetOption<bool>("BotHire.Enable", true);
        cfg.costPerLevelSq = sConfigMgr->GetOption<uint32>("BotHire.CostPerLevelSquared", 100);
        cfg.gearMulUncommon = sConfigMgr->GetOption<uint32>("BotHire.GearMultiplierUncommon", 1);
        cfg.gearMulRare = sConfigMgr->GetOption<uint32>("BotHire.GearMultiplierRare", 3);
        cfg.gearMulEpic = sConfigMgr->GetOption<uint32>("BotHire.GearMultiplierEpic", 10);
        cfg.maxHired = std::max<uint32>(1, sConfigMgr->GetOption<uint32>("BotHire.MaxHired", 4));
    }
};

class BotHireGiver : public CreatureScript
{
public:
    // gleicher Name wie der NPCBots-Bot-Geber in der Repack-DB (creature_template 70000)
    BotHireGiver() : CreatureScript("script_bot_giver") { }

    bool OnGossipHello(Player* player, Creature* creature) override
    {
        if (!cfg.enable || player->GetSession()->IsHeadless())
            return true;
        ShowMain(player, creature);
        return true;
    }

    bool OnGossipSelect(Player* player, Creature* creature, uint32 sender, uint32 action) override
    {
        if (!cfg.enable)
        {
            CloseGossipMenuFor(player);
            return true;
        }

        switch (sender)
        {
            case S_MAIN:
                if (action == A_HIRE_MENU)
                    ShowHire(player, creature);
                else if (action == A_LIST)
                    ShowList(player, creature);
                else if (action == A_BACK)
                    ShowMain(player, creature);
                else
                    CloseGossipMenuFor(player);
                return true;
            case S_HIRE:
                Hire(player, uint8(action));
                CloseGossipMenuFor(player);
                return true;
            case S_BOT:
                if (Player* bot = FindHired(player, action))
                    ShowBot(player, creature, bot);
                else
                    ShowList(player, creature);
                return true;
            case S_DISMISS:
                if (Player* bot = FindHired(player, action))
                    Dismiss(player, bot);
                CloseGossipMenuFor(player);
                return true;
            default:
                if (sender == S_GEAR + uint32(ITEM_QUALITY_UNCOMMON) || sender == S_GEAR + uint32(ITEM_QUALITY_RARE) ||
                    sender == S_GEAR + uint32(ITEM_QUALITY_EPIC))
                {
                    if (Player* bot = FindHired(player, action))
                        Gear(player, bot, sender - S_GEAR);
                }
                CloseGossipMenuFor(player);
                return true;
        }
    }
};

void Addmod_bot_hireScripts()
{
    new BotHireWorld();
    new BotHireGiver();
}
