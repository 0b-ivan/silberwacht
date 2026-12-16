/*
 * mod-sw-livemap – Daten für Website und Weltkarte, die Lua nicht sehen kann
 *
 *  - laufende Stadtbelagerungen aus mod-city-siege (CitySiegeAPI, nur im Speicher des Moduls)
 *    → alle 3 s in acore_characters.sw_livemap_events (MEMORY)
 *    und jede beendete Belagerung dauerhaft in sw_livemap_siege_history (für die Tageszeitung der Website):
 *    endet sie vor Ablauf der Zeit, ist der Stadtanführer gefallen (Angreifer siegen), sonst hielt die Stadt
 *  - Spielereignisse (Feiertage, Dunkelmond-Jahrmarkt …) mit den vom Server berechneten Zeiten; für Feiertage
 *    steht in game_event kein Startdatum, der Server rechnet es beim Start aus Holidays.dbc aus
 *    → alle 60 s in acore_characters.sw_livemap_gameevents (MEMORY), gelesen vom Ereignis-Kalender der Website
 *  - Schiffe, Zeppeline und Schildkröten (MotionTransport) mit Position, Kurs, Fahrt/Halt und Spielern an Bord
 *    → alle 2 s in acore_characters.sw_livemap_transport (MEMORY), gezeigt als Symbole auf der Weltkarte (SW-20).
 *    Gelesen wird im Kartenthread (AllMapScript::OnMapUpdate, dort ändert sich die Transporterliste nicht),
 *    geschrieben im Weltthread.
 *
 *  - Laufstrecke und Trampelpfade (SW-29/SW-30): jede Sekunde alle Charaktere abtasten, jede Bewegung einem Topf zuordnen
 *    (zu Fuß, geritten, geschwommen, geflogen, Flugmeister, Schiff/Fahrzeug, als Geist; Teleport und Sprünge nie)
 *    → alle 60 s in sw_laufstrecke (gesamt), sw_laufstrecke_tag (je Tag, 60 Tage) und sw_laufstrecke_gebiet (je Zone).
 *    Zu Fuß und geritten, außerhalb des Kampfs und der Hauptstädte, auf den Kontinenten: Übergänge zwischen Nachbarzellen eines 8-yd-Gitters
 *    (je Charakter und Kante höchstens einmal je Minute) → alle 5 min in sw_pfad (fein) und sw_pfad_grob (32 yd, fürs Navi).
 *    Einmal am Tag zerfallen die Pfade (Halbwertszeit SwLivemap.Pfade.Halbwertszeit Tage). Website: Karte, Profil, Statistik.
 *
 * Die Charakterpositionen und den Ereignis-Feed schreiben lua_scripts/Livemap.lua und LivemapFeed.lua.
 */
#include "ScriptMgr.h"
#include "Config.h"
#include "DatabaseEnv.h"
#include "DBCStores.h"
#include "ObjectAccessor.h"
#include "Player.h"
#include "WorldSession.h"
#include "GameEventMgr.h"
#include "Log.h"
#include "Map.h"
#include "Transport.h"
#include "sw_karte_redis.h"
#include "Battleground.h"
#include <algorithm>
#include <cmath>
#include <chrono>
#include <ctime>
#include <map>
#include <mutex>
#include <iomanip>
#include <sstream>
#include <shared_mutex>
#include <unordered_map>
#include <unordered_set>

#if __has_include("mod-city-siege/src/CitySiegeAPI.h")
#include "mod-city-siege/src/CitySiegeAPI.h"
#define SW_LIVEMAP_SIEGE 1
#endif

namespace
{
    constexpr uint32 SIEGE_INTERVAL_MS = 3000;
    constexpr uint32 EVENTS_INTERVAL_MS = 60000;
    constexpr uint32 TRANSPORT_INTERVAL_MS = 2000;
    constexpr uint32 TRANSPORT_ABTAST_MS = 1000;   // SW-688: Kartenthreads tasten jede Sekunde ab (Redis), SQL bleibt bei 2 s
    constexpr uint32 KARTE_REDIS_MS = 1000;        // SW-688: Schnappschuss für die Live-Karte

    // Schnappschuss der Transporter, gefüllt aus den Kartenthreads, geleert vom Weltthread
    struct TransportRow
    {
        uint32 entry = 0, map = 0, period = 0, progress = 0, players = 0;
        float x = 0, y = 0, z = 0, o = 0;
        bool moving = false;
        uint32 seen = 0;
    };
    std::mutex gTransportLock;
    std::unordered_map<uint32, TransportRow> gTransports;     // nach GUID (Zähler), überlebt Kartenwechsel
    std::unordered_map<uint32, uint32> gTransportTimer;       // je Kontinent
    bool gTransportDirty = false;

    bool IsContinent(uint32 id) { return id == 0 || id == 1 || id == 530 || id == 571; }

    std::string Quote(std::string const& s)
    {
        std::string out = "'";
        for (char c : s)
        {
            if (c == '\'' || c == '\\')
                out += c;
            out += c;
        }
        return out + "'";
    }
}

// ---------------------------------------------------------------------------------------- Laufstrecke + Trampelpfade
namespace
{
    constexpr uint32 ABTAST_MS = 1000;
    constexpr uint32 STRECKE_MS = 60000;
    constexpr uint32 PFAD_MS = 300000;
    constexpr uint32 ZERFALL_MS = 3600000;     // stündlich prüfen, ob ein neuer Tag begonnen hat
    constexpr float ZELLE = 8.0f;               // yd, Raster der Trampelpfade
    constexpr int32 GROB = 4;                   // Grobraster = 4 × 4 Zellen (32 yd), fürs Navi
    constexpr double YD_M = 0.9144;
    constexpr uint32 SPERRE_S = 60;             // je Charakter und Kante höchstens einmal je Minute

    enum Topf : uint8 { T_FUSS, T_REITEN, T_SCHWIMMEN, T_FLIEGEN, T_FLUG, T_SCHIFF, T_GEIST, T_N };
    char const* const SPALTE[T_N] = {"fuss_m", "reiten_m", "schwimmen_m", "fliegen_m", "flug_m", "schiff_m", "geist_m"};

    struct Spur
    {
        uint32 map = 0, inst = 0, ms = 0;
        float x = 0, y = 0;
        bool gueltig = false;
        std::unordered_map<uint64, uint32> kanten;   // zuletzt gezählte Kanten → Sekunde
    };
    struct Summe
    {
        double m[T_N] = {};
    };

    std::mutex gTeleLock;
    std::unordered_set<uint32> gTele;                 // seit dem letzten Takt teleportiert (aus den Kartenthreads)

    uint64 KantenKey(uint32 map, int32 cx, int32 cy, uint8 dir)
    {
        return (uint64(map & 0xFFF) << 36) | (uint64(uint32(cx + 32768) & 0xFFFF) << 20) | (uint64(uint32(cy + 32768) & 0xFFFF) << 4) | dir;
    }
    uint64 GrobKey(uint32 map, int32 gx, int32 gy)
    {
        return (uint64(map & 0xFFF) << 32) | (uint64(uint32(gx + 32768) & 0xFFFF) << 16) | uint64(uint32(gy + 32768) & 0xFFFF);
    }
    bool PfadKarte(uint32 map) { return map == 0 || map == 1 || map == 530 || map == 571; }

    // SW-391: Bots gleiten oft über die Wasseroberfläche, ohne als schwimmend zu gelten (isSwimming nur aus dem Bewegungsflag)
    // → sie legten Trampelpfade quer über Seen. Zwischengespeicherte Flüssigkeitsdaten der Figur (keine Geländeabfrage hier):
    // Wasser tiefer als 1,5 yd und die Figur höchstens 1,5 yd über der Oberfläche (Brücken und Stege liegen höher).
    bool AufWasser(Player const* p)
    {
        LiquidData const ld = p->GetLiquidData();
        return ld.Status != LIQUID_MAP_NO_WATER && ld.Level > INVALID_HEIGHT && ld.DepthLevel > INVALID_HEIGHT &&
               ld.Level - ld.DepthLevel >= 1.5f && p->GetPositionZ() < ld.Level + 1.5f;
    }

    // In Hauptstädten keine Trampelpfade (Wunsch des Users 25.11.: dort wird es unübersichtlich); Laufstrecke zählt weiter
    bool Hauptstadt(uint32 zone)
    {
        AreaTableEntry const* a = sAreaTableStore.LookupEntry(zone);
        return a && (a->flags & AREA_FLAG_CAPITAL);
    }

    std::string Tag(time_t t)
    {
        tm lt{};
        localtime_r(&t, &lt);
        char b[16];
        strftime(b, sizeof(b), "%Y-%m-%d", &lt);
        return b;
    }
    int32 TagNr(time_t t)
    {
        tm lt{};
        localtime_r(&t, &lt);
        return int32((t + lt.tm_gmtoff) / 86400);
    }
}

class SwLaufstrecke
{
public:
    static SwLaufstrecke& Get()
    {
        static SwLaufstrecke g;
        return g;
    }

    void Start()
    {
        _strecke = sConfigMgr->GetOption<bool>("SwLivemap.Laufstrecke.Enable", true);
        _pfade = sConfigMgr->GetOption<bool>("SwLivemap.Pfade.Enable", true);
        _hwz = std::max(1.0f, sConfigMgr->GetOption<float>("SwLivemap.Pfade.Halbwertszeit", 14.0f));
        _tageHalten = sConfigMgr->GetOption<uint32>("SwLivemap.Laufstrecke.TageHalten", 60);
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_laufstrecke (guid INT UNSIGNED NOT NULL PRIMARY KEY,"
            " fuss_m DOUBLE NOT NULL DEFAULT 0, reiten_m DOUBLE NOT NULL DEFAULT 0, schwimmen_m DOUBLE NOT NULL DEFAULT 0,"
            " fliegen_m DOUBLE NOT NULL DEFAULT 0, flug_m DOUBLE NOT NULL DEFAULT 0, schiff_m DOUBLE NOT NULL DEFAULT 0,"
            " geist_m DOUBLE NOT NULL DEFAULT 0, seit INT UNSIGNED NOT NULL DEFAULT 0, upd INT UNSIGNED NOT NULL DEFAULT 0,"
            " KEY fuss (fuss_m)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_laufstrecke_tag (guid INT UNSIGNED NOT NULL, tag DATE NOT NULL,"
            " fuss_m DOUBLE NOT NULL DEFAULT 0, reiten_m DOUBLE NOT NULL DEFAULT 0, PRIMARY KEY (guid, tag), KEY tag (tag))"
            " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_laufstrecke_gebiet (guid INT UNSIGNED NOT NULL, zone INT UNSIGNED NOT NULL,"
            " fuss_m DOUBLE NOT NULL DEFAULT 0, PRIMARY KEY (guid, zone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_pfad (map SMALLINT UNSIGNED NOT NULL, cx SMALLINT NOT NULL, cy SMALLINT NOT NULL,"
            " dir TINYINT UNSIGNED NOT NULL, n FLOAT NOT NULL, o FLOAT NOT NULL DEFAULT 0.5, PRIMARY KEY (map, cx, cy, dir))"
            " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // o = mittlerer Kreuzungspunkt auf der Zellgrenze (0 … 1), damit die Karte dem echten Weg folgt statt der Zellmitte
        if (QueryResult r = CharacterDatabase.Query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()"
                                                    " AND table_name = 'sw_pfad' AND column_name = 'o'"))
            if (r->Fetch()[0].Get<uint64>() == 0)
                CharacterDatabase.DirectExecute("ALTER TABLE sw_pfad ADD COLUMN o FLOAT NOT NULL DEFAULT 0.5");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_pfad_grob (map SMALLINT UNSIGNED NOT NULL, gx SMALLINT NOT NULL, gy SMALLINT NOT NULL,"
            " n FLOAT NOT NULL, PRIMARY KEY (map, gx, gy)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_pfad_stand (k VARCHAR(32) NOT NULL PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // seit wann gezählt wird (Website: „gezählt seit …“) und wann zuletzt zerfallen
        uint32 const now = uint32(time(nullptr));
        CharacterDatabase.DirectExecute("INSERT IGNORE INTO sw_pfad_stand (k, v) VALUES ('laufstrecke_seit', " + std::to_string(now) +
                                        "), ('zerfall_tag', " + std::to_string(TagNr(now)) + ")");
        _zerfallMs = ZERFALL_MS;  // gleich beim ersten Takt prüfen
        LOG_INFO("module", "mod-sw-livemap: Laufstrecke {} · Trampelpfade {} (Halbwertszeit {} Tage)", _strecke ? "an" : "aus",
                 _pfade ? "an" : "aus", _hwz);
    }

    void Update(uint32 diff)
    {
        if (!_strecke && !_pfade)
            return;
        _abtastMs += diff;
        _streckeMs += diff;
        _pfadMs += diff;
        _zerfallMs += diff;
        _jetztMs += diff;
        if (_abtastMs >= ABTAST_MS)
        {
            _abtastMs = 0;
            Abtasten();
        }
        if (_streckeMs >= STRECKE_MS)
        {
            _streckeMs = 0;
            StreckeSchreiben(false);
        }
        if (_pfadMs >= PFAD_MS)
        {
            _pfadMs = 0;
            PfadeSchreiben(false);
        }
        if (_zerfallMs >= ZERFALL_MS)
        {
            _zerfallMs = 0;
            Zerfallen();
        }
    }

    void Teleportiert(uint32 guid)
    {
        std::lock_guard<std::mutex> lock(gTeleLock);
        gTele.insert(guid);
    }

    void Abgemeldet(uint32 guid) { _spur.erase(guid); }

    void Geloescht(uint32 guid)
    {
        _summe.erase(guid);
        for (auto it = _gebiet.begin(); it != _gebiet.end();)
            it = (uint32(it->first >> 32) == guid) ? _gebiet.erase(it) : std::next(it);
        std::string const g = std::to_string(guid);
        CharacterDatabase.Execute("DELETE FROM sw_laufstrecke WHERE guid = " + g);
        CharacterDatabase.Execute("DELETE FROM sw_laufstrecke_tag WHERE guid = " + g);
        CharacterDatabase.Execute("DELETE FROM sw_laufstrecke_gebiet WHERE guid = " + g);
    }

    void Herunterfahren()
    {
        StreckeSchreiben(true);
        PfadeSchreiben(true);
    }

private:
    void Abtasten()
    {
        std::unordered_set<uint32> tele;
        {
            std::lock_guard<std::mutex> lock(gTeleLock);
            tele.swap(gTele);
        }
        uint32 const sek = uint32(time(nullptr));
        std::shared_lock<std::shared_mutex> lock(*HashMapHolder<Player>::GetLock());
        for (auto const& [guidObj, p] : ObjectAccessor::GetPlayers())
        {
            if (!p || !p->IsInWorld() || !p->GetSession() || p->GetSession()->PlayerLogout())
                continue;
            uint32 const guid = guidObj.GetCounter();
            Spur& s = _spur[guid];
            float const x = p->GetPositionX(), y = p->GetPositionY();
            uint32 const map = p->GetMapId(), inst = p->GetInstanceId();
            bool const neu = !s.gueltig || s.map != map || s.inst != inst || tele.count(guid) || p->IsBeingTeleported() ||
                             _jetztMs - s.ms > 3500;
            float const dt = float(_jetztMs - s.ms) / 1000.0f;
            float const d = neu ? 0.0f : std::hypot(x - s.x, y - s.y);
            float const ax = s.x, ay = s.y;
            s.map = map;
            s.inst = inst;
            s.x = x;
            s.y = y;
            s.ms = _jetztMs;
            s.gueltig = true;
            if (neu || d < 0.3f || dt <= 0.0f)
                continue;

            Topf t;
            if (p->IsInFlight())
                t = T_FLUG;
            else if (p->GetTransport() || p->GetVehicle())
                t = T_SCHIFF;
            else if (p->HasPlayerFlag(PLAYER_FLAGS_GHOST))
                t = T_GEIST;
            else if (p->IsFlying())
                t = T_FLIEGEN;
            else if (p->isSwimming() || AufWasser(p))
                t = T_SCHWIMMEN;
            else if (p->IsMounted())
                t = T_REITEN;
            else
                t = T_FUSS;

            // Sprünge (Blinzeln, Sturmangriff, Rückstoß, Teleport ohne Kartenwechsel) zählen nie
            float vmax = std::max({p->GetSpeed(MOVE_RUN), p->GetSpeed(MOVE_SWIM), p->GetSpeed(MOVE_FLIGHT)});
            if (t == T_FLUG || t == T_SCHIFF)
                vmax = std::max(vmax, 60.0f);
            if (d > vmax * dt * 1.4f + 3.0f)
                continue;

            if (_strecke)
            {
                double const m = double(d) * YD_M;
                _summe[guid].m[t] += m;
                if (t == T_FUSS)
                    _gebiet[(uint64(guid) << 32) | p->GetZoneId()] += m;
            }
            if (_pfade && (t == T_FUSS || t == T_REITEN) && PfadKarte(map) && !p->IsInCombat() && !Hauptstadt(p->GetZoneId()))
                Rastern(s, map, ax, ay, x, y, sek);
        }
        // Abgemeldete fallen nach ein paar Takten heraus (Logout-Hook räumt sofort auf)
        if (++_aufraeumen >= 60)
        {
            _aufraeumen = 0;
            for (auto it = _spur.begin(); it != _spur.end();)
                it = (_jetztMs - it->second.ms > 120000) ? _spur.erase(it) : std::next(it);
        }
    }

    // Strecke durch das 8-yd-Gitter verfolgen (Amanatides-Woo): jede überschrittene Zellgrenze ist eine Kante
    void Rastern(Spur& s, uint32 map, float x0, float y0, float x1, float y1, uint32 sek)
    {
        int32 cx = int32(std::floor(x0 / ZELLE)), cy = int32(std::floor(y0 / ZELLE));
        int32 const ex = int32(std::floor(x1 / ZELLE)), ey = int32(std::floor(y1 / ZELLE));
        float const dx = x1 - x0, dy = y1 - y0;
        int32 const sx = dx > 0 ? 1 : -1, sy = dy > 0 ? 1 : -1;
        float tMaxX = dx != 0 ? ((sx > 0 ? (cx + 1) * ZELLE : cx * ZELLE) - x0) / dx : 1e30f;
        float tMaxY = dy != 0 ? ((sy > 0 ? (cy + 1) * ZELLE : cy * ZELLE) - y0) / dy : 1e30f;
        float const tdX = dx != 0 ? ZELLE / std::fabs(dx) : 1e30f, tdY = dy != 0 ? ZELLE / std::fabs(dy) : 1e30f;
        for (int guard = 0; guard < 256 && (cx != ex || cy != ey); ++guard)
        {
            uint64 key;
            float lage;   // wo auf der Zellgrenze (0 … 1 quer zur Grenze)
            if (tMaxX < tMaxY)
            {
                key = KantenKey(map, sx > 0 ? cx : cx - 1, cy, 0);
                lage = (y0 + dy * tMaxX) / ZELLE - float(cy);
                cx += sx;
                tMaxX += tdX;
            }
            else
            {
                key = KantenKey(map, cx, sy > 0 ? cy : cy - 1, 1);
                lage = (x0 + dx * tMaxY) / ZELLE - float(cx);
                cy += sy;
                tMaxY += tdY;
            }
            auto it = s.kanten.find(key);
            if (it != s.kanten.end() && sek - it->second < SPERRE_S)
                continue;
            s.kanten[key] = sek;
            Neu& nk = _pfadNeu[key];
            ++nk.n;
            nk.o += std::clamp(lage, 0.0f, 1.0f);
        }
        if (s.kanten.size() > 400)
            for (auto it = s.kanten.begin(); it != s.kanten.end();)
                it = (sek - it->second >= SPERRE_S) ? s.kanten.erase(it) : std::next(it);
    }

    void StreckeSchreiben(bool direkt)
    {
        if (_summe.empty() && _gebiet.empty())
            return;
        time_t const now = time(nullptr);
        std::string const tag = Tag(now), jetzt = std::to_string(uint32(now));
        std::vector<std::string> sql;
        std::ostringstream ges, tg;
        size_t n = 0;
        auto ausgeben = [&]()
        {
            if (!n)
                return;
            std::string a = ges.str(), b = tg.str();
            sql.push_back("INSERT INTO sw_laufstrecke (guid,fuss_m,reiten_m,schwimmen_m,fliegen_m,flug_m,schiff_m,geist_m,seit,upd) VALUES " +
                          a + " ON DUPLICATE KEY UPDATE fuss_m=fuss_m+VALUES(fuss_m), reiten_m=reiten_m+VALUES(reiten_m),"
                          " schwimmen_m=schwimmen_m+VALUES(schwimmen_m), fliegen_m=fliegen_m+VALUES(fliegen_m), flug_m=flug_m+VALUES(flug_m),"
                          " schiff_m=schiff_m+VALUES(schiff_m), geist_m=geist_m+VALUES(geist_m), upd=VALUES(upd)");
            if (!b.empty())
                sql.push_back("INSERT INTO sw_laufstrecke_tag (guid,tag,fuss_m,reiten_m) VALUES " + b +
                              " ON DUPLICATE KEY UPDATE fuss_m=fuss_m+VALUES(fuss_m), reiten_m=reiten_m+VALUES(reiten_m)");
            ges.str("");
            tg.str("");
            n = 0;
        };
        for (auto const& [guid, sm] : _summe)
        {
            ges << (n ? "," : "") << '(' << guid;
            for (double v : sm.m)
                ges << ',' << std::fixed << std::setprecision(2) << v;
            ges << ',' << jetzt << ',' << jetzt << ')';
            if (sm.m[T_FUSS] > 0 || sm.m[T_REITEN] > 0)
            {
                tg << (tg.tellp() > 0 ? "," : "") << '(' << guid << ",'" << tag << "'," << std::fixed << std::setprecision(2)
                   << sm.m[T_FUSS] << ',' << sm.m[T_REITEN] << ')';
            }
            if (++n >= 500)
                ausgeben();
        }
        ausgeben();
        std::ostringstream gb;
        size_t g = 0;
        for (auto const& [k, m] : _gebiet)
        {
            gb << (g ? "," : "") << '(' << uint32(k >> 32) << ',' << uint32(k & 0xFFFFFFFF) << ',' << std::fixed << std::setprecision(2) << m << ')';
            if (++g >= 1000)
            {
                sql.push_back("INSERT INTO sw_laufstrecke_gebiet (guid,zone,fuss_m) VALUES " + gb.str() + " ON DUPLICATE KEY UPDATE fuss_m=fuss_m+VALUES(fuss_m)");
                gb.str("");
                g = 0;
            }
        }
        if (g)
            sql.push_back("INSERT INTO sw_laufstrecke_gebiet (guid,zone,fuss_m) VALUES " + gb.str() + " ON DUPLICATE KEY UPDATE fuss_m=fuss_m+VALUES(fuss_m)");
        _summe.clear();
        _gebiet.clear();
        for (std::string const& q : sql)
            direkt ? CharacterDatabase.DirectExecute(q) : CharacterDatabase.Execute(q);
    }

    void PfadeSchreiben(bool direkt)
    {
        if (_pfadNeu.empty())
            return;
        std::unordered_map<uint64, uint32> grob;
        std::vector<std::string> sql;
        std::ostringstream o;
        size_t n = 0;
        auto ausgeben = [&]()
        {
            if (n)
                // o zuerst: MySQL rechnet die Zuweisungen von links nach rechts, n ist dort noch der alte Wert
                sql.push_back("INSERT INTO sw_pfad (map,cx,cy,dir,n,o) VALUES " + o.str() +
                              " ON DUPLICATE KEY UPDATE o=(o*n+VALUES(o)*VALUES(n))/(n+VALUES(n)), n=n+VALUES(n)");
            o.str("");
            n = 0;
        };
        for (auto const& [k, neu] : _pfadNeu)
        {
            uint32 const c = neu.n;
            uint32 const map = uint32(k >> 36);
            int32 const cx = int32((k >> 20) & 0xFFFF) - 32768, cy = int32((k >> 4) & 0xFFFF) - 32768;
            uint8 const dir = uint8(k & 0xF);
            o << (n ? "," : "") << '(' << map << ',' << cx << ',' << cy << ',' << uint32(dir) << ',' << c << ','
              << std::fixed << std::setprecision(3) << (neu.o / float(std::max<uint32>(1, c))) << ')';
            auto fl = [](int32 v) { return v >= 0 ? v / GROB : -((-v + GROB - 1) / GROB); };
            grob[GrobKey(map, fl(cx), fl(cy))] += c;
            if (++n >= 1000)
                ausgeben();
        }
        ausgeben();
        for (auto const& [k, c] : grob)
        {
            o << (n ? "," : "") << '(' << uint32(k >> 32) << ',' << (int32((k >> 16) & 0xFFFF) - 32768) << ','
              << (int32(k & 0xFFFF) - 32768) << ',' << c << ')';
            if (++n >= 1000)
            {
                sql.push_back("INSERT INTO sw_pfad_grob (map,gx,gy,n) VALUES " + o.str() + " ON DUPLICATE KEY UPDATE n=n+VALUES(n)");
                o.str("");
                n = 0;
            }
        }
        if (n)
            sql.push_back("INSERT INTO sw_pfad_grob (map,gx,gy,n) VALUES " + o.str() + " ON DUPLICATE KEY UPDATE n=n+VALUES(n)");
        LOG_DEBUG("module", "mod-sw-livemap: {} Pfadkanten geschrieben", _pfadNeu.size());
        _pfadNeu.clear();
        for (std::string const& q : sql)
            direkt ? CharacterDatabase.DirectExecute(q) : CharacterDatabase.Execute(q);
    }

    // Einmal je Tag: Pfade zerfallen lassen, alte Tageswerte löschen
    void Zerfallen()
    {
        QueryResult r = CharacterDatabase.Query("SELECT v FROM sw_pfad_stand WHERE k = 'zerfall_tag'");
        if (!r)
            return;
        int32 const letzter = r->Fetch()[0].Get<int32>();
        int32 const heute = TagNr(time(nullptr));
        if (heute <= letzter)
            return;
        double const f = std::pow(0.5, double(heute - letzter) / double(_hwz));
        std::ostringstream fs;
        fs << std::fixed << std::setprecision(6) << f;
        CharacterDatabase.Execute("UPDATE sw_pfad SET n = n * " + fs.str());
        CharacterDatabase.Execute("DELETE FROM sw_pfad WHERE n < 0.5");
        CharacterDatabase.Execute("UPDATE sw_pfad_grob SET n = n * " + fs.str());
        CharacterDatabase.Execute("DELETE FROM sw_pfad_grob WHERE n < 0.5");
        CharacterDatabase.Execute("DELETE FROM sw_laufstrecke_tag WHERE tag < CURDATE() - INTERVAL " + std::to_string(_tageHalten) + " DAY");
        CharacterDatabase.Execute("UPDATE sw_pfad_stand SET v = " + std::to_string(heute) + " WHERE k = 'zerfall_tag'");
        LOG_INFO("module", "mod-sw-livemap: Trampelpfade zerfallen um Faktor {} ({} Tage)", fs.str(), heute - letzter);
    }

    bool _strecke = true, _pfade = true;
    float _hwz = 14.0f;
    uint32 _tageHalten = 60;
    uint32 _abtastMs = 0, _streckeMs = 0, _pfadMs = 0, _zerfallMs = 0, _jetztMs = 0, _aufraeumen = 0;
    std::unordered_map<uint32, Spur> _spur;
    std::unordered_map<uint32, Summe> _summe;
    std::unordered_map<uint64, double> _gebiet;   // guid << 32 | Zone → Meter zu Fuß
    struct Neu
    {
        uint32 n = 0;
        float o = 0;   // Summe der Kreuzungspunkte
    };
    std::unordered_map<uint64, Neu> _pfadNeu;     // Kante → Durchgänge seit dem letzten Schreiben
};

class SwLaufstreckePlayer : public PlayerScript
{
public:
    SwLaufstreckePlayer() : PlayerScript("SwLaufstreckePlayer", { PLAYERHOOK_ON_BEFORE_TELEPORT, PLAYERHOOK_ON_LOGOUT, PLAYERHOOK_ON_DELETE }) { }

    // läuft in den Kartenthreads – nur merken
    bool OnPlayerBeforeTeleport(Player* player, uint32 /*mapid*/, float /*x*/, float /*y*/, float /*z*/, float /*o*/, uint32 /*options*/,
                                Unit* /*target*/) override
    {
        if (player)
            SwLaufstrecke::Get().Teleportiert(player->GetGUID().GetCounter());
        return true;
    }

    void OnPlayerLogout(Player* player) override
    {
        if (player)
            SwLaufstrecke::Get().Teleportiert(player->GetGUID().GetCounter());   // Baseline beim nächsten Login neu
    }

    void OnPlayerDelete(ObjectGuid guid, uint32 /*accountId*/) override { SwLaufstrecke::Get().Geloescht(guid.GetCounter()); }
};

class SwLivemapTransportMap : public AllMapScript
{
public:
    SwLivemapTransportMap() : AllMapScript("SwLivemapTransportMap", { ALLMAPHOOK_ON_MAP_UPDATE }) { }

    void OnMapUpdate(Map* map, uint32 diff) override
    {
        // SW 0074: auch die Tiefenbahn (Karte 369, je Zug der Mittelwagen, StaticTransport)
        if (!map || map->Instanceable() || (!IsContinent(map->GetId()) && map->GetId() != 369))
            return;
        {
            std::lock_guard<std::mutex> lock(gTransportLock);
            uint32& t = gTransportTimer[map->GetId()];
            t += diff;
            if (t < TRANSPORT_ABTAST_MS)
                return;
            t = 0;
        }
        uint32 const now = static_cast<uint32>(time(nullptr));
        std::vector<std::pair<uint32, TransportRow>> rows;
        for (Transport* tr : map->GetAllTransports())
        {
            MotionTransport* mt = tr ? tr->ToMotionTransport() : nullptr;
            StaticTransport* st = tr && map->GetId() == 369 && (tr->GetEntry() == 176081 || tr->GetEntry() == 176082)
                                      ? tr->ToStaticTransport() : nullptr;
            Transport* t = mt ? static_cast<Transport*>(mt) : static_cast<Transport*>(st);
            if (!t || !t->IsInWorld())
                continue;
            TransportRow r;
            r.entry = t->GetEntry();
            r.map = map->GetId();
            r.x = t->GetPositionX();
            r.y = t->GetPositionY();
            r.z = t->GetPositionZ();
            r.o = t->GetOrientation();
            r.period = mt ? mt->GetPeriod() : st->GetPeriod();
            r.progress = r.period ? t->GetPathProgress() % r.period : 0;
            for (WorldObject* p : t->GetPassengers())
                if (p && p->IsPlayer())
                    ++r.players;
            r.seen = now;
            // SW 0074: Wagen der Tiefenbahn zählen ihre GUIDs je Karte ab 1 wie die Schiffe – eigener Schlüssel
            rows.emplace_back(st ? 3000000000u + st->GetEntry() : t->GetGUID().GetCounter(), r);
        }
        std::lock_guard<std::mutex> lock(gTransportLock);
        // Fahrt/Halt aus der Bewegung seit dem letzten Schnappschuss (MotionTransport::IsMoving ist privat)
        for (auto& [guid, r] : rows)
        {
            auto it = gTransports.find(guid);
            if (it != gTransports.end())
                r.moving = it->second.map != r.map || std::fabs(it->second.x - r.x) + std::fabs(it->second.y - r.y) > 0.5f;
            gTransports[guid] = r;
        }
        gTransportDirty = true;
    }
};

class SwLivemapWorld : public WorldScript
{
public:
    SwLivemapWorld() : WorldScript("SwLivemapWorld", { WORLDHOOK_ON_STARTUP, WORLDHOOK_ON_UPDATE, WORLDHOOK_ON_SHUTDOWN }) { }

    void OnShutdown() override
    {
        SwKarteRedis::Stop();
        SwLaufstrecke::Get().Herunterfahren();
    }

    void OnStartup() override
    {
#ifdef SW_LIVEMAP_SIEGE
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_livemap_events ("
            " id VARCHAR(32) NOT NULL PRIMARY KEY, type VARCHAR(16) NOT NULL, city TINYINT UNSIGNED NOT NULL,"
            " name VARCHAR(32) NOT NULL, active TINYINT UNSIGNED NOT NULL, cinematic TINYINT UNSIGNED NOT NULL,"
            " started INT UNSIGNED NOT NULL, ends INT UNSIGNED NOT NULL, remaining INT UNSIGNED NOT NULL,"
            " attackers INT UNSIGNED NOT NULL, defenders INT UNSIGNED NOT NULL,"
            " attacker_bots INT UNSIGNED NOT NULL, defender_bots INT UNSIGNED NOT NULL, upd INT UNSIGNED NOT NULL"
            ") ENGINE=MEMORY DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.Execute("TRUNCATE TABLE sw_livemap_events");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_livemap_siege_history ("
            " id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, city TINYINT UNSIGNED NOT NULL, name VARCHAR(32) NOT NULL,"
            " started INT UNSIGNED NOT NULL, ended INT UNSIGNED NOT NULL, planned_end INT UNSIGNED NOT NULL,"
            " outcome VARCHAR(16) NOT NULL, max_attackers INT UNSIGNED NOT NULL, max_defenders INT UNSIGNED NOT NULL,"
            " max_attacker_bots INT UNSIGNED NOT NULL, max_defender_bots INT UNSIGNED NOT NULL, KEY ended (ended)"
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        LOG_INFO("module", "mod-sw-livemap: Stadtbelagerungen für die Weltkarte aktiv");
#endif
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_livemap_gameevents ("
            " id SMALLINT UNSIGNED NOT NULL PRIMARY KEY, holiday INT UNSIGNED NOT NULL, description VARCHAR(255) NOT NULL,"
            " start INT UNSIGNED NOT NULL, end_time INT UNSIGNED NOT NULL, occurence INT UNSIGNED NOT NULL,"
            " length INT UNSIGNED NOT NULL, active TINYINT UNSIGNED NOT NULL, next_check INT UNSIGNED NOT NULL,"
            " upd INT UNSIGNED NOT NULL"
            ") ENGINE=MEMORY DEFAULT CHARSET=utf8mb4");
        _eventsTimer = EVENTS_INTERVAL_MS; // gleich beim ersten Takt schreiben
        LOG_INFO("module", "mod-sw-livemap: Spielereignisse für den Kalender aktiv");
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_livemap_transport ("
            " guid INT UNSIGNED NOT NULL PRIMARY KEY, entry INT UNSIGNED NOT NULL, map SMALLINT UNSIGNED NOT NULL,"
            " x FLOAT NOT NULL, y FLOAT NOT NULL, z FLOAT NOT NULL, o FLOAT NOT NULL, moving TINYINT UNSIGNED NOT NULL,"
            " players SMALLINT UNSIGNED NOT NULL, period INT UNSIGNED NOT NULL, progress INT UNSIGNED NOT NULL,"
            " upd INT UNSIGNED NOT NULL"
            ") ENGINE=MEMORY DEFAULT CHARSET=utf8mb4");
        CharacterDatabase.Execute("TRUNCATE TABLE sw_livemap_transport");
        LOG_INFO("module", "mod-sw-livemap: Schiffe und Zeppeline für die Weltkarte aktiv");
        SwLaufstrecke::Get().Start();
        SwKarteRedis::Start();
    }

    void OnUpdate(uint32 diff) override
    {
        SwLaufstrecke::Get().Update(diff);
        _karteTimer += diff;
        if (_karteTimer >= KARTE_REDIS_MS)
        {
            _karteTimer = 0;
            KarteAbgeben();
        }
        _transportTimer += diff;
        if (_transportTimer >= TRANSPORT_INTERVAL_MS)
        {
            _transportTimer = 0;
            WriteTransports();
        }
        _eventsTimer += diff;
        if (_eventsTimer >= EVENTS_INTERVAL_MS)
        {
            _eventsTimer = 0;
            WriteGameEvents();
        }
#ifdef SW_LIVEMAP_SIEGE
        _siegeTimer += diff;
        if (_siegeTimer >= SIEGE_INTERVAL_MS)
        {
            _siegeTimer = 0;
            WriteSieges();
        }
#endif
    }

private:
    // SW-688: nur Werte kopieren – JSON und Redis macht der Schreib-Thread (sw_karte_redis.cpp)
    void KarteAbgeben()
    {
        if (!SwKarteRedis::An())
            return;
        std::vector<SwKarteRedis::Punkt> punkte;
        std::vector<SwKarteRedis::Schiff> schiffe;
        std::vector<SwKarteRedis::Feld> felder;
        std::unordered_map<Battleground*, size_t> feldNr;   // SW-694
        uint64 const ms = uint64(std::chrono::duration_cast<std::chrono::milliseconds>(
                                     std::chrono::system_clock::now().time_since_epoch()).count());
        {
            std::shared_lock<std::shared_mutex> lock(*HashMapHolder<Player>::GetLock());
            punkte.reserve(ObjectAccessor::GetPlayers().size());
            for (auto const& [guidObj, p] : ObjectAccessor::GetPlayers())
            {
                WorldSession* s = p ? p->GetSession() : nullptr;
                if (!p || !p->IsInWorld() || !s || s->PlayerLogout())
                    continue;
                SwKarteRedis::Punkt k;
                k.guid = guidObj.GetCounter();
                k.konto = s->GetAccountId();
                k.kopflos = s->IsHeadless();
                k.map = p->GetMapId();
                k.zone = p->GetZoneId();
                k.area = p->GetAreaId();
                k.x = p->GetPositionX();
                k.y = p->GetPositionY();
                k.hp = uint8(std::clamp(p->GetHealthPct(), 0.0f, 100.0f));
                k.fl = uint8((p->IsInCombat() ? 1 : 0) | (p->IsAlive() ? 0 : 2));
                punkte.push_back(k);
                // SW-694: Schlachtfeld bzw. Arena, in der die Figur gerade steht (nicht nur angemeldet)
                Battleground* bg = p->GetBattleground();
                if (bg && p->InBattleground() && bg->GetMapId() == k.map)
                    FeldWert(bg, p, k, felder, feldNr);
            }
        }
        uint32 const now = static_cast<uint32>(time(nullptr));
        {
            std::lock_guard<std::mutex> lock(gTransportLock);
            schiffe.reserve(gTransports.size());
            for (auto const& [guid, r] : gTransports)
            {
                if (r.seen + 30 < now)
                    continue;
                SwKarteRedis::Schiff k;
                k.guid = guid;
                k.entry = r.entry;
                k.map = r.map;
                k.period = r.period;
                k.progress = r.progress;
                k.players = r.players;
                k.x = r.x;
                k.y = r.y;
                k.o = r.o;
                k.moving = r.moving;
                schiffe.push_back(k);
            }
        }
        SwKarteRedis::Abgeben(std::move(punkte), std::move(schiffe), std::move(felder), ms);
    }

    // SW-694: Kopf (Status, Zeiten, Spielstand) beim ersten Mitglied anlegen, dann die Werte der Figur anhängen.
    // Läuft im Weltthread zwischen den Kartentakten – die Schlachtfelder ändern sich dabei nicht.
    static void FeldWert(Battleground* bg, Player* p, SwKarteRedis::Punkt const& k, std::vector<SwKarteRedis::Feld>& felder,
                         std::unordered_map<Battleground*, size_t>& feldNr)
    {
        auto it = feldNr.find(bg);
        if (it == feldNr.end())
        {
            SwKarteRedis::Feld f;
            f.map = bg->GetMapId();
            f.instanz = bg->GetInstanceID();
            f.status = uint8(bg->GetStatus());
            f.arena = bg->isArena();
            int32 const seit = int32(bg->GetStartTime());   // ms seit Anlage, mit Vorbereitung (2 min, Arena 1 min)
            int32 const vorbereitung = f.arena ? MINUTE * IN_MILLISECONDS : 2 * MINUTE * IN_MILLISECONDS;
            if (f.status == STATUS_WAIT_JOIN)
                f.startIn = std::max(0, bg->GetStartDelayTime());
            else if (f.status == STATUS_IN_PROGRESS)
                f.laeuft = std::max(0, seit - vorbereitung);
            else if (f.status == STATUS_WAIT_LEAVE)
                f.endet = std::max(0, int32(bg->GetEndTime()));
            switch (bg->GetBgTypeID())
            {
                case BATTLEGROUND_WS:   // Flaggen, 25 min Spielzeit (27 min mit Vorbereitung)
                    f.punkteMax = 3;
                    f.rest = std::max(0, 27 * MINUTE * IN_MILLISECONDS - seit);
                    break;
                case BATTLEGROUND_AB:
                case BATTLEGROUND_EY:
                    f.punkteMax = 1600;
                    break;
                default:
                    break;
            }
            if (f.punkteMax)
            {
                f.punkteA = int32(bg->GetTeamScore(TEAM_ALLIANCE));
                f.punkteH = int32(bg->GetTeamScore(TEAM_HORDE));
            }
            if (f.status == STATUS_WAIT_LEAVE)
            {
                PvPTeamId const w = bg->GetWinner();
                f.sieger = w == PVP_TEAM_ALLIANCE ? 'A' : w == PVP_TEAM_HORDE ? 'H' : 'N';
            }
            it = feldNr.emplace(bg, felder.size()).first;
            felder.push_back(std::move(f));
        }
        SwKarteRedis::Wert w;
        w.guid = k.guid;
        w.konto = k.konto;
        w.kopflos = k.kopflos;
        w.team = p->GetBgTeamId() == TEAM_HORDE ? 1 : 0;
        auto const* scores = bg->GetPlayerScores();
        auto const s = scores->find(k.guid);
        if (s != scores->end() && s->second)
        {
            w.kb = s->second->GetKillingBlows();
            w.tode = s->second->GetDeaths();
            w.hk = s->second->GetHonorableKills();
            w.schaden = s->second->GetDamageDone();
            w.heilung = s->second->GetHealingDone();
        }
        felder[it->second].werte.push_back(w);
    }

    void WriteTransports()
    {
        std::ostringstream sql;
        uint32 const now = static_cast<uint32>(time(nullptr));
        {
            std::lock_guard<std::mutex> lock(gTransportLock);
            if (!gTransportDirty)
                return;
            gTransportDirty = false;
            sql << "REPLACE INTO sw_livemap_transport (guid,entry,map,x,y,z,o,moving,players,period,progress,upd) VALUES ";
            bool first = true;
            for (auto it = gTransports.begin(); it != gTransports.end();)
            {
                if (it->second.seen + 30 < now) // nicht mehr gesehen (entfernt)
                {
                    it = gTransports.erase(it);
                    continue;
                }
                TransportRow const& r = it->second;
                if (!first)
                    sql << ',';
                first = false;
                sql << '(' << it->first << ',' << r.entry << ',' << r.map << ',' << r.x << ',' << r.y << ',' << r.z << ','
                    << r.o << ',' << (r.moving ? 1 : 0) << ',' << r.players << ',' << r.period << ',' << r.progress << ','
                    << r.seen << ')';
                ++it;
            }
            if (first)
                return;
        }
        CharacterDatabase.Execute(sql.str());
        CharacterDatabase.Execute("DELETE FROM sw_livemap_transport WHERE upd + 30 < " + std::to_string(now));
    }

    // Alle gültigen Ereignisse mit Zeiten, wie sie der Server gerade verwendet
    void WriteGameEvents()
    {
        uint32 const now = static_cast<uint32>(time(nullptr));
        GameEventMgr::GameEventDataMap const& events = sGameEventMgr->GetEventMap();
        std::ostringstream sql;
        sql << "REPLACE INTO sw_livemap_gameevents (id,holiday,description,start,end_time,occurence,length,active,next_check,upd) VALUES ";
        bool first = true;
        for (uint16 id = 1; id < events.size(); ++id)
        {
            GameEventData const& e = events[id];
            if (!e.isValid())
                continue;
            if (!first)
                sql << ',';
            first = false;
            sql << '(' << id << ',' << uint32(e.HolidayId) << ',' << Quote(e.Description.substr(0, 255)) << ','
                << uint32(std::max<time_t>(0, e.Start)) << ',' << uint32(std::max<time_t>(0, e.End)) << ','
                << e.Occurence << ',' << e.Length << ',' << (sGameEventMgr->IsActiveEvent(id) ? 1 : 0) << ','
                << (now + sGameEventMgr->NextCheck(id)) << ',' << now << ')';
        }
        if (first)
            return;
        CharacterDatabase.Execute(sql.str());
        CharacterDatabase.Execute("DELETE FROM sw_livemap_gameevents WHERE upd < " + std::to_string(now));
    }

#ifdef SW_LIVEMAP_SIEGE
    void WriteSieges()
    {
        uint32 const now = static_cast<uint32>(time(nullptr));
        std::vector<CitySiegeAPI::ActiveSiegeSnapshot> sieges = CitySiegeAPI::GetActiveSieges();
        TrackHistory(sieges, now);
        if (sieges.empty())
        {
            if (_hadSieges)
                CharacterDatabase.Execute("DELETE FROM sw_livemap_events");
            _hadSieges = false;
            return;
        }

        std::ostringstream sql;
        sql << "REPLACE INTO sw_livemap_events (id,type,city,name,active,cinematic,started,ends,remaining,"
               "attackers,defenders,attacker_bots,defender_bots,upd) VALUES ";
        bool first = true;
        for (auto const& s : sieges)
        {
            if (!first)
                sql << ',';
            first = false;
            sql << "('siege:" << s.cityId << "','siege'," << s.cityId << ',' << Quote(s.cityName) << ','
                << (s.isActive ? 1 : 0) << ',' << (s.cinematicPhase ? 1 : 0) << ',' << s.startTime << ','
                << s.endTime << ',' << s.remainingSeconds << ',' << s.spawnedAttackers << ',' << s.spawnedDefenders
                << ',' << s.attackerBotCount << ',' << s.defenderBotCount << ',' << now << ')';
        }
        CharacterDatabase.Execute(sql.str());
        CharacterDatabase.Execute("DELETE FROM sw_livemap_events WHERE upd < " + std::to_string(now));
        _hadSieges = true;
    }

    // Verlauf: laufende Belagerungen mitschreiben; verschwindet eine, wird sie mit Ausgang gespeichert
    struct Track
    {
        std::string name;
        uint32 started = 0, plannedEnd = 0, lastSeen = 0, lastRemaining = 0;
        uint32 maxAtk = 0, maxDef = 0, maxAtkBots = 0, maxDefBots = 0;
        bool active = false;
    };

    void TrackHistory(std::vector<CitySiegeAPI::ActiveSiegeSnapshot> const& sieges, uint32 now)
    {
        std::map<uint32, bool> seen;
        for (auto const& s : sieges)
        {
            seen[s.cityId] = true;
            Track& t = _tracks[s.cityId];
            if (t.started != s.startTime)
                t = Track();
            t.name = s.cityName;
            t.started = s.startTime;
            t.plannedEnd = s.endTime;
            t.lastSeen = now;
            t.lastRemaining = s.remainingSeconds;
            t.active = t.active || (s.isActive && !s.cinematicPhase);
            t.maxAtk = std::max(t.maxAtk, s.spawnedAttackers);
            t.maxDef = std::max(t.maxDef, s.spawnedDefenders);
            t.maxAtkBots = std::max(t.maxAtkBots, s.attackerBotCount);
            t.maxDefBots = std::max(t.maxDefBots, s.defenderBotCount);
        }
        for (auto it = _tracks.begin(); it != _tracks.end();)
        {
            if (seen.count(it->first))
            {
                ++it;
                continue;
            }
            Track const& t = it->second;
            if (t.active) // nur echte Belagerungen, nicht abgebrochene Vorspiele
            {
                // vorzeitiges Ende = Stadtanführer gefallen; bis zum Zeitende gehalten = Verteidiger siegen
                std::string const outcome = t.lastRemaining > 10 ? "gefallen" : "gehalten";
                std::ostringstream sql;
                sql << "INSERT INTO sw_livemap_siege_history (city,name,started,ended,planned_end,outcome,max_attackers,"
                       "max_defenders,max_attacker_bots,max_defender_bots) VALUES (" << it->first << ',' << Quote(t.name) << ','
                    << t.started << ',' << t.lastSeen << ',' << t.plannedEnd << ",'" << outcome << "'," << t.maxAtk << ','
                    << t.maxDef << ',' << t.maxAtkBots << ',' << t.maxDefBots << ')';
                CharacterDatabase.Execute(sql.str());
                LOG_INFO("module", "mod-sw-livemap: Belagerung von {} beendet ({})", t.name, outcome);
            }
            it = _tracks.erase(it);
        }
    }

    std::map<uint32, Track> _tracks;
    uint32 _siegeTimer = 0;
    bool _hadSieges = true; // beim ersten Takt alte Zeilen sicher löschen
#endif
    uint32 _eventsTimer = 0;
    uint32 _transportTimer = 0;
    uint32 _karteTimer = 0;
};

void Addmod_sw_livemapScripts()
{
    new SwLivemapWorld();
    new SwLivemapTransportMap();
    new SwLaufstreckePlayer();
}
