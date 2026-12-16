// mod-ollama-director: ein LLM entscheidet regelmäßig, was die Bots in der Gruppe eines Spielers als Nächstes tun,
// übersetzt freie Anweisungen des Spielers in Playerbots-Befehle und führt längere Aufträge aus
// (Quests abarbeiten, an einen Ort reisen, sich treffen, zurückkommen).
// Kämpfen, Laufen und Zielwahl bleiben bei mod-playerbots – hier werden nur dessen Strategien/Befehle benutzt.
// Ablauf: Welt-Thread sammelt den Zustand -> Worker-Thread fragt das LLM -> Welt-Thread wendet die Antwort an.

#define httplib director_httplib // eigener Namespace, andere Module bündeln andere httplib-Versionen
#include "director_httplib.h"
#include "director_json.hpp"

#include "AiObjectContext.h"
#include "CellImpl.h"
#include "Chat.h"
#include "Config.h"
#include "Creature.h"
#include "DBCStores.h"
#include "Group.h"
#include "GridNotifiers.h"
#include "GridNotifiersImpl.h"
#include "GridTerrainData.h"
#include "IVMapMgr.h"
#include "Log.h"
#include "MapMgr.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Player.h"
#include "PlayerbotAI.h"
#include "PlayerbotAIConfig.h"
#include "PlayerbotMgr.h"
#include "Playerbots.h"
#include "PositionValue.h"
#include "QuestDef.h"
#include "SpellInfo.h"
#include "SpellMgr.h"
#include "Trainer.h"
#include "Random.h"
#include "ScriptMgr.h"

#include <algorithm>
#include <cfloat>
#include <condition_variable>
#include <deque>
#include <list>
#include <mutex>
#include <set>
#include <shared_mutex>
#include <sstream>
#include <thread>
#include <unordered_map>
#include <unordered_set>

using namespace Acore::ChatCommands;
using json = nlohmann::json;

namespace
{
    enum class Intent : uint8
    {
        Keep,
        Follow,
        Hunt,
        Stay,
        Vendor
    };

    char const* IntentName(Intent intent)
    {
        switch (intent)
        {
            case Intent::Follow: return "folgen";
            case Intent::Hunt:   return "jagen";
            case Intent::Stay:   return "warten";
            case Intent::Vendor: return "verkaufen";
            default:             return "beibehalten";
        }
    }

    bool ParseIntent(std::string const& text, Intent& out)
    {
        for (Intent i : { Intent::Keep, Intent::Follow, Intent::Hunt, Intent::Stay, Intent::Vendor })
            if (text == IntentName(i))
            {
                out = i;
                return true;
            }
        return false;
    }

    std::string Lower(std::string s)
    {
        std::transform(s.begin(), s.end(), s.begin(), [](unsigned char c) { return std::tolower(c); });
        return s;
    }

    std::string Trim(std::string s)
    {
        s.erase(0, s.find_first_not_of(" \t\r\n"));
        s.erase(s.find_last_not_of(" \t\r\n") + 1);
        return s;
    }

    std::unordered_set<std::string> SplitList(std::string const& text)
    {
        std::unordered_set<std::string> out;
        std::stringstream ss(text);
        std::string item;
        while (std::getline(ss, item, ','))
        {
            item = Lower(Trim(item));
            if (!item.empty())
                out.insert(item);
        }
        return out;
    }

    struct DirectorConfig
    {
        bool enable = true;
        bool defaultOn = true;
        std::string provider = "ollama"; // ollama | openai (OpenAI-kompatibel, z. B. OpenRouter)
        std::string url = "http://127.0.0.1:11434";
        std::string apiKey;
        std::string model = "gemma3:4b";
        float temperature = 0.4f;
        uint32 numCtx = 0;
        uint32 timeoutSec = 30;
        uint32 intervalSec = 30;
        uint32 reactSec = 2;
        float leash = 45.0f;
        float scanRadius = 40.0f;
        uint32 overrideSec = 300;
        std::unordered_set<std::string> overrideCommands;
        bool skipInstances = true;
        bool announce = true;
        uint32 announceChance = 60;
        bool debug = false;
        // Anweisungen im Chat -> Befehle/Aufträge
        bool orders = true;
        uint32 maxCommands = 6;
        uint32 confirmSec = 60;
        // Aufträge
        uint32 taskMaxMin = 120;
        uint32 taskStuckSec = 300;
        float meetRadius = 30.0f;
        bool taskTeleport = true;
    };

    DirectorConfig cfg;

    // Alle Chat-Befehle von mod-playerbots (erstes Wort, nach führenden @-Filtern wie "@tank"): solche Nachrichten gehen unverändert an die Bots
    constexpr char const* DefaultOverrideCommands =
        "accept,add,attack,attackers,aura,autogear,b,bank,buff,buy,bwl,c,calc,cancel,cast,castnc,cdebug,chat,cheat,co,craft,"
        "cs,de,debug,destroy,disperse,dps,drink,drop,e,emblems,emote,enter,equip,flag,flee,focus,follow,force,formation,free,"
        "gb,ginvite,give,glyph,glyphs,go,gossip,grind,guard,guild,heal,help,hire,home,inv,invite,item,items,leave,lfg,ll,log,"
        "loot,mail,maintenance,max,move,naxx,nc,nt,open,outfit,passive,pet,pull,pvp,q,qi,query,quests,r,ra,range,"
        "ready,rebuff,release,remove,rep,repair,reputation,reset,revive,reward,roll,rpg,rti,rtsc,runaway,s,save,sell,sendmail,"
        "share,spell,spells,spirit,ss,stance,stats,stay,summon,t,talents,talk,tame,tank,target,taxi,teleport,tell,trade,trainer,"
        "u,ue,unequip,unlock,use,wait,warning,who,wipe,wts";

    void LoadConfig()
    {
        cfg.enable = sConfigMgr->GetOption<bool>("OllamaDirector.Enable", true);
        cfg.defaultOn = sConfigMgr->GetOption<bool>("OllamaDirector.DefaultOn", true);
        cfg.provider = Lower(sConfigMgr->GetOption<std::string>("OllamaDirector.Provider", "ollama"));
        cfg.url = sConfigMgr->GetOption<std::string>("OllamaDirector.Url", "http://127.0.0.1:11434");
        cfg.apiKey = sConfigMgr->GetOption<std::string>("OllamaDirector.ApiKey", "");
        cfg.model = sConfigMgr->GetOption<std::string>("OllamaDirector.Model", "gemma3:4b");
        cfg.temperature = sConfigMgr->GetOption<float>("OllamaDirector.Temperature", 0.4f);
        cfg.numCtx = sConfigMgr->GetOption<uint32>("OllamaDirector.NumCtx", 0);
        cfg.timeoutSec = std::max<uint32>(5, sConfigMgr->GetOption<uint32>("OllamaDirector.TimeoutSeconds", 30));
        cfg.intervalSec = std::max<uint32>(5, sConfigMgr->GetOption<uint32>("OllamaDirector.IntervalSeconds", 30));
        cfg.reactSec = sConfigMgr->GetOption<uint32>("OllamaDirector.ReactSeconds", 2);
        cfg.leash = sConfigMgr->GetOption<float>("OllamaDirector.LeashDistance", 45.0f);
        cfg.scanRadius = sConfigMgr->GetOption<float>("OllamaDirector.ScanRadius", 40.0f);
        cfg.overrideSec = sConfigMgr->GetOption<uint32>("OllamaDirector.OverrideSeconds", 300);
        cfg.skipInstances = sConfigMgr->GetOption<bool>("OllamaDirector.SkipInstances", true);
        cfg.announce = sConfigMgr->GetOption<bool>("OllamaDirector.Announce", true);
        cfg.announceChance = std::min<uint32>(100, sConfigMgr->GetOption<uint32>("OllamaDirector.AnnounceChance", 60));
        cfg.debug = sConfigMgr->GetOption<bool>("OllamaDirector.Debug", false);
        cfg.orders = sConfigMgr->GetOption<bool>("OllamaDirector.Orders.Enable", true);
        cfg.maxCommands = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("OllamaDirector.Orders.MaxCommands", 6), 1, 12);
        cfg.confirmSec = std::max<uint32>(10, sConfigMgr->GetOption<uint32>("OllamaDirector.Orders.ConfirmSeconds", 60));
        cfg.taskMaxMin = std::max<uint32>(5, sConfigMgr->GetOption<uint32>("OllamaDirector.Tasks.MaxMinutes", 120));
        cfg.taskStuckSec = std::max<uint32>(60, sConfigMgr->GetOption<uint32>("OllamaDirector.Tasks.StuckSeconds", 300));
        cfg.meetRadius = sConfigMgr->GetOption<float>("OllamaDirector.Tasks.MeetRadius", 30.0f);
        cfg.taskTeleport = sConfigMgr->GetOption<bool>("OllamaDirector.Tasks.AllowTeleport", true);
        while (!cfg.url.empty() && cfg.url.back() == '/')
            cfg.url.pop_back();

        std::string overrides = Trim(sConfigMgr->GetOption<std::string>("OllamaDirector.OverrideCommands", ""));
        cfg.overrideCommands = SplitList(overrides.empty() ? DefaultOverrideCommands : overrides);
    }

    // ------------------------------------------------------------ Befehls-Whitelist für Befehle aus dem LLM

    enum class CmdCheck : uint8
    {
        Allowed,
        Confirm,
        Blocked
    };

    // Erlaubte Playerbots-Befehle (Präfix = ganzer Befehl oder gefolgt von Leerzeichen + Argumenten)
    std::vector<std::string> const AllowedCommands = {
        // Bewegung
        "follow", "stay", "flee", "runaway", "go", "home", "formation", "position", "rtsc", "move from group", "disperse",
        "range", "taxi", "summon", "release", "revive", "spirit healer",
        // Kampf
        "attack", "attack my target", "tank attack", "pull", "pull my target", "pull rti", "pull rti target", "pull back",
        "max dps", "save mana", "focus heal", "focus heal targets", "rti", "target", "tell target", "attackers",
        "tell attackers", "wait for attack time", "grind",
        // Zauber, Haltung, Begleiter
        "cast", "castnc", "buff", "rebuff", "force rebuff", "stance", "cancel", "pet", "pet attack", "aura",
        // Strategien
        "co", "nc", "dps", "tell estimated dps",
        // Gegenstände
        "loot", "add all loot", "roll", "use", "open items", "drink", "equip", "unequip", "equip upgrade", "autogear",
        "outfit", "items", "inv", "item count", "query item usage",
        // Quests
        "accept", "accept quest", "reward", "talk to quest giver", "quests", "query quest", "share", "gossip hello", "talk",
        // Händler und Dienste
        "sell gray", "sell grey", "repair", "buy", "trainer", "bank", "craft", "tame", "enter vehicle", "leave vehicle",
        // Abfragen
        "stats", "spells", "talents", "glyphs", "reputation", "rep", "emblems", "who", "pvp stats", "tell pvp stats",
        "rpg status", "help", "emote", "ready check", "ready", "los",
    };

    // Erlaubt, aber erst nach "ja" des Spielers
    std::vector<std::string> const ConfirmCommands = {
        "trade", "give leader", "invite", "ginvite", "glyph equip", "remove glyph", "talents", "sendmail", "teleport", "de",
        "sell",
    };

    // Strategien, die das LLM nie per co/nc setzen darf (Aufträge, PvP, Debug, Cheats)
    std::unordered_set<std::string> const BlockedStrategies = {
        "cheat", "debug", "debug move", "debug quest", "debug rpg", "debug spell", "duel", "start duel", "pvp",
        "battleground", "bg", "arena", "warsong", "alterac", "arathi", "eye", "isle", "lfg", "new rpg", "rpg", "travel",
        "explore", "guild", "maintenance", "worldbuff", "move random", "map", "map full", "reveal",
    };

    // Befehle, die einen laufenden Auftrag beenden (der Bot soll dann etwas anderes tun)
    std::unordered_set<std::string> const TaskBreakingCommands = {
        "follow", "stay", "flee", "runaway", "go", "summon", "grind", "release", "taxi", "home",
    };

    bool MatchesPrefix(std::string const& low, std::string const& key)
    {
        return low == key || (low.size() > key.size() && low.compare(0, key.size(), key) == 0 && low[key.size()] == ' ');
    }

    CmdCheck CheckCommand(std::string const& cmd, std::string& why)
    {
        std::string low = Lower(Trim(cmd));
        if (low.empty())
        {
            why = "leer";
            return CmdCheck::Blocked;
        }
        if (low.find_first_of("#|\n\r") != std::string::npos ||
            (!sPlayerbotAIConfig.CommandSeparator.empty() && low.find(sPlayerbotAIConfig.CommandSeparator) != std::string::npos))
        {
            why = "unerlaubte Zeichen";
            return CmdCheck::Blocked;
        }

        size_t bestAllowed = 0, bestConfirm = 0;
        for (std::string const& key : AllowedCommands)
            if (MatchesPrefix(low, key))
                bestAllowed = std::max(bestAllowed, key.size());
        for (std::string const& key : ConfirmCommands)
            if (MatchesPrefix(low, key))
                bestConfirm = std::max(bestConfirm, key.size());

        // "attack" hat kein Argument ("attack 2" wäre ein erfundener Befehl)
        if (bestAllowed == 6 && low.compare(0, 6, "attack") == 0 && low != "attack")
        {
            why = "attack ohne Argument";
            return CmdCheck::Blocked;
        }

        // "talents" allein ist eine Abfrage, mit Argumenten ändert es die Talente
        if (bestAllowed == 7 && low.compare(0, 7, "talents") == 0 && low != "talents")
            bestAllowed = 0;

        if (!bestAllowed && !bestConfirm)
        {
            why = "nicht in der Liste";
            return CmdCheck::Blocked;
        }

        // Strategien prüfen: co +a,-b,~c
        if (MatchesPrefix(low, "co") || MatchesPrefix(low, "nc"))
        {
            std::stringstream ss(low.size() > 3 ? low.substr(3) : "");
            std::string item;
            while (std::getline(ss, item, ','))
            {
                item = Trim(item);
                while (!item.empty() && (item[0] == '+' || item[0] == '-' || item[0] == '~'))
                    item.erase(0, 1);
                item = Trim(item);
                if (item.empty() || item == "?")
                    continue;
                if (BlockedStrategies.count(item) || item.compare(0, 5, "debug") == 0)
                {
                    why = "Strategie " + item + " gesperrt";
                    return CmdCheck::Blocked;
                }
            }
        }
        return bestAllowed >= bestConfirm ? CmdCheck::Allowed : CmdCheck::Confirm;
    }

    bool BreaksTask(std::string const& cmd)
    {
        std::string low = Lower(Trim(cmd));
        return TaskBreakingCommands.count(low.substr(0, low.find(' '))) != 0;
    }

    // ------------------------------------------------------------ Zustand (nur Welt-Thread + Chat-Hooks)

    enum class TaskKind : uint8
    {
        None,
        Quests, // eigene Quests abarbeiten
        Travel, // zu einem Ort und dort warten (auch "warte hier")
        Meet,   // zu einem Ort, auf den Spieler warten, dann folgen
        Return, // zum Spieler zurück
        Hunt    // einen bestimmten Gegner suchen, hinlaufen, töten, zurückkommen
    };

    // Erledigung am Ziel, danach kommt der Bot zurück
    enum class Errand : uint8
    {
        None,
        Train, // beim Klassenlehrer lernen
        Bind   // beim Wirt Ruhestein setzen
    };

    struct BotTask
    {
        TaskKind kind = TaskKind::None;
        Errand errand = Errand::None;
        // Handwerk
        bool craftMode = false;                  // gezielt Handwerk ("macht euer Handwerk"), sonst nur nebenbei
        bool fishWanted = false;                 // danach/stattdessen angeln
        bool campfireTried = false;
        uint32 crafted = 0;
        std::map<uint32, uint32> craftedItems;   // Item -> Anzahl (für die Meldung)
        std::unordered_set<uint32> badRecipes;   // Rezepte, die hier nicht gehen
        time_t craftUntil = 0;                   // Zauber läuft noch
        time_t fishingUntil = 0;
        // Quests
        std::vector<uint32> quests;
        std::unordered_map<uint32, uint8> tries;
        std::unordered_set<uint32> skipped;
        uint32 current = 0;
        uint32 done = 0;
        // Reisen
        WorldPosition dest;
        ObjectGuid target; // Ziel ist ein Spieler/Bot (bewegt sich)
        std::string destName;
        bool arrived = false;
        // Treffpunkt an einer Stelle im Ort (Wirt, Schmied …) und Freizeit beim Warten
        uint32 spotFlag = 0;
        uint32 spotEntry = 0;
        time_t nextLeisure = 0;
        uint32 drinks = 0;
        bool drinkPending = false;
        Position counter;                        // vor dem Tresen/NPC (Getränk holen, Händler besuchen)
        time_t awayUntil = 0;                    // gerade beim Tresen/NPC, danach zurück zum Wartepunkt
        bool masterWasAway = false;              // Treffen: Spieler war zwischendurch weg (sonst endet es sofort)
        // Jagd
        ObjectGuid prey;                         // konkreter Gegner (geladen, in der Nähe)
        std::unordered_set<uint32> preyEntries;  // passende creature_template-Einträge (Suche nach Name)
        std::unordered_set<uint64> visitedSpawns;
        bool hasDest = false;                    // gerade unterwegs zu einem Spawnpunkt
        bool attacking = false;
        time_t attackSince = 0;
        ObjectGuid engaged;                      // zuletzt selbst angegriffener Gegner
        std::deque<ObjectGuid> preyQueue;        // weitere Gegner ("tötet alle Skelette")
        uint32 kills = 0;
        uint32 attackFails = 0;
        Position moveTarget;                     // letztes direktes Laufziel (kurze Strecken)
        uint32 spawnTries = 0;
        Intent after = Intent::Follow;           // Haltung nach der Jagd
        float bestDist = FLT_MAX;
        time_t started = 0;
        time_t deadline = 0;
        time_t lastProgress = 0;
    };

    struct DirectedBot
    {
        Intent intent = Intent::Follow;
        time_t pausedUntil = 0;
        ObjectGuid vendor;
        time_t vendorDeadline = 0;
        // beim Bauen der Anfrage berechnet: was gerade sicher erlaubt ist und was das Spiel selbst empfehlen würde
        uint8 allowed = 0;
        Intent recommended = Intent::Follow;
        BotTask task;
        uint64 master = 0; // Spieler, für den Haltung und Auftrag gelten
    };

    constexpr uint8 Bit(Intent intent) { return uint8(1u << uint8(intent)); }

    struct PendingCommand
    {
        uint64 bot;
        std::string cmd;
        time_t expires;
    };

    struct MasterState
    {
        bool enabled = true;
        bool pending = false;
        time_t pendingSince = 0;
        time_t nextDecision = 0;
        uint32 mapId = 0;
        float x = 0, y = 0, z = 0;
        time_t lastMoved = 0;
        std::string wish;
        time_t wishTime = 0;
        std::string lastError;
        std::string lastSummary;
        time_t lastDecision = 0;
        std::string lastOrder;
        time_t lastOrderTime = 0;
        uint32 ordersPending = 0;
        std::vector<PendingCommand> confirm;
        std::deque<std::pair<time_t, std::string>> history; // Gesprächsverlauf Spieler <-> Bots
    };

    std::recursive_mutex stateLock; // rekursiv: Bot-Chat aus ApplyIntent kann Chat-Hooks auslösen
    std::unordered_map<uint64, MasterState> masters;
    std::unordered_map<uint64, DirectedBot> botStates;

    MasterState& MasterFor(Player* player)
    {
        auto [itr, inserted] = masters.try_emplace(player->GetGUID().GetRawValue());
        if (inserted)
        {
            itr->second.enabled = cfg.defaultOn;
            itr->second.lastMoved = time(nullptr);
        }
        return itr->second;
    }

    // Gesprächsverlauf für Anweisungen ("ja" bezieht sich auf die letzte Frage eines Bots, auch von mod-pbc)
    void Note(Player* master, std::string const& who, std::string text)
    {
        if (!master || text.empty())
            return;
        for (char& c : text)
            if (c == '\n' || c == '\r')
                c = ' ';
        if (text.size() > 200)
            text.resize(200);
        auto& h = MasterFor(master).history;
        h.emplace_back(time(nullptr), who + ": " + text);
        while (h.size() > 10)
            h.pop_front();
    }

    struct GroupBot
    {
        Player* bot;
        PlayerbotAI* ai;
    };

    // Bots in der Gruppe, deren Master dieser Spieler ist (anyMap: auch auf anderen Karten, z. B. auf Reisen)
    std::vector<GroupBot> BotsOf(Player* master, bool anyMap = false)
    {
        std::vector<GroupBot> result;
        Group* group = master->GetGroup();
        if (!group)
            return result;

        for (GroupReference* ref = group->GetFirstMember(); ref; ref = ref->next())
        {
            Player* member = ref->GetSource();
            if (!member || member == master || !member->IsInWorld() || (!anyMap && member->GetMapId() != master->GetMapId()))
                continue;
            PlayerbotAI* ai = GET_PLAYERBOT_AI(member);
            if (ai && ai->GetMaster() == master)
                result.push_back({ member, ai });
        }
        return result;
    }

    // ------------------------------------------------------------ Worker-Thread (nur HTTP + JSON)

    enum class JobKind : uint8
    {
        Decide,
        Order
    };

    struct Decision
    {
        std::string name;
        Intent intent = Intent::Keep;
        std::string say;
        std::string reason;
    };

    struct OrderBot
    {
        std::string name;
        std::string intent;
        std::vector<std::string> commands;
        std::string task;
        std::string target;
        std::vector<uint32> quests;
        std::string say;
        std::vector<uint32> attack; // Nummern aus der Gegnerliste der Anfrage
        std::string hunt;  // Name eines Gegners, den der Bot suchen und töten soll
        std::string spot;  // Stelle im Zielort: gasthaus, schmied, bank …
    };

    struct Job
    {
        JobKind kind;
        uint64 master;
        bool openai;
        std::string url;
        std::string apiKey;
        uint32 timeoutSec;
        std::string body;
        bool debug;
        // nur Order
        std::string message;
        uint64 receiver = 0;
        std::vector<uint64> enemies; // Gegnerliste der Anfrage (Nummer = Index + 1)
    };

    struct Result
    {
        JobKind kind = JobKind::Decide;
        uint64 master;
        bool ok = false;
        std::string error;
        std::vector<Decision> decisions;
        std::vector<OrderBot> orders;
        std::string message;
        uint64 receiver = 0;
        std::vector<uint64> enemies;
    };

    class Worker
    {
    public:
        ~Worker() { Stop(); }

        void Push(Job job, bool urgent = false)
        {
            std::lock_guard<std::mutex> guard(_lock);
            if (!_thread.joinable())
            {
                _stop = false;
                _thread = std::thread([this] { Run(); });
            }
            if (urgent)
                _jobs.push_front(std::move(job));
            else
                _jobs.push_back(std::move(job));
            _cv.notify_one();
        }

        std::deque<Result> TakeResults()
        {
            std::lock_guard<std::mutex> guard(_lock);
            std::deque<Result> out;
            out.swap(_results);
            return out;
        }

        void Stop()
        {
            {
                std::lock_guard<std::mutex> guard(_lock);
                _stop = true;
                _jobs.clear();
                _cv.notify_all();
            }
            if (_thread.joinable())
                _thread.join();
        }

    private:
        void Run()
        {
            for (;;)
            {
                Job job;
                {
                    std::unique_lock<std::mutex> guard(_lock);
                    _cv.wait(guard, [this] { return _stop || !_jobs.empty(); });
                    if (_stop)
                        return;
                    job = std::move(_jobs.front());
                    _jobs.pop_front();
                }
                Result result = Ask(job);
                std::lock_guard<std::mutex> guard(_lock);
                _results.push_back(std::move(result));
            }
        }

        static std::vector<std::string> StringList(json const& value)
        {
            std::vector<std::string> out;
            if (value.is_string() && !value.get<std::string>().empty())
                out.push_back(value.get<std::string>());
            else if (value.is_array())
                for (json const& v : value)
                    if (v.is_string() && !v.get<std::string>().empty())
                        out.push_back(v.get<std::string>());
            return out;
        }

        static std::string Str(json const& obj, char const* key)
        {
            if (!obj.is_object() || !obj.contains(key) || !obj[key].is_string())
                return "";
            return obj[key].get<std::string>();
        }

        static Result Ask(Job const& job)
        {
            Result result;
            result.kind = job.kind;
            result.master = job.master;
            result.message = job.message;
            result.receiver = job.receiver;
            result.enemies = job.enemies;

            // Url = Schema+Host[:Port] plus optionaler Basispfad (OpenRouter: https://openrouter.ai/api/v1)
            size_t hostStart = job.url.find("://");
            size_t pathStart = job.url.find('/', hostStart == std::string::npos ? 0 : hostStart + 3);
            std::string origin = pathStart == std::string::npos ? job.url : job.url.substr(0, pathStart);
            std::string basePath = pathStart == std::string::npos ? "" : job.url.substr(pathStart);
            char const* service = job.openai ? "LLM-API" : "Ollama";

            director_httplib::Client client(origin);
            client.set_connection_timeout(5);
            client.set_read_timeout(job.timeoutSec);
            client.set_write_timeout(10);
            director_httplib::Headers headers;
            if (!job.apiKey.empty())
                headers.emplace("Authorization", "Bearer " + job.apiKey);
            headers.emplace("X-Title", "GermanUnityCore mod-ollama-director");

            auto res = client.Post(basePath + (job.openai ? "/chat/completions" : "/api/chat"), headers, job.body, "application/json");
            if (!res)
            {
                result.error = std::string(service) + " nicht erreichbar (" + director_httplib::to_string(res.error()) + ")";
                return result;
            }
            if (res->status != 200)
            {
                result.error = std::string(service) + " HTTP " + std::to_string(res->status) + ": " + res->body.substr(0, 200);
                return result;
            }
            if (job.debug)
                LOG_INFO("server.loading", "[Director] Antwort: {}", res->body);

            json reply = json::parse(res->body, nullptr, false);
            json const* message = nullptr;
            if (!reply.is_discarded() && job.openai && reply.contains("choices") && reply["choices"].is_array() &&
                !reply["choices"].empty())
                message = &reply["choices"][0]["message"];
            else if (!reply.is_discarded() && !job.openai && reply.contains("message"))
                message = &reply["message"];
            if (!message || !message->contains("content") || !(*message)["content"].is_string())
            {
                result.error = std::string("Ungültige Antwort von ") + service;
                return result;
            }
            std::string text = (*message)["content"].get<std::string>();
            // manche Modelle packen JSON trotz json_object in einen ```json-Block
            size_t open = text.find('{'), close = text.rfind('}');
            if (open != std::string::npos && close != std::string::npos && close > open)
                text = text.substr(open, close - open + 1);
            json content = json::parse(text, nullptr, false);
            if (content.is_discarded() || !content.contains("bots") || !content["bots"].is_array())
            {
                result.error = "Modell hat kein gültiges JSON geliefert";
                return result;
            }

            if (job.kind == JobKind::Order)
            {
                for (json const& entry : content["bots"])
                {
                    if (!entry.is_object() || Str(entry, "name").empty())
                        continue;
                    OrderBot o;
                    o.name = Str(entry, "name");
                    o.intent = Lower(Trim(Str(entry, "absicht")));
                    if (entry.contains("befehle"))
                        o.commands = StringList(entry["befehle"]);
                    if (entry.contains("auftrag") && entry["auftrag"].is_object())
                    {
                        json const& a = entry["auftrag"];
                        o.task = Lower(Trim(Str(a, "art")));
                        o.target = Trim(Str(a, "ziel"));
                        o.spot = Lower(Trim(Str(a, "stelle")));
                        if (a.contains("quests") && a["quests"].is_array())
                            for (json const& q : a["quests"])
                                if (q.is_number_unsigned() || q.is_number_integer())
                                    o.quests.push_back(q.get<uint32>());
                    }
                    else if (entry.contains("auftrag") && entry["auftrag"].is_string())
                        o.task = Lower(Trim(entry["auftrag"].get<std::string>()));
                    o.say = Str(entry, "sagen");
                    if (entry.contains("angreifen"))
                    {
                        json const& a = entry["angreifen"];
                        auto add = [&](json const& v) {
                            if ((v.is_number_unsigned() || v.is_number_integer()) && v.get<int64>() > 0)
                                o.attack.push_back(uint32(v.get<int64>()));
                        };
                        if (a.is_array())
                            for (json const& v : a)
                                add(v);
                        else
                            add(a);
                    }
                    o.hunt = Trim(Str(entry, "suchen"));
                    result.orders.push_back(std::move(o));
                }
                result.ok = true;
                return result;
            }

            for (json const& entry : content["bots"])
            {
                if (!entry.is_object() || !entry.contains("name") || !entry.contains("absicht"))
                    continue;
                Decision d;
                d.name = entry.value("name", "");
                if (!ParseIntent(entry.value("absicht", ""), d.intent))
                    continue;
                d.say = entry.value("sagen", "");
                d.reason = entry.value("grund", "");
                result.decisions.push_back(std::move(d));
            }
            result.ok = true;
            return result;
        }

        std::mutex _lock;
        std::condition_variable _cv;
        std::deque<Job> _jobs;
        std::deque<Result> _results;
        std::thread _thread;
        bool _stop = false;
    };

    Worker worker;

    // ------------------------------------------------------------ Umgebung erfassen

    char const* ClassName(uint8 cls)
    {
        switch (cls)
        {
            case CLASS_WARRIOR:      return "Krieger";
            case CLASS_PALADIN:      return "Paladin";
            case CLASS_HUNTER:       return "Jäger";
            case CLASS_ROGUE:        return "Schurke";
            case CLASS_PRIEST:       return "Priester";
            case CLASS_DEATH_KNIGHT: return "Todesritter";
            case CLASS_SHAMAN:       return "Schamane";
            case CLASS_MAGE:         return "Magier";
            case CLASS_WARLOCK:      return "Hexenmeister";
            case CLASS_DRUID:        return "Druide";
            default:                 return "?";
        }
    }

    char const* RoleName(Player* bot)
    {
        if (PlayerbotAI::IsTank(bot))
            return "Tank";
        if (PlayerbotAI::IsHeal(bot))
            return "Heiler";
        return "Schaden";
    }

    std::string ZoneName(WorldObject* obj)
    {
        if (AreaTableEntry const* area = sAreaTableStore.LookupEntry(obj->GetZoneId()))
            return PlayerbotAI::GetLocalizedAreaName(area);
        return "";
    }

    std::list<Unit*> UnitsAround(WorldObject* center, float radius)
    {
        std::list<Unit*> units;
        Acore::AnyUnitInObjectRangeCheck check(center, radius);
        Acore::UnitListSearcher<Acore::AnyUnitInObjectRangeCheck> searcher(center, units, check);
        Cell::VisitObjects(center, searcher, radius);
        return units;
    }

    Creature* NearestVendor(WorldObject* center, Player* viewer, float radius)
    {
        Creature* best = nullptr;
        float bestDist = radius;
        for (Unit* unit : UnitsAround(center, radius))
        {
            Creature* c = unit->ToCreature();
            if (!c || !c->IsVendor() || c->IsHostileTo(viewer))
                continue;
            float d = center->GetDistance(c);
            if (d < bestDist)
            {
                best = c;
                bestDist = d;
            }
        }
        return best;
    }

    uint32 MinDurabilityPct(Player* player)
    {
        uint32 minPct = 100;
        for (uint8 slot = EQUIPMENT_SLOT_START; slot < EQUIPMENT_SLOT_END; ++slot)
        {
            Item* item = player->GetItemByPos(INVENTORY_SLOT_BAG_0, slot);
            if (!item)
                continue;
            uint32 max = item->GetUInt32Value(ITEM_FIELD_MAXDURABILITY);
            if (!max)
                continue;
            minPct = std::min<uint32>(minPct, item->GetUInt32Value(ITEM_FIELD_DURABILITY) * 100 / max);
        }
        return minPct;
    }

    uint32 OpenQuests(Player* player)
    {
        uint32 count = 0;
        for (uint16 i = 0; i < MAX_QUEST_LOG_SIZE; ++i)
            if (uint32 questId = player->GetQuestSlotQuestId(i))
                if (player->GetQuestStatus(questId) == QUEST_STATUS_INCOMPLETE)
                    ++count;
        return count;
    }

    std::string QuestTitle(Quest const* quest, LocaleConstant locale)
    {
        std::string title = quest->GetTitle();
        if (QuestLocale const* ql = sObjectMgr->GetQuestLocale(quest->GetQuestId()))
            ObjectMgr::GetLocaleString(ql->Title, locale, title);
        return title;
    }

    std::string QuestLink(Quest const* quest, LocaleConstant locale)
    {
        std::ostringstream out;
        out << "|cffffff00|Hquest:" << quest->GetQuestId() << ':' << quest->GetQuestLevel() << "|h[" << QuestTitle(quest, locale)
            << "]|h|r";
        return out.str();
    }

    // Quests, die ein Bot allein schaffen kann (keine Dungeons/Raids/PvP/Gruppenquests)
    bool QuestSoloOk(Quest const* quest)
    {
        if (!quest)
            return false;
        switch (quest->GetType())
        {
            case QUEST_TYPE_PVP:
            case QUEST_TYPE_RAID:
            case QUEST_TYPE_DUNGEON:
            case QUEST_TYPE_HEROIC:
            case QUEST_TYPE_RAID_10:
            case QUEST_TYPE_RAID_25:
                return false;
            default:
                break;
        }
        return quest->GetSuggestedPlayers() <= 2;
    }

    // Kleine Modelle (gemma3:4b) wenden Zahlenregeln unzuverlässig an – die harten Regeln rechnet deshalb der Code
    // (empfehlung/erlaubt), das Modell setzt Wünsche des Spielers um und formuliert die Ansage.
    constexpr char const* SystemPrompt =
        "Du steuerst die Begleiter-Bots eines Spielers in World of Warcraft, damit sie selbststaendig handeln. "   // SW: ohne „Classic-Zeit“, gilt in jeder Phase
        "Moegliche Absichten: folgen (beim Spieler bleiben, rasten, reisen), jagen (beim Spieler bleiben und selbststaendig Gegner "
        "in der Naehe angreifen), warten (an der Stelle stehen bleiben), verkaufen (zum Haendler in der Naehe, Plunder verkaufen, "
        "reparieren), beibehalten (nichts aendern).\n"
        "Jeder Bot hat das Feld empfehlung, vom Spiel aus Leben, Mana, Gegnerstufen und Haendler berechnet, und erlaubt (welche "
        "Absichten gerade sicher moeglich sind).\n"
        "Regeln:\n"
        "1. Gibt es einen wunsch_des_spielers, setze ihn um, soweit die Absicht erlaubt ist (z. B. 'wartet' -> warten, "
        "'kommt'/'weiter' -> folgen, 'farmt'/'greift an'/'toetet' -> jagen, 'verkauft'/'repariert' -> verkaufen).\n"
        "2. Sonst nimm die empfehlung.\n"
        "3. Waehle nur Absichten aus erlaubt.\n"
        "Feld sagen: ein kurzer, lockerer Satz auf Deutsch (hoechstens 12 Woerter), den der Bot im Gruppenchat sagt, nur wenn sich "
        "seine Absicht aendert, sonst leer. Keine Emojis, erwaehne nie, dass du eine KI bist. Feld grund: wenige Worte.";

    constexpr char const* OrderPrompt =
        "Du setzt Anweisungen eines World-of-Warcraft-Spielers (Server mit mod-playerbots, Spieldaten englisch/enUS) an seine "
        "Begleiter-Bots um. Du bekommst die nachricht, an wen sie ging (ein einzelner Bot oder die Gruppe) und den Zustand der Bots.\n"
        "Ging die Nachricht an einen einzelnen Bot, betrifft sie nur ihn. In der Gruppe betrifft sie alle Bots, ausser der Spieler "
        "nennt Namen, Klassen oder Rollen ('Arice', 'die Heiler', 'der Tank').\n"
        "Ist die Nachricht keine Anweisung (Plaudern, Frage, Lob, Witz, Gefuehle), antworte {\"bots\":[]}.\n"
        "verlauf enthaelt die letzten Nachrichten zwischen Spieler und Bots. Kurze Antworten wie 'ja', 'mach das', 'genau', 'los' "
        "beziehen sich auf die letzte Frage oder den letzten Vorschlag eines Bots im verlauf: setze dann genau diesen Vorschlag um "
        "(z. B. Bot fragte 'soll ich die Skelette beseitigen?' -> angreifen auf ein Skelett). Ohne passenden Zusammenhang ist 'ja' "
        "keine Anweisung.\n"
        "Pro Bot gibt es drei Werkzeuge. Nimm das einfachste, das passt; kombinieren ist erlaubt.\n"
        "A) absicht: folgen | jagen | warten | verkaufen - NUR setzen, wenn der Spieler eine neue Haltung verlangt; nie die aktuelle "
        "absicht des Bots wiederholen, sonst leer lassen. Einfache Haltungen: 'kommt mit'/'weiter' -> folgen, 'farmt hier'/"
        "'toetet die Woelfe' -> jagen, 'wartet hier' -> warten (bleibt, bis der Spieler etwas anderes sagt), 'verkauft euren Kram' -> verkaufen.\n"
        "B) auftrag: laengere Aufgabe, die der Bot selbststaendig erledigt und dabei im Gruppenchat meldet:\n"
        "   {\"art\":\"quests\"} eigene offene Quests abarbeiten und abgeben, danach zurueckkommen (optional \"quests\":[ids] aus seinem "
        "questlog, sonst alle, die er allein schafft).\n"
        "   {\"art\":\"reisen\",\"ziel\":\"Ort\"} hingehen und dort warten.\n"
        "   {\"art\":\"treffen\",\"ziel\":\"Ort\"} hingehen, dort auf den Spieler warten, dann wieder folgen.\n"
        "   {\"art\":\"zurueck\"} zum Spieler zurueckkommen.   {\"art\":\"abbrechen\"} laufenden Auftrag beenden und folgen.\n"
        "   {\"art\":\"trainieren\"} zum Lehrer der eigenen Klasse gehen, neue Zauber lernen, zurueckkommen ('geht trainieren', "
        "'lernt eure neuen Faehigkeiten').\n"
        "   {\"art\":\"ruhestein\"} im Gasthaus den Ruhestein setzen und zurueckkommen (optional ziel = Ort, sonst das Gasthaus in der "
        "Naehe; 'bindet euch hier', 'setzt euren Ruhestein in Brill').\n"
        "   {\"art\":\"handwerk\"} Berufe ausueben: herstellen, wofuer Rezept und Material da sind (Kochen macht notfalls ein "
        "Lagerfeuer), danach angeln, wenn moeglich. Ohne ziel/stelle hier vor Ort, sonst dort (z. B. stelle gasthaus).\n"
        "   {\"art\":\"angeln\"} ein paar Minuten angeln (hier oder an ziel/stelle).\n"
        "   optional \"stelle\": gasthaus | schmied | haendler | bank | flugmeister | ausbilder | stallmeister | auktionshaus - "
        "eine bestimmte Stelle im Ort, z. B. 'wartet in Brill im Wirtshaus' -> {\"art\":\"treffen\",\"ziel\":\"Brill\",\"stelle\":"
        "\"gasthaus\"}; 'geht zum Schmied' (ohne Ort) -> ziel leer, stelle schmied - nie einen Ort erfinden, den der Spieler nicht "
        "nennt; 'hier' heisst ziel leer, nie die Zone (z. B. Tirisfal) als ziel. Mit auftrag bleibt absicht leer. Wartende Bots vertreiben sich die Zeit selbst "
        "(im Gasthaus mit einem Getraenk).\n"
        "   ziel = englischer Ortsname (Unterstadt=Undercity, Sturmwind=Stormwind, Eisenschmiede=Ironforge, Donnerfels=Thunder Bluff, "
        "Silbermond=Silvermoon, Wegekreuz=Crossroads, Goldhain=Goldshire, Beutebucht=Booty Bay, Ratschet=Ratchet, "
        "Tarrens Muehle=Tarren Mill, Suederstade=Southshore, Brill, Klingenhuegel=Razor Hill, Hafen von Menethil=Menethil Harbor, "
        "Auberdine, Astranaar, Theramore, Gadgetzan, Everlook, Shattrath, Dalaran) oder der Name eines Gruppenmitglieds oder "
        "\"spieler\" (dort, wo der Spieler gerade ist).\n"
        "C) befehle: mod-playerbots-Chatbefehle, die sofort ausgefuehrt werden, hoechstens 6, in sinnvoller Reihenfolge. Zauber-, "
        "Gegenstands- und NPC-Namen ENGLISCH. Nur diese Befehle gibt es:\n"
        "- Bewegung: follow | stay | flee | go <NPC/Objekt in Sichtweite> | summon (Bot sofort zum Spieler holen) | release (Geist "
        "freilassen) | revive | taxi | formation <near|melee|line|circle|arrow|queue|chaos> | range <Meter>\n"
        "- Kampf: attack (eigenes Ziel) | attack my target (Ziel des Spielers) | tank attack | pull my target | pull back | max dps | "
        "save mana | focus heal <Name> | rti <skull|cross|circle|star|square|triangle|diamond|moon> | tell target | attackers\n"
        "- Zauber: cast <Spell> | cast <Spell> on <Name> | castnc <Spell> | buff | rebuff | stance <Name> | "
        "pet <aggressive|defensive|passive|attack|follow|stay> | aura\n"
        "- Strategien: co +x,-y (im Kampf) und nc +x,-y (ausserhalb), z. B. co +aoe, co -aoe, co +tank assist, co +dps assist, "
        "co +passive, co +threat, co +behind, nc +food, nc +loot, nc +gather, nc +mount; co ? und nc ? zeigen die aktiven\n"
        "- Gegenstaende: loot | roll | use <Item> | use <Item> on <Name> | open items | drink | equip <Item> | unequip <Item> | "
        "equip upgrade | autogear | items | item count <Item>\n"
        "- Quests/NPC: accept (Quests des NPCs im Ziel annehmen) | reward <Item> | talk to quest giver | quests | share <Quest> | talk | "
        "gossip hello\n"
        "- Haendler/Dienste: sell gray | repair | buy <Item> | trainer (beim Lehrer im Ziel lernen) | craft <Rezept> | tame | "
        "enter vehicle | leave vehicle | bank\n"
        "- Infos: stats | spells | talents | glyphs | reputation | emblems | who | rpg status | emote <emote> | ready check\n"
        "- Nur nach Rueckfrage beim Spieler (trotzdem moeglich): trade | give leader | invite <Name> | glyph equip | remove glyph | "
        "talents <...> | sendmail | teleport | de <Item> | sell <Item>\n"
        "D) angreifen: Liste von nr aus gegner, die der Bot nacheinander toetet, z. B. [3] oder [1,4,6]. Bei 'alle'/'die Skelette'/"
        "'sie alle' gehoeren ALLE passenden Gegner in die Listen: verteile sie auf die Bots (jeder Bot eine eigene Liste, zusammen "
        "alle passenden nr, naechste zuerst), nicht nur einen pro Bot. Passend heisst: der name passt zur Beschreibung des Spielers "
        "('Skelette' = nur Gegner mit Skelett im Namen, nie Ghule); gibt es weniger passende als Bots, greifen mehrere denselben an. "
        "Nie 'attack <nr>' als Befehl schreiben. Bei einem einzelnen "
        "Gegner: die nr eines Gegners aus der Liste gegner (richtung ist relativ zur Blickrichtung des Spielers, abstand in Metern "
        "vom Spieler) - fuer 'greif den Zombie da rechts an', 'toetet den Elite', 'nimm den hinter mir'. Waehle den Gegner, der zu "
        "Name, Richtung und Beschreibung am besten passt; bei 'den da'/'mein Ziel' den mit ziel_des_spielers. Sollen mehrere Bots "
        "denselben Gegner angreifen, gib jedem dieselbe nr. Sonst angreifen leer []. Der Bot laeuft selbst hin, toetet ihn "
        "und kommt danach zurueck.\n"
        "E) suchen: Name eines Gegners (wie der Spieler ihn nennt, deutsch oder englisch, auch nur ein Teil wie 'Aasfresser') - wenn der "
        "Spieler einen Gegner sucht/finden laesst ('findet einen Aasfresser und toetet ihn', 'holt mir einen Wolf') oder der genannte "
        "Gegner nicht in gegner steht. Der Bot sucht ihn in der Umgebung, laeuft hin, toetet ihn und kommt zurueck. Mit suchen bleibt "
        "angreifen leer.\n"
        "attack my target und pull my target NUR, wenn spieler.ziel gesetzt ist.\n"
        "Regeln: Erfinde keine Befehle. Was nicht geht, lass weg und sag es im Feld sagen. Ein neuer auftrag ersetzt den alten. "
        "Ist unklar, wer oder was gemeint ist, frag im Feld sagen nach und gib keine befehle. Sagt der Spieler 'stopp', 'kommt "
        "zurueck' oder 'lasst das', beende laufende auftraege (art abbrechen oder zurueck).\n"
        "Feld sagen: kurzer, lockerer Satz auf Deutsch (hoechstens 15 Woerter), mit dem der Bot antwortet. Keine Emojis, erwaehne nie, "
        "dass du eine KI bist.\n"
        "Antworte nur mit JSON: {\"bots\":[{\"name\":\"...\",\"absicht\":\"\",\"auftrag\":null,\"befehle\":[],\"angreifen\":[],\"suchen\":\"\",\"sagen\":\"...\"}]}";

    void Recommend(DirectedBot& bs, Player* bot, Player* master, bool moving, uint32 standingSec, uint32 mobs, uint32 elite,
                   uint32 maxMobLevel, bool vendorNear)
    {
        uint32 hp = uint32(bot->GetHealthPct());
        uint32 mana = bot->GetMaxPower(POWER_MANA) ? uint32(bot->GetPowerPct(POWER_MANA)) : 100;
        bool mustRest = hp < 40 || (PlayerbotAI::IsHeal(bot) && mana < 30);
        bool huntOk = !mustRest && mobs > 0 && elite == 0 && maxMobLevel <= bot->GetLevel() + 2 && hp >= 50 && mana >= 40 &&
                      master->GetHealthPct() >= 50.0f;
        bool needVendor = vendorNear && (bot->GetFreeInventorySpace() < 4 || MinDurabilityPct(bot) < 30);

        bs.allowed = Bit(Intent::Follow) | Bit(Intent::Stay);
        if (huntOk)
            bs.allowed |= Bit(Intent::Hunt);
        if (vendorNear)
            bs.allowed |= Bit(Intent::Vendor);
        if (bs.allowed & Bit(bs.intent))
            bs.allowed |= Bit(Intent::Keep);

        if (mustRest || moving)
            bs.recommended = Intent::Follow;
        else if (needVendor)
            bs.recommended = Intent::Vendor;
        else if (huntOk && standingSec >= 8)
            bs.recommended = Intent::Hunt;
        else if (bs.intent == Intent::Stay)
            bs.recommended = Intent::Keep;
        else
            bs.recommended = Intent::Follow;
    }

    json RequestBody(char const* system, std::string const& user, json const* schema, uint32 maxTokens, float temperature)
    {
        json messages = json::array({
            { { "role", "system" }, { "content", system } },
            { { "role", "user" }, { "content", user } },
        });
        json body;
        if (cfg.provider == "openai")
            body = {
                { "model", cfg.model },
                { "temperature", temperature },
                { "max_tokens", maxTokens },
                { "response_format", { { "type", "json_object" } } },
                { "reasoning", { { "enabled", false } } },
                { "messages", messages },
            };
        else
        {
            body = {
                { "model", cfg.model },
                { "stream", false },
                { "keep_alive", "24h" },
                { "format", schema ? *schema : json("json") },
                { "options", { { "temperature", temperature }, { "num_predict", maxTokens } } },
                { "messages", messages },
            };
            // gleicher Kontext wie die anderen Module auf demselben Modell, sonst lädt Ollama den Runner bei jedem Wechsel neu
            if (cfg.numCtx)
                body["options"]["num_ctx"] = cfg.numCtx;
        }
        return body;
    }

    std::string BuildRequest(Player* master, MasterState const& ms, std::vector<GroupBot> const& bots, time_t now)
    {
        LocaleConstant locale = master->GetSession()->GetSessionDbLocaleIndex();

        json state;
        state["spieler"] = {
            { "name", master->GetName() },
            { "stufe", master->GetLevel() },
            { "klasse", ClassName(master->getClass()) },
            { "leben_prozent", uint32(master->GetHealthPct()) },
            { "bewegt_sich", now - ms.lastMoved < 3 },
            { "steht_seit_sekunden", uint32(now - ms.lastMoved) },
            { "zone", ZoneName(master) },
            { "offene_quests", OpenQuests(master) },
        };
        if (!ms.wish.empty() && now - ms.wishTime < 120)
            state["wunsch_des_spielers"] = { { "text", ms.wish }, { "vor_sekunden", uint32(now - ms.wishTime) } };

        uint32 count = 0, elite = 0, minLevel = 255, maxLevel = 0;
        std::vector<std::string> examples;
        Creature* vendor = nullptr;
        float vendorDist = cfg.scanRadius;
        for (Unit* unit : UnitsAround(master, cfg.scanRadius))
        {
            Creature* c = unit->ToCreature();
            if (!c)
                continue;
            if (c->IsVendor() && !c->IsHostileTo(master))
            {
                float d = master->GetDistance(c);
                if (d < vendorDist)
                {
                    vendor = c;
                    vendorDist = d;
                }
                continue;
            }
            if (c->IsCritter() || c->IsCivilian() || c->GetOwnerGUID() || !master->IsValidAttackTarget(c) ||
                !master->isHonorOrXPTarget(c))
                continue;
            ++count;
            if (c->isElite() || c->isWorldBoss())
                ++elite;
            minLevel = std::min<uint32>(minLevel, c->GetLevel());
            maxLevel = std::max<uint32>(maxLevel, c->GetLevel());
            if (examples.size() < 4)
                examples.push_back(c->GetNameForLocaleIdx(locale) + " (" + std::to_string(c->GetLevel()) + ")");
        }
        json mobs = { { "anzahl", count }, { "elite", elite }, { "beispiele", examples } };
        if (count)
            mobs["stufen"] = std::to_string(minLevel) + "-" + std::to_string(maxLevel);
        state["gegner_in_der_naehe"] = mobs;
        state["haendler_in_der_naehe"] = vendor ? json(vendor->GetNameForLocaleIdx(locale)) : json(nullptr);

        bool moving = now - ms.lastMoved < 3;
        json botList = json::array();
        json names = json::array();
        for (GroupBot const& gb : bots)
        {
            DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
            Recommend(bs, gb.bot, master, moving, uint32(now - ms.lastMoved), count, elite, maxLevel, vendor != nullptr);
            json entry = {
                { "name", gb.bot->GetName() },
                { "klasse", ClassName(gb.bot->getClass()) },
                { "rolle", RoleName(gb.bot) },
                { "stufe", gb.bot->GetLevel() },
                { "leben_prozent", uint32(gb.bot->GetHealthPct()) },
                { "abstand_zum_spieler", uint32(gb.bot->GetDistance(master)) },
                { "freie_taschenplaetze", gb.bot->GetFreeInventorySpace() },
                { "haltbarkeit_prozent", MinDurabilityPct(gb.bot) },
                { "aktuelle_absicht", IntentName(bs.intent) },
            };
            entry["mana_prozent"] = gb.bot->GetMaxPower(POWER_MANA) ? json(uint32(gb.bot->GetPowerPct(POWER_MANA))) : json(nullptr);
            entry["empfehlung"] = IntentName(bs.recommended);
            json allowed = json::array();
            for (Intent i : { Intent::Follow, Intent::Hunt, Intent::Stay, Intent::Vendor, Intent::Keep })
                if (bs.allowed & Bit(i))
                    allowed.push_back(IntentName(i));
            entry["erlaubt"] = allowed;
            botList.push_back(entry);
            names.push_back(gb.bot->GetName());
        }
        state["bots"] = botList;

        json intents = json::array();
        for (Intent i : { Intent::Follow, Intent::Hunt, Intent::Stay, Intent::Vendor, Intent::Keep })
            intents.push_back(IntentName(i));

        // Strukturierte Ausgabe: Ollama erzwingt dieses Schema, auch kleine Modelle liefern so gültiges JSON
        json schema = {
            { "type", "object" },
            { "properties", { { "bots", {
                { "type", "array" },
                { "items", {
                    { "type", "object" },
                    { "properties", {
                        { "name", { { "type", "string" }, { "enum", names } } },
                        { "absicht", { { "type", "string" }, { "enum", intents } } },
                        { "grund", { { "type", "string" } } },
                        { "sagen", { { "type", "string" } } },
                    } },
                    { "required", { "name", "absicht", "grund", "sagen" } },
                } },
            } } } },
            { "required", { "bots" } },
        };

        // Ohne Schema-Zwang (OpenAI-kompatibel) steht das Antwortformat zusätzlich im Prompt
        std::string user = "Aktuelle Lage:\n" + state.dump(2) + "\nEntscheide jetzt fuer jeden Bot. "
            "Antworte nur mit JSON: {\"bots\":[{\"name\":\"...\",\"absicht\":\"...\",\"grund\":\"...\",\"sagen\":\"...\"}]}";
        if (cfg.debug)
            LOG_INFO("server.loading", "[Director] Lage für {}: {}", master->GetName(), state.dump());
        return RequestBody(SystemPrompt, user, &schema, 400, cfg.temperature).dump();
    }

    std::string DescribeTask(BotTask const& t)
    {
        switch (t.kind)
        {
            case TaskKind::Quests:
                return "Quests abarbeiten (" + std::to_string(t.done) + " abgegeben, " +
                       std::to_string(t.quests.size() - std::min<size_t>(t.quests.size(), t.done + t.skipped.size())) + " offen)";
            case TaskKind::Travel:
                return "reisen nach " + t.destName + (t.arrived ? " (angekommen, wartet)" : " (unterwegs)");
            case TaskKind::Meet:
                return "treffen in " + t.destName + (t.arrived ? " (angekommen, wartet auf dich)" : " (unterwegs)");
            case TaskKind::Return:
                return "kommt zu dir zurück";
            case TaskKind::Hunt:
                return "jagt " + t.destName + (t.attacking ? " (kämpft)" : t.prey.IsEmpty() ? " (sucht)" : " (läuft hin)");
            default:
                return "";
        }
    }

    // Richtung eines Objekts aus Sicht des Spielers (0 = vorne, gegen den Uhrzeigersinn = links)
    char const* DirectionFrom(Player* viewer, WorldObject* obj)
    {
        static char const* const names[8] = { "vorne", "vorne links", "links", "hinten links", "hinten", "hinten rechts", "rechts",
                                               "vorne rechts" };
        float angle = viewer->GetRelativeAngle(obj);
        int sector = int(std::floor((angle + float(M_PI) / 8.0f) / (float(M_PI) / 4.0f))) % 8;
        return names[sector < 0 ? sector + 8 : sector];
    }

    // Angreifbare Gegner um den Spieler, nächste zuerst
    std::vector<Creature*> EnemiesAround(Player* master, float radius, size_t limit)
    {
        std::vector<Creature*> out;
        for (Unit* unit : UnitsAround(master, radius))
        {
            Creature* c = unit->ToCreature();
            if (!c || !c->IsAlive() || c->IsCritter() || c->GetOwnerGUID() || !master->IsValidAttackTarget(c) || !c->IsVisible())
                continue;
            out.push_back(c);
        }
        std::sort(out.begin(), out.end(), [&](Creature* a, Creature* b) { return master->GetDistance(a) < master->GetDistance(b); });
        if (out.size() > limit)
            out.resize(limit);
        return out;
    }

    std::string BuildOrderRequest(Player* master, std::string const& message, Player* receiver, std::vector<GroupBot> const& bots,
                                  std::vector<uint64>& enemyGuids)
    {
        LocaleConstant locale = master->GetSession()->GetSessionDbLocaleIndex();
        json state;
        state["nachricht"] = message;
        state["an"] = receiver ? receiver->GetName() : "Gruppe";
        {
            json history = json::array();
            time_t now = time(nullptr);
            auto const& h = MasterFor(master).history;
            // letzte Zeile ist die aktuelle Nachricht selbst
            for (size_t i = 0; i + 1 < h.size(); ++i)
                if (now - h[i].first < 300)
                    history.push_back("vor " + std::to_string(now - h[i].first) + " s - " + h[i].second);
            if (!history.empty())
                state["verlauf"] = history;
        }
        json player = {
            { "name", master->GetName() },
            { "stufe", master->GetLevel() },
            { "klasse", ClassName(master->getClass()) },
            { "zone", ZoneName(master) },
        };
        if (Unit* target = master->GetSelectedUnit())
            if (target != master)
                player["ziel"] = target->GetNameForLocaleIdx(locale);
        state["spieler"] = player;

        json enemies = json::array();
        enemyGuids.clear();
        for (Creature* c : EnemiesAround(master, std::max(cfg.scanRadius, 50.0f), 12))
        {
            enemyGuids.push_back(c->GetGUID().GetRawValue());
            json e = {
                { "nr", enemyGuids.size() },
                { "name", c->GetNameForLocaleIdx(locale) },
                { "stufe", c->GetLevel() },
                { "abstand", uint32(master->GetDistance(c)) },
                { "richtung", DirectionFrom(master, c) },
                { "leben_prozent", uint32(c->GetHealthPct()) },
            };
            if (c->isElite() || c->isWorldBoss())
                e["elite"] = true;
            if (c->IsInCombat())
                e["im_kampf"] = true;
            if (master->GetTarget() == c->GetGUID())
                e["ziel_des_spielers"] = true;
            enemies.push_back(e);
        }
        state["gegner"] = enemies;

        json botList = json::array();
        for (GroupBot const& gb : bots)
        {
            DirectedBot fresh; // gehört der Zustand noch zu einem anderen Spieler, gilt er hier nicht (StateOf setzt ihn zurück)
            DirectedBot const& stored = botStates[gb.bot->GetGUID().GetRawValue()];
            DirectedBot const& bs = (stored.master && stored.master != master->GetGUID().GetRawValue()) ? fresh : stored;
            json entry = {
                { "name", gb.bot->GetName() },
                { "klasse", ClassName(gb.bot->getClass()) },
                { "rolle", RoleName(gb.bot) },
                { "stufe", gb.bot->GetLevel() },
                { "leben_prozent", uint32(gb.bot->GetHealthPct()) },
                { "zone", ZoneName(gb.bot) },
                { "absicht", IntentName(bs.intent) },
            };
            entry["mana_prozent"] = gb.bot->GetMaxPower(POWER_MANA) ? json(uint32(gb.bot->GetPowerPct(POWER_MANA))) : json(nullptr);
            entry["abstand_zum_spieler"] = gb.bot->GetMapId() == master->GetMapId() ? json(uint32(gb.bot->GetDistance(master)))
                                                                                    : json("anderer Kontinent");
            entry["auftrag"] = bs.task.kind == TaskKind::None ? json(nullptr) : json(DescribeTask(bs.task));
            json quests = json::array();
            for (uint16 i = 0; i < MAX_QUEST_LOG_SIZE && quests.size() < 25; ++i)
            {
                uint32 questId = gb.bot->GetQuestSlotQuestId(i);
                Quest const* quest = questId ? sObjectMgr->GetQuestTemplate(questId) : nullptr;
                if (!quest)
                    continue;
                QuestStatus status = gb.bot->GetQuestStatus(questId);
                quests.push_back({
                    { "id", questId },
                    { "titel", QuestTitle(quest, locale) },
                    { "status", status == QUEST_STATUS_COMPLETE ? "fertig, abgeben" : status == QUEST_STATUS_FAILED ? "fehlgeschlagen" : "offen" },
                    { "allein_machbar", QuestSoloOk(quest) },
                });
            }
            entry["questlog"] = quests;
            botList.push_back(entry);
        }
        state["bots"] = botList;
        if (cfg.debug)
            LOG_INFO("server.loading", "[Director] Anweisung von {}: {}", master->GetName(), state.dump());
        return RequestBody(OrderPrompt, "Lage:\n" + state.dump(2) + "\nSetze die nachricht um.", nullptr, 700, 0.2f).dump();
    }

    // ------------------------------------------------------------ Absichten anwenden

    void SetPosition(PlayerbotAI* ai, char const* key, Position const* pos, uint32 mapId)
    {
        PositionMap& posMap = ai->GetAiObjectContext()->GetValue<PositionMap&>("position")->Get();
        PositionInfo info = posMap[key];
        if (pos)
            info.Set(pos->GetPositionX(), pos->GetPositionY(), pos->GetPositionZ(), mapId);
        else
            info.Reset();
        posMap[key] = info;
    }

    // Entspricht den Playerbots-Befehlen follow / grind / stay, nur ohne deren Rückmeldung im Flüsterchat
    void ApplyIntent(GroupBot const& gb, DirectedBot& bs, Intent intent, Creature* vendor = nullptr)
    {
        PlayerbotAI* ai = gb.ai;
        switch (intent)
        {
            case Intent::Follow:
                ai->ChangeStrategy("+follow,-grind,-stay,-passive,-move from group,-new rpg", BOT_STATE_NON_COMBAT);
                ai->ChangeStrategy("-stay,-follow,-passive,-grind,-move from group", BOT_STATE_COMBAT);
                SetPosition(ai, "stay", nullptr, 0);
                SetPosition(ai, "return", nullptr, 0);
                break;
            case Intent::Hunt:
                ai->ChangeStrategy("+follow,+grind,-stay,-passive,-move from group,-new rpg", BOT_STATE_NON_COMBAT);
                ai->ChangeStrategy("-stay,-follow,-passive,-move from group", BOT_STATE_COMBAT);
                SetPosition(ai, "stay", nullptr, 0);
                SetPosition(ai, "return", nullptr, 0);
                break;
            case Intent::Stay:
            case Intent::Vendor:
            {
                // Beim Händler: Stay-Position auf den Händler legen, "return to stay position" läuft dann hin
                Position const* target = (intent == Intent::Vendor && vendor) ? static_cast<Position const*>(vendor) : gb.bot;
                ai->ChangeStrategy("+stay,-grind,-passive,-move from group,-new rpg", BOT_STATE_NON_COMBAT);
                ai->ChangeStrategy("+stay,-follow,-passive,-move from group", BOT_STATE_COMBAT);
                SetPosition(ai, "stay", target, gb.bot->GetMapId());
                SetPosition(ai, "return", target, gb.bot->GetMapId());
                if (intent == Intent::Vendor && vendor)
                {
                    bs.vendor = vendor->GetGUID();
                    bs.vendorDeadline = time(nullptr) + 60;
                }
                break;
            }
            default:
                return;
        }
        bs.intent = intent;
    }

    void UpdateVendorVisit(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        if (bs.intent != Intent::Vendor)
            return;
        if (Creature* vendor = gb.bot->GetNPCIfCanInteractWith(bs.vendor, UNIT_NPC_FLAG_VENDOR))
        {
            gb.ai->DoSpecificAction("sell", Event("director", "gray", master), true);
            if (vendor->HasNpcFlag(UNIT_NPC_FLAG_REPAIR))
                gb.ai->DoSpecificAction("repair", Event("director", "", master), true);
            ApplyIntent(gb, bs, Intent::Follow);
        }
        else if (now > bs.vendorDeadline || gb.bot->IsInCombat())
            ApplyIntent(gb, bs, Intent::Follow);
    }

    std::string SanitizeSay(std::string text)
    {
        for (char& c : text)
            if (c == '\n' || c == '\r' || c == '|')
                c = ' ';
        if (text.size() > 160)
        {
            size_t cut = 160;
            while (cut > 0 && (static_cast<unsigned char>(text[cut]) & 0xC0) == 0x80)
                --cut; // nicht mitten in einem UTF-8-Zeichen abschneiden
            text.resize(cut);
        }
        text.erase(0, text.find_first_not_of(" \"'"));
        text.erase(text.find_last_not_of(" \"'") + 1);
        return text;
    }

    // force: ausdrückliche Anweisung des Spielers – Haltung neu setzen, auch wenn sie laut bs.intent schon gilt
    // (die echte Playerbots-Strategie kann abweichen, z. B. nach einem eigenen "stay" des Spielers)
    void Decide(GroupBot const& gb, DirectedBot& bs, Intent want, std::string const& say, bool force = false)
    {
        if (want == Intent::Keep || (want == bs.intent && !force))
            return;
        Creature* vendor = nullptr;
        if (want == Intent::Vendor)
        {
            vendor = NearestVendor(gb.bot, gb.bot, cfg.scanRadius);
            if (!vendor || gb.bot->IsInCombat())
                return;
        }
        ApplyIntent(gb, bs, want, vendor);

        std::string text = SanitizeSay(say);
        if (cfg.announce && !text.empty() && urand(1, 100) <= cfg.announceChance)
            gb.ai->SayToParty(text);
    }

    // ------------------------------------------------------------ Aufträge

    // Meldungen zu Aufträgen gehen immer raus (Gruppenchat, notfalls geflüstert)
    void TaskSay(GroupBot const& gb, Player* master, std::string const& text)
    {
        if (text.empty())
            return;
        if (gb.ai->SayToParty(text))
            Note(master, gb.bot->GetName(), text);
        else if (master)
            gb.bot->Whisper(text, LANG_UNIVERSAL, master); // landet über den Flüster-Hook im Verlauf
    }

    void EnterTaskStrategies(GroupBot const& gb, TaskKind kind)
    {
        // "new rpg" liefert Laufen über weite Strecken (mit Hängen-Erkennung) und das Abarbeiten einer Quest;
        // welchen Status es hat, setzt nur der Director (patches/pb/mod-playerbots/0003)
        if (kind == TaskKind::Quests)
            gb.ai->ChangeStrategy("+new rpg,+grind,+loot,-follow,-stay,-passive,-move from group", BOT_STATE_NON_COMBAT);
        else
            gb.ai->ChangeStrategy("+new rpg,-grind,-follow,-stay,-passive,-move from group", BOT_STATE_NON_COMBAT);
        gb.ai->ChangeStrategy("-follow,-stay,-passive", BOT_STATE_COMBAT);
        SetPosition(gb.ai, "stay", nullptr, 0);
        SetPosition(gb.ai, "return", nullptr, 0);
        gb.ai->rpgInfo.ChangeToIdle();
    }

    // Auftrag beenden, ohne die Haltung zu ändern (das macht der Aufrufer bzw. ein Befehl des Spielers)
    void ClearTask(GroupBot const& gb, DirectedBot& bs)
    {
        if (bs.task.kind == TaskKind::None)
            return;
        gb.ai->ChangeStrategy("-new rpg", BOT_STATE_NON_COMBAT);
        gb.ai->rpgInfo.ChangeToIdle();
        if (gb.bot->getStandState() != UNIT_STAND_STATE_STAND)
            gb.bot->SetStandState(UNIT_STAND_STATE_STAND);
        if (gb.bot->GetUInt32Value(UNIT_NPC_EMOTESTATE))
            gb.bot->SetUInt32Value(UNIT_NPC_EMOTESTATE, 0);
        bs.task = BotTask();
    }

    // Zustand eines Bots für diesen Spieler. Wechselt der Bot den Spieler (neue Gruppe, Söldner, Testfigur),
    // gelten Haltung und Auftrag des alten nicht mehr – sonst sucht er z. B. noch den alten Spieler
    // ("Ich finde … nicht, ich warte hier") und bleibt stehen.
    DirectedBot& StateOf(GroupBot const& gb, Player* master)
    {
        DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
        uint64 id = master ? master->GetGUID().GetRawValue() : 0;
        if (id && bs.master != id)
        {
            if (bs.master)
            {
                ClearTask(gb, bs);
                if (bs.intent != Intent::Follow)
                    ApplyIntent(gb, bs, Intent::Follow);
                bs.pausedUntil = 0;
                bs.vendor.Clear();
                bs.vendorDeadline = 0;
            }
            bs.master = id;
        }
        return bs;
    }

    // Echte Dienst-NPCs: keine Entwickler-Platzhalter ("[DND] …"), anklickbar, mit Untertitel ("Innkeeper", "Armorer" …)
    // NPC-Vorlage ist dem Spieler nicht feindlich (keine Ziele in feindlichen Städten)
    bool FriendlyTemplate(CreatureTemplate const* tmpl, Player* who)
    {
        if (!tmpl || !who)
            return true;
        FactionTemplateEntry const* theirs = sFactionTemplateStore.LookupEntry(tmpl->faction);
        FactionTemplateEntry const* mine = who->GetFactionTemplateEntry();
        return !theirs || !mine || !theirs->IsHostileTo(*mine);
    }

    bool IsServiceNpc(CreatureTemplate const* tmpl, uint32 flag)
    {
        return tmpl && (tmpl->npcflag & flag) && !tmpl->Name.empty() && tmpl->Name[0] != '[' && !tmpl->SubName.empty() &&
               !(tmpl->unit_flags & UNIT_FLAG_NOT_SELECTABLE);
    }

    // Beim Schmied lieber einen echten Schmied als einen Händler, der nebenbei repariert
    bool PreferredService(CreatureTemplate const* tmpl, uint32 flag)
    {
        if (flag != UNIT_NPC_FLAG_REPAIR)
            return false;
        std::string sub = Lower(tmpl->SubName);
        return sub.find("smith") != std::string::npos || sub.find("armorer") != std::string::npos;
    }

    // Warten an der aktuellen Stelle als Auftrag: so zieht die Leine (LeashDistance) den Bot nicht zurück
    void WaitHere(GroupBot const& gb, DirectedBot& bs, std::string const& name, time_t now)
    {
        ClearTask(gb, bs);
        ApplyIntent(gb, bs, Intent::Stay);
        BotTask& t = bs.task;
        t.kind = TaskKind::Travel;
        t.dest = WorldPosition(gb.bot->GetMapId(), gb.bot->GetPositionX(), gb.bot->GetPositionY(), gb.bot->GetPositionZ());
        t.destName = name;
        t.arrived = true;
        t.started = t.lastProgress = now;
        t.deadline = 0;
        t.nextLeisure = now + urand(10, 25);
        // Freizeit je nach Ort: Wirt in der Nähe > Händler/Schmied/Ausbilder > draußen
        Creature* best = nullptr;
        int bestRank = 0;
        for (Unit* unit : UnitsAround(gb.bot, 35.0f))
        {
            Creature* c = unit->ToCreature();
            if (!c || !c->IsAlive() || c->IsHostileTo(gb.bot))
                continue;
            CreatureTemplate const* tmpl = c->GetCreatureTemplate();
            int rank = IsServiceNpc(tmpl, UNIT_NPC_FLAG_INNKEEPER) ? 3 :
                       IsServiceNpc(tmpl, UNIT_NPC_FLAG_VENDOR | UNIT_NPC_FLAG_REPAIR) ? 2 :
                       IsServiceNpc(tmpl, UNIT_NPC_FLAG_TRAINER) ? 1 : 0;
            if (rank > bestRank || (rank && rank == bestRank && best && gb.bot->GetDistance(c) < gb.bot->GetDistance(best)))
            {
                best = c;
                bestRank = rank;
            }
        }
        if (best)
        {
            t.spotFlag = bestRank == 3 ? UNIT_NPC_FLAG_INNKEEPER : bestRank == 2 ? UNIT_NPC_FLAG_VENDOR : UNIT_NPC_FLAG_TRAINER;
            t.spotEntry = best->GetEntry();
            float o = best->GetOrientation();
            float cx = best->GetPositionX() + 3.0f * std::cos(o), cy = best->GetPositionY() + 3.0f * std::sin(o), cz = best->GetPositionZ();
            gb.bot->UpdateAllowedPositionZ(cx, cy, cz);
            t.counter.Relocate(cx, cy, cz);
        }
    }

    // Stay-Position umsetzen (für kurze Gänge zum Tresen/NPC und zurück)
    void SetStayPos(GroupBot const& gb, Position const& pos)
    {
        SetPosition(gb.ai, "stay", &pos, gb.bot->GetMapId());
        SetPosition(gb.ai, "return", &pos, gb.bot->GetMapId());
    }

    void StartReturn(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        ClearTask(gb, bs);
        BotTask& t = bs.task;
        t.kind = TaskKind::Return;
        t.target = master->GetGUID();
        t.destName = master->GetName();
        t.started = t.lastProgress = now;
        t.deadline = now + cfg.taskMaxMin * MINUTE;
        EnterTaskStrategies(gb, t.kind);
        bs.pausedUntil = 0;
    }

    // Wieder folgen – ist der Bot weit weg, kommt er erst zurück
    void BackToMaster(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        ClearTask(gb, bs);
        if (master && (gb.bot->GetMapId() != master->GetMapId() || gb.bot->GetDistance(master) > cfg.leash))
            StartReturn(gb, bs, master, now);
        else
            ApplyIntent(gb, bs, Intent::Follow);
    }

    // Stelle im Ort -> NPC-Flag ("gasthaus" -> Wirt)
    uint32 SpotFlag(std::string const& spot, char const*& label)
    {
        struct Entry { char const* key; uint32 flag; char const* label; };
        static Entry const entries[] = {
            { "gasthaus", UNIT_NPC_FLAG_INNKEEPER, "Gasthaus" }, { "wirt", UNIT_NPC_FLAG_INNKEEPER, "Gasthaus" },
            { "taverne", UNIT_NPC_FLAG_INNKEEPER, "Gasthaus" }, { "inn", UNIT_NPC_FLAG_INNKEEPER, "Gasthaus" },
            { "schmied", UNIT_NPC_FLAG_REPAIR, "Schmied" }, { "repar", UNIT_NPC_FLAG_REPAIR, "Schmied" },
            { "haendler", UNIT_NPC_FLAG_VENDOR, "Händler" }, { "händler", UNIT_NPC_FLAG_VENDOR, "Händler" },
            { "bank", UNIT_NPC_FLAG_BANKER, "Bank" }, { "flug", UNIT_NPC_FLAG_FLIGHTMASTER, "Flugmeister" },
            { "ausbilder", UNIT_NPC_FLAG_TRAINER, "Ausbilder" }, { "lehrer", UNIT_NPC_FLAG_TRAINER, "Ausbilder" },
            { "stall", UNIT_NPC_FLAG_STABLEMASTER, "Stallmeister" }, { "auktion", UNIT_NPC_FLAG_AUCTIONEER, "Auktionshaus" },
        };
        for (Entry const& e : entries)
            if (spot.find(e.key) != std::string::npos)
            {
                label = e.label;
                return e.flag;
            }
        return 0;
    }

    // NPC mit diesem Flag, der am nächsten am Ortspunkt steht; Ziel = ein paar Meter vor ihm (vor dem Tresen)
    bool ResolveSpot(BotTask& t, uint32 mapId, float x, float y, std::string const& spot, std::string const& town, LocaleConstant locale,
                     Player* who = nullptr)
    {
        char const* label = "";
        uint32 flag = SpotFlag(spot, label);
        if (!flag)
            return false;
        CreatureData const* best = nullptr;
        float bestScore = FLT_MAX;
        for (auto const& [spawnId, data] : sObjectMgr->GetAllCreatureData())
        {
            if (data.mapid != mapId || !(data.phaseMask & PHASEMASK_NORMAL))
                continue;
            float d = std::hypot(data.posX - x, data.posY - y);
            if (d >= 400.0f)
                continue;
            CreatureTemplate const* tmpl = sObjectMgr->GetCreatureTemplate(data.id);
            if (!IsServiceNpc(tmpl, flag) || !FriendlyTemplate(tmpl, who))
                continue;
            float score = d - (PreferredService(tmpl, flag) ? 150.0f : 0.0f);
            if (score < bestScore)
            {
                best = &data;
                bestScore = score;
            }
        }
        if (!best)
            return false;
        float ox = best->posX + 3.0f * std::cos(best->orientation);
        float oy = best->posY + 3.0f * std::sin(best->orientation);
        t.dest = WorldPosition(best->mapid, ox, oy, best->posZ);
        t.counter.Relocate(ox, oy, best->posZ);
        t.target.Clear();
        t.spotFlag = flag;
        t.spotEntry = best->id;
        std::string npc;
        if (CreatureTemplate const* tmpl = sObjectMgr->GetCreatureTemplate(best->id))
        {
            npc = tmpl->Name;
            if (CreatureLocale const* cl = sObjectMgr->GetCreatureLocale(best->id))
                ObjectMgr::GetLocaleString(cl->Name, locale, npc);
        }
        t.destName = std::string(label) + (town.empty() ? "" : " in " + town) + (npc.empty() ? "" : " (" + npc + ")");
        return true;
    }

    // game_tele kennt nur englische Namen ("Stormwind", "Goldshire"): Anzeigename aus dem lokalisierten Gebiet
    // (Gebiet/Zone am Punkt, deren englischer Name passt oder damit beginnt, sonst Gebiet gleichen Namens auf der Karte)
    std::string TeleDisplayName(GameTele const* tele)
    {
        auto key = [](std::string text) {
            text = Lower(text);
            text.erase(std::remove(text.begin(), text.end(), ' '), text.end());
            return text;
        };
        std::string want = key(tele->name);
        if (want.empty())
            return tele->name;
        uint32 zoneId = 0, areaId = 0;
        sMapMgr->GetZoneAndAreaId(PHASEMASK_NORMAL, zoneId, areaId, tele->mapId, tele->position_x, tele->position_y, tele->position_z);
        for (uint32 id : { areaId, zoneId })
            if (AreaTableEntry const* area = sAreaTableStore.LookupEntry(id))
                if (area->area_name[LOCALE_enUS] && key(area->area_name[LOCALE_enUS]).rfind(want, 0) == 0)
                    return PlayerbotAI::GetLocalizedAreaName(area);
        for (AreaTableEntry const* area : sAreaTableStore)
            if (area && area->mapid == tele->mapId && area->area_name[LOCALE_enUS] && key(area->area_name[LOCALE_enUS]) == want)
                return PlayerbotAI::GetLocalizedAreaName(area);
        return tele->name;
    }

    // Ortsname -> Position: Gruppenmitglied/Spieler, sonst game_tele (die Orte von .tele)
    bool ResolveDestination(std::string const& name, Player* master, BotTask& t)
    {
        std::string low = Lower(Trim(name));
        if (low.empty())
            return false;
        if (low == "spieler" || low == "hier" || low == "mir" || low == "zu mir" || low == "bei mir" || low == Lower(master->GetName()))
        {
            t.target = master->GetGUID();
            t.destName = master->GetName();
            return true;
        }
        if (Group* group = master->GetGroup())
            for (GroupReference* ref = group->GetFirstMember(); ref; ref = ref->next())
                if (Player* member = ref->GetSource())
                    if (Lower(member->GetName()) == low)
                    {
                        t.target = member->GetGUID();
                        t.destName = member->GetName();
                        return true;
                    }

        std::string noSpace = name;
        noSpace.erase(std::remove(noSpace.begin(), noSpace.end(), ' '), noSpace.end());
        GameTele const* tele = sObjectMgr->GetGameTele(name, true);
        if (!tele)
            tele = sObjectMgr->GetGameTele(noSpace, true);
        if (!tele)
            tele = sObjectMgr->GetGameTele(name, false);
        if (!tele)
            tele = sObjectMgr->GetGameTele(noSpace, false);
        if (!tele)
            return false;
        MapEntry const* map = sMapStore.LookupEntry(tele->mapId);
        if (!map || map->Instanceable())
            return false; // Dungeons/Schlachtfelder sind kein Treffpunkt
        t.dest = WorldPosition(tele->mapId, tele->position_x, tele->position_y, tele->position_z, tele->orientation);
        t.destName = TeleDisplayName(tele);
        return true;
    }

    std::vector<uint32> SoloQuests(Player* bot, std::vector<uint32> const& wanted)
    {
        std::vector<uint32> out;
        for (uint16 i = 0; i < MAX_QUEST_LOG_SIZE; ++i)
        {
            uint32 questId = bot->GetQuestSlotQuestId(i);
            if (!questId || (!wanted.empty() && std::find(wanted.begin(), wanted.end(), questId) == wanted.end()))
                continue;
            QuestStatus status = bot->GetQuestStatus(questId);
            if ((status == QUEST_STATUS_INCOMPLETE || status == QUEST_STATUS_COMPLETE) && QuestSoloOk(sObjectMgr->GetQuestTemplate(questId)))
                out.push_back(questId);
        }
        return out;
    }

    // Kann Playerbots ("new rpg", NewRpgBaseAction::GetQuestPOIPosAndObjectiveIdx) die Quest von hier aus angehen?
    // Es braucht einen Quest-POI für ein offenes Mob-/Gegenstandsziel (bzw. die Abgabe) auf dieser Karte,
    // in der aktuellen Zone und unter 1500 m – sonst bricht "do quest" sofort ab (Erkundungsquests, andere Zonen).
    bool QuestReachableHere(Player* bot, uint32 questId)
    {
        Quest const* quest = sObjectMgr->GetQuestTemplate(questId);
        QuestPOIVector const* pois = sObjectMgr->GetQuestPOIVector(questId);
        if (!quest || !pois)
            return false;
        QuestStatus status = bot->GetQuestStatus(questId);
        std::unordered_set<int32> wanted;
        if (status == QUEST_STATUS_COMPLETE)
            wanted.insert(-1);
        else if (status == QUEST_STATUS_INCOMPLETE)
        {
            auto const& statusMap = bot->getQuestStatusMap();
            auto itr = statusMap.find(questId);
            if (itr == statusMap.end())
                return false;
            for (int i = 0; i < QUEST_OBJECTIVES_COUNT; ++i)
                if (quest->RequiredNpcOrGo[i] && itr->second.CreatureOrGOCount[i] < quest->RequiredNpcOrGoCount[i])
                    wanted.insert(i);
            for (int i = 0; i < QUEST_ITEM_OBJECTIVES_COUNT; ++i)
                if (quest->RequiredItemId[i] && itr->second.ItemCount[i] < quest->RequiredItemCount[i])
                    wanted.insert(QUEST_OBJECTIVES_COUNT + i);
        }
        if (wanted.empty())
            return false;
        Map* map = bot->GetMap();
        for (QuestPOI const& poi : *pois)
        {
            if (poi.MapId != bot->GetMapId() || poi.points.empty() || !wanted.count(poi.ObjectiveIndex))
                continue;
            float x = 0, y = 0;
            for (QuestPOIPoint const& point : poi.points)
            {
                x += point.x;
                y += point.y;
            }
            x /= poi.points.size();
            y /= poi.points.size();
            if (bot->GetDistance2d(x, y) >= 1500.0f)
                continue;
            float z = std::max(map->GetHeight(x, y, MAX_HEIGHT), map->GetWaterLevel(x, y));
            if (z == INVALID_HEIGHT || z == VMAP_INVALID_HEIGHT_VALUE)
                continue;
            if (map->GetZoneId(bot->GetPhaseMask(), x, y, z) == bot->GetZoneId())
                return true;
        }
        return false;
    }

    std::vector<uint32> ReachableQuests(Player* bot, std::vector<uint32> const& quests)
    {
        std::vector<uint32> out;
        for (uint32 questId : quests)
            if (QuestReachableHere(bot, questId))
                out.push_back(questId);
        return out;
    }

    // Nächster freundlicher Lehrer der eigenen Klasse auf dieser Karte; Ziel = vor ihm
    bool FindClassTrainer(Player* bot, Player* master, BotTask& t)
    {
        CreatureData const* best = nullptr;
        float bestDist = 6000.0f;
        for (auto const& [spawnId, data] : sObjectMgr->GetAllCreatureData())
        {
            if (data.mapid != bot->GetMapId() || !(data.phaseMask & PHASEMASK_NORMAL))
                continue;
            float d = bot->GetExactDist2d(data.posX, data.posY);
            if (d >= bestDist)
                continue;
            CreatureTemplate const* tmpl = sObjectMgr->GetCreatureTemplate(data.id);
            if (!IsServiceNpc(tmpl, UNIT_NPC_FLAG_TRAINER) || !FriendlyTemplate(tmpl, bot))
                continue;
            Trainer::Trainer* trainer = sObjectMgr->GetTrainer(data.id);
            if (!trainer || trainer->GetTrainerType() != Trainer::Type::Class || trainer->GetTrainerRequirement() != bot->getClass())
                continue;
            best = &data;
            bestDist = d;
        }
        if (!best)
            return false;
        float ox = best->posX + 3.0f * std::cos(best->orientation);
        float oy = best->posY + 3.0f * std::sin(best->orientation);
        t.dest = WorldPosition(best->mapid, ox, oy, best->posZ);
        t.counter.Relocate(ox, oy, best->posZ);
        t.spotFlag = UNIT_NPC_FLAG_TRAINER;
        t.spotEntry = best->id;
        LocaleConstant locale = master ? master->GetSession()->GetSessionDbLocaleIndex() : LOCALE_enUS;
        std::string npc = sObjectMgr->GetCreatureTemplate(best->id)->Name;
        if (CreatureLocale const* cl = sObjectMgr->GetCreatureLocale(best->id))
            ObjectMgr::GetLocaleString(cl->Name, locale, npc);
        t.destName = npc;
        return true;
    }

    // Startet einen Auftrag; false + Ansage, wenn er nicht geht
    bool StartTask(GroupBot const& gb, DirectedBot& bs, Player* master, OrderBot const& orderIn, time_t now)
    {
        // Ruhestein = zum Wirt; Handwerk/Angeln mit Ort = dorthin reisen
        OrderBot order = orderIn;
        Errand errand = Errand::None;
        bool craft = order.task == "handwerk" || order.task == "angeln";
        if (order.task == "ruhestein")
        {
            errand = Errand::Bind;
            order.spot = "gasthaus";
            order.task = "reisen";
        }
        else if (craft && (!order.target.empty() || !order.spot.empty()))
            order.task = "reisen";
        std::string const& art = order.task;
        if (art == "abbrechen" || art == "stopp")
        {
            BackToMaster(gb, bs, master, now);
            return true;
        }
        if (art == "zurueck" || art == "zurück")
        {
            BackToMaster(gb, bs, master, now);
            return true;
        }

        if (craft && art != "reisen")
        {
            // Handwerk hier vor Ort
            WaitHere(gb, bs, "hier", now);
            bs.task.craftMode = orderIn.task == "handwerk";
            bs.task.fishWanted = true;
            bs.task.nextLeisure = now + 2;
            bs.pausedUntil = 0;
            return true;
        }

        BotTask t;
        t.errand = errand;
        t.craftMode = craft && orderIn.task == "handwerk";
        t.fishWanted = craft;
        if (art == "trainieren")
        {
            t.kind = TaskKind::Travel;
            t.errand = Errand::Train;
            if (!FindClassTrainer(gb.bot, master, t))
            {
                TaskSay(gb, master, "Ich finde hier keinen Lehrer für meine Klasse.");
                return false;
            }
        }
        else if (art == "quests")
        {
            t.kind = TaskKind::Quests;
            t.quests = ReachableQuests(gb.bot, SoloQuests(gb.bot, order.quests));
            if (t.quests.empty() && !order.quests.empty())
                t.quests = ReachableQuests(gb.bot, SoloQuests(gb.bot, {}));
            if (t.quests.empty())
            {
                TaskSay(gb, master, SoloQuests(gb.bot, {}).empty() ? "Ich habe keine offenen Quests, die ich allein schaffe." :
                                                                     "Hier in der Gegend habe ich keine Quest, die ich allein schaffe.");
                return false;
            }
        }
        else if (art == "reisen" || art == "treffen")
        {
            t.kind = art == "reisen" ? TaskKind::Travel : TaskKind::Meet;
            LocaleConstant locale = master->GetSession()->GetSessionDbLocaleIndex();
            bool resolved = !order.target.empty() && ResolveDestination(order.target, master, t);
            if (!order.target.empty() && !resolved)
            {
                TaskSay(gb, master, "Ich weiß nicht, wo \"" + SanitizeSay(order.target) + "\" ist.");
                return false;
            }
            if (!order.spot.empty())
            {
                // Mittelpunkt: der genannte Ort, sonst dort, wo der Spieler gerade ist
                uint32 mapId = master->GetMapId();
                float cx = master->GetPositionX(), cy = master->GetPositionY();
                std::string town = resolved ? t.destName : ZoneName(master);
                if (resolved && t.target.IsEmpty())
                {
                    mapId = t.dest.GetMapId();
                    cx = t.dest.GetPositionX();
                    cy = t.dest.GetPositionY();
                }
                if (!ResolveSpot(t, mapId, cx, cy, order.spot, town, locale, master))
                {
                    if (!resolved)
                    {
                        TaskSay(gb, master, "Hier in der Nähe finde ich kein " + SanitizeSay(order.spot) + ".");
                        return false;
                    }
                    TaskSay(gb, master, "Ein " + SanitizeSay(order.spot) + " finde ich in " + t.destName + " nicht, ich warte in der Ortsmitte.");
                }
            }
            else if (!resolved)
            {
                TaskSay(gb, master, "Wohin denn genau?");
                return false;
            }
            if (t.target == gb.bot->GetGUID())
                return false;
            if (t.target.IsEmpty() && t.dest.GetMapId() != gb.bot->GetMapId() && !cfg.taskTeleport)
            {
                TaskSay(gb, master, "Nach " + t.destName + " komme ich von hier zu Fuß nicht hin.");
                return false;
            }
        }
        else
            return false;

        ClearTask(gb, bs);
        t.started = t.lastProgress = now;
        t.deadline = now + cfg.taskMaxMin * MINUTE;
        bs.task = std::move(t);
        bs.pausedUntil = 0;
        EnterTaskStrategies(gb, bs.task.kind);
        return true;
    }

    void Arrive(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        BotTask& t = bs.task;
        switch (t.kind)
        {
            case TaskKind::Return:
                ClearTask(gb, bs);
                ApplyIntent(gb, bs, Intent::Follow);
                return;
            case TaskKind::Travel:
            case TaskKind::Meet:
            {
                gb.ai->ChangeStrategy("-new rpg", BOT_STATE_NON_COMBAT);
                gb.ai->rpgInfo.ChangeToIdle();
                ApplyIntent(gb, bs, Intent::Stay);
                t.arrived = true;
                t.nextLeisure = now + (t.craftMode ? 3 : urand(8, 20));
                // Erledigung am Ziel (Lehrer, Ruhestein), danach zurück
                if (t.errand != Errand::None)
                {
                    Creature* npc = t.spotEntry ? gb.bot->FindNearestCreature(t.spotEntry, 12.0f) : nullptr;
                    std::string msg;
                    if (t.errand == Errand::Train)
                    {
                        uint32 learned = 0;
                        if (npc)
                            if (Trainer::Trainer* trainer = sObjectMgr->GetTrainer(npc->GetEntry()))
                                for (int pass = 0; pass < 3; ++pass) // manche Zauber setzen andere voraus
                                {
                                    bool any = false;
                                    for (Trainer::Spell const& spell : trainer->GetSpells())
                                        if (trainer->CanTeachSpell(gb.bot, &spell) && gb.bot->HasEnoughMoney(spell.MoneyCost))
                                        {
                                            trainer->TeachSpell(npc, gb.bot, spell.SpellId);
                                            ++learned;
                                            any = true;
                                        }
                                    if (!any)
                                        break;
                                }
                        msg = !npc ? "Mein Lehrer ist gerade nicht da." :
                              learned ? "Habe " + std::to_string(learned) + " neue Zauber gelernt." :
                                        "Nichts Neues zu lernen – oder mir fehlt das Gold.";
                    }
                    else if (t.errand == Errand::Bind)
                    {
                        if (npc)
                        {
                            gb.bot->SetHomebind(WorldLocation(gb.bot->GetMapId(), gb.bot->GetPositionX(), gb.bot->GetPositionY(),
                                                              gb.bot->GetPositionZ(), gb.bot->GetOrientation()), gb.bot->GetAreaId());
                            msg = "Ruhestein gesetzt: " + t.destName + ".";
                        }
                        else
                            msg = "Der Wirt ist gerade nicht da.";
                    }
                    TaskSay(gb, master, msg);
                    if (master)
                        BackToMaster(gb, bs, master, now);
                    else
                        ClearTask(gb, bs);
                    return;
                }
                // beim Schmied/Händler gleich Plunder verkaufen und reparieren – bei "treffen" danach zurück
                if (t.spotEntry && (t.spotFlag & (UNIT_NPC_FLAG_REPAIR | UNIT_NPC_FLAG_VENDOR)))
                {
                    if (Creature* npc = gb.bot->FindNearestCreature(t.spotEntry, 10.0f))
                    {
                        if (npc->HasNpcFlag(UNIT_NPC_FLAG_VENDOR))
                            gb.ai->DoSpecificAction("sell", Event("director", "gray", master), true);
                        if (npc->HasNpcFlag(UNIT_NPC_FLAG_REPAIR))
                            gb.ai->DoSpecificAction("repair", Event("director", "", master), true);
                    }
                    if (t.kind == TaskKind::Meet && master)
                    {
                        TaskSay(gb, master, "Plunder verkauft und repariert, ich komme zurück.");
                        BackToMaster(gb, bs, master, now);
                        return;
                    }
                }
                TaskSay(gb, master, t.kind == TaskKind::Meet ? "Bin da: " + t.destName + ". Ich warte hier auf dich." :
                                                                "Bin angekommen: " + t.destName + ".");
                return;
            }
            default:
                return;
        }
    }

    // Getränk vom Wirt: Name wie "Ale", "Malt", "Mead" … zuerst, sonst irgendein Getränk; Preis vom Bot bezahlt
    ItemTemplate const* PickDrink(uint32 vendorEntry, Player* bot)
    {
        VendorItemData const* items = sObjectMgr->GetNpcVendorItemList(vendorEntry);
        if (!items)
            return nullptr;
        static char const* const booze[] = { "ale", "malt", "mead", "wine", "beer", "brew", "grog", "rum", "cider", "stout", "port", "whisk" };
        static char const* const soft[] = { "water", "juice", "milk", "tea", "drink" };
        ItemTemplate const* fallback = nullptr;
        std::vector<ItemTemplate const*> alcohol;
        for (VendorItem const* vi : items->m_items)
        {
            if (!vi)
                continue;
            ItemTemplate const* proto = sObjectMgr->GetItemTemplate(vi->item);
            if (!proto || proto->Class != ITEM_CLASS_CONSUMABLE || proto->SubClass != ITEM_SUBCLASS_FOOD ||
                proto->RequiredLevel > bot->GetLevel() || proto->Spells[0].SpellId <= 0 || proto->BuyPrice < 0 ||
                !bot->HasEnoughMoney(uint32(proto->BuyPrice)))
                continue;
            std::string name = Lower(proto->Name1);
            for (char const* b : booze)
                if (name.find(b) != std::string::npos)
                {
                    alcohol.push_back(proto);
                    break;
                }
            if (!fallback)
                for (char const* w : soft)
                    if (name.find(w) != std::string::npos)
                    {
                        fallback = proto;
                        break;
                    }
        }
        if (!alcohol.empty())
            return alcohol[urand(0, alcohol.size() - 1)];
        // Wirt ohne Bier (z. B. Brill): meistens trotzdem ein Donnerbräu oder Rhapsody Malt (50 Kupfer)
        if (!fallback || urand(1, 100) <= 70)
            for (uint32 id : { urand(0, 1) ? 2686u : 2894u, 2686u })
                if (ItemTemplate const* beer = sObjectMgr->GetItemTemplate(id))
                    if (beer->Spells[0].SpellId > 0 && beer->BuyPrice >= 0 && bot->HasEnoughMoney(uint32(beer->BuyPrice)))
                        return beer;
        return fallback;
    }

    // ------------------------------------------------------------ Handwerk

    bool HasFishingPole(Player* bot)
    {
        auto isPole = [](Item* item) {
            return item && item->GetTemplate()->Class == ITEM_CLASS_WEAPON && item->GetTemplate()->SubClass == ITEM_SUBCLASS_WEAPON_FISHING_POLE;
        };
        if (isPole(bot->GetItemByPos(INVENTORY_SLOT_BAG_0, EQUIPMENT_SLOT_MAINHAND)))
            return true;
        for (uint8 slot = INVENTORY_SLOT_ITEM_START; slot < INVENTORY_SLOT_ITEM_END; ++slot)
            if (isPole(bot->GetItemByPos(INVENTORY_SLOT_BAG_0, slot)))
                return true;
        for (uint8 bag = INVENTORY_SLOT_BAG_START; bag < INVENTORY_SLOT_BAG_END; ++bag)
            if (Bag* b = bot->GetBagByPos(bag))
                for (uint32 j = 0; j < b->GetBagSize(); ++j)
                    if (isPole(b->GetItemByPos(j)))
                        return true;
        return false;
    }

    bool CanFish(Player* bot) { return bot->HasSkill(SKILL_FISHING) && HasFishingPole(bot); }

    // Bestes Rezept, für das Material und Werkzeug da sind (Skill-Gewinn bevorzugt); 0 = nichts
    uint32 BestRecipe(Player* bot, BotTask const& t, uint32* skillOut = nullptr)
    {
        if (bot->GetFreeInventorySpace() == 0)
            return 0;
        uint32 best = 0, bestSkill = 0;
        int bestPrio = -1;
        for (auto const& [spellId, ps] : bot->GetSpellMap())
        {
            if (!ps || ps->State == PLAYERSPELL_REMOVED || !ps->Active || t.badRecipes.count(spellId))
                continue;
            SpellInfo const* si = sSpellMgr->GetSpellInfo(spellId);
            if (!si || !si->HasEffect(SPELL_EFFECT_CREATE_ITEM))
                continue;
            SkillLineAbilityEntry const* sla = nullptr;
            auto bounds = sSpellMgr->GetSkillLineAbilityMapBounds(spellId);
            for (auto itr = bounds.first; itr != bounds.second && !sla; ++itr)
                sla = itr->second;
            if (!sla)
                continue;
            SkillLineEntry const* line = sSkillLineStore.LookupEntry(sla->SkillLine);
            if (!line || (line->categoryId != SKILL_CATEGORY_PROFESSION && line->categoryId != SKILL_CATEGORY_SECONDARY))
                continue;
            bool ok = true;
            for (uint8 r = 0; r < MAX_SPELL_REAGENTS && ok; ++r)
                if (si->Reagent[r] > 0 && !bot->HasItemCount(uint32(si->Reagent[r]), si->ReagentCount[r]))
                    ok = false;
            for (uint8 r = 0; r < 2 && ok; ++r)
                if (si->Totem[r] && !bot->HasItemCount(si->Totem[r], 1))
                    ok = false;
            if (!ok)
                continue;
            uint32 skill = bot->GetSkillValue(sla->SkillLine);
            int prio = skill < sla->TrivialSkillLineRankLow ? 2 : skill < sla->TrivialSkillLineRankHigh ? 1 : 0;
            if (prio > bestPrio)
            {
                best = spellId;
                bestPrio = prio;
                bestSkill = sla->SkillLine;
            }
        }
        if (skillOut)
            *skillOut = bestSkill;
        return best;
    }

    // Ein Stück herstellen; true = Zauber läuft (oder Lagerfeuer wird gemacht)
    bool TryCraft(GroupBot const& gb, BotTask& t, time_t now)
    {
        Player* bot = gb.bot;
        for (int attempt = 0; attempt < 3; ++attempt)
        {
            uint32 skill = 0;
            uint32 spellId = BestRecipe(bot, t, &skill);
            if (!spellId)
                return false;
            if (bot->IsSitState())
                bot->SetStandState(UNIT_STAND_STATE_STAND);
            SpellInfo const* si = sSpellMgr->GetSpellInfo(spellId);
            SpellCastResult result = bot->CastSpell(bot, spellId, false);
            if (result == SPELL_CAST_OK)
            {
                t.craftUntil = now + time_t(si->CalcCastTime() / 1000) + 2;
                ++t.crafted;
                for (SpellEffectInfo const& eff : si->GetEffects())
                    if (eff.Effect == SPELL_EFFECT_CREATE_ITEM && eff.ItemType)
                        ++t.craftedItems[eff.ItemType];
                if (cfg.debug)
                    LOG_INFO("server.loading", "[Director] {} stellt her: {}", bot->GetName(), si->SpellName[0]);
                return true;
            }
            // Kochen ohne Feuer: einfaches Lagerfeuer (Spell 818), wenn er es kann
            if (result == SPELL_FAILED_REQUIRES_SPELL_FOCUS && skill == SKILL_COOKING && !t.campfireTried && bot->HasSpell(818))
            {
                t.campfireTried = true;
                if (bot->CastSpell(bot, 818, false) == SPELL_CAST_OK)
                {
                    t.craftUntil = now + 4;
                    bot->Say("Ich mach mal ein Feuer an.", LANG_UNIVERSAL);
                    return true;
                }
            }
            t.badRecipes.insert(spellId); // hier nicht möglich (Feuer, Amboss, Schmiede …): nächstes Rezept
        }
        return false;
    }

    std::string CraftSummary(BotTask const& t, LocaleConstant locale)
    {
        std::ostringstream out;
        bool first = true;
        for (auto const& [itemId, count] : t.craftedItems)
        {
            ItemTemplate const* proto = sObjectMgr->GetItemTemplate(itemId);
            if (!proto)
                continue;
            std::string name = proto->Name1;
            if (ItemLocale const* il = sObjectMgr->GetItemLocale(itemId))
                ObjectMgr::GetLocaleString(il->Name, locale, name);
            out << (first ? "" : ", ") << count << "x " << name;
            first = false;
        }
        return out.str();
    }

    void StopFishing(GroupBot const& gb, BotTask& t, Position const& home)
    {
        t.fishingUntil = 0;
        gb.ai->ChangeStrategy("-master fishing,+stay", BOT_STATE_NON_COMBAT);
        SetStayPos(gb, home);
        gb.bot->GetMotionMaster()->MovePoint(0, home.GetPositionX(), home.GetPositionY(), home.GetPositionZ());
    }

    // Wartende Bots vertreiben sich die Zeit je nach Ort: im Gasthaus ein Getränk am Tresen, bei Händlern/Schmieden mal
    // vorbeischauen, sonst sitzen, Emotes, ein paar Schritte. Danach immer zurück zum Wartepunkt (t.dest).
    void TickLeisure(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        BotTask& t = bs.task;
        Player* bot = gb.bot;
        if (bot->IsInCombat())
            return;
        LocaleConstant locale = master ? master->GetSession()->GetSessionDbLocaleIndex() : LOCALE_enUS;
        bool inn = t.spotFlag == UNIT_NPC_FLAG_INNKEEPER;
        Position home(t.dest.GetPositionX(), t.dest.GetPositionY(), t.dest.GetPositionZ());

        // Gang zum Tresen/NPC vorbei: zurück an den Wartepunkt
        if (t.awayUntil && now >= t.awayUntil && !t.drinkPending)
        {
            t.awayUntil = 0;
            if (bot->IsSitState())
                bot->SetStandState(UNIT_STAND_STATE_STAND);
            SetStayPos(gb, home);
            bot->GetMotionMaster()->MovePoint(0, home.GetPositionX(), home.GetPositionY(), home.GetPositionZ());
            t.nextLeisure = now + urand(15, 30);
            return;
        }
        // Handwerk läuft (Zauber) bzw. Angeln läuft
        if (t.craftUntil && now < t.craftUntil)
            return;
        t.craftUntil = 0;
        if (t.fishingUntil)
        {
            if (now >= t.fishingUntil || !gb.ai->HasStrategy("master fishing", BOT_STATE_NON_COMBAT))
            {
                StopFishing(gb, t, home);
                TaskSay(gb, master, "Genug geangelt.");
                t.nextLeisure = now + urand(20, 40);
            }
            return;
        }
        if (now < t.nextLeisure || (bot->isMoving() && !t.drinkPending))
            return;

        // gezieltes Handwerk: Stück für Stück, dann angeln (wenn möglich), dann Meldung
        if (t.craftMode)
        {
            t.nextLeisure = now + 2;
            if (TryCraft(gb, t, now))
                return;
            t.craftMode = false;
            std::string summary = CraftSummary(t, locale);
            TaskSay(gb, master, summary.empty() ? "Für mein Handwerk fehlt mir gerade das Material." : "Fertig mit dem Handwerk: " + summary + ".");
            if (t.fishWanted && CanFish(bot))
            {
                t.fishWanted = false;
                gb.ai->ChangeStrategy("-stay,+master fishing", BOT_STATE_NON_COMBAT);
                t.fishingUntil = now + 300;
                TaskSay(gb, master, "Ich angle noch ein bisschen.");
            }
            t.nextLeisure = now + urand(20, 40);
            return;
        }
        if (t.fishWanted && CanFish(bot))
        {
            // "geht angeln"
            t.fishWanted = false;
            gb.ai->ChangeStrategy("-stay,+master fishing", BOT_STATE_NON_COMBAT);
            t.fishingUntil = now + 300;
            return;
        }

        if (t.drinkPending)
        {
            t.drinkPending = false;
            Creature* npc = t.spotEntry ? bot->FindNearestCreature(t.spotEntry, 10.0f) : nullptr;
            if (npc)
                bot->SetFacingToObject(npc);
            if (inn)
            {
                ItemTemplate const* drink = npc ? PickDrink(t.spotEntry, bot) : nullptr;
                if (drink && bot->ModifyMoney(-int32(drink->BuyPrice), false))
                {
                    std::string name = drink->Name1;
                    if (ItemLocale const* il = sObjectMgr->GetItemLocale(drink->ItemId))
                        ObjectMgr::GetLocaleString(il->Name, locale, name);
                    if (urand(0, 1))
                        bot->Say((urand(0, 1) ? "Ein " : "Noch ein ") + name + ", bitte!", LANG_UNIVERSAL);
                    bot->SetStandState(UNIT_STAND_STATE_SIT);
                    bot->CastSpell(bot, uint32(drink->Spells[0].SpellId), true);
                    ++t.drinks;
                    if (cfg.debug)
                        LOG_INFO("server.loading", "[Director] {} trinkt {} ({} Kupfer)", bot->GetName(), drink->Name1, drink->BuyPrice);
                }
            }
            else if (npc)
            {
                // beim Händler/Schmied/Ausbilder: kurz plaudern, Ware anschauen
                bot->HandleEmoteCommand(urand(0, 1) ? EMOTE_ONESHOT_TALK : EMOTE_ONESHOT_POINT);
                if (urand(1, 100) <= 30)
                {
                    static char const* const lines[] = { "Was kostet das hier?", "Schöne Ware habt Ihr.", "Hm, vielleicht später.",
                                                         "Habt Ihr auch was Besseres?" };
                    bot->Say(lines[urand(0, 3)], LANG_UNIVERSAL);
                }
            }
            t.awayUntil = now + urand(inn ? 30 : 10, inn ? 60 : 20); // am Tresen sitzen bleiben, dann zurück
            t.nextLeisure = t.awayUntil + 5;
            return;
        }

        t.nextLeisure = now + urand(10, 30);
        if (bot->GetUInt32Value(UNIT_NPC_EMOTESTATE))
            bot->SetUInt32Value(UNIT_NPC_EMOTESTATE, 0); // Tanzen o. Ä. vom letzten Mal beenden
        uint32 roll = urand(1, 100);
        // nebenbei basteln (ohne Meldung)
        if (roll <= 12 && !t.awayUntil && TryCraft(gb, t, now))
            return;
        bool canVisit = t.spotEntry && t.counter.GetPositionX() != 0.0f && !t.awayUntil;
        if (canVisit && ((inn && roll <= 30 && t.drinks < 4) || (!inn && roll <= 12)))
        {
            // zum Tresen/NPC gehen, beim nächsten Takt bestellen bzw. plaudern
            if (bot->IsSitState() || bot->getStandState() != UNIT_STAND_STATE_STAND)
                bot->SetStandState(UNIT_STAND_STATE_STAND);
            SetStayPos(gb, t.counter);
            bot->GetMotionMaster()->MovePoint(0, t.counter.GetPositionX(), t.counter.GetPositionY(), t.counter.GetPositionZ());
            t.drinkPending = true;
            t.nextLeisure = now + 6;
            if (cfg.debug)
                LOG_INFO("server.loading", "[Director] {} Freizeit: geht zum Tresen/NPC", bot->GetName());
            return;
        }

        // ein anderer wartender Bot in der Nähe: mit dem unterhält er sich
        Player* buddy = nullptr;
        if (master)
            for (GroupBot const& other : BotsOf(master, true))
                if (other.bot != bot && other.bot->GetMapId() == bot->GetMapId() && bot->GetDistance(other.bot) < 12.0f)
                {
                    BotTask const& ot = botStates[other.bot->GetGUID().GetRawValue()].task;
                    if (ot.arrived && (ot.kind == TaskKind::Travel || ot.kind == TaskKind::Meet))
                    {
                        buddy = other.bot;
                        break;
                    }
                }

        std::string what;
        uint32 r = urand(1, 100);
        if (bot->getStandState() != UNIT_STAND_STATE_STAND)
        {
            // sitzend/kniend: essen und trinken, plaudern, aufstehen
            if (r <= 35)
            {
                bot->HandleEmoteCommand(EMOTE_ONESHOT_EAT);
                what = "isst/trinkt im Sitzen";
            }
            else if (r <= 70)
            {
                if (buddy)
                    bot->SetFacingToObject(buddy);
                bot->HandleEmoteCommand(urand(0, 2) ? EMOTE_ONESHOT_TALK : EMOTE_ONESHOT_LAUGH);
                what = buddy ? "plaudert im Sitzen mit " + buddy->GetName() : "redet vor sich hin";
            }
            else
            {
                bot->SetStandState(UNIT_STAND_STATE_STAND);
                t.nextLeisure = now + urand(3, 8);
                what = "steht auf";
            }
        }
        else if (r <= 25)
        {
            bot->SetStandState(urand(0, 3) ? UNIT_STAND_STATE_SIT : UNIT_STAND_STATE_KNEEL);
            what = "setzt sich";
        }
        else if (r <= 42)
        {
            bot->SetFacingTo(frand(0.0f, 2.0f * float(M_PI)));
            if (urand(0, 1))
                bot->HandleEmoteCommand(urand(0, 1) ? EMOTE_ONESHOT_POINT : EMOTE_ONESHOT_QUESTION);
            what = "schaut sich um";
        }
        else if (r <= 62 && buddy)
        {
            static uint32 const chat[] = { EMOTE_ONESHOT_TALK, EMOTE_ONESHOT_TALK, EMOTE_ONESHOT_LAUGH, EMOTE_ONESHOT_YES,
                                           EMOTE_ONESHOT_NO, EMOTE_ONESHOT_APPLAUD, EMOTE_ONESHOT_QUESTION };
            bot->SetFacingToObject(buddy);
            bot->HandleEmoteCommand(chat[urand(0, 6)]);
            what = "unterhält sich mit " + buddy->GetName();
        }
        else if (r <= 80)
        {
            if (inn)
            {
                static uint32 const innEmotes[] = { EMOTE_ONESHOT_CHEER, EMOTE_ONESHOT_LAUGH, EMOTE_ONESHOT_TALK, EMOTE_ONESHOT_APPLAUD };
                if (urand(1, 100) <= 15)
                {
                    bot->SetUInt32Value(UNIT_NPC_EMOTESTATE, EMOTE_STATE_DANCE); // bis zur nächsten Freizeit-Aktion
                    what = "tanzt";
                }
                else
                {
                    bot->HandleEmoteCommand(innEmotes[urand(0, 3)]);
                    what = "stößt an/lacht";
                }
                if (urand(1, 100) <= 25)
                {
                    static char const* const toasts[] = { "Prost!", "Auf uns!", "Auf die Gruppe!", "Das tut gut.", "Ah, herrlich." };
                    bot->Say(toasts[urand(0, 4)], LANG_UNIVERSAL);
                }
            }
            else
            {
                static uint32 const outEmotes[] = { EMOTE_ONESHOT_WAVE, EMOTE_ONESHOT_FLEX, EMOTE_ONESHOT_BOW, EMOTE_ONESHOT_SHY,
                                                    EMOTE_ONESHOT_POINT, EMOTE_ONESHOT_LAUGH, EMOTE_ONESHOT_EXCLAMATION };
                bot->HandleEmoteCommand(outEmotes[urand(0, 6)]);
                what = "Emote";
            }
        }
        else if (!t.awayUntil)
        {
            // ein paar Schritte in der Nähe des Wartepunkts
            float angle = frand(0.0f, 2.0f * float(M_PI));
            float dist = frand(3.0f, 8.0f);
            float x = home.GetPositionX() + dist * std::cos(angle);
            float y = home.GetPositionY() + dist * std::sin(angle);
            float z = home.GetPositionZ();
            bot->UpdateAllowedPositionZ(x, y, z);
            bot->GetMotionMaster()->MovePoint(0, x, y, z);
            t.nextLeisure = now + urand(8, 20);
            what = "geht ein paar Schritte";
        }
        if (cfg.debug && !what.empty())
            LOG_INFO("server.loading", "[Director] {} Freizeit: {}", bot->GetName(), what);
    }

    void TickTravel(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        BotTask& t = bs.task;
        Player* bot = gb.bot;

        WorldPosition dest = t.dest;
        if (!t.target.IsEmpty())
        {
            Player* p = ObjectAccessor::FindPlayer(t.target);
            if (!p || !p->IsInWorld())
            {
                std::string name = t.destName;
                WaitHere(gb, bs, ZoneName(bot), now);
                TaskSay(gb, master, "Ich finde " + name + " nicht, ich warte hier.");
                return;
            }
            dest = WorldPosition(p->GetMapId(), p->GetPositionX(), p->GetPositionY(), p->GetPositionZ());
        }

        // Angekommen und wartet: Treffen endet, wenn der Spieler da ist
        if (t.arrived)
        {
            bool masterNear = master && master->GetMapId() == bot->GetMapId() && bot->GetDistance(master) <= cfg.meetRadius;
            if (!masterNear)
                t.masterWasAway = true;
            if (!(t.kind == TaskKind::Meet && masterNear && t.masterWasAway))
            {
                TickLeisure(gb, bs, master, now);
                return;
            }
            {
                ClearTask(gb, bs);
                ApplyIntent(gb, bs, Intent::Follow);
                TaskSay(gb, master, "Da bist du ja! Ich komme mit.");
            }
            return;
        }

        MapEntry const* destMap = sMapStore.LookupEntry(dest.GetMapId());
        if (dest.GetMapId() != bot->GetMapId())
        {
            if (!destMap || destMap->Instanceable() || !cfg.taskTeleport)
            {
                WaitHere(gb, bs, ZoneName(bot), now);
                TaskSay(gb, master, destMap && destMap->Instanceable() ? "Da drin kann ich nicht zu dir, ich warte hier." :
                                                                          "Dahin komme ich zu Fuß nicht, ich warte hier.");
                return;
            }
            TaskSay(gb, master, "Ich nehme das Schiff, bis gleich.");
            bot->TeleportTo(dest.GetMapId(), dest.GetPositionX(), dest.GetPositionY(), dest.GetPositionZ(), bot->GetOrientation());
            t.lastProgress = now;
            t.bestDist = FLT_MAX;
            return;
        }

        float dist = bot->GetExactDist(dest.GetPositionX(), dest.GetPositionY(), dest.GetPositionZ());
        float arriveDist = t.spotEntry ? 4.0f : t.target.IsEmpty() ? 15.0f : 10.0f;
        // Zurück zum Spieler: in Sichtweite übernimmt das normale Folgen das letzte Stück (schneller und
        // ohne die Umwege, die "new rpg" um den Spieler herum läuft)
        Player* targetPlayer = t.kind == TaskKind::Return && !t.target.IsEmpty() ? ObjectAccessor::FindPlayer(t.target) : nullptr;
        if (targetPlayer && targetPlayer->GetMapId() == bot->GetMapId() && dist <= cfg.leash && bot->IsWithinLOSInMap(targetPlayer))
            arriveDist = cfg.leash;
        if (dist <= arriveDist)
        {
            Arrive(gb, bs, master, now);
            return;
        }

        // Ziel (neu) setzen; bei einem Spieler als Ziel nachführen, sobald er sich deutlich bewegt hat
        auto* grind = std::get_if<NewRpgInfo::GoGrind>(&gb.ai->rpgInfo.data);
        if (!grind || grind->pos.GetMapId() != dest.GetMapId() ||
            grind->pos.GetExactDist(dest.GetPositionX(), dest.GetPositionY(), dest.GetPositionZ()) > 20.0f)
            gb.ai->rpgInfo.ChangeToGoGrind(dest);

        if (dist + 5.0f < t.bestDist)
        {
            t.bestDist = dist;
            t.lastProgress = now;
        }
        // Zurück zum Spieler: nach 20 s ohne Annäherung abkürzen (der Spieler wartet ja), sonst StuckSeconds
        else if (now - t.lastProgress > time_t(t.kind == TaskKind::Return ? std::min<uint32>(20, cfg.taskStuckSec) : cfg.taskStuckSec) ||
                 (t.deadline && now > t.deadline))
        {
            if (cfg.debug)
                LOG_INFO("server.loading", "[Director] {}: {} kommt nicht voran ({:.0f} m, RPG-Status {})", gb.bot->GetName(),
                         DescribeTask(t), dist, uint32(gb.ai->rpgInfo.GetStatus()));
            if (cfg.taskTeleport && destMap && !destMap->Instanceable())
            {
                TaskSay(gb, master, "Ich hänge hier fest, ich nehme eine Abkürzung.");
                bot->TeleportTo(dest.GetMapId(), dest.GetPositionX(), dest.GetPositionY(), dest.GetPositionZ(), bot->GetOrientation());
                t.lastProgress = now;
                t.bestDist = FLT_MAX;
                t.deadline = now + cfg.taskMaxMin * MINUTE;
            }
            else
            {
                WaitHere(gb, bs, ZoneName(bot), now);
                TaskSay(gb, master, "Ich komme nicht weiter, ich warte hier.");
            }
        }
    }

    void TickQuests(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        BotTask& t = bs.task;
        Player* bot = gb.bot;
        NewRpgInfo& info = gb.ai->rpgInfo;
        LocaleConstant locale = master ? master->GetSession()->GetSessionDbLocaleIndex() : LOCALE_enUS;

        if (t.current)
        {
            Quest const* quest = sObjectMgr->GetQuestTemplate(t.current);
            QuestStatus status = bot->GetQuestStatus(t.current);
            bool inLog = bot->FindQuestSlot(t.current) < MAX_QUEST_LOG_SIZE;
            if (status == QUEST_STATUS_REWARDED || !inLog)
            {
                if (status == QUEST_STATUS_REWARDED)
                {
                    ++t.done;
                    if (quest)
                        TaskSay(gb, master, "Quest " + QuestLink(quest, locale) + " abgegeben.");
                }
                t.skipped.insert(t.current);
                t.current = 0;
            }
            else if (info.GetStatus() != RPG_DO_QUEST)
            {
                // Playerbots hat aufgehört (kein Questziel gefunden, 5 Minuten ohne Fortschritt, Abgabe geht nicht)
                if (++t.tries[t.current] >= 2 || gb.ai->lowPriorityQuest.count(t.current))
                {
                    t.skipped.insert(t.current);
                    if (quest)
                        TaskSay(gb, master, "Bei " + QuestLink(quest, locale) + " komme ich nicht weiter, die lasse ich erstmal.");
                }
                t.current = 0;
            }
            else
            {
                t.lastProgress = now;
                if (now > t.deadline)
                {
                    TaskSay(gb, master, "So, genug gequestet (" + std::to_string(t.done) + " abgegeben). Ich komme zurück.");
                    if (master)
                        BackToMaster(gb, bs, master, now);
                    else
                        ClearTask(gb, bs);
                }
                return;
            }
        }

        if (now > t.deadline)
        {
            TaskSay(gb, master, "So, genug gequestet (" + std::to_string(t.done) + " abgegeben). Ich komme zurück.");
            if (master)
                BackToMaster(gb, bs, master, now);
            else
                ClearTask(gb, bs);
            return;
        }

        // Nächste Quest: erst fertige abgeben, dann offene in der aktuellen Zone, dann den Rest
        uint32 next = 0;
        int bestScore = -1;
        for (uint32 questId : t.quests)
        {
            if (t.skipped.count(questId) || gb.ai->lowPriorityQuest.count(questId) || bot->FindQuestSlot(questId) >= MAX_QUEST_LOG_SIZE)
                continue;
            QuestStatus status = bot->GetQuestStatus(questId);
            if (status != QUEST_STATUS_INCOMPLETE && status != QUEST_STATUS_COMPLETE)
                continue;
            if (!QuestReachableHere(bot, questId)) // z. B. Abgabe in einer anderen Zone: Playerbots bricht sofort ab
            {
                t.skipped.insert(questId);
                continue;
            }
            Quest const* quest = sObjectMgr->GetQuestTemplate(questId);
            int score = (status == QUEST_STATUS_COMPLETE ? 2 : 0) + (quest && quest->GetZoneOrSort() == int32(bot->GetZoneId()) ? 1 : 0);
            if (score > bestScore)
            {
                bestScore = score;
                next = questId;
            }
        }

        if (!next)
        {
            TaskSay(gb, master, t.done ? "Fertig mit meinen Quests, " + std::to_string(t.done) + " abgegeben. Ich komme zurück." :
                                         "Mehr Quests schaffe ich gerade nicht allein. Ich komme zurück.");
            if (master)
                BackToMaster(gb, bs, master, now);
            else
                ClearTask(gb, bs);
            return;
        }

        Quest const* quest = sObjectMgr->GetQuestTemplate(next);
        info.ChangeToDoQuest(next, quest);
        t.current = next;
        t.lastProgress = now;
        if (!t.tries[next]) // beim zweiten Anlauf nicht noch einmal ansagen
            TaskSay(gb, master, (bot->GetQuestStatus(next) == QUEST_STATUS_COMPLETE ? "Ich gebe jetzt " : "Ich mache jetzt ") +
                                QuestLink(quest, locale) + (bot->GetQuestStatus(next) == QUEST_STATUS_COMPLETE ? " ab." : "."));
    }

    std::wstring WLower(std::string const& text)
    {
        std::wstring w;
        if (!Utf8toWStr(text, w))
            return L"";
        wstrToLower(w);
        return w;
    }

    // creature_template-Einträge, deren englischer oder lokalisierter Name den Suchtext enthält (exakte Treffer bevorzugt)
    std::unordered_set<uint32> CreatureEntriesByName(std::string const& search, LocaleConstant locale)
    {
        std::unordered_set<uint32> exact, partial;
        std::wstring needle = WLower(Trim(search));
        if (needle.size() < 3)
            return exact;
        for (auto const& [entry, tmpl] : *sObjectMgr->GetCreatureTemplates())
        {
            std::wstring names[2] = { WLower(tmpl.Name), L"" };
            if (CreatureLocale const* cl = sObjectMgr->GetCreatureLocale(entry))
            {
                std::string local;
                ObjectMgr::GetLocaleString(cl->Name, locale, local);
                names[1] = WLower(local);
            }
            for (std::wstring const& n : names)
            {
                if (n.empty())
                    continue;
                if (n == needle)
                    exact.insert(entry);
                else if (n.find(needle) != std::wstring::npos)
                    partial.insert(entry);
            }
        }
        return exact.empty() ? partial : exact;
    }

    Creature* FindPreyNear(Player* bot, std::unordered_set<uint32> const& entries, float radius)
    {
        Creature* best = nullptr;
        float bestDist = radius;
        for (Unit* unit : UnitsAround(bot, radius))
        {
            Creature* c = unit->ToCreature();
            if (!c || !entries.count(c->GetEntry()) || !c->IsAlive() || !bot->IsValidAttackTarget(c))
                continue;
            float d = bot->GetDistance(c);
            if (d < bestDist)
            {
                best = c;
                bestDist = d;
            }
        }
        return best;
    }

    // Nächster noch nicht besuchter Spawnpunkt eines passenden Gegners auf dieser Karte
    bool NextPreySpawn(Player* bot, BotTask& t)
    {
        float bestDist = 2500.0f;
        uint64 bestId = 0;
        CreatureData const* best = nullptr;
        for (auto const& [spawnId, data] : sObjectMgr->GetAllCreatureData())
        {
            if (data.mapid != bot->GetMapId() || !t.preyEntries.count(data.id) || t.visitedSpawns.count(spawnId))
                continue;
            float d = bot->GetExactDist2d(data.posX, data.posY);
            if (d < bestDist)
            {
                bestDist = d;
                bestId = spawnId;
                best = &data;
            }
        }
        if (!best)
            return false;
        t.visitedSpawns.insert(bestId);
        t.dest = WorldPosition(best->mapid, best->posX, best->posY, best->posZ);
        t.hasDest = true;
        t.bestDist = FLT_MAX;
        ++t.spawnTries;
        return true;
    }

    bool StartHunt(GroupBot const& gb, DirectedBot& bs, Player* master, Unit* prey, std::string const& search, Intent after, time_t now,
                   std::vector<ObjectGuid> const& more = {})
    {
        BotTask t;
        t.preyQueue.assign(more.begin(), more.end());
        t.kind = TaskKind::Hunt;
        t.after = after;
        LocaleConstant locale = master->GetSession()->GetSessionDbLocaleIndex();
        if (prey)
        {
            t.prey = prey->GetGUID();
            t.destName = prey->GetNameForLocaleIdx(locale);
            if (Creature* c = prey->ToCreature())
                t.preyEntries.insert(c->GetEntry());
        }
        else
        {
            t.preyEntries = CreatureEntriesByName(search, locale);
            t.destName = SanitizeSay(search);
            if (t.preyEntries.empty())
            {
                TaskSay(gb, master, "Was soll denn ein \"" + t.destName + "\" sein? Kenne ich nicht.");
                return false;
            }
            Creature* near = FindPreyNear(gb.bot, t.preyEntries, 150.0f);
            if (near)
            {
                t.prey = near->GetGUID();
                t.destName = near->GetNameForLocaleIdx(locale);
            }
            else if (!NextPreySpawn(gb.bot, t))
            {
                TaskSay(gb, master, "Hier in der Gegend gibt es keinen " + t.destName + ".");
                return false;
            }
        }
        ClearTask(gb, bs);
        t.started = t.lastProgress = now;
        t.deadline = now + 15 * MINUTE;
        bs.task = std::move(t);
        bs.pausedUntil = 0;
        EnterTaskStrategies(gb, TaskKind::Hunt);
        return true;
    }

    void FinishHunt(GroupBot const& gb, DirectedBot& bs, Player* master, std::string const& say, time_t now)
    {
        Intent after = bs.task.after;
        TaskSay(gb, master, say);
        ClearTask(gb, bs);
        if (master && gb.bot->GetMapId() == master->GetMapId() && gb.bot->GetDistance(master) <= cfg.leash)
            ApplyIntent(gb, bs, after == Intent::Hunt ? Intent::Hunt : Intent::Follow);
        else
            BackToMaster(gb, bs, master, now);
    }

    void HeadTo(GroupBot const& gb, WorldPosition const& dest)
    {
        auto* grind = std::get_if<NewRpgInfo::GoGrind>(&gb.ai->rpgInfo.data);
        if (!grind || grind->pos.GetMapId() != dest.GetMapId() ||
            grind->pos.GetExactDist(dest.GetPositionX(), dest.GetPositionY(), dest.GetPositionZ()) > 5.0f)
            gb.ai->rpgInfo.ChangeToGoGrind(dest);
    }

    void TickHunt(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        BotTask& t = bs.task;
        Player* bot = gb.bot;
        Unit* prey = t.prey.IsEmpty() ? nullptr : ObjectAccessor::GetUnit(*bot, t.prey);

        LocaleConstant locale = master ? master->GetSession()->GetSessionDbLocaleIndex() : LOCALE_enUS;
        // Gegner tot (TickTask läuft im Kampf nicht): zählt, wenn dieser Bot ihn angegriffen hatte
        if ((!prey || !prey->IsAlive()) && !t.engaged.IsEmpty() && t.engaged == t.prey)
        {
            ++t.kills;
            t.attacking = false;
            t.engaged.Clear();
            t.prey.Clear();
            prey = nullptr;
            // nächster aus der Liste ("alle")
            while (!t.preyQueue.empty() && !prey)
            {
                Unit* next = ObjectAccessor::GetUnit(*bot, t.preyQueue.front());
                t.preyQueue.pop_front();
                if (next && next->IsAlive() && next->IsInWorld() && bot->IsValidAttackTarget(next))
                {
                    prey = next;
                    t.prey = next->GetGUID();
                    t.destName = next->GetNameForLocaleIdx(locale);
                    t.bestDist = FLT_MAX;
                    t.lastProgress = now;
                }
            }
            if (!prey)
            {
                FinishHunt(gb, bs, master, t.kills > 1 ? "Erledigt, " + std::to_string(t.kills) + " Stück erledigt." :
                                                         "Erledigt! " + t.destName + " liegt.", now);
                return;
            }
        }
        else if (t.attacking && prey && prey->IsAlive())
        {
            // Zauberer brauchen ein paar Sekunden bis zum Kampf – nicht gleich neu ansetzen
            bool engaged = bot->GetVictim() == prey || prey->GetVictim() == bot || gb.ai->GetState() == BOT_STATE_COMBAT;
            if (engaged || now - t.attackSince < 10)
                return;
            t.attacking = false;
        }

        if (now > t.deadline)
        {
            FinishHunt(gb, bs, master, "Ich habe keinen " + t.destName + " erwischt, ich komme zurück.", now);
            return;
        }

        if (!prey || !prey->IsAlive() || !prey->IsInWorld())
        {
            t.prey.Clear();
            prey = nullptr;
            // jemand anderes war schneller: nächster aus der Liste
            while (!t.preyQueue.empty() && !prey)
            {
                Unit* next = ObjectAccessor::GetUnit(*bot, t.preyQueue.front());
                t.preyQueue.pop_front();
                if (next && next->IsAlive() && next->IsInWorld() && bot->IsValidAttackTarget(next))
                {
                    prey = next;
                    t.prey = next->GetGUID();
                    t.destName = next->GetNameForLocaleIdx(locale);
                    t.bestDist = FLT_MAX;
                }
            }
            if (prey)
                ;
            else if (t.kills && t.preyEntries.size() <= 1 && t.visitedSpawns.empty())
            {
                // Liste abgearbeitet (Gegner aus der Nähe-Liste, nicht per Namenssuche)
                FinishHunt(gb, bs, master, "Erledigt, " + std::to_string(t.kills) + " Stück erledigt.", now);
                return;
            }
            else if (Creature* c = FindPreyNear(bot, t.preyEntries, 60.0f))
            {
                t.prey = c->GetGUID();
                prey = c;
                t.hasDest = false;
                t.bestDist = FLT_MAX;
            }
        }

        if (prey)
        {
            float d = bot->GetDistance(prey);
            // in Sichtweite: angreifen, in Reichweite bringt ihn dann der Kampfteil von Playerbots
            if (d <= 60.0f && bot->IsWithinLOSInMap(prey))
            {
                AiObjectContext* ctx = gb.ai->GetAiObjectContext();
                ctx->GetValue<GuidVector>("prioritized targets")->Set({ prey->GetGUID() });
                ctx->GetValue<Unit*>("current target")->Set(prey);
                bool ok = gb.ai->DoSpecificAction("attack", Event("director"), true) || bot->GetVictim() == prey;
                if (cfg.debug)
                    LOG_INFO("server.loading", "[Director] {} greift {} an ({} m): {}", bot->GetName(), prey->GetName(), uint32(d), ok ? "ok" : "abgelehnt");
                t.lastProgress = now;
                if (ok)
                {
                    t.attacking = true;
                    t.attackSince = now;
                    t.engaged = prey->GetGUID();
                    t.attackFails = 0;
                    gb.ai->rpgInfo.ChangeToIdle(); // nicht mehr zum alten Laufziel
                }
                else if (++t.attackFails >= 5)
                {
                    t.prey.Clear(); // an diesen kommt er nicht ran, einen anderen nehmen
                    t.attackFails = 0;
                }
                return;
            }
            if (d <= 120.0f)
            {
                // kurze Strecke: direkt hinlaufen (new rpg macht unterwegs Abstecher zu Questgebern)
                if (gb.ai->rpgInfo.GetStatus() != RPG_IDLE)
                    gb.ai->rpgInfo.ChangeToIdle();
                if (!bot->isMoving() || prey->GetExactDist(&t.moveTarget) > 5.0f)
                {
                    t.moveTarget.Relocate(prey->GetPositionX(), prey->GetPositionY(), prey->GetPositionZ());
                    bot->GetMotionMaster()->MovePoint(0, t.moveTarget.GetPositionX(), t.moveTarget.GetPositionY(),
                                                      t.moveTarget.GetPositionZ());
                }
            }
            else
                HeadTo(gb, WorldPosition(prey->GetMapId(), prey->GetPositionX(), prey->GetPositionY(), prey->GetPositionZ()));
            if (d + 3.0f < t.bestDist)
            {
                t.bestDist = d;
                t.lastProgress = now;
            }
            else if (now - t.lastProgress > 60)
            {
                // kommt nicht an diesen heran (Wand, Wasser, Höhle): einen anderen suchen
                t.prey.Clear();
                t.bestDist = FLT_MAX;
                t.lastProgress = now;
            }
            return;
        }

        // Keiner in Sicht: nächsten Spawnpunkt abklappern
        if (!t.hasDest || bot->GetExactDist(t.dest.GetPositionX(), t.dest.GetPositionY(), t.dest.GetPositionZ()) < 15.0f ||
            now - t.lastProgress > 120)
        {
            if (t.spawnTries >= 8 || !NextPreySpawn(bot, t))
            {
                FinishHunt(gb, bs, master, "Ich finde keinen " + t.destName + ", ich komme zurück.", now);
                return;
            }
            t.lastProgress = now;
        }
        HeadTo(gb, t.dest);
        float d = bot->GetExactDist(t.dest.GetPositionX(), t.dest.GetPositionY(), t.dest.GetPositionZ());
        if (d + 5.0f < t.bestDist)
        {
            t.bestDist = d;
            t.lastProgress = now;
        }
    }

    void TickTask(GroupBot const& gb, DirectedBot& bs, Player* master, time_t now)
    {
        Player* bot = gb.bot;
        if (!bot->IsAlive())
        {
            ClearTask(gb, bs);
            ApplyIntent(gb, bs, Intent::Follow);
            TaskSay(gb, master, "Mich hat's erwischt, Auftrag abgebrochen.");
            return;
        }
        if (bot->IsInCombat() || bot->IsInFlight() || bot->IsBeingTeleported())
        {
            bs.task.lastProgress = now; // Kämpfen/Fliegen ist kein Festhängen
            return;
        }
        switch (bs.task.kind)
        {
            case TaskKind::Quests:
                TickQuests(gb, bs, master, now);
                break;
            case TaskKind::Travel:
            case TaskKind::Meet:
            case TaskKind::Return:
                TickTravel(gb, bs, master, now);
                break;
            case TaskKind::Hunt:
                TickHunt(gb, bs, master, now);
                break;
            default:
                break;
        }
    }

    // ------------------------------------------------------------ Anweisungen anwenden

    void ExecuteCommand(GroupBot const& gb, DirectedBot& bs, Player* master, std::string const& cmd, time_t now)
    {
        if (bs.task.kind != TaskKind::None && BreaksTask(cmd))
            ClearTask(gb, bs);
        gb.ai->HandleCommand(CHAT_MSG_WHISPER, Trim(cmd), master);
        bs.pausedUntil = now + cfg.overrideSec;
    }

    void Remember(Player* player, std::string const& msg, time_t now)
    {
        MasterState& ms = MasterFor(player);
        ms.wish = msg.substr(0, 300);
        ms.wishTime = now;
        ms.nextDecision = std::min<time_t>(ms.nextDecision, now + cfg.reactSec);
    }

    void ApplyOrder(Result& result, MasterState& ms, time_t now)
    {
        Player* master = ObjectAccessor::FindPlayer(ObjectGuid(result.master));
        if (!master)
            return;
        Player* receiver = result.receiver ? ObjectAccessor::FindPlayer(ObjectGuid(result.receiver)) : nullptr;
        std::string wish = receiver ? "(an " + receiver->GetName() + ") " + result.message : result.message;
        if (!result.ok)
        {
            if (ms.lastError != result.error)
                LOG_WARN("server.loading", "[Director] Anweisung: {}", result.error);
            ms.lastError = result.error;
            Remember(master, wish, now);
            return;
        }

        std::vector<GroupBot> bots = BotsOf(master, true);
        std::ostringstream summary;
        bool acted = false;
        for (OrderBot const& order : result.orders)
        {
            auto gbItr = std::find_if(bots.begin(), bots.end(),
                [&](GroupBot const& gb) { return Lower(gb.bot->GetName()) == Lower(order.name); });
            if (gbItr == bots.end() || (result.receiver && gbItr->bot->GetGUID().GetRawValue() != result.receiver))
                continue;
            GroupBot const& gb = *gbItr;
            DirectedBot& bs = StateOf(gb, master);
            summary << gb.bot->GetName() << ":";
            std::streampos botMark = summary.tellp();
            std::string say = SanitizeSay(order.say);

            bool taskStarted = false;
            if (!order.task.empty() && order.task != "keiner" && order.task != "null")
            {
                if (StartTask(gb, bs, master, order, now))
                {
                    taskStarted = order.task != "abbrechen" && order.task != "stopp" && order.task != "zurueck" && order.task != "zurück";
                    // Ziel so wie im Auftrag aufgelöst (deutscher Ortsname statt des game_tele-Namens vom Modell)
                    std::string target = taskStarted && !bs.task.destName.empty() ? bs.task.destName : order.target;
                    summary << " Auftrag " << order.task << (target.empty() ? "" : " " + target);
                    acted = true;
                }
                else
                    say.clear(); // StartTask hat schon erklärt, warum es nicht geht
            }

            Intent intent;
            // ein Auftrag bestimmt die Haltung selbst – "warten"/"folgen" daneben würde ihn sofort wieder löschen
            if (!taskStarted && !order.intent.empty() && ParseIntent(order.intent, intent) && intent != Intent::Keep)
            {
                if (intent == Intent::Stay)
                    WaitHere(gb, bs, "hier", now);
                else
                {
                    ClearTask(gb, bs);
                    if (intent == Intent::Follow && (gb.bot->GetMapId() != master->GetMapId() || gb.bot->GetDistance(master) > cfg.leash))
                        StartReturn(gb, bs, master, now);
                    else
                    {
                        if (gb.bot->GetMapId() == master->GetMapId())
                            Decide(gb, bs, intent, "", true);
                        bs.pausedUntil = 0;
                    }
                }
                summary << " " << IntentName(intent);
                acted = true;
            }

            Intent huntAfter = (!order.intent.empty() && order.intent == IntentName(Intent::Hunt)) ? Intent::Hunt : Intent::Follow;
            if (!order.attack.empty() && order.hunt.empty())
            {
                std::vector<Unit*> targets;
                for (uint32 nr : order.attack)
                    if (nr && nr <= result.enemies.size())
                        if (Unit* enemy = ObjectAccessor::GetUnit(*gb.bot, ObjectGuid(result.enemies[nr - 1])))
                            if (enemy->IsAlive() && enemy->IsInWorld() && enemy->GetMapId() == gb.bot->GetMapId() &&
                                gb.bot->IsValidAttackTarget(enemy) && std::find(targets.begin(), targets.end(), enemy) == targets.end())
                                targets.push_back(enemy);
                std::vector<ObjectGuid> more;
                for (size_t i = 1; i < targets.size(); ++i)
                    more.push_back(targets[i]->GetGUID());
                if (!targets.empty() && StartHunt(gb, bs, master, targets[0], "", huntAfter, now, more))
                {
                    summary << " greift " << targets[0]->GetName() << " an";
                    if (!more.empty())
                        summary << " (+" << more.size() << ")";
                    acted = true;
                }
                else
                    summary << " Gegner nicht erreichbar";
            }
            else if (!order.hunt.empty())
            {
                if (StartHunt(gb, bs, master, nullptr, order.hunt, huntAfter, now))
                    summary << " jagt " << order.hunt;
                else
                    summary << " findet " << order.hunt << " nicht";
                acted = true;
            }

            uint32 executed = 0;
            bool hasIntent = !order.intent.empty() && order.intent != IntentName(Intent::Keep);
            for (std::string const& cmd : order.commands)
            {
                if (executed >= cfg.maxCommands)
                    break;
                // "stay"/"follow" zusätzlich zur Haltung würden den Warte-Auftrag gleich wieder löschen
                std::string first = Lower(Trim(cmd));
                if (hasIntent && (first == "stay" || first == "follow"))
                    continue;
                std::string why;
                std::string lowCmd = Lower(Trim(cmd));
                if (lowCmd == "attack my target" || lowCmd == "pull my target")
                {
                    Unit* target = master->GetSelectedUnit();
                    if (!target || target == master || !target->IsAlive() || !gb.bot->IsValidAttackTarget(target))
                    {
                        TaskSay(gb, master, "Du hast doch gar keinen Gegner im Ziel.");
                        summary << " [" << cmd << ": kein Ziel]";
                        acted = true;
                        continue;
                    }
                    if (bs.task.kind != TaskKind::Hunt || bs.task.prey != target->GetGUID())
                        StartHunt(gb, bs, master, target, "", huntAfter, now);
                    summary << " greift " << target->GetName() << " an";
                    ++executed;
                    acted = true;
                    continue;
                }
                switch (CheckCommand(cmd, why))
                {
                    case CmdCheck::Allowed:
                        ExecuteCommand(gb, bs, master, cmd, now);
                        summary << " [" << cmd << "]";
                        ++executed;
                        acted = true;
                        break;
                    case CmdCheck::Confirm:
                        ms.confirm.push_back({ gb.bot->GetGUID().GetRawValue(), Trim(cmd), now + time_t(cfg.confirmSec) });
                        TaskSay(gb, master, "Soll ich wirklich \"" + SanitizeSay(cmd) + "\"? (ja/nein)");
                        summary << " [" << cmd << "?]";
                        acted = true;
                        break;
                    default:
                        summary << " [" << cmd << " gesperrt: " << why << "]";
                        LOG_INFO("server.loading", "[Director] {}: Befehl \"{}\" abgelehnt ({})", gb.bot->GetName(), cmd, why);
                        break;
                }
            }

            // Plaudern übernimmt mod-pbc/ollama-chat – der Director spricht nur, wenn er nichts ausführen konnte
            // (Rückfrage, "kann ich nicht"), sonst antworten die Bots doppelt
            bool botActed = summary.tellp() != botMark;
            bool requested = !order.intent.empty() || (!order.task.empty() && order.task != "keiner" && order.task != "null") ||
                             !order.attack.empty() || !order.hunt.empty() || !order.commands.empty();
            if (!say.empty() && !botActed && requested)
            {
                if (receiver)
                    gb.bot->Whisper(say, LANG_UNIVERSAL, master);
                else
                    TaskSay(gb, master, say);
                summary << " sagt: " << say;
                acted = true;
            }
            summary << "  ";
        }

        ms.lastError.clear();
        ms.lastOrder = "\"" + SanitizeSay(result.message) + "\" -> " + (acted ? summary.str() : std::string("keine Anweisung"));
        ms.lastOrderTime = now;
        if (cfg.debug)
            LOG_INFO("server.loading", "[Director] {}: {}", master->GetName(), ms.lastOrder);
        // Keine Anweisung erkannt: wie bisher als Wunsch in die nächste Entscheidung
        if (!acted)
            Remember(master, wish, now);
    }

    void PushOrder(Player* master, Player* receiver, std::string const& msg)
    {
        std::vector<GroupBot> bots = BotsOf(master, true);
        if (receiver)
            bots.erase(std::remove_if(bots.begin(), bots.end(), [&](GroupBot const& gb) { return gb.bot != receiver; }), bots.end());
        if (bots.empty())
            return;
        MasterState& ms = MasterFor(master);
        ++ms.ordersPending;
        Job job;
        job.kind = JobKind::Order;
        job.master = master->GetGUID().GetRawValue();
        job.openai = cfg.provider == "openai";
        job.url = cfg.url;
        job.apiKey = cfg.apiKey;
        job.timeoutSec = cfg.timeoutSec;
        job.body = BuildOrderRequest(master, msg.substr(0, 400), receiver, bots, job.enemies);
        job.debug = cfg.debug;
        job.message = msg.substr(0, 400);
        job.receiver = receiver ? receiver->GetGUID().GetRawValue() : 0;
        worker.Push(std::move(job), true);
    }

    // "ja"/"nein" auf eine Rückfrage; true = Nachricht war die Antwort
    bool HandleConfirm(Player* master, std::string const& msg, time_t now)
    {
        auto itr = masters.find(master->GetGUID().GetRawValue());
        if (itr == masters.end() || itr->second.confirm.empty())
            return false;
        MasterState& ms = itr->second;
        ms.confirm.erase(std::remove_if(ms.confirm.begin(), ms.confirm.end(), [&](PendingCommand const& p) { return p.expires < now; }),
                         ms.confirm.end());
        if (ms.confirm.empty())
            return false;

        std::string low = Lower(Trim(msg));
        while (!low.empty() && (low.back() == '!' || low.back() == '.'))
            low.pop_back();
        static std::unordered_set<std::string> const yes = { "ja", "jo", "jap", "yes", "ok", "okay", "klar", "mach", "mach das", "mach ruhig", "ja, mach" };
        static std::unordered_set<std::string> const no = { "nein", "nee", "no", "lass", "lass das", "lieber nicht", "abbrechen" };
        bool accept = yes.count(low) != 0;
        if (!accept && !no.count(low))
            return false;

        std::vector<GroupBot> bots = BotsOf(master, true);
        for (PendingCommand const& p : ms.confirm)
        {
            auto gb = std::find_if(bots.begin(), bots.end(), [&](GroupBot const& b) { return b.bot->GetGUID().GetRawValue() == p.bot; });
            if (gb == bots.end())
                continue;
            if (accept)
                ExecuteCommand(*gb, botStates[p.bot], master, p.cmd, now);
            else
                TaskSay(*gb, master, "Okay, lasse ich.");
        }
        ms.confirm.clear();
        return true;
    }

    // ------------------------------------------------------------ Takt

    void ApplyResults(time_t now)
    {
        for (Result& result : worker.TakeResults())
        {
            auto itr = masters.find(result.master);
            if (itr == masters.end())
                continue;
            MasterState& ms = itr->second;

            if (result.kind == JobKind::Order)
            {
                if (ms.ordersPending)
                    --ms.ordersPending;
                ApplyOrder(result, ms, now);
                continue;
            }

            ms.pending = false;
            if (!result.ok)
            {
                if (ms.lastError != result.error)
                    LOG_WARN("server.loading", "[Director] {} – Bots handeln nach eigener Empfehlung", result.error);
                ms.lastError = result.error;
            }
            else
                ms.lastError.clear();
            ms.lastDecision = now;

            Player* master = ObjectAccessor::FindPlayer(ObjectGuid(result.master));
            if (!master || !ms.enabled)
                continue;

            // Bots ohne (gültige) Antwort des Modells – oder alle, wenn das LLM ausfällt – nehmen die Empfehlung des Codes
            std::ostringstream summary;
            for (GroupBot const& gb : BotsOf(master))
            {
                DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
                if (bs.pausedUntil > now || !bs.allowed || bs.task.kind != TaskKind::None)
                    continue;

                auto d = std::find_if(result.decisions.begin(), result.decisions.end(),
                    [&](Decision const& dec) { return Lower(dec.name) == Lower(gb.bot->GetName()); });
                Intent want = bs.recommended;
                std::string say, note = "Empfehlung";
                if (d != result.decisions.end() && (bs.allowed & Bit(d->intent)))
                {
                    want = d->intent;
                    say = d->say;
                    note = SanitizeSay(d->reason);
                }
                else if (d != result.decisions.end())
                    note = std::string(IntentName(d->intent)) + " nicht erlaubt -> Empfehlung";

                summary << gb.bot->GetName() << ": " << IntentName(want == Intent::Keep ? bs.intent : want);
                if (!note.empty())
                    summary << " (" << note << ")";
                summary << "  ";

                Decide(gb, bs, want, say);
                bs.allowed = 0; // gilt nur für diese eine Anfrage
            }
            ms.lastSummary = summary.str();
            if (cfg.debug)
                LOG_INFO("server.loading", "[Director] {}: {}", master->GetName(), ms.lastSummary);
        }
    }

    void TickMaster(Player* master, time_t now)
    {
        std::vector<GroupBot> all = BotsOf(master, true);
        if (all.empty())
            return;
        MasterState& ms = MasterFor(master);
        if (!ms.enabled)
            return;

        if (ms.mapId != master->GetMapId() || master->GetExactDist(ms.x, ms.y, ms.z) > 2.0f)
        {
            ms.mapId = master->GetMapId();
            ms.x = master->GetPositionX();
            ms.y = master->GetPositionY();
            ms.z = master->GetPositionZ();
            ms.lastMoved = now;
        }

        // Aufträge laufen überall weiter (auch wenn der Spieler gerade im Dungeon ist)
        std::vector<GroupBot> bots;
        for (GroupBot const& gb : all)
        {
            DirectedBot& bs = StateOf(gb, master);
            if (bs.task.kind != TaskKind::None)
                TickTask(gb, bs, master, now);
            else if (gb.bot->GetMapId() == master->GetMapId())
                bots.push_back(gb);
        }
        if (bots.empty())
            return;

        Map* map = master->GetMap();
        if (cfg.skipInstances && (map->IsDungeon() || map->IsBattlegroundOrArena()))
            return;

        // Feste Leitplanken ohne LLM: unterwegs oder zu weit weg -> wieder folgen
        bool travelling = master->IsMounted() || master->IsInFlight() || !master->IsAlive();
        bool anyInCombat = master->IsInCombat();
        std::vector<GroupBot> active;
        for (GroupBot const& gb : bots)
        {
            DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
            anyInCombat = anyInCombat || gb.bot->IsInCombat();
            if (bs.pausedUntil > now)
                continue;
            UpdateVendorVisit(gb, bs, master, now);
            if (bs.intent != Intent::Follow && (travelling || gb.bot->GetDistance(master) > cfg.leash))
                ApplyIntent(gb, bs, Intent::Follow);
            active.push_back(gb);
        }

        if (ms.pending && now - ms.pendingSince > time_t(cfg.timeoutSec + 15))
            ms.pending = false; // Worker hängt oder Ergebnis verloren
        // während eine Anweisung übersetzt wird, nicht dazwischen entscheiden
        if (active.empty() || ms.pending || ms.ordersPending || now < ms.nextDecision || travelling || anyInCombat)
            return;

        ms.pending = true;
        ms.pendingSince = now;
        ms.nextDecision = now + cfg.intervalSec;
        Job job;
        job.kind = JobKind::Decide;
        job.master = master->GetGUID().GetRawValue();
        job.openai = cfg.provider == "openai";
        job.url = cfg.url;
        job.apiKey = cfg.apiKey;
        job.timeoutSec = cfg.timeoutSec;
        job.body = BuildRequest(master, ms, active, now);
        job.debug = cfg.debug;
        worker.Push(std::move(job));
    }

    // Playerbots-Filtervorsätze ("@tank flee", "@warrior @60 attack", "@group2 follow", "@skull …") abschneiden:
    // ChatFilter in mod-playerbots entfernt jedes führende "@wort" selbst, der Befehl ist das erste Wort danach
    std::string StripBotFilters(std::string const& msg)
    {
        std::string rest = Trim(msg);
        while (!rest.empty() && rest[0] == '@')
        {
            size_t space = rest.find(' ');
            rest = space == std::string::npos ? "" : Trim(rest.substr(space + 1));
        }
        return rest;
    }

    bool IsBotCommand(std::string const& msg)
    {
        std::string rest = StripBotFilters(msg);
        // Nur ein Filter ohne Befehl ("@tank"): Playerbots-Syntax, kein Auftrag für das Sprachmodell
        if (rest.empty())
            return !Trim(msg).empty() && Trim(msg)[0] == '@';
        std::string first = Lower(rest.substr(0, rest.find(' ')));
        return cfg.overrideCommands.count(first) != 0;
    }

    // Was dieser Bot vom Befehl tatsächlich ausführt: Playerbots' eigene Filterkette (Rolle, Klasse, Stufe,
    // Untergruppe, Markierung, Spezialisierung …). Leer = Bot ist nicht gemeint.
    std::string CommandForBot(PlayerbotAI* ai, std::string const& msg)
    {
        std::string text = Trim(msg);
        if (text.empty() || text[0] != '@')
            return text;
        CompositeChatFilter filter(ai);
        std::string filtered = Trim(filter.Filter(text));
        if (filtered.empty() || filtered[0] == '@')
            return "";
        return filtered;
    }

    // Eigener Playerbots-Befehl des Spielers: Director lässt den Bot in Ruhe, Bewegungsbefehle beenden Aufträge
    void ManualCommand(GroupBot const& gb, Player* master, std::string const& msg, time_t now)
    {
        // "@tank stay" gilt nur für die Bots, die Playerbots' Filter auch meint; die anderen bleiben unberührt
        std::string cmd = CommandForBot(gb.ai, msg);
        if (cmd.empty())
            return;
        // Zuerst dem Befehlsgeber zuordnen: sonst setzt der erste Takt für den neuen Spieler (StateOf) die Haltung
        // auf "folgen" zurück und überschreibt z. B. ein gerade gegebenes "stay"
        DirectedBot& bs = StateOf(gb, master);
        bs.pausedUntil = now + cfg.overrideSec;
        if (bs.task.kind != TaskKind::None && BreaksTask(cmd))
            ClearTask(gb, bs);
        // Haltung mitführen, sonst hält der Director z. B. nach "stay" den Bot weiter für folgend
        // und ein späteres "folgen" (Anweisung oder Entscheidung) wird als "schon so" übersprungen
        std::string first = Lower(cmd.substr(0, cmd.find(' ')));
        if (first == "stay")
            bs.intent = Intent::Stay;
        else if (first == "follow")
            bs.intent = Intent::Follow;
    }

    void Disable(Player* master)
    {
        MasterState& ms = MasterFor(master);
        ms.enabled = false;
        ms.confirm.clear();
        time_t now = time(nullptr);
        for (GroupBot const& gb : BotsOf(master, true))
        {
            DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
            if (bs.task.kind != TaskKind::None)
            {
                ClearTask(gb, bs);
                ApplyIntent(gb, bs, Intent::Follow);
            }
            else if (bs.intent != Intent::Follow && bs.pausedUntil <= now)
                ApplyIntent(gb, bs, Intent::Follow);
        }
    }
}

class OllamaDirectorWorld : public WorldScript
{
public:
    OllamaDirectorWorld() : WorldScript("OllamaDirectorWorld", {
        WORLDHOOK_ON_AFTER_CONFIG_LOAD,
        WORLDHOOK_ON_UPDATE,
        WORLDHOOK_ON_SHUTDOWN,
    }) {}

    void OnAfterConfigLoad(bool /*reload*/) override
    {
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        LoadConfig();
        LOG_INFO("server.loading", "[Director] {} – {} {} @ {}, alle {} s, Anweisungen {}", cfg.enable ? "aktiv" : "aus", cfg.provider,
            cfg.model, cfg.url, cfg.intervalSec, cfg.orders ? "an" : "aus");
    }

    void OnUpdate(uint32 diff) override
    {
        if (!cfg.enable)
            return;
        _timer += diff;
        if (_timer < 1000)
            return;
        _timer = 0;

        std::lock_guard<std::recursive_mutex> guard(stateLock);
        time_t now = time(nullptr);
        ApplyResults(now);
        std::vector<Player*> players;
        {
            std::shared_lock<std::shared_mutex> lock(*HashMapHolder<Player>::GetLock());
            for (auto const& [guid, player] : ObjectAccessor::GetPlayers())
                if (player && player->IsInWorld() && IsRealPlayer(player))
                    players.push_back(player);
        }
        for (Player* player : players)
            TickMaster(player, now);
    }

    void OnShutdown() override { worker.Stop(); }

private:
    uint32 _timer = 0;
};

class OllamaDirectorPlayer : public PlayerScript
{
public:
    OllamaDirectorPlayer() : PlayerScript("OllamaDirectorPlayer", {
        PLAYERHOOK_CAN_PLAYER_USE_PRIVATE_CHAT,
        PLAYERHOOK_CAN_PLAYER_USE_GROUP_CHAT,
        PLAYERHOOK_ON_LOGOUT,
    }) {}

    using PlayerScript::OnPlayerCanUseChat;

    // Flüstern an einen eigenen Bot: Befehl -> direkt an Playerbots, sonst als Anweisung übersetzen
    bool OnPlayerCanUseChat(Player* player, uint32 /*type*/, uint32 lang, std::string& msg, Player* receiver) override
    {
        if (!cfg.enable || lang == LANG_ADDON || !receiver || msg.empty())
            return true;
        // Bot flüstert seinem Spieler (Playerbots, mod-pbc, Director): für den Gesprächsverlauf merken
        if (!IsRealPlayer(player))
        {
            if (PlayerbotAI* botAi = GET_PLAYERBOT_AI(player))
                if (botAi->GetMaster() == receiver && msg.compare(0, 3, "---") != 0)
                {
                    std::lock_guard<std::recursive_mutex> guard(stateLock);
                    Note(receiver, player->GetName(), msg);
                }
            return true;
        }
        if (msg[0] == '.')
            return true;
        PlayerbotAI* ai = GET_PLAYERBOT_AI(receiver);
        if (!ai || ai->GetMaster() != player)
            return true;

        std::lock_guard<std::recursive_mutex> guard(stateLock);
        time_t now = time(nullptr);
        Note(player, player->GetName() + " (an " + receiver->GetName() + ")", msg);
        if (HandleConfirm(player, msg, now))
            return true;
        if (IsBotCommand(msg))
            ManualCommand({ receiver, ai }, player, msg, now);
        else if (cfg.orders && MasterFor(player).enabled)
            PushOrder(player, receiver, msg);
        else
            Remember(player, "(an " + receiver->GetName() + ") " + msg, now);
        return true;
    }

    // Gruppenchat: Befehl -> alle eigenen Bots, sonst als Anweisung übersetzen (oder als Wunsch merken)
    bool OnPlayerCanUseChat(Player* player, uint32 type, uint32 lang, std::string& msg, Group* /*group*/) override
    {
        if (!cfg.enable || lang == LANG_ADDON || !IsRealPlayer(player) || msg.empty() || msg[0] == '.')
            return true;
        if (type != CHAT_MSG_PARTY && type != CHAT_MSG_PARTY_LEADER && type != CHAT_MSG_RAID && type != CHAT_MSG_RAID_LEADER)
            return true;

        std::lock_guard<std::recursive_mutex> guard(stateLock);
        time_t now = time(nullptr);
        std::vector<GroupBot> bots = BotsOf(player, true);
        if (bots.empty())
            return true;
        Note(player, player->GetName() + " (Gruppe)", msg);
        if (HandleConfirm(player, msg, now))
            return true;
        if (IsBotCommand(msg))
        {
            for (GroupBot const& gb : bots)
                ManualCommand(gb, player, msg, now);
        }
        else if (cfg.orders && MasterFor(player).enabled)
            PushOrder(player, nullptr, msg);
        else
            Remember(player, msg, now);
        return true;
    }

    void OnPlayerLogout(Player* player) override
    {
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        masters.erase(player->GetGUID().GetRawValue());
        botStates.erase(player->GetGUID().GetRawValue());
    }
};

class OllamaDirectorCommands : public CommandScript
{
public:
    OllamaDirectorCommands() : CommandScript("OllamaDirectorCommands") {}

    ChatCommandTable GetCommands() const override
    {
        static ChatCommandTable directorTable =
        {
            { "status", HandleStatus, SEC_PLAYER, Console::No },
            { "on",     HandleOn,     SEC_PLAYER, Console::No },
            { "off",    HandleOff,    SEC_PLAYER, Console::No },
            { "now",    HandleNow,    SEC_PLAYER, Console::No },
            { "stop",   HandleStop,   SEC_PLAYER, Console::No },
            { "",       HandleStatus, SEC_PLAYER, Console::No },
        };
        static ChatCommandTable commandTable =
        {
            { "director", directorTable },
        };
        return commandTable;
    }

    static bool HandleStatus(ChatHandler* handler)
    {
        Player* player = handler->GetPlayer();
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        MasterState& ms = MasterFor(player);
        time_t now = time(nullptr);
        handler->PSendSysMessage("|cff00ccff[Director]|r {} – Modell {}, alle {} s, Anweisungen {}{}", (cfg.enable && ms.enabled) ? "an" : "aus",
            cfg.model, cfg.intervalSec, cfg.orders ? "an" : "aus", (ms.pending || ms.ordersPending) ? ", fragt gerade das LLM …" : "");
        for (GroupBot const& gb : BotsOf(player, true))
        {
            DirectedBot const& bs = botStates[gb.bot->GetGUID().GetRawValue()];
            if (bs.task.kind != TaskKind::None)
                handler->PSendSysMessage("  {}: Auftrag {} ({} min)", gb.bot->GetName(), DescribeTask(bs.task), uint32((now - bs.task.started) / 60));
            else if (bs.pausedUntil > now)
                handler->PSendSysMessage("  {}: {} (dein Befehl, noch {} s Pause)", gb.bot->GetName(), IntentName(bs.intent), uint32(bs.pausedUntil - now));
            else
                handler->PSendSysMessage("  {}: {}", gb.bot->GetName(), IntentName(bs.intent));
        }
        if (ms.lastDecision)
            handler->PSendSysMessage("Letzte Entscheidung vor {} s: {}", uint32(now - ms.lastDecision), ms.lastSummary);
        if (ms.lastOrderTime)
            handler->PSendSysMessage("Letzte Anweisung vor {} s: {}", uint32(now - ms.lastOrderTime), ms.lastOrder);
        if (!ms.confirm.empty())
            handler->PSendSysMessage("Wartet auf dein ja/nein: {} Befehl(e)", uint32(ms.confirm.size()));
        if (!ms.lastError.empty())
            handler->PSendSysMessage("|cffff6060Fehler:|r {}", ms.lastError);
        return true;
    }

    static bool HandleOn(ChatHandler* handler)
    {
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        MasterState& ms = MasterFor(handler->GetPlayer());
        ms.enabled = true;
        ms.nextDecision = 0;
        for (GroupBot const& gb : BotsOf(handler->GetPlayer()))
            botStates[gb.bot->GetGUID().GetRawValue()].pausedUntil = 0;
        handler->SendSysMessage("[Director] an – deine Bots entscheiden wieder selbst.");
        return true;
    }

    static bool HandleOff(ChatHandler* handler)
    {
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        Disable(handler->GetPlayer());
        handler->SendSysMessage("[Director] aus – deine Bots folgen dir wieder normal.");
        return true;
    }

    static bool HandleNow(ChatHandler* handler)
    {
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        MasterFor(handler->GetPlayer()).nextDecision = 0;
        handler->SendSysMessage("[Director] Entscheidung angefordert.");
        return true;
    }

    // Alle Aufträge beenden, weit entfernte Bots kommen zurück
    static bool HandleStop(ChatHandler* handler)
    {
        Player* player = handler->GetPlayer();
        std::lock_guard<std::recursive_mutex> guard(stateLock);
        time_t now = time(nullptr);
        uint32 count = 0;
        MasterFor(player).confirm.clear();
        for (GroupBot const& gb : BotsOf(player, true))
        {
            DirectedBot& bs = botStates[gb.bot->GetGUID().GetRawValue()];
            if (bs.task.kind == TaskKind::None || bs.task.kind == TaskKind::Return)
                continue;
            BackToMaster(gb, bs, player, now);
            ++count;
        }
        handler->PSendSysMessage("[Director] {} Auftrag/Aufträge beendet.", count);
        return true;
    }
};

void Addmod_ollama_directorScripts()
{
    new OllamaDirectorWorld();
    new OllamaDirectorPlayer();
    new OllamaDirectorCommands();
}
