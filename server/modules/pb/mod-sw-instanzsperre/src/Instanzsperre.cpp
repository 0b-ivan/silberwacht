/*
 * mod-sw-instanzsperre (Arbeitsbrett SW-364): verschlossene Instanzen sichtbar machen.
 *
 * Vor dem Eingang jeder Instanz, die im laufenden Kapitel gesperrt ist (disables sourceType 2 mit Normalmodus), steht ein
 * Gitter oder ein Kraftfeld. Lage und Art je Eingang stehen in acore_world.sw_instanz_sperre (sql/world/2026-12-03-instanzsperre.sql,
 * erzeugt mit tools/instanzsperre.py). Gesetzt wird beim Weltstart, also nach den Sperren des Fortschritts-Systems
 * (OnAfterDatabasesLoaded) – darum stimmt es immer mit dem Kapitel. Die Objekte stehen nur im Speicher (AddGOData, wie bei
 * Schlachtfeldern): keine Zeilen in gameobject, nach dem nächsten Start ist eine freigegebene Instanz wieder offen.
 */

#include "Chat.h"
#include "ChatCommand.h"
#include "DatabaseEnv.h"
#include "GameObject.h"
#include "Log.h"
#include "ObjectMgr.h"
#include "Player.h"
#include "ScriptMgr.h"

#include <cmath>
#include <list>
#include <unordered_map>

using namespace Acore::ChatCommands;

namespace
{
constexpr uint32 VORLAGE_GITTER = 950641;
constexpr uint32 VORLAGE_KRAFTFELD = 950642;

// Größe je Eingang (Faktor auf die Vorlagengröße), nach Spawn-Nummer der Speicher-Objekte; nur beim Start gefüllt
std::unordered_map<ObjectGuid::LowType, float> groessen;

bool unsere(uint32 entry) { return entry == VORLAGE_GITTER || entry == VORLAGE_KRAFTFELD; }

class SwInstanzsperreWorld : public WorldScript
{
public:
    SwInstanzsperreWorld() : WorldScript("SwInstanzsperreWorld", { WORLDHOOK_ON_STARTUP }) { }

    void OnStartup() override
    {
        // Normalmodus gesperrt (Flag 1: Dungeon normal bzw. Schlachtzug 10er normal)
        QueryResult r = WorldDatabase.Query(
            "SELECT s.trig, s.art, s.map, s.x, s.y, s.z, s.o, s.groesse FROM sw_instanz_sperre s "
            "WHERE EXISTS (SELECT 1 FROM disables d WHERE d.sourceType = 2 AND d.entry = s.ziel AND (d.flags & 1) <> 0)");
        if (!r)
        {
            LOG_INFO("module", "mod-sw-instanzsperre: keine gesperrte Instanz (oder Tabelle fehlt)");
            return;
        }
        uint32 n = 0, fehler = 0;
        do
        {
            Field* f = r->Fetch();
            uint32 entry = f[1].Get<std::string>() == "gitter" ? VORLAGE_GITTER : VORLAGE_KRAFTFELD;
            float o = f[6].Get<float>();
            float groesse = f[7].Get<float>();
            if (ObjectGuid::LowType id = sObjectMgr->AddGOData(entry, f[2].Get<uint32>(), f[3].Get<float>(), f[4].Get<float>(),
                                                               f[5].Get<float>(), o, 0, 0.0f, 0.0f, std::sin(o / 2.0f), std::cos(o / 2.0f)))
            {
                ++n;
                if (groesse > 0.0f && std::fabs(groesse - 1.0f) > 0.001f)
                    groessen[id] = groesse;
            }
            else
            {
                ++fehler;
                LOG_ERROR("module", "mod-sw-instanzsperre: Eingang {} nicht gesetzt (Vorlage {} fehlt?)", f[0].Get<uint32>(), entry);
            }
        } while (r->NextRow());
        LOG_INFO("module", "mod-sw-instanzsperre: {} Eingänge gesperrter Instanzen verschlossen{}", n,
                 fehler ? " (" + std::to_string(fehler) + " Fehler)" : std::string());
    }
};

class SwInstanzsperreObjekt : public AllGameObjectScript
{
public:
    SwInstanzsperreObjekt() : AllGameObjectScript("SwInstanzsperreObjekt") { }

    void OnGameObjectAddWorld(GameObject* go) override
    {
        if (!unsere(go->GetEntry()) || groessen.empty())
            return;
        auto it = groessen.find(go->GetSpawnId());
        if (it != groessen.end())
            go->SetObjectScale(go->GetGOInfo()->size * it->second);
    }
};

// Nur zum Einrichten (tools/instanzsperre.py): .sperre probe gitter|kraftfeld [groesse] – entfernt die Sperr-Objekte im
// Umkreis von 40 m (bis zum nächsten Laden des Gebiets) und stellt ein Probeobjekt an Lage und Blickrichtung der Figur.
class SwInstanzsperreBefehle : public CommandScript
{
public:
    SwInstanzsperreBefehle() : CommandScript("SwInstanzsperreBefehle") { }

    ChatCommandTable GetCommands() const override
    {
        static ChatCommandTable sperre =
        {
            { "probe", HandleProbe, SEC_GAMEMASTER, Console::No },
        };
        static ChatCommandTable root = { { "sperre", sperre } };
        return root;
    }

    static bool HandleProbe(ChatHandler* handler, std::string art, Optional<float> groesse)
    {
        Player* p = handler->GetPlayer();
        uint32 entry = art == "gitter" ? VORLAGE_GITTER : art == "kraftfeld" ? VORLAGE_KRAFTFELD : 0;
        if (!entry)
        {
            handler->SendSysMessage(".sperre probe gitter|kraftfeld [groesse]");
            return false;
        }
        std::list<GameObject*> alte;
        p->GetGameObjectListWithEntryInGrid(alte, std::vector<uint32>{ VORLAGE_GITTER, VORLAGE_KRAFTFELD }, 40.0f);
        for (GameObject* go : alte)
            go->Delete();
        float o = p->GetOrientation();
        GameObject* go = p->SummonGameObject(entry, p->GetPositionX(), p->GetPositionY(), p->GetPositionZ(), o, 0.0f, 0.0f,
                                             std::sin(o / 2.0f), std::cos(o / 2.0f), 3600, false, GO_SUMMON_TIMED_DESPAWN);
        if (!go)
            return false;
        float g = groesse.value_or(1.0f);
        go->SetObjectScale(go->GetGOInfo()->size * g);
        handler->PSendSysMessage("Sperre-Probe {} x{:.2f}: {:.2f} {:.2f} {:.2f} o {:.3f} ({} alte entfernt)", art, g,
                                 p->GetPositionX(), p->GetPositionY(), p->GetPositionZ(), o, alte.size());
        return true;
    }
};
}

void AddSwInstanzsperreScripts()
{
    new SwInstanzsperreWorld();
    new SwInstanzsperreObjekt();
    new SwInstanzsperreBefehle();
}
