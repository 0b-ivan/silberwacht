/*
 * mod-sw-turnier – wöchentliches 3v3-Arenaturnier von Silberwacht
 *
 * Ablauf (alles in Ortszeit des Servers, Europe/Berlin):
 *   angekuendigt → (Einladung: Brief an alle passenden echten Spieler) → anmeldung
 *   → (Anmeldeschluss: Auslosung) → quali → haupt → beendet
 *
 *  - Teilnehmer: alle vollen 3v3-Arenateams der Zufallsbots in der Turnierstufe (60–64) plus Spielerteams,
 *    die sich mit .turnier anmelden eingetragen haben (Gruppe aus 3; eigene Söldner/Begleit-Bots erlaubt).
 *    Ohne Spieler findet das Turnier unter Bots statt.
 *  - Die besten Bot-Teams nach Arena-Wertung sind direkt gesetzt, die übrigen spielen die Qualifikation
 *    (K.-o. mit Freilosen) um die restlichen Plätze im Hauptfeld (Standard 8 Teams, 3 Runden).
 *  - Kämpfe sind ungewertete 3v3-Arenen mit fester Paarung: beide Gruppen kommen direkt in die
 *    Warteschlange und werden sofort in eine neu erzeugte Arena eingeladen (BattlegroundQueue::AddGroup +
 *    InviteGroupToBG). Die normale Arena-Wertung ändert sich dadurch nicht.
 *  - Preise: Titel und Wanderpokal (gelten bis zum nächsten Sieger, werden beim Einloggen abgeglichen),
 *    Gold per Brief, Ruhmespunkte (schreibt die Website aus sw_turnier_preis gut).
 *
 * Daten für die Website: sw_turnier, sw_turnier_team, sw_turnier_spiel, sw_turnier_kaempfer,
 * sw_turnier_preis (acore_characters).
 */
#include "ArenaTeam.h"
#include "ArenaTeamMgr.h"
#include "Battleground.h"
#include "BattlegroundMgr.h"
#include "BattlegroundQueue.h"
#include "CharacterCache.h"
#include "Chat.h"
#include "ChatCommand.h"
#include "Config.h"
#include "DBCStores.h"
#include "DatabaseEnv.h"
#include "Group.h"
#include "GroupMgr.h"
#include "Item.h"
#include "Log.h"
#include "Mail.h"
#include "MotionMaster.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Player.h"
#include "Pet.h"
#include "PlayerbotAI.h"
#include "PlayerbotAIConfig.h"
#include "PlayerbotMgr.h"
#include "Playerbots.h"
#include "RandomPlayerbotMgr.h"
#include "ScriptMgr.h"
#include "ScriptedGossip.h"
#include "StringFormat.h"
#include "SwSchalter.h"
#include "Util.h"
#include "World.h"
#include "WorldPacket.h"
#include "WorldSession.h"
#include "WorldSessionMgr.h"
#include "Tokenize.h"

#include <algorithm>
#include <cstdio>
#include <ctime>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <sstream>
#include <unordered_map>
#include <vector>

using namespace Acore::ChatCommands;

namespace SwTurnier
{
    constexpr uint32 FREI = 0xFFFFFFFF;          // Freilos (kein Gegner)
    constexpr uint32 TICK_MS = 5000;
    constexpr uint32 NACHHOLEN_S = 90;  // SW-318: so lange werden Bot-Nachzügler in die Arena geholt (Vorbereitung 60 s)
    constexpr uint8 TEAMGROESSE = 3;
    std::string const PREFIX = "|cffe6c35c[Turnier]|r ";
    constexpr char const* SCHALTER_SIEGEL = "turnier-siegel";   // SW-714: Herolds-Brief mit Siegel und Meldedialog

    // ------------------------------------------------------------------ Einstellungen
    struct Config
    {
        bool enable = true;
        uint8 qualiTag = 6, qualiH = 20, qualiM = 0;
        uint8 hauptTag = 0, hauptH = 20, hauptM = 0;
        uint8 einlTag = 5, einlH = 18, einlM = 0;
        uint32 schlussMin = 30;
        uint32 minVorlaufStunden = 24;
        uint32 abstand = 15;
        uint32 feld = 8;
        uint32 gesetzt = 4;
        uint32 minStufe = 60, maxStufe = 64;
        uint32 minMitglieder = 2;
        uint32 aufrufVorlauf = 180;
        uint32 warteMax = 600;
        uint32 kampfMax = 1500;
        uint32 titel = 42;
        uint32 pokal = 93100;
        uint32 herold = 93100;
        uint32 siegel = 93101;   // SW-714: Siegelbrief des Turnierherolds (Anhang der Einladung)
        uint32 goldSieger = 1000000, goldFinale = 500000, goldHalb = 250000;
        uint32 ruhmSieger = 100, ruhmFinale = 50, ruhmHalb = 25, ruhmTeilnahme = 10;
        uint32 ansage = 1;
        uint32 aktivTage = 14;
    };
    Config cfg;

    void ParseZeit(std::string const& s, uint8& h, uint8& m)
    {
        unsigned hh = 20, mm = 0;
        if (std::sscanf(s.c_str(), "%u:%u", &hh, &mm) >= 1 && hh < 24 && mm < 60)
        {
            h = uint8(hh);
            m = uint8(mm);
        }
    }

    void LoadConfig()
    {
        cfg.enable = sConfigMgr->GetOption<bool>("Turnier.Enable", true);
        cfg.qualiTag = uint8(sConfigMgr->GetOption<uint32>("Turnier.Quali.Wochentag", 6) % 7);
        ParseZeit(sConfigMgr->GetOption<std::string>("Turnier.Quali.Uhrzeit", "20:00"), cfg.qualiH, cfg.qualiM);
        cfg.hauptTag = uint8(sConfigMgr->GetOption<uint32>("Turnier.Haupt.Wochentag", 0) % 7);
        ParseZeit(sConfigMgr->GetOption<std::string>("Turnier.Haupt.Uhrzeit", "20:00"), cfg.hauptH, cfg.hauptM);
        cfg.einlTag = uint8(sConfigMgr->GetOption<uint32>("Turnier.Einladung.Wochentag", 5) % 7);
        ParseZeit(sConfigMgr->GetOption<std::string>("Turnier.Einladung.Uhrzeit", "18:00"), cfg.einlH, cfg.einlM);
        cfg.schlussMin = sConfigMgr->GetOption<uint32>("Turnier.Anmeldeschluss.Minuten", 30);
        cfg.minVorlaufStunden = sConfigMgr->GetOption<uint32>("Turnier.MinVorlaufStunden", 24);
        cfg.abstand = std::max<uint32>(3, sConfigMgr->GetOption<uint32>("Turnier.RundenAbstand", 15));
        uint32 feld = sConfigMgr->GetOption<uint32>("Turnier.Feld", 8);
        cfg.feld = (feld >= 16) ? 16 : (feld >= 8 ? 8 : 4);
        cfg.gesetzt = std::min<uint32>(sConfigMgr->GetOption<uint32>("Turnier.Gesetzt", 4), cfg.feld);
        cfg.minStufe = sConfigMgr->GetOption<uint32>("Turnier.MinStufe", 60);
        cfg.maxStufe = std::max(cfg.minStufe, sConfigMgr->GetOption<uint32>("Turnier.MaxStufe", 64));
        cfg.minMitglieder = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("Turnier.MinMitglieder", 2), 1, TEAMGROESSE);
        cfg.aufrufVorlauf = sConfigMgr->GetOption<uint32>("Turnier.AufrufVorlauf", 180);
        cfg.warteMax = sConfigMgr->GetOption<uint32>("Turnier.WarteMax", 600);
        cfg.kampfMax = std::max<uint32>(300, sConfigMgr->GetOption<uint32>("Turnier.KampfMax", 1500));
        cfg.titel = sConfigMgr->GetOption<uint32>("Turnier.Titel", 42);
        cfg.pokal = sConfigMgr->GetOption<uint32>("Turnier.Pokal", 93100);
        cfg.herold = sConfigMgr->GetOption<uint32>("Turnier.Herold", 93100);
        cfg.siegel = sConfigMgr->GetOption<uint32>("Turnier.Siegel", 93101);
        cfg.goldSieger = sConfigMgr->GetOption<uint32>("Turnier.Gold.Sieger", 1000000);
        cfg.goldFinale = sConfigMgr->GetOption<uint32>("Turnier.Gold.Finale", 500000);
        cfg.goldHalb = sConfigMgr->GetOption<uint32>("Turnier.Gold.Halbfinale", 250000);
        cfg.ruhmSieger = sConfigMgr->GetOption<uint32>("Turnier.Ruhm.Sieger", 100);
        cfg.ruhmFinale = sConfigMgr->GetOption<uint32>("Turnier.Ruhm.Finale", 50);
        cfg.ruhmHalb = sConfigMgr->GetOption<uint32>("Turnier.Ruhm.Halbfinale", 25);
        cfg.ruhmTeilnahme = sConfigMgr->GetOption<uint32>("Turnier.Ruhm.Teilnahme", 10);
        cfg.ansage = sConfigMgr->GetOption<uint32>("Turnier.Ansage", 1);
        cfg.aktivTage = sConfigMgr->GetOption<uint32>("Turnier.Einladung.AktivTage", 14);
    }

    // ------------------------------------------------------------------ Datenmodell
    struct Turnier
    {
        uint32 id = 0;
        std::string name, status = "angekuendigt";
        uint32 einladung = 0, schluss = 0, quali = 0, haupt = 0;
        uint32 abstand = 15, feld = 8, gesetzt = 0, qualiRunden = 0, hauptRunden = 0;
        bool eingeladen = false;
        uint32 sieger = 0;
        bool test = false;
        uint32 erstellt = 0, beendet = 0;
        // nur im Speicher
        bool erinnertQuali = false, erinnertHaupt = false;
    };

    struct Team
    {
        uint32 id = 0, turnier = 0;
        std::string name;
        bool bot = true;
        uint32 arenaTeam = 0, kapitaen = 0;
        std::vector<uint32> mitglieder;
        uint32 wertung = 0;
        uint8 setz = 0, qualiSetz = 0;
        bool gesetzt = false;
        std::string status = "angemeldet";
        uint8 platz = 0;
        uint32 angemeldet = 0;
    };

    struct Spiel
    {
        uint32 id = 0, turnier = 0;
        std::string phase;
        uint8 runde = 1, slot = 0;
        uint32 a = 0, b = 0, sieger = 0;     // FREI = Freilos, 0 = noch offen
        std::string status = "offen";
        uint32 geplant = 0, start = 0, ende = 0, karte = 0;
        uint32 schadenA = 0, schadenB = 0, heilA = 0, heilB = 0;
        std::string notiz;
        // nur im Speicher
        uint32 instanz = 0;
        TeamId seiteA = TEAM_ALLIANCE;
        uint32 letzterLogin = 0;
        bool aufgerufen = false;
    };

    struct Wert { ObjectGuid::LowType guid; uint32 schaden, heilung, kb, tode; };
    struct Ergebnis { uint32 instanz; TeamId sieger; uint32 dauerMs; uint32 karte; std::vector<Wert> werte; };

    std::optional<Turnier> cur;
    std::map<uint32, Team> teams;
    std::vector<Spiel> spiele;
    uint32 nextTurnierId = 1, nextTeamId = 1, nextSpielId = 1;
    std::set<uint32> titelHalter;
    uint32 pokalHalter = 0;
    std::mutex pendMx;
    std::vector<Ergebnis> pending;
    uint32 tickTimer = 0;
    bool geladen = false;

    // ------------------------------------------------------------------ Hilfen
    uint32 Jetzt() { return uint32(std::time(nullptr)); }

    std::string Esc(std::string s)
    {
        CharacterDatabase.EscapeString(s);
        return s;
    }

    std::string Csv(std::vector<uint32> const& v)
    {
        std::ostringstream o;
        for (size_t i = 0; i < v.size(); ++i)
            o << (i ? "," : "") << v[i];
        return o.str();
    }

    std::vector<uint32> VonCsv(std::string const& s)
    {
        std::vector<uint32> v;
        std::stringstream ss(s);
        std::string part;
        while (std::getline(ss, part, ','))
            if (!part.empty())
                v.push_back(uint32(std::stoul(part)));
        return v;
    }

    ObjectGuid Guid(uint32 low) { return ObjectGuid::Create<HighGuid::Player>(low); }

    std::string CharName(uint32 low)
    {
        if (CharacterCacheEntry const* e = sCharacterCache->GetCharacterCacheByGuid(Guid(low)))
            return e->Name;
        return "?";
    }

    bool IstEchterSpieler(uint32 accountId)
    {
        return accountId && !sPlayerbotAIConfig.IsInRandomAccountList(accountId) &&
               !sRandomPlayerbotMgr.IsAddClassAccount(accountId);
    }

    // nächster Zeitpunkt > ab mit Wochentag (0 = So) und Uhrzeit, Ortszeit
    uint32 NaechsterTermin(uint32 ab, uint8 wtag, uint8 h, uint8 m)
    {
        time_t t = time_t(ab);
        std::tm lt{};
        localtime_r(&t, &lt);
        for (int d = 0; d <= 8; ++d)
        {
            std::tm c = lt;
            c.tm_mday += d;
            c.tm_hour = h;
            c.tm_min = m;
            c.tm_sec = 0;
            c.tm_isdst = -1;
            time_t k = std::mktime(&c);
            std::tm kt{};
            localtime_r(&k, &kt);
            if (kt.tm_wday == wtag && k > t)
                return uint32(k);
        }
        return ab + 7 * 86400;
    }

    std::string Zeit(uint32 ts)
    {
        static char const* tage[] = { "So", "Mo", "Di", "Mi", "Do", "Fr", "Sa" };
        time_t t = time_t(ts);
        std::tm lt{};
        localtime_r(&t, &lt);
        return Acore::StringFormat("{} {:02}.{:02}. um {:02}:{:02}", tage[lt.tm_wday], lt.tm_mday, lt.tm_mon + 1, lt.tm_hour, lt.tm_min);
    }

    // SW-714: ausgeschrieben für den Herolds-Brief, z. B. „Samstag, 12.12., 20:00 Uhr“
    std::string ZeitLang(uint32 ts)
    {
        static char const* tage[] = { "Sonntag", "Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag" };
        time_t t = time_t(ts);
        std::tm lt{};
        localtime_r(&t, &lt);
        return Acore::StringFormat("{}, {:02}.{:02}., {:02}:{:02} Uhr", tage[lt.tm_wday], lt.tm_mday, lt.tm_mon + 1, lt.tm_hour, lt.tm_min);
    }

    // SW-714: „Stufe 60“ oder „Stufen 15 bis 19“ (der alte Brief nannte nur die Mindeststufe)
    std::string StufenText()
    {
        if (cfg.minStufe == cfg.maxStufe)
            return Acore::StringFormat("Stufe {}", cfg.minStufe);
        return Acore::StringFormat("Stufen {} bis {}", cfg.minStufe, cfg.maxStufe);
    }

    std::string Datum(uint32 ts)
    {
        time_t t = time_t(ts);
        std::tm lt{};
        localtime_r(&t, &lt);
        return Acore::StringFormat("{:02}.{:02}.{}", lt.tm_mday, lt.tm_mon + 1, lt.tm_year + 1900);
    }

    Team* FindTeam(uint32 id)
    {
        auto it = teams.find(id);
        return it == teams.end() ? nullptr : &it->second;
    }

    std::string TeamName(uint32 id)
    {
        if (id == FREI)
            return "Freilos";
        Team* t = FindTeam(id);
        return t ? t->name : "?";
    }

    Spiel* FindSpiel(std::string const& phase, uint8 runde, uint8 slot)
    {
        for (Spiel& s : spiele)
            if (s.phase == phase && s.runde == runde && s.slot == slot)
                return &s;
        return nullptr;
    }

    bool Erledigt(Spiel const& s)
    {
        return s.status == "beendet" || s.status == "freilos" || s.status == "kampflos" || s.status == "leer";
    }

    void Ansage(uint32 stufe, std::string const& text)
    {
        // Rundruf an alle im Spiel. NICHT ChatHandler(nullptr).SendWorldText: in diesem Core schickt SendWorldText nur an
        // die eigene Sitzung (m_session->SendPacket) – mit nullptr ASSERT in ScriptMgr::OnPacketSent, Weltserver weg
        // (Staging 20.11.2026 ab 18:00: Freitagseinladungen, Absturzschleife alle ~2 min).
        if (cfg.ansage >= stufe && cur && !cur->test)
        {
            std::string const ganz = PREFIX + text;
            for (std::string_view zeile : Acore::Tokenize(ganz, '\n', true))
            {
                WorldPacket data;
                ChatHandler::BuildChatPacket(data, CHAT_MSG_SYSTEM, LANG_UNIVERSAL, nullptr, nullptr, zeile);
                sWorldSessionMgr->SendGlobalMessage(&data);
            }
        }
        LOG_INFO("module", "mod-sw-turnier: {}", text);
    }

    void Nachricht(Player* p, std::string const& text)
    {
        if (p && p->GetSession())
            ChatHandler(p->GetSession()).SendSysMessage(PREFIX + text);
    }

    std::string RundenName(std::string const& phase, uint8 runde, uint8 runden)
    {
        if (phase == "quali")
            return runde == runden ? "Qualifikation, letzte Runde" : Acore::StringFormat("Qualifikation, Runde {}", runde);
        uint8 rest = runden - runde;
        if (rest == 0) return "Finale";
        if (rest == 1) return "Halbfinale";
        if (rest == 2) return "Viertelfinale";
        if (rest == 3) return "Achtelfinale";
        return Acore::StringFormat("Runde {}", runde);
    }

    // ------------------------------------------------------------------ Speichern
    void SaveTurnier(Turnier const& t)
    {
        CharacterDatabase.Execute(
            "REPLACE INTO sw_turnier (id, name, status, einladung, anmeldeschluss, quali_start, haupt_start, runden_abstand, "
            "feld, gesetzt, quali_runden, haupt_runden, eingeladen, sieger, test, erstellt, beendet) VALUES "
            "({}, '{}', '{}', {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {})",
            t.id, Esc(t.name), t.status, t.einladung, t.schluss, t.quali, t.haupt, t.abstand, t.feld, t.gesetzt,
            t.qualiRunden, t.hauptRunden, t.eingeladen ? 1 : 0, t.sieger, t.test ? 1 : 0, t.erstellt, t.beendet);
    }

    void SaveTeam(Team const& t)
    {
        CharacterDatabase.Execute(
            "REPLACE INTO sw_turnier_team (id, turnier, name, art, arena_team, kapitaen, mitglieder, wertung, setzplatz, "
            "quali_setz, gesetzt, status, platz, angemeldet) VALUES ({}, {}, '{}', '{}', {}, {}, '{}', {}, {}, {}, {}, '{}', {}, {})",
            t.id, t.turnier, Esc(t.name), t.bot ? "bot" : "spieler", t.arenaTeam, t.kapitaen, Csv(t.mitglieder), t.wertung,
            t.setz, t.qualiSetz, t.gesetzt ? 1 : 0, t.status, t.platz, t.angemeldet);
    }

    void SaveSpiel(Spiel const& s)
    {
        CharacterDatabase.Execute(
            "REPLACE INTO sw_turnier_spiel (id, turnier, phase, runde, slot, team_a, team_b, sieger, status, geplant, start, "
            "ende, karte, schaden_a, schaden_b, heilung_a, heilung_b, notiz) VALUES ({}, {}, '{}', {}, {}, {}, {}, {}, '{}', "
            "{}, {}, {}, {}, {}, {}, {}, {}, '{}')",
            s.id, s.turnier, s.phase, s.runde, s.slot, s.a == FREI ? 0 : s.a, s.b == FREI ? 0 : s.b,
            s.sieger == FREI ? 0 : s.sieger, s.status, s.geplant, s.start, s.ende, s.karte, s.schadenA, s.schadenB,
            s.heilA, s.heilB, Esc(s.notiz));
    }

    // ------------------------------------------------------------------ Laden
    void LadeHalter()
    {
        titelHalter.clear();
        pokalHalter = 0;
        QueryResult r = CharacterDatabase.Query(
            "SELECT t.mitglieder, t.kapitaen FROM sw_turnier u JOIN sw_turnier_team t ON t.id = u.sieger "
            "WHERE u.status = 'beendet' AND u.test = 0 ORDER BY u.id DESC LIMIT 1");
        if (!r)
            return;
        Field* f = r->Fetch();
        for (uint32 g : VonCsv(f[0].Get<std::string>()))
            titelHalter.insert(g);
        pokalHalter = f[1].Get<uint32>();
    }

    void Lade()
    {
        cur.reset();
        teams.clear();
        spiele.clear();

        if (QueryResult r = CharacterDatabase.Query("SELECT IFNULL(MAX(id), 0) FROM sw_turnier"))
            nextTurnierId = r->Fetch()[0].Get<uint32>() + 1;
        if (QueryResult r = CharacterDatabase.Query("SELECT IFNULL(MAX(id), 0) FROM sw_turnier_team"))
            nextTeamId = r->Fetch()[0].Get<uint32>() + 1;
        if (QueryResult r = CharacterDatabase.Query("SELECT IFNULL(MAX(id), 0) FROM sw_turnier_spiel"))
            nextSpielId = r->Fetch()[0].Get<uint32>() + 1;

        LadeHalter();

        QueryResult r = CharacterDatabase.Query(
            "SELECT id, name, status, einladung, anmeldeschluss, quali_start, haupt_start, runden_abstand, feld, gesetzt, "
            "quali_runden, haupt_runden, eingeladen, sieger, test, erstellt, beendet FROM sw_turnier "
            "WHERE status NOT IN ('beendet', 'abgebrochen') ORDER BY id DESC LIMIT 1");
        if (!r)
            return;

        Field* f = r->Fetch();
        Turnier t;
        t.id = f[0].Get<uint32>();
        t.name = f[1].Get<std::string>();
        t.status = f[2].Get<std::string>();
        t.einladung = f[3].Get<uint32>();
        t.schluss = f[4].Get<uint32>();
        t.quali = f[5].Get<uint32>();
        t.haupt = f[6].Get<uint32>();
        t.abstand = f[7].Get<uint32>();
        t.feld = f[8].Get<uint32>();
        t.gesetzt = f[9].Get<uint32>();
        t.qualiRunden = f[10].Get<uint32>();
        t.hauptRunden = f[11].Get<uint32>();
        t.eingeladen = f[12].Get<uint32>() != 0;
        t.sieger = f[13].Get<uint32>();
        t.test = f[14].Get<uint32>() != 0;
        t.erstellt = f[15].Get<uint32>();
        t.beendet = f[16].Get<uint32>();
        cur = t;

        if (QueryResult tr = CharacterDatabase.Query(
                "SELECT id, name, art, arena_team, kapitaen, mitglieder, wertung, setzplatz, quali_setz, gesetzt, status, platz, "
                "angemeldet FROM sw_turnier_team WHERE turnier = {}", t.id))
        {
            do
            {
                Field* g = tr->Fetch();
                Team m;
                m.id = g[0].Get<uint32>();
                m.turnier = t.id;
                m.name = g[1].Get<std::string>();
                m.bot = g[2].Get<std::string>() == "bot";
                m.arenaTeam = g[3].Get<uint32>();
                m.kapitaen = g[4].Get<uint32>();
                m.mitglieder = VonCsv(g[5].Get<std::string>());
                m.wertung = g[6].Get<uint32>();
                m.setz = g[7].Get<uint8>();
                m.qualiSetz = g[8].Get<uint8>();
                m.gesetzt = g[9].Get<uint32>() != 0;
                m.status = g[10].Get<std::string>();
                m.platz = g[11].Get<uint8>();
                m.angemeldet = g[12].Get<uint32>();
                teams[m.id] = m;
            } while (tr->NextRow());
        }

        if (QueryResult sr = CharacterDatabase.Query(
                "SELECT id, phase, runde, slot, team_a, team_b, sieger, status, geplant, start, ende, karte, schaden_a, "
                "schaden_b, heilung_a, heilung_b, notiz FROM sw_turnier_spiel WHERE turnier = {} ORDER BY phase, runde, slot", t.id))
        {
            do
            {
                Field* g = sr->Fetch();
                Spiel s;
                s.id = g[0].Get<uint32>();
                s.turnier = t.id;
                s.phase = g[1].Get<std::string>();
                s.runde = g[2].Get<uint8>();
                s.slot = g[3].Get<uint8>();
                s.a = g[4].Get<uint32>();
                s.b = g[5].Get<uint32>();
                s.sieger = g[6].Get<uint32>();
                s.status = g[7].Get<std::string>();
                s.geplant = g[8].Get<uint32>();
                s.start = g[9].Get<uint32>();
                s.ende = g[10].Get<uint32>();
                s.karte = g[11].Get<uint32>();
                s.schadenA = g[12].Get<uint32>();
                s.schadenB = g[13].Get<uint32>();
                s.heilA = g[14].Get<uint32>();
                s.heilB = g[15].Get<uint32>();
                s.notiz = g[16].Get<std::string>();
                // Freilose stehen in der DB als 0 – bei erledigten Spielen mit nur einer Seite wiederherstellen
                if (s.status == "freilos" || s.status == "leer")
                {
                    if (!s.a) s.a = FREI;
                    if (!s.b) s.b = FREI;
                    if (!s.sieger) s.sieger = FREI;
                }
                // Kampf lief beim Neustart: neu ansetzen
                if (s.status == "laeuft" || s.status == "aufruf")
                {
                    s.status = "geplant";
                    s.start = 0;
                    s.notiz = "nach Serverneustart neu angesetzt";
                    SaveSpiel(s);
                }
                spiele.push_back(s);
            } while (sr->NextRow());
        }

        // Freilos-Seiten in offenen Folgespielen: ein Vorgängerspiel mit Sieger FREI hinterlässt dort 0
        for (Spiel& s : spiele)
        {
            if (s.runde <= 1)
                continue;
            Spiel* va = FindSpiel(s.phase, s.runde - 1, s.slot * 2);
            Spiel* vb = FindSpiel(s.phase, s.runde - 1, s.slot * 2 + 1);
            if (va && Erledigt(*va) && va->sieger == FREI && !s.a) s.a = FREI;
            if (vb && Erledigt(*vb) && vb->sieger == FREI && !s.b) s.b = FREI;
        }

        LOG_INFO("module", "mod-sw-turnier: '{}' geladen ({}, {} Teams, {} Spiele)", t.name, t.status, teams.size(), spiele.size());
    }

    // ------------------------------------------------------------------ Turnier anlegen
    void NeuesTurnier(uint32 now, bool test, uint32 vorlaufMin, uint32 abstandMin)
    {
        Turnier t;
        t.id = nextTurnierId++;
        t.test = test;
        t.erstellt = now;
        t.feld = cfg.feld;
        if (test)
        {
            t.abstand = std::max<uint32>(3, abstandMin);
            t.einladung = now;
            t.schluss = now + vorlaufMin * 60;
            t.quali = t.schluss + 60;
            t.haupt = t.quali;
            t.name = "Testturnier vom " + Datum(now);
            t.eingeladen = true;
            t.status = "anmeldung";
        }
        else
        {
            t.abstand = cfg.abstand;
            uint32 ab = now + cfg.minVorlaufStunden * 3600;
            t.quali = NaechsterTermin(ab, cfg.qualiTag, cfg.qualiH, cfg.qualiM);
            t.haupt = NaechsterTermin(t.quali, cfg.hauptTag, cfg.hauptH, cfg.hauptM);
            uint32 einl = NaechsterTermin(t.quali > 7 * 86400 ? t.quali - 7 * 86400 : 0, cfg.einlTag, cfg.einlH, cfg.einlM);
            t.einladung = std::max(now, einl < t.quali ? einl : t.quali - 86400);
            t.schluss = t.quali - cfg.schlussMin * 60;
            t.name = "Turnier von Silberwacht – " + Datum(t.haupt);
        }
        cur = t;
        teams.clear();
        spiele.clear();
        SaveTurnier(t);
        LOG_INFO("module", "mod-sw-turnier: '{}' angelegt (Quali {}, Hauptturnier {})", t.name, Zeit(t.quali), Zeit(t.haupt));
    }

    // ------------------------------------------------------------------ Briefe
    void Brief(uint32 guidLow, std::string const& betreff, std::string const& text, uint32 gold, uint32 itemEntry = 0)
    {
        CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
        MailDraft draft(betreff, text);
        if (gold)
            draft.AddMoney(gold);
        Player* p = ObjectAccessor::FindPlayerByLowGUID(guidLow);
        if (itemEntry)
        {
            if (Item* item = Item::CreateItem(itemEntry, 1, p))
            {
                item->SaveToDB(trans);
                draft.AddItem(item);
            }
        }
        MailReceiver empf = p ? MailReceiver(p) : MailReceiver(guidLow);
        draft.SendMailTo(trans, empf, MailSender(MAIL_CREATURE, cfg.herold, MAIL_STATIONERY_DEFAULT));
        CharacterDatabase.CommitTransaction(trans);
    }

    // SW-714: Einladung im Ton des Herolds, mit Abschnitten und beiliegendem Siegel (Schalter turnier-siegel)
    std::string SiegelBrief(std::string const& name, uint8 geschlecht, Turnier const& t)
    {
        char const* feld = t.feld >= 16 ? "Sechzehn" : (t.feld >= 8 ? "Acht" : "Vier");
        return Acore::StringFormat(
            "Heil Euch, {} {}!\n\n"
            "Hört, hört! Im Namen von Silberwacht ruft der Turnierherold alle Recken der {} in die Schranken der Arena.\n\n"
            "– Die Tage des Kampfes –\n"
            "Qualifikation: {}\n"
            "Hauptturnier: {}\n\n"
            "– Die Ordnung der Schranken –\n"
            "{} Mannschaften zu je drei Kämpen. Sieger tritt gegen Sieger an, bis nur einer bleibt. "
            "Die Besten der Arena-Rangliste sind gesetzt, die übrigen Plätze werden in der Qualifikation erstritten.\n\n"
            "– So tragt Ihr Euch in die Listen ein –\n"
            "Sammelt zwei Gefährten um Euch. Eure eigenen Söldner und Begleiter dürfen mit Euch reiten. "
            "Nehmt dann das beiliegende Siegel, brecht es als Anführer Eurer Gruppe und nennt dem Herold das Banner, "
            "unter dem Ihr reiten wollt.\n"
            "Die Listen schließen am {}.\n"
            "(Wer lieber ruft als siegelt: .turnier anmelden <Name>)\n\n"
            "– Der Lohn –\n"
            "Ehrentitel, Gold, Ruhm und der Wanderpokal von Silberwacht.\n\n"
            "Möge Euer Schild halten und Eure Klinge treffen!\n\n"
            "Gesiegelt zu Silberwacht,\nder Turnierherold",
            geschlecht == GENDER_FEMALE ? "edle" : "edler", name, StufenText(), ZeitLang(t.quali), ZeitLang(t.haupt), feld,
            ZeitLang(t.schluss));
    }

    void Einladungen(Turnier& t, uint32 now)
    {
        uint32 seit = now > cfg.aktivTage * 86400 ? now - cfg.aktivTage * 86400 : 0;
        std::set<uint32> schon;
        if (QueryResult r = CharacterDatabase.Query("SELECT guid FROM sw_turnier_einladung WHERE turnier = {}", t.id))
            do { schon.insert(r->Fetch()[0].Get<uint32>()); } while (r->NextRow());

        QueryResult r = CharacterDatabase.Query(
            "SELECT guid, account, name, gender FROM characters WHERE level BETWEEN {} AND {} AND deleteInfos_Account IS NULL "
            "AND (online = 1 OR logout_time >= {})", cfg.minStufe, cfg.maxStufe, seit);
        uint32 n = 0;
        if (r)
        {
            std::string betreff = "Einladung zum Turnier von Silberwacht";
            do
            {
                Field* f = r->Fetch();
                uint32 g = f[0].Get<uint32>();
                if (schon.count(g) || !IstEchterSpieler(f[1].Get<uint32>()))
                    continue;
                std::string text = Acore::StringFormat(
                    "Edle(r) {},\n\n"
                    "der Herold von Silberwacht ruft alle Recken der Stufe {} zum Turnier in die Arena!\n\n"
                    "Qualifikation: {}\nHauptturnier: {}\n\n"
                    "{} Mannschaften zu je drei Kämpen ziehen in die Schranken – Sieger gegen Sieger, bis nur einer bleibt. "
                    "Die besten der Arena-Rangliste sind gesetzt, die übrigen Plätze werden in der Qualifikation ausgefochten.\n\n"
                    "So meldet Ihr Euch an: Bildet eine Gruppe aus drei Kämpen (eigene Söldner und Begleiter dürfen mit Euch "
                    "reiten) und sprecht als Anführer bis {}:\n.turnier anmelden <Name Eurer Mannschaft>\n\n"
                    "Dem Sieger winken ein Ehrentitel, Gold, Ruhm und der Wanderpokal von Silberwacht.\n\n"
                    "Möge Euer Schild halten und Eure Klinge treffen!\nDer Turnierherold",
                    f[2].Get<std::string>(), cfg.minStufe, Zeit(t.quali), Zeit(t.haupt), t.feld, Zeit(t.schluss));
                // SW-714: hinter dem Schalter der neue Herolds-Brief mit beiliegendem Siegel (Meldedialog), sonst wie bisher
                if (SwSchalter::GiltKonto(SCHALTER_SIEGEL, f[1].Get<uint32>()))
                    Brief(g, "Aufruf des Herolds – Turnier von Silberwacht",
                          SiegelBrief(f[2].Get<std::string>(), f[3].Get<uint8>(), t), 0, cfg.siegel);
                else
                    Brief(g, betreff, text, 0);
                CharacterDatabase.Execute("INSERT IGNORE INTO sw_turnier_einladung (turnier, guid, zeit) VALUES ({}, {}, {})", t.id, g, now);
                ++n;
            } while (r->NextRow());
        }
        LOG_INFO("module", "mod-sw-turnier: {} Einladungen verschickt", n);
        Ansage(1, Acore::StringFormat("Der Herold ruft zum {}! Qualifikation {}, Hauptturnier {}. Anmeldung: .turnier info",
                                      t.name, Zeit(t.quali), Zeit(t.haupt)));
    }

    // ------------------------------------------------------------------ Turnierbaum
    std::vector<uint32> Setzfolge(uint32 p)  // Position im Baum → Setzplatz (1-basiert): 8 → 1,8,4,5,2,7,3,6
    {
        std::vector<uint32> v{ 1 };
        while (v.size() < p)
        {
            uint32 n = uint32(v.size()) * 2;
            std::vector<uint32> w;
            for (uint32 s : v)
            {
                w.push_back(s);
                w.push_back(n + 1 - s);
            }
            v = w;
        }
        return v;
    }

    uint32 Pow2Ceil(uint32 n)
    {
        uint32 p = 1;
        while (p < n)
            p <<= 1;
        return p;
    }

    uint8 Log2(uint32 n)
    {
        uint8 r = 0;
        while (n > 1)
        {
            n >>= 1;
            ++r;
        }
        return r;
    }

    void Weiter(Spiel& s, uint32 sieger);

    // Spiel mit Freilos auf einer Seite sofort entscheiden
    void PruefeFreilos(Spiel& s)
    {
        if (Erledigt(s) || !s.a || !s.b)
            return;
        if (s.a == FREI && s.b == FREI)
        {
            s.status = "leer";
            s.sieger = FREI;
        }
        else if (s.a == FREI || s.b == FREI)
        {
            s.status = "freilos";
            s.sieger = s.a == FREI ? s.b : s.a;
        }
        else
        {
            if (s.status == "offen")
            {
                s.status = "geplant";
                SaveSpiel(s);
            }
            return;
        }
        s.ende = Jetzt();
        SaveSpiel(s);
        Weiter(s, s.sieger);
    }

    // Baum einer Phase anlegen. sitze[i] = Team auf Setzplatz i+1 (0 = kommt später, FREI = Freilos)
    void BaueBaum(Turnier const& t, std::string const& phase, std::vector<uint32> const& sitze, uint8 runden, uint32 start)
    {
        uint32 p = uint32(sitze.size());
        std::vector<uint32> folge = Setzfolge(p);
        for (uint8 r = 1; r <= runden; ++r)
        {
            uint32 slots = p >> r;
            for (uint32 k = 0; k < slots; ++k)
            {
                Spiel s;
                s.id = nextSpielId++;
                s.turnier = t.id;
                s.phase = phase;
                s.runde = r;
                s.slot = uint8(k);
                s.geplant = start + (r - 1) * t.abstand * 60;
                if (r == 1)
                {
                    s.a = sitze[folge[2 * k] - 1];
                    s.b = sitze[folge[2 * k + 1] - 1];
                }
                spiele.push_back(s);
                SaveSpiel(s);
            }
        }
    }

    void PruefeAlleFreilose()
    {
        for (size_t i = 0; i < spiele.size(); ++i)
            PruefeFreilos(spiele[i]);
    }

    // Qualifikant mit Platz k (0-basiert) auf seinen Setzplatz im Hauptturnier setzen
    void SetzeQualifikant(uint32 teamId, uint8 k)
    {
        if (!cur)
            return;
        uint32 setz = cur->gesetzt + 1 + k;
        std::vector<uint32> folge = Setzfolge(cur->feld);
        for (uint32 pos = 0; pos < folge.size(); ++pos)
        {
            if (folge[pos] != setz)
                continue;
            if (Spiel* s = FindSpiel("haupt", 1, uint8(pos / 2)))
            {
                (pos % 2 ? s->b : s->a) = teamId;
                SaveSpiel(*s);
                if (s->a && s->b)
                    PruefeFreilos(*s);
            }
        }
        if (Team* t = FindTeam(teamId))
        {
            t->setz = uint8(setz);
            t->status = "haupt";
            SaveTeam(*t);
        }
    }

    void Siegerehrung(uint32 siegerId);

    void Weiter(Spiel& s, uint32 sieger)
    {
        if (!cur)
            return;
        uint8 runden = s.phase == "quali" ? cur->qualiRunden : cur->hauptRunden;
        uint32 verlierer = (sieger == s.a) ? s.b : s.a;

        if (verlierer && verlierer != FREI)
        {
            if (Team* v = FindTeam(verlierer))
            {
                v->status = "ausgeschieden";
                if (s.phase == "haupt")
                    v->platz = uint8((1u << (runden - s.runde)) + 1);
                SaveTeam(*v);
            }
        }

        if (s.runde < runden)
        {
            if (Spiel* n = FindSpiel(s.phase, s.runde + 1, s.slot / 2))
            {
                (s.slot % 2 ? n->b : n->a) = sieger;
                SaveSpiel(*n);
                if (n->a && n->b)
                    PruefeFreilos(*n);
            }
            return;
        }

        if (s.phase == "quali")
        {
            if (sieger != FREI)
            {
                if (Team* w = FindTeam(sieger))
                    w->qualiSetz = s.slot + 1;
                SetzeQualifikant(sieger, s.slot);
                Ansage(2, Acore::StringFormat("{} hat sich für das Hauptturnier qualifiziert!", TeamName(sieger)));
            }
            else
                SetzeQualifikant(FREI, s.slot);
            return;
        }

        Siegerehrung(sieger);
    }

    // ------------------------------------------------------------------ Auslosung
    void Auslosung(Turnier& t, uint32 now)
    {
        // Bot-Teams: volle 3v3-Arenateams der Zufallsbots in der Turnierstufe
        std::vector<Team> bots;
        for (auto it = sArenaTeamMgr->GetArenaTeamMapBegin(); it != sArenaTeamMgr->GetArenaTeamMapEnd(); ++it)
        {
            ArenaTeam* at = it->second;
            if (!at || at->GetType() != ARENA_TYPE_3v3 || at->GetMembersSize() < TEAMGROESSE)
                continue;
            // Bot-Team = Kapitän auf einem Zufallsbot-Konto (wie RandomPlayerbotFactory::IsBotArenaTeam, das privat ist)
            uint32 capAcc = sCharacterCache->GetCharacterAccountIdByGuid(at->GetCaptain());
            if (!capAcc || !sPlayerbotAIConfig.IsInRandomAccountList(capAcc) || sRandomPlayerbotMgr.IsAddClassAccount(capAcc))
                continue;
            CharacterCacheEntry const* cap = sCharacterCache->GetCharacterCacheByGuid(at->GetCaptain());
            if (!cap || cap->Level < cfg.minStufe || cap->Level > cfg.maxStufe)
                continue;
            Team m;
            m.turnier = t.id;
            m.name = at->GetName();
            m.bot = true;
            m.arenaTeam = at->GetId();
            m.kapitaen = at->GetCaptain().GetCounter();
            m.mitglieder.push_back(m.kapitaen);
            for (ArenaTeamMember const& am : at->GetMembers())
                if (am.Guid.GetCounter() != m.kapitaen && m.mitglieder.size() < TEAMGROESSE)
                    m.mitglieder.push_back(am.Guid.GetCounter());
            m.wertung = at->GetRating();
            m.angemeldet = now;
            bots.push_back(m);
        }
        std::sort(bots.begin(), bots.end(), [](Team const& a, Team const& b) { return a.wertung > b.wertung; });

        std::vector<uint32> spieler;
        for (auto& [id, m] : teams)
            if (!m.bot && m.status == "angemeldet")
                spieler.push_back(id);
        std::sort(spieler.begin(), spieler.end(), [](uint32 a, uint32 b) { return teams[a].angemeldet < teams[b].angemeldet; });

        std::vector<uint32> botIds;
        for (Team& m : bots)
        {
            m.id = nextTeamId++;
            teams[m.id] = m;
            botIds.push_back(m.id);
        }

        uint32 gesamt = uint32(botIds.size() + spieler.size());
        if (gesamt < 2)
        {
            t.status = "abgebrochen";
            t.beendet = now;
            SaveTurnier(t);
            Ansage(1, Acore::StringFormat("Das {} fällt aus – es haben sich zu wenige Mannschaften eingefunden.", t.name));
            return;
        }

        uint32 feld = t.feld;
        uint32 gesetzt = 0;
        std::vector<uint32> direkt, quali;
        if (gesamt <= feld)
        {
            feld = std::max<uint32>(2, Pow2Ceil(gesamt));
            direkt = botIds;
            direkt.insert(direkt.end(), spieler.begin(), spieler.end());
            gesetzt = uint32(direkt.size());
        }
        else
        {
            gesetzt = std::min<uint32>(cfg.gesetzt, uint32(botIds.size()));
            // Restplätze müssen eine Zweierpotenz sein, damit die Qualifikation glatt aufgeht
            while (gesetzt > 0 && (feld - gesetzt) != Pow2Ceil(feld - gesetzt))
                --gesetzt;
            direkt.assign(botIds.begin(), botIds.begin() + gesetzt);
            quali.assign(botIds.begin() + gesetzt, botIds.end());
            quali.insert(quali.end(), spieler.begin(), spieler.end());
        }
        t.feld = feld;
        t.gesetzt = gesetzt;
        t.hauptRunden = Log2(feld);

        for (uint32 i = 0; i < direkt.size(); ++i)
        {
            Team& m = teams[direkt[i]];
            m.gesetzt = true;
            m.setz = uint8(i + 1);
            m.status = "haupt";
        }

        std::vector<uint32> hauptSitze(feld, 0);
        for (uint32 i = 0; i < feld; ++i)
            hauptSitze[i] = i < direkt.size() ? direkt[i] : (quali.empty() ? FREI : 0);

        if (!quali.empty())
        {
            uint32 ziel = feld - gesetzt;
            uint32 p = Pow2Ceil(uint32(quali.size()));
            t.qualiRunden = Log2(p / ziel);
            std::vector<uint32> qs(p, FREI);
            for (uint32 i = 0; i < quali.size(); ++i)
            {
                qs[i] = quali[i];
                Team& m = teams[quali[i]];
                m.qualiSetz = uint8(i + 1);
                m.status = "quali";
            }
            BaueBaum(t, "quali", qs, t.qualiRunden, t.quali);
            t.status = "quali";
        }
        else
            t.status = "haupt";

        BaueBaum(t, "haupt", hauptSitze, t.hauptRunden, t.haupt);
        for (auto& [id, m] : teams)
            SaveTeam(m);
        SaveTurnier(t);
        PruefeAlleFreilose();

        std::ostringstream o;
        for (uint32 i = 0; i < direkt.size() && i < 4; ++i)
            o << (i ? ", " : "") << teams[direkt[i]].name;
        Ansage(1, Acore::StringFormat("Die Lose sind gezogen: {} Mannschaften, {} im Hauptfeld. Gesetzt: {}. {}",
                                      gesamt, feld, o.str(), quali.empty() ? "" : "Die Qualifikation beginnt " + Zeit(t.quali) + "."));
    }

    // ------------------------------------------------------------------ Kader und Bereitschaft
    struct Kader
    {
        std::vector<Player*> da;
        Player* fuehrer = nullptr;
        bool bereit = false;
        std::string grund;
    };

    void AusWarteschlangen(Player* p)
    {
        for (uint32 i = 0; i < PLAYER_MAX_BATTLEGROUND_QUEUES; ++i)
        {
            BattlegroundQueueTypeId q = p->GetBattlegroundQueueTypeId(i);
            if (q == BATTLEGROUND_QUEUE_NONE)
                continue;
            sBattlegroundMgr->GetBattlegroundQueue(q).RemovePlayer(p->GetGUID(), true);
            p->RemoveBattlegroundQueueId(q);
            WorldPacket data;
            sBattlegroundMgr->BuildBattlegroundStatusPacket(&data, nullptr, uint8(i), STATUS_NONE, 0, 0, 0, TEAM_NEUTRAL);
            p->SendDirectMessage(&data);
        }
    }

    // SW-318: Bot-Kämpen selbst in die Arena holen. Playerbots nimmt die Einladung zwar an, aber
    // HandleBattleFieldPortOpcode lehnt im Kampf still ab (LANG_YOU_IN_COMBAT) – Questbots sind oft im Kampf –
    // und ein zweiter Versuch kommt nicht zuverlässig. Turnier 29.11.: Viertelfinale 1 gegen 2, Finale 3 gegen 2.
    // Darum: Kampf beenden und die Annahme direkt ausführen (wie AcceptBgInvitationAction), solange eingeladen.
    bool HatMeister(Player* p);
    bool BotHinein(Player* p, Battleground* bg)
    {
        if (!p || !bg || !p->IsInWorld() || !GET_PLAYERBOT_AI(p) || HatMeister(p) || p->IsBeingTeleported())
            return false;
        if (p->GetBattlegroundId() == bg->GetInstanceID())
            return false;
        BattlegroundQueueTypeId qt = BattlegroundMgr::BGQueueTypeId(BATTLEGROUND_AA, ARENA_TYPE_3v3);
        if (!p->IsInvitedForBattlegroundQueueType(qt))
            return false;
        p->CombatStop(true, true);
        if (Pet* pet = p->GetPet())
            pet->CombatStop(true, true);
        if (p->IsInCombat() || p->GetCharm())
        {
            LOG_INFO("module", "mod-sw-turnier: {} steckt noch im Kampf – nächster Versuch im nächsten Takt", p->GetName());
            return false;
        }
        WorldPacket packet(CMSG_BATTLEFIELD_PORT, 9);
        packet << uint8(ARENA_TYPE_3v3) << uint8(0) << uint32(bg->GetBgTypeID()) << uint16(0x1F90) << uint8(1);
        p->GetSession()->HandleBattleFieldPortOpcode(packet);
        LOG_INFO("module", "mod-sw-turnier: {} in die Arena geholt (Instanz {})", p->GetName(), bg->GetInstanceID());
        return true;
    }

    // Bot gehört einem echten Spieler (Söldner/Begleiter) – dann nie für ein Bot-Team umgruppieren
    bool HatMeister(Player* p)
    {
        PlayerbotAI* ai = GET_PLAYERBOT_AI(p);
        return ai && ai->HasGameClientMaster();
    }

    Kader PruefeKader(Spiel& s, Team& t, uint32 now, bool einloggen)
    {
        Kader k;
        if (t.bot)
        {
            for (uint32 g : t.mitglieder)
            {
                Player* p = ObjectAccessor::FindPlayer(Guid(g));
                if (!p)
                {
                    if (einloggen && !ObjectAccessor::FindConnectedPlayer(Guid(g)))
                        sRandomPlayerbotMgr.AddPlayerBot(Guid(g), 0);
                    continue;
                }
                if (!GET_PLAYERBOT_AI(p) || HatMeister(p) || p->InBattleground() || p->IsBeingTeleported())
                    continue;
                k.da.push_back(p);
            }
            if (k.da.size() >= cfg.minMitglieder)
            {
                k.bereit = true;
                k.fuehrer = k.da.front();
                for (Player* p : k.da)
                    if (p->GetGUID().GetCounter() == t.kapitaen)
                        k.fuehrer = p;
            }
            else
                k.grund = Acore::StringFormat("{} von {} Kämpen bereit", k.da.size(), t.mitglieder.size());
            if (einloggen)
                s.letzterLogin = now;
            return k;
        }

        Player* leader = ObjectAccessor::FindPlayer(Guid(t.kapitaen));
        if (!leader)
        {
            k.grund = "Anführer nicht im Spiel";
            return k;
        }
        if (leader->InBattleground())
        {
            k.grund = "Anführer ist noch in einem Schlachtfeld";
            return k;
        }
        Group* grp = leader->GetGroup();
        if (!grp || grp->GetLeaderGUID() != leader->GetGUID())
        {
            k.grund = "Anführer führt keine Gruppe";
            return k;
        }
        std::set<uint32> erlaubt(t.mitglieder.begin(), t.mitglieder.end());
        bool fremd = false, beschaeftigt = false;
        for (GroupReference* ref = grp->GetFirstMember(); ref; ref = ref->next())
        {
            Player* m = ref->GetSource();
            if (!m)
                continue;
            if (!erlaubt.count(m->GetGUID().GetCounter()))
            {
                fremd = true;
                continue;
            }
            // die ganze Gruppe kommt in die Warteschlange – niemand darf noch in einem Schlachtfeld stecken
            if (m->InBattleground() || m->IsBeingTeleported())
            {
                beschaeftigt = true;
                continue;
            }
            k.da.push_back(m);
        }
        if (fremd)
            k.grund = "In der Gruppe sind Mitglieder, die nicht angemeldet sind";
        else if (beschaeftigt)
            k.grund = "Ein Mitglied ist noch in einem Schlachtfeld oder unterwegs";
        else if (k.da.size() < cfg.minMitglieder)
            k.grund = Acore::StringFormat("{} von {} Kämpen bereit", k.da.size(), t.mitglieder.size());
        else
        {
            k.bereit = true;
            k.fuehrer = leader;
        }
        return k;
    }

    Group* BotGruppe(Kader& k)
    {
        for (Player* p : k.da)
            if (Group* g = p->GetGroup())
                g->RemoveMember(p->GetGUID());
        Group* grp = new Group();
        if (!grp->Create(k.fuehrer))
        {
            delete grp;
            return nullptr;
        }
        sGroupMgr->AddGroup(grp);
        for (Player* p : k.da)
            if (p != k.fuehrer)
                grp->AddMember(p);
        for (Player* p : k.da)
        {
            if (PlayerbotAI* ai = GET_PLAYERBOT_AI(p))
                ai->Reset();
            if (p->isDead())
            {
                p->ResurrectPlayer(1.0f);
                p->SpawnCorpseBones();
            }
            if (p->IsInFlight())
            {
                p->GetMotionMaster()->Clear();
                p->CleanupAfterTaxiFlight();
            }
        }
        return grp;
    }

    // ------------------------------------------------------------------ Kampf starten
    std::unordered_map<uint32, uint32> instanzSpiel;  // Arena-Instanz → Spiel-ID

    bool StarteKampf(Spiel& s, Team& ta, Kader& ka, Team& tb, Kader& kb)
    {
        Battleground* bgt = sBattlegroundMgr->GetBattlegroundTemplate(BATTLEGROUND_AA);
        if (!bgt)
            return false;
        PvPDifficultyEntry const* br = GetBattlegroundBracketByLevel(bgt->GetMapId(), ka.fuehrer->GetLevel());
        PvPDifficultyEntry const* brB = GetBattlegroundBracketByLevel(bgt->GetMapId(), kb.fuehrer->GetLevel());
        if (!br || !brB)
            return false;

        Group* ga = ta.bot ? BotGruppe(ka) : ka.fuehrer->GetGroup();
        Group* gb = tb.bot ? BotGruppe(kb) : kb.fuehrer->GetGroup();
        if (!ga || !gb)
            return false;

        // alle Gruppenmitglieder aus anderen Warteschlangen nehmen (AddGroup darf niemanden doppelt einreihen)
        for (Group* g : { ga, gb })
            for (GroupReference* ref = g->GetFirstMember(); ref; ref = ref->next())
                if (Player* m = ref->GetSource())
                    AusWarteschlangen(m);

        BattlegroundQueueTypeId qt = BattlegroundMgr::BGQueueTypeId(BATTLEGROUND_AA, ARENA_TYPE_3v3);
        BattlegroundQueue& queue = sBattlegroundMgr->GetBattlegroundQueue(qt);
        bgt->SetRated(false);

        GroupQueueInfo* qa = queue.AddGroup(ka.fuehrer, ga, BATTLEGROUND_AA, br, ARENA_TYPE_3v3, false, false, 0, 0);
        GroupQueueInfo* qb = queue.AddGroup(kb.fuehrer, gb, BATTLEGROUND_AA, br, ARENA_TYPE_3v3, false, false, 0, 0);

        auto anmelden = [&](Group* g)
        {
            for (GroupReference* ref = g->GetFirstMember(); ref; ref = ref->next())
                if (Player* m = ref->GetSource())
                {
                    uint32 slot = m->AddBattlegroundQueueId(qt);
                    WorldPacket data;
                    sBattlegroundMgr->BuildBattlegroundStatusPacket(&data, bgt, uint8(slot), STATUS_WAIT_QUEUE, 0, 0, ARENA_TYPE_3v3, TEAM_NEUTRAL);
                    m->SendDirectMessage(&data);
                }
        };
        anmelden(ga);
        anmelden(gb);

        // gleiche Fraktion: zweite Gruppe auf die andere Arenaseite schieben (wie CheckSkirmishForSameFaction)
        BattlegroundBracketId bid = br->GetBracketId();
        if (qa->teamId == qb->teamId)
        {
            TeamId andere = qa->teamId == TEAM_ALLIANCE ? TEAM_HORDE : TEAM_ALLIANCE;
            auto& alt = queue.m_QueuedGroups[bid][qb->GroupType];
            alt.remove(qb);
            qb->teamId = andere;
            qb->GroupType = uint8(BG_QUEUE_NORMAL_ALLIANCE) + uint8(andere);
            queue.m_QueuedGroups[bid][qb->GroupType].push_front(qb);
        }

        Battleground* bg = sBattlegroundMgr->CreateNewBattleground(BATTLEGROUND_AA, br, ARENA_TYPE_3v3, false);
        if (!bg)
        {
            for (Group* g : { ga, gb })
                for (GroupReference* ref = g->GetFirstMember(); ref; ref = ref->next())
                    if (Player* m = ref->GetSource())
                        AusWarteschlangen(m);
            return false;
        }
        queue.InviteGroupToBG(qa, bg, qa->teamId);
        queue.InviteGroupToBG(qb, bg, qb->teamId);
        bg->StartBattleground();
        for (Kader* k : { &ka, &kb })
            if (k == &ka ? ta.bot : tb.bot)
                for (Player* p : k->da)
                    BotHinein(p, bg);

        s.instanz = bg->GetInstanceID();
        s.seiteA = qa->teamId;
        s.karte = bg->GetMapId();
        s.start = Jetzt();
        s.status = "laeuft";
        instanzSpiel[s.instanz] = s.id;
        SaveSpiel(s);

        uint8 runden = s.phase == "quali" ? cur->qualiRunden : cur->hauptRunden;
        Ansage(s.phase == "haupt" ? 1 : 2, Acore::StringFormat("{}: {} gegen {} – die Schranken sind offen!",
                                                               RundenName(s.phase, s.runde, runden), ta.name, tb.name));
        return true;
    }

    // ------------------------------------------------------------------ Ergebnis
    void Entscheide(Spiel& s, uint32 sieger, std::string const& status, std::string const& notiz)
    {
        s.sieger = sieger;
        s.status = status;
        s.ende = Jetzt();
        if (!notiz.empty())
            s.notiz = notiz;
        SaveSpiel(s);
        instanzSpiel.erase(s.instanz);

        uint8 runden = s.phase == "quali" ? cur->qualiRunden : cur->hauptRunden;
        uint32 verl = sieger == s.a ? s.b : s.a;
        std::string zusatz = status == "kampflos" ? " (kampflos)" : "";
        Ansage(s.phase == "haupt" ? 1 : 2, Acore::StringFormat("{}: {} besiegt {}{}.", RundenName(s.phase, s.runde, runden),
                                                               TeamName(sieger), TeamName(verl), zusatz));
        Weiter(s, sieger);
    }

    // bessere Setzung gewinnt bei Gleichstand / beidseitigem Fernbleiben
    uint32 BessereSetzung(Spiel const& s)
    {
        Team* a = FindTeam(s.a);
        Team* b = FindTeam(s.b);
        if (!a || !b)
            return a ? s.a : s.b;
        uint8 sa = s.phase == "quali" ? a->qualiSetz : a->setz;
        uint8 sb = s.phase == "quali" ? b->qualiSetz : b->setz;
        return sa <= sb ? s.a : s.b;
    }

    void VerarbeiteErgebnis(Ergebnis const& e)
    {
        auto it = instanzSpiel.find(e.instanz);
        if (it == instanzSpiel.end())
            return;
        Spiel* s = nullptr;
        for (Spiel& x : spiele)
            if (x.id == it->second)
                s = &x;
        if (!s || s->status != "laeuft")
            return;
        Team* ta = FindTeam(s->a);
        Team* tb = FindTeam(s->b);
        if (!ta || !tb)
            return;

        std::set<uint32> inA(ta->mitglieder.begin(), ta->mitglieder.end());
        s->schadenA = s->schadenB = s->heilA = s->heilB = 0;
        for (Wert const& w : e.werte)
        {
            bool a = inA.count(w.guid) > 0;
            (a ? s->schadenA : s->schadenB) += w.schaden;
            (a ? s->heilA : s->heilB) += w.heilung;
            CharacterCacheEntry const* c = sCharacterCache->GetCharacterCacheByGuid(Guid(w.guid));
            CharacterDatabase.Execute(
                "REPLACE INTO sw_turnier_kaempfer (spiel, guid, team, name, klasse, rasse, schaden, heilung, todesstoesse, tode) "
                "VALUES ({}, {}, {}, '{}', {}, {}, {}, {}, {}, {})", s->id, w.guid, a ? ta->id : tb->id,
                Esc(c ? c->Name : "?"), c ? c->Class : 0, c ? c->Race : 0, w.schaden, w.heilung, w.kb, w.tode);
        }
        if (e.karte)
            s->karte = e.karte;

        uint32 sieger = 0;
        std::string notiz;
        if (e.sieger == s->seiteA)
            sieger = s->a;
        else if (e.sieger == TEAM_ALLIANCE || e.sieger == TEAM_HORDE)
            sieger = s->b;
        else
        {
            uint32 wa = s->schadenA + s->heilA, wb = s->schadenB + s->heilB;
            sieger = wa == wb ? BessereSetzung(*s) : (wa > wb ? s->a : s->b);
            notiz = "Unentschieden – entschieden nach Schaden und Heilung";
        }
        Entscheide(*s, sieger, "beendet", notiz);
    }

    // ------------------------------------------------------------------ Siegerehrung
    void HalterAbgleich(Player* p)
    {
        if (!p)
            return;
        uint32 g = p->GetGUID().GetCounter();
        if (cfg.titel)
        {
            if (CharTitlesEntry const* t = sCharTitlesStore.LookupEntry(cfg.titel))
            {
                bool soll = titelHalter.count(g) > 0;
                if (soll != p->HasTitle(t))
                    p->SetTitle(t, !soll);
            }
        }
        if (cfg.pokal && sObjectMgr->GetItemTemplate(cfg.pokal))
        {
            uint32 n = p->GetItemCount(cfg.pokal, true);
            if (g == pokalHalter && n == 0)
            {
                ItemPosCountVec dest;
                if (p->CanStoreNewItem(NULL_BAG, NULL_SLOT, dest, cfg.pokal, 1) == EQUIP_ERR_OK)
                {
                    if (Item* it = p->StoreNewItem(dest, cfg.pokal, true))
                        p->SendNewItem(it, 1, true, false);
                }
                else
                    Brief(g, "Der Wanderpokal", "Eure Taschen waren voll – hier ist der Wanderpokal von Silberwacht.", 0, cfg.pokal);
            }
            else if (g != pokalHalter && n > 0)
                p->DestroyItemCount(cfg.pokal, n, true, false);
        }
    }

    void Preis(Team const& t, uint32 guid, std::string const& art, uint32 wert, uint8 platz, bool echt)
    {
        CharacterDatabase.Execute(
            "INSERT INTO sw_turnier_preis (turnier, team, guid, art, wert, platz, echt, zeit) VALUES ({}, {}, {}, '{}', {}, {}, {}, {})",
            t.turnier, t.id, guid, art, wert, platz, echt ? 1 : 0, Jetzt());
    }

    void Siegerehrung(uint32 siegerId)
    {
        if (!cur)
            return;
        Turnier& t = *cur;
        Team* w = FindTeam(siegerId);
        if (w)
        {
            w->platz = 1;
            w->status = "sieger";
            SaveTeam(*w);
        }
        t.sieger = w ? w->id : 0;
        t.status = "beendet";
        t.beendet = Jetzt();
        SaveTurnier(t);

        if (!t.test)
        {
            for (auto& [id, m] : teams)
            {
                if (m.status == "angemeldet")
                    continue;
                uint32 gold = m.platz == 1 ? cfg.goldSieger : m.platz == 2 ? cfg.goldFinale : m.platz == 3 ? cfg.goldHalb : 0;
                uint32 ruhm = (m.platz == 1 ? cfg.ruhmSieger : m.platz == 2 ? cfg.ruhmFinale : m.platz == 3 ? cfg.ruhmHalb : 0) + cfg.ruhmTeilnahme;
                for (uint32 g : m.mitglieder)
                {
                    bool echt = IstEchterSpieler(sCharacterCache->GetCharacterAccountIdByGuid(Guid(g)));
                    if (gold)
                    {
                        Brief(g, "Preis des Turniers von Silberwacht",
                              Acore::StringFormat("Für Euren {}. Platz mit „{}“ beim {} überreicht Euch der Herold dieses Preisgeld.\n\nDer Turnierherold",
                                                  m.platz, m.name, t.name), gold);
                        Preis(m, g, "gold", gold, m.platz, echt);
                    }
                    if (echt && ruhm)
                        Preis(m, g, "ruhm", ruhm, m.platz, echt);
                    if (m.platz == 1)
                    {
                        if (cfg.titel)
                            Preis(m, g, "titel", cfg.titel, 1, echt);
                        if (cfg.pokal && g == m.kapitaen)
                            Preis(m, g, "pokal", cfg.pokal, 1, echt);
                    }
                }
            }

            // neue Halter: alte verlieren Titel/Pokal, neue bekommen sie (Offline-Chars beim nächsten Einloggen)
            std::set<uint32> alt = titelHalter;
            uint32 altPokal = pokalHalter;
            titelHalter.clear();
            pokalHalter = 0;
            if (w)
            {
                titelHalter.insert(w->mitglieder.begin(), w->mitglieder.end());
                pokalHalter = w->kapitaen;
            }
            alt.insert(altPokal);
            alt.insert(titelHalter.begin(), titelHalter.end());
            for (uint32 g : alt)
                HalterAbgleich(ObjectAccessor::FindPlayerByLowGUID(g));
        }

        if (w)
        {
            std::ostringstream o;
            for (size_t i = 0; i < w->mitglieder.size(); ++i)
                o << (i ? ", " : "") << CharName(w->mitglieder[i]);
            Ansage(1, Acore::StringFormat("Heil den Siegern! „{}“ ({}) gewinnt das {}!", w->name, o.str(), t.name));
        }
    }

    // ------------------------------------------------------------------ Takt
    void Spiele(uint32 now)
    {
        if (!cur)
            return;
        Turnier& t = *cur;
        for (Spiel& s : spiele)
        {
            if (Erledigt(s) || !s.a || !s.b || s.a == FREI || s.b == FREI)
                continue;
            if (s.phase == "quali" && t.status != "quali")
                continue;
            if (s.phase == "haupt" && (t.status != "haupt" || now < t.haupt))
                continue;
            if (s.status == "offen")
            {
                s.status = "geplant";
                SaveSpiel(s);
            }

            Team* ta = FindTeam(s.a);
            Team* tb = FindTeam(s.b);
            if (!ta || !tb)
                continue;

            if (s.status == "laeuft")
            {
                Battleground* bg = sBattlegroundMgr->GetBattleground(s.instanz, BATTLEGROUND_TYPE_NONE);
                // SW-318: Nachzügler unter den Bot-Kämpen holen (Einladung im Kampf abgelehnt), bis die Tore aufgehen
                if (bg && now < s.start + NACHHOLEN_S && bg->GetStatus() != STATUS_WAIT_LEAVE)
                    for (Team* tm : { ta, tb })
                        if (tm->bot)
                            for (uint32 g : tm->mitglieder)
                                BotHinein(ObjectAccessor::FindPlayer(Guid(g)), bg);
                if (!bg && now > s.start + 120)
                {
                    // Arena aufgelöst ohne Ergebnis (z. B. niemand angetreten)
                    Entscheide(s, BessereSetzung(s), "kampflos", "Arena ohne Ergebnis aufgelöst – Setzung entscheidet");
                    continue;
                }
                if (now > s.start + cfg.kampfMax)
                {
                    if (bg && bg->GetStatus() == STATUS_IN_PROGRESS)
                    {
                        // Zeit abgelaufen: mehr Schaden + Heilung gewinnt, die Arena endet regulär (Ergebnis über OnBattlegroundEnd)
                        std::set<uint32> inA(ta->mitglieder.begin(), ta->mitglieder.end());
                        uint64 wa = 0, wb = 0;
                        for (auto const& [low, sc] : *bg->GetPlayerScores())
                            (inA.count(low) ? wa : wb) += uint64(sc->GetDamageDone()) + sc->GetHealingDone();
                        TeamId seiteB = s.seiteA == TEAM_ALLIANCE ? TEAM_HORDE : TEAM_ALLIANCE;
                        bg->EndBattleground(wa >= wb ? s.seiteA : seiteB);
                    }
                    else if (now > s.start + cfg.kampfMax + 120)
                        Entscheide(s, BessereSetzung(s), "beendet", "Kampf ohne Ergebnis abgebrochen – Setzung entscheidet");
                }
                continue;
            }

            if (now + cfg.aufrufVorlauf < s.geplant)
                continue;

            if (s.status == "geplant")
            {
                s.status = "aufruf";
                SaveSpiel(s);
                uint8 runden = s.phase == "quali" ? t.qualiRunden : t.hauptRunden;
                for (Team* tm : { ta, tb })
                    if (!tm->bot)
                        for (uint32 g : tm->mitglieder)
                            Nachricht(ObjectAccessor::FindPlayerByLowGUID(g),
                                      Acore::StringFormat("{}: Euer Kampf gegen „{}“ beginnt {}. Seid in einer Gruppe mit Euren "
                                                          "angemeldeten Kämpen und nehmt die Arena-Einladung an!",
                                                          RundenName(s.phase, s.runde, runden), TeamName(tm == ta ? s.b : s.a), Zeit(s.geplant)));
            }

            bool einloggen = now >= s.letzterLogin + 30;
            Kader ka = PruefeKader(s, *ta, now, einloggen);
            Kader kb = PruefeKader(s, *tb, now, einloggen);
            if (now < s.geplant)
                continue;

            if (ka.bereit && kb.bereit)
            {
                if (!StarteKampf(s, *ta, ka, *tb, kb))
                    LOG_ERROR("module", "mod-sw-turnier: Kampf {} gegen {} konnte nicht gestartet werden", ta->name, tb->name);
                continue;
            }
            if (now >= s.geplant + cfg.warteMax)
            {
                if (ka.bereit != kb.bereit)
                    Entscheide(s, ka.bereit ? s.a : s.b, "kampflos",
                               Acore::StringFormat("{} trat nicht an ({})", ka.bereit ? tb->name : ta->name, ka.bereit ? kb.grund : ka.grund));
                else
                    Entscheide(s, BessereSetzung(s), "kampflos", "Beide Mannschaften traten nicht an – Setzung entscheidet");
            }
        }

        // Phase fertig?
        if (t.status == "quali")
        {
            bool fertig = true;
            for (Spiel const& s : spiele)
                if (s.phase == "quali" && !Erledigt(s))
                    fertig = false;
            if (fertig)
            {
                t.status = "haupt";
                SaveTurnier(t);
                Ansage(1, Acore::StringFormat("Die Qualifikation ist entschieden. Das Hauptturnier beginnt {}.", Zeit(std::max(t.haupt, now))));
            }
        }
    }

    void Takt()
    {
        if (!cfg.enable || !geladen)
            return;
        uint32 now = Jetzt();

        std::vector<Ergebnis> erg;
        {
            std::lock_guard<std::mutex> lock(pendMx);
            erg.swap(pending);
        }
        for (Ergebnis const& e : erg)
            VerarbeiteErgebnis(e);

        if (!cur || cur->status == "beendet" || cur->status == "abgebrochen")
        {
            // nach dem Ende eine Minute stehen lassen, dann das nächste Wochenturnier ankündigen
            if (cur && now < cur->beendet + 60)
                return;
            NeuesTurnier(now, false, 0, 0);
            return;
        }

        Turnier& t = *cur;
        if (t.status == "angekuendigt" && now >= t.einladung)
        {
            if (!t.eingeladen && !t.test)
                Einladungen(t, now);
            t.eingeladen = true;
            t.status = "anmeldung";
            SaveTurnier(t);
        }
        if ((t.status == "angekuendigt" || t.status == "anmeldung") && now >= t.schluss)
        {
            Auslosung(t, now);
            return;
        }
        if (!t.erinnertQuali && t.status == "quali" && now + 1800 >= t.quali && now < t.quali)
        {
            t.erinnertQuali = true;
            Ansage(1, Acore::StringFormat("In {} Minuten beginnt die Qualifikation zum {}.", (t.quali - now + 59) / 60, t.name));
        }
        if (!t.erinnertHaupt && (t.status == "quali" || t.status == "haupt") && now + 1800 >= t.haupt && now < t.haupt)
        {
            t.erinnertHaupt = true;
            Ansage(1, Acore::StringFormat("In {} Minuten beginnt das Hauptturnier – {} Mannschaften kämpfen um den Wanderpokal.", (t.haupt - now + 59) / 60, t.feld));
        }
        if (t.status == "quali" || t.status == "haupt")
            Spiele(now);
    }

    // ------------------------------------------------------------------ Anzeige
    std::string Baum(std::string const& phase)
    {
        std::ostringstream o;
        uint8 runden = phase == "quali" ? cur->qualiRunden : cur->hauptRunden;
        for (uint8 r = 1; r <= runden; ++r)
        {
            o << "|cffe6c35c" << RundenName(phase, r, runden) << "|r\n";
            for (Spiel const& s : spiele)
            {
                if (s.phase != phase || s.runde != r)
                    continue;
                auto nm = [&](uint32 id) { return id == 0 ? std::string("…") : TeamName(id); };
                o << "  " << nm(s.a) << " – " << nm(s.b);
                if (Erledigt(s) && s.sieger && s.sieger != FREI)
                    o << "  → " << TeamName(s.sieger) << (s.status == "kampflos" ? " (kampflos)" : "");
                else if (s.status == "laeuft")
                    o << "  (läuft)";
                else if (s.geplant)
                    o << "  (" << Zeit(s.geplant) << ")";
                o << "\n";
            }
        }
        return o.str();
    }

    Team* TeamVon(uint32 guid)
    {
        for (auto& [id, m] : teams)
            if (std::find(m.mitglieder.begin(), m.mitglieder.end(), guid) != m.mitglieder.end())
                return &m;
        return nullptr;
    }

    // ------------------------------------------------------------------ Anmeldung (Befehl und Siegel)
    // SW-714: aus HandleAnmelden/HandleAbmelden herausgezogen, Texte und Ablauf unverändert.
    // Rückgabe false: meldung = Grund (ohne PREFIX). true: eingetragen, Nachrichten an die Gruppe sind raus.
    bool Anmelden(Player* p, std::optional<std::string> name, std::string& meldung)
    {
        if (!p || !cur || (cur->status != "angekuendigt" && cur->status != "anmeldung") || Jetzt() >= cur->schluss)
        {
            meldung = "Eine Anmeldung ist gerade nicht möglich.";
            return false;
        }
        Group* grp = p->GetGroup();
        if (!grp || grp->GetLeaderGUID() != p->GetGUID())
        {
            meldung = "Ihr müsst Anführer einer Gruppe aus drei Kämpen sein (eigene Söldner und Begleiter zählen).";
            return false;
        }
        std::vector<Player*> ms;
        for (GroupReference* ref = grp->GetFirstMember(); ref; ref = ref->next())
            if (Player* m = ref->GetSource())
                ms.push_back(m);
        if (ms.size() != TEAMGROESSE || grp->GetMembersCount() != TEAMGROESSE)
        {
            meldung = Acore::StringFormat("Eure Gruppe muss genau {} Mitglieder haben, die alle im Spiel sind.", TEAMGROESSE);
            return false;
        }
        std::set<Player*> echte;
        for (Player* m : ms)
            if (!GET_PLAYERBOT_AI(m))
                echte.insert(m);
        for (Player* m : ms)
        {
            if (m->GetLevel() < cfg.minStufe || m->GetLevel() > cfg.maxStufe)
            {
                meldung = Acore::StringFormat("{} hat nicht die Turnierstufe ({}–{}).", m->GetName(), cfg.minStufe, cfg.maxStufe);
                return false;
            }
            if (TeamVon(m->GetGUID().GetCounter()))
            {
                meldung = Acore::StringFormat("{} ist schon für ein Team angemeldet.", m->GetName());
                return false;
            }
            if (PlayerbotAI* ai = GET_PLAYERBOT_AI(m))
            {
                Player* meister = ai->GetMaster();
                if (!ai->HasGameClientMaster() || !meister || !echte.count(meister))
                {
                    meldung = Acore::StringFormat("{} ist kein Söldner oder Begleiter eines Mitspielers dieser Gruppe.", m->GetName());
                    return false;
                }
            }
        }
        std::string teamName = name ? *name : std::string(p->GetName()) + "s Recken";
        if (teamName.size() > 40)
            teamName.resize(40);
        for (auto const& [id, m] : teams)
            if (m.name == teamName)
            {
                meldung = "Dieser Name ist schon vergeben.";
                return false;
            }

        Team m;
        m.id = nextTeamId++;
        m.turnier = cur->id;
        m.name = teamName;
        m.bot = false;
        m.kapitaen = p->GetGUID().GetCounter();
        m.mitglieder.push_back(m.kapitaen);
        for (Player* x : ms)
            if (x != p)
                m.mitglieder.push_back(x->GetGUID().GetCounter());
        m.angemeldet = Jetzt();
        teams[m.id] = m;
        SaveTeam(m);

        for (Player* x : ms)
            Nachricht(x, Acore::StringFormat("„{}“ ist für das {} angemeldet. Qualifikation {} – seid pünktlich und in dieser Gruppe!",
                                             teamName, cur->name, Zeit(cur->quali)));
        Ansage(2, Acore::StringFormat("Die Mannschaft „{}“ hat sich für das Turnier eingeschrieben.", teamName));
        meldung = teamName;
        return true;
    }

    // Rückgabe true: abgemeldet. meldung leer = nichts zu sagen (kein Turnier).
    bool Abmelden(Player* p, std::string& meldung)
    {
        meldung.clear();
        if (!p || !cur)
            return false;
        for (auto it = teams.begin(); it != teams.end(); ++it)
        {
            if (!it->second.bot && it->second.kapitaen == p->GetGUID().GetCounter() && it->second.status == "angemeldet")
            {
                CharacterDatabase.Execute("DELETE FROM sw_turnier_team WHERE id = {}", it->first);
                meldung = Acore::StringFormat("„{}“ ist abgemeldet.", it->second.name);
                teams.erase(it);
                return true;
            }
        }
        meldung = "Nur der Anführer kann sein Team vor der Auslosung abmelden.";
        return false;
    }

    // ------------------------------------------------------------------ Siegelbrief des Herolds (SW-714)
    // Anhang der Einladung (Schalter turnier-siegel). Rechtsklick öffnet die Meldeliste des Herolds mit Namensfeld.
    // Der Gegenstand trägt den wirkungslosen „Dummyzauber“ 18282, nur damit der Client den Rechtsklick schickt;
    // OnUse fängt ihn ab. Bei „aus“ läuft hier nichts (der Dummyzauber verpufft).
    namespace Siegel
    {
        constexpr uint32 TEXT_OFFEN = 93101, TEXT_EINGETRAGEN = 93102, TEXT_GESCHLOSSEN = 93103, TEXT_REGELN = 93104;
        constexpr uint32 KLANG_PERGAMENT = 1192;                          // PickUpParchment_Paper
        constexpr uint32 GLOCKE_ALLIANZ = 6594, GLOCKE_HORDE = 6595;      // BellTollAlliance / BellTollHorde
        constexpr uint32 FEUERWERK_ALLIANZ = 11540, FEUERWERK_HORDE = 6668; // Blaues / Rotes Feuerwerk (nur Effekt)
        constexpr size_t NAMEN_LAENGE = 40;                                    // Bytes, wie in Anmelden()

        enum Aktion : uint32 { NENNEN = 1, REGELN, TERMINE, ZURUECK, ABMELDEN, VERWERFEN, SCHLIESSEN };

        bool ListenOffen()
        {
            return cur && (cur->status == "angekuendigt" || cur->status == "anmeldung") && Jetzt() < cur->schluss;
        }

        // Eingabe aus dem Namensfeld: keine Farbcodes/Steuerzeichen, Ränder weg, höchstens 40 Bytes ohne halbe Zeichen
        std::string Bereinigen(char const* roh)
        {
            std::string r;
            for (char const* c = roh; c && *c; ++c)
                if (*c != '|' && uint8(*c) >= 0x20)
                    r += *c;
            size_t a = r.find_first_not_of(' ');
            if (a == std::string::npos)
                return "";
            r = r.substr(a, r.find_last_not_of(' ') - a + 1);
            size_t zeichen = NAMEN_LAENGE;
            utf8truncate(r, zeichen);
            while (r.size() > NAMEN_LAENGE && zeichen > 0)
                utf8truncate(r, --zeichen);
            return r;
        }

        // wie ALE (ItemHooks.cpp): stille Fehlermeldung, damit der Gegenstand nach dem abgefangenen Zauber nicht grau bleibt
        void Freigeben(Player* p, Item* item)
        {
            WorldPacket data(SMSG_INVENTORY_CHANGE_FAILURE, 18);
            data << uint8(59);
            data << item->GetGUID();
            data << ObjectGuid::Empty;
            data << uint8(0);
            p->GetSession()->SendPacket(&data);
        }

        void Termine(Player* p)
        {
            if (!cur)
                return;
            Nachricht(p, Acore::StringFormat("Die Listen schließen {}. Qualifikation {}, Hauptturnier {}. Turnierstufe: {}.",
                                             Zeit(cur->schluss), Zeit(cur->quali), Zeit(cur->haupt), StufenText()));
        }

        void Menue(Player* p, Item* item)
        {
            ClearGossipMenuFor(p);
            uint32 low = p->GetGUID().GetCounter();
            Team* m = (cur && cur->status != "beendet" && cur->status != "abgebrochen") ? TeamVon(low) : nullptr;
            if (m)
            {
                AddGossipItemFor(p, GOSSIP_ICON_TABARD, Acore::StringFormat("Euer Banner: „{}“", m->name), 0, TERMINE);
                if (m->kapitaen == low && m->status == "angemeldet")
                    AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Mein Banner aus den Listen zurückziehen.", 0, ABMELDEN,
                                     "Wollt Ihr Euer Banner wirklich zurückziehen? Eure Gefährten stehen dann nicht mehr in den Listen.", 0, false);
                AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Das Siegel verschließen.", 0, SCHLIESSEN);
                SendGossipMenuFor(p, TEXT_EINGETRAGEN, item->GetGUID());
                return;
            }
            if (!ListenOffen())
            {
                AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Das gebrochene Siegel fortwerfen.", 0, VERWERFEN);
                AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Das Siegel verschließen.", 0, SCHLIESSEN);
                SendGossipMenuFor(p, TEXT_GESCHLOSSEN, item->GetGUID());
                return;
            }
            AddGossipItemFor(p, GOSSIP_ICON_TABARD, "Mein Banner nennen …", 0, NENNEN,
                             "Nennt dem Herold den Namen Eurer Mannschaft.\n\nIhr meldet als Anführer Eurer Gruppe aus drei Kämpen.", 0, true);
            AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Wer darf mit mir in die Schranken reiten?", 0, REGELN);
            AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Wann wird gekämpft?", 0, TERMINE);
            AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Das Siegel wieder verschließen.", 0, SCHLIESSEN);
            SendGossipMenuFor(p, TEXT_OFFEN, item->GetGUID());
        }

        // Eintrag gelungen: Gruß, Feuerwerk der eigenen Fraktion, Glocke; das Siegel bleibt beim Herold
        void Feiern(Player* p, std::string const& teamName)
        {
            bool allianz = p->GetTeamId() == TEAM_ALLIANCE;
            p->HandleEmoteCommand(EMOTE_ONESHOT_SALUTE);
            p->CastSpell(p, allianz ? FEUERWERK_ALLIANZ : FEUERWERK_HORDE, true);
            p->PlayDirectSound(allianz ? GLOCKE_ALLIANZ : GLOCKE_HORDE, p);
            p->GetSession()->SendAreaTriggerMessage(Acore::StringFormat("Der Herold trägt „{}“ in die Listen ein!", teamName));
            Nachricht(p, "Der Herold behält Euer Siegel. Zurückziehen könnt Ihr Euer Banner mit .turnier abmelden.");
            p->DestroyItemCount(cfg.siegel, 1, true);
        }
    }

    class TurnierSiegel : public ItemScript
    {
    public:
        TurnierSiegel() : ItemScript("item_sw_turnier_siegel") { }

        bool OnUse(Player* p, Item* item, SpellCastTargets const& /*targets*/) override
        {
            if (!p || !item || !cfg.enable || !SwSchalter::Gilt(SCHALTER_SIEGEL, p))
                return false;
            Siegel::Freigeben(p, item);
            p->PlayDirectSound(Siegel::KLANG_PERGAMENT, p);
            Siegel::Menue(p, item);
            return true;
        }

        void OnGossipSelect(Player* p, Item* item, uint32 /*sender*/, uint32 action) override
        {
            if (!p)
                return;
            if (!item || !SwSchalter::Gilt(SCHALTER_SIEGEL, p))
            {
                CloseGossipMenuFor(p);
                return;
            }
            switch (action)
            {
                case Siegel::REGELN:
                    ClearGossipMenuFor(p);
                    AddGossipItemFor(p, GOSSIP_ICON_CHAT, "Zurück zur Meldeliste.", 0, Siegel::ZURUECK);
                    SendGossipMenuFor(p, Siegel::TEXT_REGELN, item->GetGUID());
                    break;
                case Siegel::TERMINE:
                    Siegel::Termine(p);
                    Siegel::Menue(p, item);
                    break;
                case Siegel::ZURUECK:
                    Siegel::Menue(p, item);
                    break;
                case Siegel::ABMELDEN:
                {
                    CloseGossipMenuFor(p);
                    std::string meldung;
                    Abmelden(p, meldung);
                    if (!meldung.empty())
                    {
                        Nachricht(p, meldung);
                        p->GetSession()->SendAreaTriggerMessage(meldung);
                    }
                    break;
                }
                case Siegel::VERWERFEN:
                    CloseGossipMenuFor(p);
                    Nachricht(p, "Ihr werft das gebrochene Siegel fort.");
                    p->DestroyItemCount(cfg.siegel, 1, true);
                    break;
                default:
                    CloseGossipMenuFor(p);
                    break;
            }
        }

        void OnGossipSelectCode(Player* p, Item* item, uint32 /*sender*/, uint32 action, char const* code) override
        {
            if (!p)
                return;
            CloseGossipMenuFor(p);
            if (!item || action != Siegel::NENNEN || !SwSchalter::Gilt(SCHALTER_SIEGEL, p))
                return;
            std::string name = Siegel::Bereinigen(code);
            std::string meldung;
            if (!Anmelden(p, name.empty() ? std::nullopt : std::optional<std::string>(name), meldung))
            {
                Nachricht(p, meldung);
                p->GetSession()->SendAreaTriggerMessage(meldung);
                return;
            }
            Siegel::Feiern(p, meldung);
        }
    };

    // ------------------------------------------------------------------ Skripte
    class TurnierWorld : public WorldScript
    {
    public:
        TurnierWorld() : WorldScript("mod_sw_turnier_world", { WORLDHOOK_ON_AFTER_CONFIG_LOAD, WORLDHOOK_ON_STARTUP, WORLDHOOK_ON_UPDATE }) { }

        void OnAfterConfigLoad(bool /*reload*/) override { LoadConfig(); }

        void OnStartup() override
        {
            if (!cfg.enable)
                return;
            Lade();
            geladen = true;
        }

        void OnUpdate(uint32 diff) override
        {
            tickTimer += diff;
            if (tickTimer < TICK_MS)
                return;
            tickTimer = 0;
            Takt();
        }
    };

    class TurnierBattleground : public AllBattlegroundScript
    {
    public:
        TurnierBattleground() : AllBattlegroundScript("mod_sw_turnier_bg", { ALLBATTLEGROUNDHOOK_ON_BATTLEGROUND_END }) { }

        void OnBattlegroundEnd(Battleground* bg, TeamId winner) override
        {
            if (!bg || !bg->isArena() || bg->isRated())
                return;
            Ergebnis e;
            e.instanz = bg->GetInstanceID();
            e.sieger = winner;
            e.dauerMs = bg->GetStartTime();
            e.karte = bg->GetMapId();
            for (auto const& [low, sc] : *bg->GetPlayerScores())
                e.werte.push_back({ low, sc->GetDamageDone(), sc->GetHealingDone(), sc->GetKillingBlows(), sc->GetDeaths() });
            std::lock_guard<std::mutex> lock(pendMx);
            pending.push_back(std::move(e));
        }
    };

    class TurnierPlayer : public PlayerScript
    {
    public:
        TurnierPlayer() : PlayerScript("mod_sw_turnier_player", { PLAYERHOOK_ON_LOGIN }) { }

        void OnPlayerLogin(Player* player) override
        {
            if (!cfg.enable || !geladen)
                return;
            HalterAbgleich(player);
        }
    };

    class TurnierCommands : public CommandScript
    {
    public:
        TurnierCommands() : CommandScript("mod_sw_turnier_commands") { }

        ChatCommandTable GetCommands() const override
        {
            static ChatCommandTable turnier =
            {
                { "info",      HandleInfo,      SEC_PLAYER,     Console::Yes },
                { "anmelden",  HandleAnmelden,  SEC_PLAYER,     Console::No },
                { "abmelden",  HandleAbmelden,  SEC_PLAYER,     Console::No },
                { "siegel",    HandleSiegel,    SEC_PLAYER,     Console::No },   // SW-715: Knopf im Herolds-Brief (Addon)
                { "baum",      HandleBaum,      SEC_PLAYER,     Console::Yes },
                { "test",      HandleTest,      SEC_GAMEMASTER, Console::Yes },
                { "abbrechen", HandleAbbrechen, SEC_GAMEMASTER, Console::Yes },
                { "laden",     HandleLaden,     SEC_ADMINISTRATOR, Console::Yes },
            };
            static ChatCommandTable root =
            {
                { "turnier", turnier },
            };
            return root;
        }

        static bool HandleInfo(ChatHandler* handler)
        {
            if (!cur || cur->status == "beendet" || cur->status == "abgebrochen")
            {
                handler->SendSysMessage(PREFIX + "Zur Zeit ist kein Turnier angesetzt.");
                return true;
            }
            Turnier const& t = *cur;
            handler->PSendSysMessage("{}{} – Stand: {}", PREFIX, t.name, t.status);
            handler->PSendSysMessage("  Anmeldeschluss {}, Qualifikation {}, Hauptturnier {}", Zeit(t.schluss), Zeit(t.quali), Zeit(t.haupt));
            uint32 spielerTeams = 0;
            for (auto const& [id, m] : teams)
                if (!m.bot)
                    ++spielerTeams;
            handler->PSendSysMessage("  Angemeldete Spielerteams: {}. Bot-Teams werden bei der Auslosung hinzugelost.", spielerTeams);
            if (Player* p = handler->GetPlayer())
            {
                if (Team* m = TeamVon(p->GetGUID().GetCounter()))
                    handler->PSendSysMessage("  Euer Team: „{}“ ({})", m->name, m->status);
                else if (t.status == "angekuendigt" || t.status == "anmeldung")
                    handler->PSendSysMessage("  Anmelden: als Anführer einer Dreiergruppe der Stufe {}  .turnier anmelden <Teamname>",
                        cfg.minStufe == cfg.maxStufe ? std::to_string(cfg.minStufe) : std::to_string(cfg.minStufe) + "–" + std::to_string(cfg.maxStufe));   // SW: folgt Turnier.MinStufe/MaxStufe (Phase)
            }
            return true;
        }

        static bool HandleAnmelden(ChatHandler* handler, Optional<Tail> name)
        {
            // SW-714: Prüfung und Eintrag liegen in Anmelden(), damit das Siegel denselben Weg nimmt
            std::string meldung;
            if (!Anmelden(handler->GetPlayer(), name ? std::optional<std::string>(std::string(*name)) : std::nullopt, meldung))
                handler->SendSysMessage(PREFIX + meldung);
            return true;
        }

        // SW-715: öffnet die Meldeliste zum Siegel in den Taschen – derselbe Dialog wie der Rechtsklick aufs Siegel.
        // Ruft der Silberwacht-Addon-Knopf im Brief auf, nachdem er das Siegel aus dem Brief genommen hat.
        static bool HandleSiegel(ChatHandler* handler)
        {
            Player* p = handler->GetPlayer();
            if (!p || !cfg.enable || !SwSchalter::Gilt(SCHALTER_SIEGEL, p))
            {
                handler->SendSysMessage(PREFIX + "Der Herold nimmt Meldungen per Siegel noch nicht an. Meldet Euch mit .turnier anmelden <Name>.");
                return true;
            }
            Item* item = p->GetItemByEntry(cfg.siegel);
            if (!item || p->IsBankPos(item->GetPos()))
            {
                handler->SendSysMessage(PREFIX + "Ihr tragt kein Siegel des Herolds bei Euch.");
                return true;
            }
            p->PlayDirectSound(Siegel::KLANG_PERGAMENT, p);
            Siegel::Menue(p, item);
            return true;
        }

        static bool HandleAbmelden(ChatHandler* handler)
        {
            std::string meldung;
            Abmelden(handler->GetPlayer(), meldung);
            if (!meldung.empty())
                handler->SendSysMessage(PREFIX + meldung);
            return true;
        }

        static bool HandleBaum(ChatHandler* handler)
        {
            if (!cur || spiele.empty())
            {
                handler->SendSysMessage(PREFIX + "Noch nicht ausgelost.");
                return true;
            }
            handler->SendSysMessage(PREFIX + cur->name);
            if (cur->qualiRunden)
                handler->SendSysMessage(Baum("quali"));
            handler->SendSysMessage(Baum("haupt"));
            return true;
        }

        static bool HandleTest(ChatHandler* handler, uint32 minuten, Optional<uint32> abstand)
        {
            if (cur && cur->status != "beendet" && cur->status != "abgebrochen")
            {
                cur->status = "abgebrochen";
                cur->beendet = Jetzt();
                SaveTurnier(*cur);
            }
            NeuesTurnier(Jetzt(), true, std::max<uint32>(1, minuten), abstand ? *abstand : 5);
            geladen = true;
            handler->PSendSysMessage("{}Testturnier angelegt: Auslosung {}, Runden alle {} Minuten (keine Briefe, keine Preise).",
                                     PREFIX, Zeit(cur->schluss), cur->abstand);
            return true;
        }

        static bool HandleAbbrechen(ChatHandler* handler)
        {
            if (!cur)
                return true;
            cur->status = "abgebrochen";
            cur->beendet = Jetzt();
            SaveTurnier(*cur);
            handler->PSendSysMessage("{}{} abgebrochen.", PREFIX, cur->name);
            return true;
        }

        static bool HandleLaden(ChatHandler* handler)
        {
            LoadConfig();
            Lade();
            geladen = true;
            handler->SendSysMessage(PREFIX + "Konfiguration und Turnierstand neu geladen.");
            return true;
        }
    };
}

void AddSwTurnierScripts()
{
    new SwTurnier::TurnierWorld();
    new SwTurnier::TurnierBattleground();
    new SwTurnier::TurnierPlayer();
    new SwTurnier::TurnierCommands();
    new SwTurnier::TurnierSiegel();   // SW-714
}
