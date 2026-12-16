/*
 * mod-sw-verbindlichkeiten (SW-585/SW-586) – Bots halten ihr Wort. Beschreibung in SwVerbindlichkeiten.h.
 * Herkunft: SW 0151 Wort halten (SW-582), aus mod-playerbots herausgelöst.
 */

#include "SwVerbindlichkeiten.h"
#include "SwSchalter.h"
#include "SwVerbindlichkeitHaken.h"

#include "CharacterCache.h"
#include "Chat.h"
#include "Config.h"
#include "DBCStores.h"
#include "DatabaseEnv.h"
#include "DisableMgr.h"
#include "GameTime.h"
#include "Group.h"
#include "SwSchiff.h"
#include "SwWille.h"
#include "Log.h"
#include "Map.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Player.h"
#include "PlayerbotAI.h"
#include "Playerbots.h"
#include "RandomPlayerbotMgr.h"
#include "ScriptMgr.h"
#include "World.h"
#include "WorldPacket.h"
#include "WorldSession.h"

#include <algorithm>
#include <cmath>
#include <cstdio>
#include <ctime>
#include <mutex>
#include <sstream>
#include <unordered_map>
#include <vector>

namespace
{
    enum Art : uint8
    {
        ART_KEINE = 0,
        ART_KOMMEN = 1,
        ART_HELFEN = 2,
        ART_DUELL = 3,
        ART_TREFFEN = 4,
        ART_DUNGEON = 5,  // SW-587: Treffen am Dungeon-Eingang, Gruppe, gemeinsam hinein
    };

    enum Phase : uint8
    {
        PH_ANREISE = 0,
        PH_EINLADEN = 1,
        PH_DUELL = 2,
    };

    constexpr uint32 ZAUBER_DUELL = 7266;
    constexpr float ANKUNFT = 140.0f;  // unter Playerbots.Sw.Reisen.MinDistanz (150): ab hier keine Navi-Reise mehr

    char const* ArtName(uint8 a)
    {
        switch (a)
        {
            case ART_KOMMEN: return "kommen";
            case ART_HELFEN: return "helfen";
            case ART_DUELL: return "duell";
            case ART_TREFFEN: return "treffen";
            case ART_DUNGEON: return "dungeon";
            default: return "?";
        }
    }

    struct Verabredung
    {
        uint32 bot = 0;
        uint32 spieler = 0;
        std::string botName, spielerName;
        uint8 art = ART_KEINE;
        uint8 phase = PH_ANREISE;
        bool ortFest = false;       // Treffpunkt statt „zum Spieler“
        std::string ort;
        uint32 map = 0;
        float x = 0.0f, y = 0.0f, z = 0.0f;
        uint32 minuten = 0;
        uint32 start = 0, frist = 0;
        uint32 naechstePlanung = 0;
        float planX = 0.0f, planY = 0.0f;
        uint32 planMap = 0;
        uint8 wegFehler = 0;
        uint32 eingeladen = 0;      // Einladung geschickt / um Einladung gebeten (Zeit)
        bool erinnert = false;
        uint32 gefordert = 0;       // Duellanfrage (Zeit)
        bool duellLief = false;
        uint32 gemeldet = 0;        // letzte Zwischenmeldung an den Spieler
        // SW-587
        uint32 id = 0;              // Zeile in sw_verbindlichkeit
        uint32 konto = 0;           // Konto des Spielers (Schalter, wenn er offline ist)
        uint32 terminZeit = 0;      // aus einem Termin (Unix-Zeit), 0 = sofortige Zusage
        bool bitte = false;         // SW-586: eigene Einladung kam nicht an – der Bot bittet um die Einladung des Spielers
    };

    // SW-586: Bot lädt den Spieler in die Gruppe ein; true = die Einladung liegt beim Spieler. Der Server verwirft sie
    // still, z. B. bei GM-Modus (GM.AllowInvite = 0), ignoriert, Einladungen aus, schon eine offene Einladung.
    bool EinladungSchicken(Player* bot, Player* spieler)
    {
        if (bot->GetGroup() && !bot->GetGroup()->IsMember(spieler->GetGUID()))
            bot->RemoveFromGroup();
        WorldPacket p(CMSG_GROUP_INVITE);
        p << spieler->GetName();
        p << uint32(0);
        bot->GetSession()->HandleGroupInviteOpcode(p);
        Group* g = spieler->GetGroupInvite();
        return g && g->GetLeaderGUID() == bot->GetGUID();
    }

    // SW-587: zugesagter Termin, der noch nicht begonnen hat (der Bot reist erst rechtzeitig los)
    struct Termin
    {
        uint32 id = 0;
        uint32 bot = 0, spieler = 0, konto = 0;
        std::string botName, spielerName;
        uint8 art = ART_KEINE;
        std::string ort;
        uint32 map = 0;
        float x = 0.0f, y = 0.0f, z = 0.0f;
        uint32 zeit = 0;            // Unix-Zeit
        uint32 minuten = 0;         // geschätzte Reisezeit bei der Zusage
        bool eingeloggt = false;    // SwKeepOnline schon angestoßen
        bool erinnert = false;      // 10-Minuten-Erinnerung geflüstert
        uint32 erinnertTag = 0;     // Tag (JJJJMMTT) der Login-Erinnerung
    };

    bool OrtFest(uint8 art) { return art == ART_TREFFEN || art == ART_DUNGEON; }

    struct Kandidat
    {
        std::string name;
        uint32 map = 0;
        float x = 0.0f, y = 0.0f, z = 0.0f;
        uint32 minuten = 0;
    };

    struct LageCache
    {
        uint32 spieler = 0;
        uint32 zeit = 0;
        std::vector<Kandidat> kandidaten;
        std::vector<std::string> dungeons;  // SW-587: genannte Dungeons
    };

    std::mutex g_mx;
    std::unordered_map<uint32, Verabredung> g_v;   // Bot-GUID → Verabredung
    std::unordered_map<uint32, LageCache> g_lage;  // Bot-GUID → zuletzt genannte Treffpunkte
    std::vector<Termin> g_termine;                 // SW-587: offene Termine (unter g_mx)
    uint32 g_naechsteId = 1;                       // SW-587: nächste id in sw_verbindlichkeit (unter g_mx)
    bool g_geladen = false;                        // SW-587: Tabelle angelegt und gelesen

    // Stundenbericht
    uint32 g_zugesagt = 0, g_gehalten = 0, g_zuWeit = 0, g_verhindert = 0, g_gebrochen = 0, g_geloest = 0;
    uint32 g_versetzt = 0, g_termin = 0;
    uint32 g_naechsterBericht = 0;

    uint32 Jetzt() { return uint32(GameTime::GetGameTime().count()); }

    int32 Opt(char const* name, int32 vorgabe)
    {
        return sConfigMgr->GetOption<int32>(std::string("Verbindlichkeiten.") + name, vorgabe);
    }

    bool LogAn() { return Opt("Log", 1) != 0; }

    // SW-587 Termine (Verbindlichkeiten.Termin.*)
    uint32 TerminMaxTage() { return uint32(std::clamp(Opt("Termin.MaxTage", 3), 0, 14)); }
    uint32 TerminMaxMinuten() { return uint32(std::max(1, Opt("Termin.MaxMinuten", 60))); }
    uint32 TerminWarteMinuten() { return uint32(std::clamp(Opt("Termin.WarteMinuten", 15), 1, 120)); }
    uint32 TerminAbstandMinuten() { return uint32(std::clamp(Opt("Termin.AbstandMinuten", 120), 0, 1440)); }
    uint32 TerminFreihaltenMinuten() { return uint32(std::clamp(Opt("Termin.FreihaltenMinuten", 30), 0, 240)); }

    // Losgehzeit eines Termins: Reisezeit (höchstens Termin.MaxMinuten) + 10 min Puffer vor dem Termin
    uint32 Losgehen(Termin const& t)
    {
        uint32 const reise = std::min(t.minuten, TerminMaxMinuten()) * 60 + 600;
        return t.zeit > reise ? t.zeit - reise : 0;
    }

    std::string Klein(std::string s)
    {
        for (char& c : s)
            c = char(std::tolower(static_cast<unsigned char>(c)));
        // Umlaute (UTF-8) auf Kleinbuchstaben: Ä Ö Ü
        auto ersetze = [&s](char const* gross, char const* klein)
        {
            for (size_t p = s.find(gross); p != std::string::npos; p = s.find(gross, p + 2))
                s.replace(p, 2, klein);
        };
        ersetze("\xC3\x84", "\xC3\xA4");
        ersetze("\xC3\x96", "\xC3\xB6");
        ersetze("\xC3\x9C", "\xC3\xBC");
        return s;
    }

    std::string Trim(std::string const& s)
    {
        size_t a = s.find_first_not_of(" \t,.;:!?");
        if (a == std::string::npos)
            return std::string();
        size_t b = s.find_last_not_of(" \t,.;:!?");
        return s.substr(a, b - a + 1);
    }

    std::string GebietName(uint32 id)
    {
        if (AreaTableEntry const* a = sAreaTableStore.LookupEntry(id))
            return PlayerbotAI::GetLocalizedAreaName(a);
        return std::string();
    }

    // „Brachland, Wegekreuz (52, 30)“
    std::string OrtText(Player* p)
    {
        uint32 const zone = p->GetZoneId();
        uint32 const area = p->GetAreaId();
        std::string text = GebietName(zone);
        std::string const teil = GebietName(area);
        if (!teil.empty() && teil != text)
            text = text.empty() ? teil : text + ", " + teil;
        if (text.empty())
            text = "irgendwo draußen";
        float x = p->GetPositionX(), y = p->GetPositionY();
        float const ox = x, oy = y;
        Map2ZoneCoordinates(x, y, zone);
        if ((x != ox || y != oy) && x >= 0.0f && x <= 100.0f && y >= 0.0f && y <= 100.0f)
        {
            char buf[32];
            std::snprintf(buf, sizeof(buf), " (%d, %d)", int(x + 0.5f), int(y + 0.5f));
            text += buf;
        }
        return text;
    }

    bool Kontinent(uint32 map) { return map == 0 || map == 1 || map == 530 || map == 571; }

    // grobe Reisezeit in Minuten (Luftlinie × 1,35 bei Lauf- bzw. Reittiertempo); anderer Kontinent = 30, unmöglich = 999
    uint32 Minuten(Player* bot, uint32 map, float x, float y)
    {
        if (!bot->GetMap() || bot->GetMap()->Instanceable())
            return 999;
        if (bot->GetMapId() != map)
            return Kontinent(map) && Kontinent(bot->GetMapId()) ? 30 : 999;
        float const d = bot->GetExactDist2d(x, y);
        float tempo = 7.0f;  // Laufen
        if (bot->GetLevel() >= 60)
            tempo = 14.0f;
        else if (bot->GetLevel() >= 30)
            tempo = 11.2f;
        float const sek = d * 1.35f / tempo;
        return std::max<uint32>(1, uint32(std::ceil(sek / 60.0f)));
    }

    std::string MinutenText(uint32 m)
    {
        if (m >= 999)
            return "unerreichbar";
        if (m >= 30)
            return "anderer Kontinent, mindestens 30 Minuten";
        return "etwa " + std::to_string(m) + (m == 1 ? " Minute" : " Minuten");
    }

    bool SpielerImSpiel(Player* p) { return p && p->IsInWorld() && p->GetSession() && !p->GetSession()->PlayerLogout(); }

    // ---------------------------------------------------------------- SW-587 Termine: Zeit
    // Serverzeit (Europe/Berlin, wie die Spieler sie kennen)
    std::tm Lokal(uint32 t)
    {
        std::time_t const tt = std::time_t(t);
        std::tm erg{};
        localtime_r(&tt, &erg);
        return erg;
    }

    uint32 TagNummer(std::tm const& tm) { return uint32((tm.tm_year + 1900) * 10000 + (tm.tm_mon + 1) * 100 + tm.tm_mday); }

    char const* Wochentag(int wd)
    {
        static char const* const namen[] = {"Sonntag", "Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag"};
        return namen[(wd % 7 + 7) % 7];
    }

    std::string Datum(std::tm const& tm)
    {
        char buf[16];
        std::snprintf(buf, sizeof(buf), "%02d.%02d.", tm.tm_mday, tm.tm_mon + 1);
        return buf;
    }

    std::string Uhrzeit(std::tm const& tm)
    {
        char buf[16];
        std::snprintf(buf, sizeof(buf), "%02d:%02d", tm.tm_hour, tm.tm_min);
        return buf;
    }

    // „heute 20:00“, „morgen 20:00“, „übermorgen 20:00“, „Freitag 11.12. 20:00“
    std::string ZeitText(uint32 zeit, uint32 jetzt)
    {
        std::tm const z = Lokal(zeit);
        std::tm j = Lokal(jetzt);
        std::string tag;
        for (int i = 0; i < 3 && tag.empty(); ++i)
        {
            std::tm d = j;
            d.tm_mday += i;
            d.tm_hour = 12;
            d.tm_isdst = -1;
            std::time_t const dt = std::mktime(&d);
            std::tm dl{};
            localtime_r(&dt, &dl);
            if (TagNummer(dl) == TagNummer(z))
                tag = i == 0 ? "heute" : i == 1 ? "morgen" : "übermorgen";
        }
        if (tag.empty())
            tag = std::string(Wochentag(z.tm_wday)) + " " + Datum(z);
        return tag + " " + Uhrzeit(z);
    }

    // Zeitangabe aus dem Kennzeichen: „TT.MM. HH:MM“, „TT.MM.JJJJ HH:MM“, „heute|morgen|übermorgen HH:MM“, „HH:MM“
    // (heute). Liefert 0, wenn nichts Brauchbares drinsteht.
    uint32 ZeitLesen(std::string const& text, uint32 jetzt)
    {
        std::string s;
        for (char c : text)
            s.push_back(char(std::tolower(static_cast<unsigned char>(c))));
        std::tm j = Lokal(jetzt);
        int tagPlus = 0;
        int tag = -1, monat = -1, jahr = -1;
        if (s.find("übermorgen") != std::string::npos || s.find("uebermorgen") != std::string::npos)
            tagPlus = 2;
        else if (s.find("morgen") != std::string::npos)
            tagPlus = 1;

        // Zahlen der Reihe nach einsammeln (Trenner egal)
        std::vector<int> zahl;
        std::vector<char> nach;  // Trennzeichen nach der Zahl
        for (size_t i = 0; i < s.size();)
        {
            if (std::isdigit(static_cast<unsigned char>(s[i])))
            {
                int v = 0;
                size_t k = i;
                while (k < s.size() && std::isdigit(static_cast<unsigned char>(s[k])) && k - i < 4)
                    v = v * 10 + (s[k++] - '0');
                zahl.push_back(v);
                nach.push_back(k < s.size() ? s[k] : ' ');
                i = k;
            }
            else
                ++i;
        }
        int stunde = -1, minute = 0;
        size_t idx = 0;
        // Datum: Zahl gefolgt von '.', dann Monat
        if (zahl.size() >= 3 && nach[0] == '.' && zahl[1] >= 1 && zahl[1] <= 12)
        {
            tag = zahl[0];
            monat = zahl[1];
            idx = 2;
            if (zahl.size() >= 5 && zahl[2] >= 2000)
            {
                jahr = zahl[2];
                idx = 3;
            }
        }
        if (idx < zahl.size())
        {
            stunde = zahl[idx];
            if (idx + 1 < zahl.size() && (nach[idx] == ':' || nach[idx] == '.' || nach[idx] == 'h'))
                minute = zahl[idx + 1];
        }
        if (stunde < 0 || stunde > 23 || minute < 0 || minute > 59)
            return 0;

        std::tm z = j;
        z.tm_sec = 0;
        z.tm_min = minute;
        z.tm_hour = stunde;
        z.tm_isdst = -1;
        if (tag > 0)
        {
            z.tm_mday = tag;
            z.tm_mon = monat - 1;
            if (jahr > 0)
                z.tm_year = jahr - 1900;
            else if (monat - 1 < j.tm_mon)
                z.tm_year = j.tm_year + 1;  // Dezember → Januar
        }
        else
            z.tm_mday += tagPlus;
        std::time_t const erg = std::mktime(&z);
        return erg > 0 ? uint32(erg) : 0;
    }

    // ---------------------------------------------------------------- SW-587 Termine: Dungeons
    struct Dungeon
    {
        std::string name;              // deutsch, wie die Bots ihn nennen
        std::vector<std::string> namen;  // alle Namen zum Erkennen (klein): deutsch, englisch (DBC), Kürzel
        uint32 map = 0;
        uint32 minStufe = 0, maxStufe = 0;
        bool eingang = false;          // Eingang draußen gefunden
        uint32 emap = 0;
        float ex = 0.0f, ey = 0.0f, ez = 0.0f;
    };

    // Die DBC des Servers ist englisch – deutsche Namen und gängige Kürzel (nur ganze Wörter) je Karte
    struct DeutscherName
    {
        uint32 map;
        char const* name;
        char const* kuerzel;  // durch Leerzeichen getrennt
    };
    constexpr DeutscherName DEUTSCH[] = {
        {389, "Flammenschlund", "rfc"},
        {36, "Die Todesminen", ""},
        {43, "Die Höhlen des Wehklagens", "hdw"},
        {33, "Burg Schattenfang", "sfk bsf"},
        {48, "Tiefschwarze Grotte", "bfd"},
        {34, "Das Verlies", "stockades"},
        {90, "Gnomeregan", "gnomer"},
        {47, "Der Kral von Klingenhauer", "rfk"},
        {189, "Das Scharlachrote Kloster", "kloster"},
        {129, "Die Hügel von Klingenhauer", "rfd"},
        {70, "Uldaman", "ulda"},
        {209, "Zul'Farrak", "zf"},
        {349, "Maraudon", "mara"},
        {109, "Der Tempel von Atal'Hakkar", ""},
        {230, "Schwarzfelstiefen", "brd"},
        {229, "Untere Schwarzfelsspitze", "lbrs ubrs"},
        {429, "Düsterbruch", ""},
        {289, "Scholomance", "scholo"},
        {329, "Stratholme", "strat"},
        {543, "Höllenfeuerbollwerk", "bollwerk"},
        {542, "Der Blutkessel", "blutkessel"},
        {547, "Die Sklavenunterkünfte", "sklaven"},
        {546, "Der Tiefensumpf", "tiefensumpf"},
        {557, "Die Managruft", "managruft"},
        {558, "Die Auchenaikrypta", "krypta"},
        {556, "Die Sethekkhallen", "sethekk"},
        {560, "Vorgebirge des Alten Hügellands", "hdz1"},
        {269, "Der Schwarze Morast", "morast"},
        {545, "Die Dampfkammer", "dampfkammer"},
        {540, "Die Zerschmetterten Hallen", ""},
        {555, "Schattenlabyrinth", "laby"},
        {553, "Die Botanika", "bota"},
        {554, "Die Mechanar", "mecha"},
        {552, "Die Arkatraz", "arka"},
        {585, "Terrasse der Magister", "tdm"},
        {574, "Burg Utgarde", ""},
        {575, "Turm Utgarde", ""},
        {576, "Der Nexus", "nexus"},
        {578, "Das Oculus", "oculus"},
        {595, "Das Ausmerzen von Stratholme", "cos"},
        {599, "Hallen des Steins", "hds"},
        {600, "Feste Drak'Tharon", "dtk"},
        {601, "Azjol-Nerub", "azjol"},
        {602, "Hallen der Blitze", "hdb"},
        {604, "Gundrak", "gundrak"},
        {608, "Die Violette Festung", "vf"},
        {619, "Ahn'kahet: Das Alte Königreich", "ahnkahet"},
        {632, "Die Seelenschmiede", "fos"},
        {650, "Prüfung des Champions", "pdc"},
        {658, "Die Grube von Saron", "pos"},
        {668, "Die Hallen der Reflexion", "hor"},
    };

    // normale Dungeons aus LFGDungeons.dbc (Typ 1, Normalmodus) mit Eingang (Areatrigger draußen → Instanz); nur
    // Welt-Thread, einmal aufgebaut
    std::vector<Dungeon> const& Dungeons()
    {
        static std::vector<Dungeon> liste;
        static bool fertig = false;
        if (fertig)
            return liste;
        fertig = true;
        LocaleConstant const loc = sWorld->GetDefaultDbcLocale();
        for (uint32 i = 0; i < sLFGDungeonStore.GetNumRows(); ++i)
        {
            LFGDungeonEntry const* d = sLFGDungeonStore.LookupEntry(i);
            if (!d || d->TypeID != 1 || d->Difficulty != 0)
                continue;
            MapEntry const* m = sMapStore.LookupEntry(d->MapID);
            if (!m || !m->IsDungeon() || m->IsRaid())
                continue;
            if (std::any_of(liste.begin(), liste.end(), [d](Dungeon const& x) { return x.map == d->MapID; }))
                continue;
            char const* n = d->Name[loc];
            if (!n || !*n)
                n = d->Name[0];
            if (!n || !*n)
                continue;
            Dungeon x;
            x.name = n;
            x.namen.push_back(Klein(n));
            for (DeutscherName const& dn : DEUTSCH)
                if (dn.map == d->MapID)
                {
                    x.name = dn.name;
                    x.namen.push_back(Klein(dn.name));
                    std::istringstream k(dn.kuerzel);
                    std::string w;
                    while (k >> w)
                        x.namen.push_back(" " + w + " ");  // Kürzel nur als ganzes Wort
                }
            x.map = d->MapID;
            x.minStufe = d->MinLevel;
            x.maxStufe = d->MaxLevel;
            liste.push_back(x);
        }
        // Eingänge: Areatrigger auf einer offenen Karte, der in die Instanz teleportiert
        for (uint32 trig = 1; trig < 6000; ++trig)
        {
            AreaTriggerTeleport const* tp = sObjectMgr->GetAreaTriggerTeleport(trig);
            if (!tp)
                continue;
            AreaTrigger const* at = sObjectMgr->GetAreaTrigger(trig);
            if (!at)
                continue;
            MapEntry const* von = sMapStore.LookupEntry(at->map);
            if (!von || von->Instanceable())
                continue;
            for (Dungeon& x : liste)
                if (!x.eingang && x.map == tp->target_mapId)
                {
                    x.eingang = true;
                    x.emap = at->map;
                    x.ex = at->x;
                    x.ey = at->y;
                    x.ez = at->z;
                }
        }
        return liste;
    }

    // Dungeons, deren Name in der Nachricht steht: ganzer Name, ein markantes Wort (ab 6 Buchstaben, Wortstamm ohne die
    // letzten zwei – „Wehklagen“ trifft „Wehklagens“) oder ein Kürzel als ganzes Wort („rfc“)
    std::vector<Dungeon> DungeonsIn(std::string const& nachricht)
    {
        static char const* const allgemein[] = {"kloster", "verlies", "höhlen", "hallen", "festung", "tempel", "burg",
                                                "keep", "deeps", "caverns", "chasm", "dungeon", "schwarze",
                                                "untere", "utgarde"};
        std::vector<Dungeon> erg;
        // Satzzeichen zu Leerzeichen, damit Kürzel als ganze Wörter erkannt werden
        std::string msg = " ";
        for (char c : Klein(nachricht))
            msg.push_back(std::ispunct(static_cast<unsigned char>(c)) && c != '\'' ? ' ' : c);
        msg.push_back(' ');
        for (Dungeon const& d : Dungeons())
        {
            bool treffer = false;
            for (std::string const& n : d.namen)
            {
                if (treffer)
                    break;
                if (n.front() == ' ')
                {
                    treffer = msg.find(n) != std::string::npos;
                    continue;
                }
                if (msg.find(n) != std::string::npos)
                {
                    treffer = true;
                    break;
                }
                std::istringstream w(n);
                std::string wort;
                while (!treffer && w >> wort)
                {
                    wort = Trim(wort);
                    if (wort.size() < 6 || std::find(std::begin(allgemein), std::end(allgemein), wort) != std::end(allgemein))
                        continue;
                    if (msg.find(wort.substr(0, std::max<size_t>(6, wort.size() - 2))) != std::string::npos)
                        treffer = true;
                }
            }
            if (treffer && erg.size() < 3)
                erg.push_back(d);
        }
        return erg;
    }

    // warum der Bot diesen Dungeon nicht zusagen kann (leer = passt)
    std::string DungeonHindernis(Player* bot, Dungeon const& d)
    {
        if (!d.eingang)
            return "den Eingang kennst du nicht";
        if (DisableMgr::IsDisabledFor(DISABLE_TYPE_MAP, d.map, nullptr, DUNGEON_DIFFICULTY_NORMAL))
            return "der ist in diesem Kapitel noch verschlossen";
        uint32 const st = bot->GetLevel();
        if (d.minStufe && st < d.minStufe)
            return "dafür bist du noch zu niedrig (ab Stufe " + std::to_string(d.minStufe) + ")";
        if (d.maxStufe && st > d.maxStufe)
            return "da bist du schon drüber hinaus (bis Stufe " + std::to_string(d.maxStufe) + ")";
        return std::string();
    }

    // ---------------------------------------------------------------- SW-587 Termine: Tabelle sw_verbindlichkeit
    std::string Esc(std::string s)
    {
        CharacterDatabase.EscapeString(s);
        return s;
    }

    void DbNeu(uint32 id, uint32 bot, uint32 spieler, uint32 konto, std::string const& botName,
               std::string const& spielerName, uint8 art, std::string const& ort, uint32 map, float x, float y, float z,
               uint32 termin, uint32 minuten, uint32 frist, char const* zustand)
    {
        if (!id)
            return;
        CharacterDatabase.Execute(
            "INSERT INTO sw_verbindlichkeit (id, bot, spieler, konto, bot_name, spieler_name, art, ort, map, x, y, z, "
            "termin, minuten, frist, erstellt, geaendert, zustand) VALUES ({}, {}, {}, {}, '{}', '{}', '{}', '{}', {}, {}, "
            "{}, {}, {}, {}, {}, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), '{}')",
            id, bot, spieler, konto, Esc(botName), Esc(spielerName), ArtName(art), Esc(ort.substr(0, 64)), map, x, y, z,
            termin, minuten, frist, zustand);
    }

    void DbZustand(uint32 id, char const* zustand, std::string const& grund)
    {
        if (!id)
            return;
        CharacterDatabase.Execute(
            "UPDATE sw_verbindlichkeit SET zustand = '{}', grund = '{}', geaendert = UNIX_TIMESTAMP() WHERE id = {}",
            zustand, Esc(grund.substr(0, 64)), id);
    }

    // echter Spieler in der Gruppe des Bots, der nicht „spieler“ ist
    Player* AndererSpielerInGruppe(Player* bot, Player* spieler)
    {
        Group* g = bot->GetGroup();
        if (!g)
            return nullptr;
        for (GroupReference* r = g->GetFirstMember(); r; r = r->next())
            if (Player* m = r->GetSource(); m && m != bot && m != spieler && IsRealPlayer(m))
                return m;
        return nullptr;
    }

    // Termin des Bots mit einem anderen Spieler, der in Kürze ansteht (leer = keiner) – unter g_mx aufrufen
    Termin const* BaldigerTermin(uint32 botGuid, uint32 spielerGuid, uint32 jetzt)
    {
        uint32 const frei = TerminFreihaltenMinuten() * 60;
        for (Termin const& t : g_termine)
            if (t.bot == botGuid && t.spieler != spielerGuid && jetzt + frei >= Losgehen(t))
                return &t;
        return nullptr;
    }

    // warum der Bot gerade nichts zusagen kann (leer = nichts)
    std::string Hindernis(Player* bot, Player* spieler)
    {
        if (!bot->GetMap() || bot->GetMap()->Instanceable())
            return bot->GetMap() && bot->GetMap()->IsBattlegroundOrArena() ? "du bist gerade in einem Schlachtfeld"
                                                                            : "du bist gerade in einer Instanz";
        if (!bot->IsAlive())
            return "du bist gerade tot und musst erst zu deiner Leiche";
        if (spieler->GetMap() && spieler->GetMap()->Instanceable())
            return spieler->GetName() + " ist gerade in einer Instanz – das geht erst danach";
        if (Player* m = AndererSpielerInGruppe(bot, spieler))
            return "du bist schon mit " + m->GetName() + " in einer Gruppe unterwegs";
        if (bot->GetTeamId() != spieler->GetTeamId())
            return "ihr gehört verschiedenen Fraktionen an";
        {
            std::lock_guard<std::mutex> lock(g_mx);
            auto it = g_v.find(bot->GetGUID().GetCounter());
            if (it != g_v.end() && it->second.spieler != spieler->GetGUID().GetCounter())
                return "du bist schon mit " + it->second.spielerName + " verabredet";
            // SW-587: Termin hat Vorrang
            if (Termin const* t = BaldigerTermin(bot->GetGUID().GetCounter(), spieler->GetGUID().GetCounter(), Jetzt()))
                return "du hast " + ZeitText(t->zeit, Jetzt()) + " einen Termin mit " + t->spielerName;
        }
        return std::string();
    }

    // Flugpunkte der Fraktion des Bots, deren Ort oder Gebiet in der Nachricht vorkommt; „Mitte“ = Flugpunkt nahe dem
    // halben Weg zwischen Bot und Spieler
    std::vector<Kandidat> Treffpunkte(Player* bot, Player* spieler, std::string const& nachricht)
    {
        std::vector<Kandidat> erg;
        std::string const msg = Klein(nachricht);
        LocaleConstant const loc = sWorld->GetDefaultDbcLocale();
        uint32 const seite = bot->GetTeamId() == TEAM_ALLIANCE ? 1 : 0;

        auto nutzbar = [seite](TaxiNodesEntry const* n) { return n && n->MountCreatureID[seite] != 0; };
        auto nodeName = [loc](TaxiNodesEntry const* n)
        {
            char const* s = n->name[loc];
            if (!s || !*s)
                s = n->name[0];
            return std::string(s ? s : "");
        };
        auto schonDa = [&erg](std::string const& name)
        {
            return std::any_of(erg.begin(), erg.end(), [&name](Kandidat const& k) { return k.name == name; });
        };

        for (uint32 i = 0; i < sTaxiNodesStore.GetNumRows() && erg.size() < 3; ++i)
        {
            TaxiNodesEntry const* n = sTaxiNodesStore.LookupEntry(i);
            if (!nutzbar(n))
                continue;
            std::string const voll = nodeName(n);
            if (voll.empty())
                continue;
            // „Orgrimmar, Durotar“ → Ort „Orgrimmar“, Gebiet „Durotar“
            size_t const komma = voll.find(',');
            std::string const ort = Trim(komma == std::string::npos ? voll : voll.substr(0, komma));
            std::string const gebiet = komma == std::string::npos ? std::string() : Trim(voll.substr(komma + 1));
            bool treffer = ort.size() >= 4 && msg.find(Klein(ort)) != std::string::npos;
            if (!treffer && gebiet.size() >= 5 && msg.find(Klein(gebiet)) != std::string::npos)
                treffer = true;
            if (!treffer || schonDa(ort))
                continue;
            Kandidat k;
            k.name = ort;
            k.map = n->map_id;
            k.x = n->x;
            k.y = n->y;
            k.z = n->z;
            k.minuten = Minuten(bot, k.map, k.x, k.y);
            erg.push_back(k);
        }

        bool const mitte = msg.find("mitte") != std::string::npos || msg.find("halbe") != std::string::npos ||
                           msg.find("zwischen") != std::string::npos;
        if (mitte && bot->GetMapId() == spieler->GetMapId())
        {
            float const mx = (bot->GetPositionX() + spieler->GetPositionX()) / 2.0f;
            float const my = (bot->GetPositionY() + spieler->GetPositionY()) / 2.0f;
            TaxiNodesEntry const* best = nullptr;
            float bestD = 0.0f;
            for (uint32 i = 0; i < sTaxiNodesStore.GetNumRows(); ++i)
            {
                TaxiNodesEntry const* n = sTaxiNodesStore.LookupEntry(i);
                if (!nutzbar(n) || n->map_id != bot->GetMapId())
                    continue;
                float const d = (n->x - mx) * (n->x - mx) + (n->y - my) * (n->y - my);
                if (!best || d < bestD)
                {
                    best = n;
                    bestD = d;
                }
            }
            if (best)
            {
                std::string const voll = nodeName(best);
                size_t const komma = voll.find(',');
                std::string const ort = Trim(komma == std::string::npos ? voll : voll.substr(0, komma));
                if (!ort.empty() && !schonDa(ort))
                {
                    Kandidat k;
                    k.name = ort;
                    k.map = best->map_id;
                    k.x = best->x;
                    k.y = best->y;
                    k.z = best->z;
                    k.minuten = Minuten(bot, k.map, k.x, k.y);
                    erg.push_back(k);
                }
            }
        }
        return erg;
    }

    // Nachricht kann mit einer Verabredung zu tun haben (sonst bleibt der Prompt schlank)
    bool Passend(std::string const& nachricht)
    {
        static char const* const woerter[] = {
            "komm", "treff", "dungeon", "dungon", "instanz", "ini ", "duell", "1v1", "1 v 1", "1vs1", "pvp",
            "gruppe", "grp", "inv", "einlad", "hilf", "help", "mit dir", "dabei", "bock", "lust", "los", "ja",
            "jo", "ok", "klar", "gern", "warte", "wo bist", "absag", "vergiss", "lass gut", "egal", "hol",
            "mitte", "zwischen", "zeig", "kämpf", "kampf", "quest", "zusammen",
            // SW-587 Termine
            "uhr", "heute", "morgen", "abend", "nachher", "später", "termin", "montag", "dienstag", "mittwoch",
            "donnerstag", "freitag", "samstag", "sonntag", "wochenende"};
        // SW-615: kurze Stichwörter (bis 3 Buchstaben: „ja“, „los“, „hol“, „uhr“ …) nur als ganzes Wort – sonst trafen
        // „Jahre“, „Holz“, „Invasion“ und jede Nachricht zog die Zusage-Regeln in den Prompt
        std::string msg = " ";
        for (char c : Klein(nachricht))
            msg.push_back(std::isalnum(static_cast<unsigned char>(c)) || (static_cast<unsigned char>(c) & 0x80) ? c : ' ');
        msg.push_back(' ');
        for (char const* w : woerter)
        {
            std::string const s(w);
            if (s.size() <= 3 ? msg.find(" " + s + " ") != std::string::npos : msg.find(s) != std::string::npos)
                return true;
        }
        return false;
    }

    // SW-615: Bot und Spieler sind schon zusammen (gleiche Gruppe oder in Rufweite) – dann gibt es nichts zu „kommen“
    bool SchonZusammen(Player* bot, Player* spieler, float* abstand = nullptr)
    {
        float const d = bot->GetMapId() == spieler->GetMapId() ? bot->GetExactDist2d(spieler) : 99999.0f;
        if (abstand)
            *abstand = d;
        Group* g = bot->GetGroup();
        bool const gruppe = g && g->IsMember(spieler->GetGUID());
        return d < ANKUNFT && (gruppe || d < 40.0f);
    }

    void Fluestern(Player* bot, Player* spieler, std::string const& text)
    {
        if (bot && spieler && bot->IsInWorld() && spieler->IsInWorld())
            bot->Whisper(text, LANG_UNIVERSAL, spieler);
    }

    std::string ZuWeitText(Player* bot, uint32 minuten, std::string const& ort)
    {
        std::string s = minuten >= 30 ? "Ehrlich gesagt ist mir das zu weit, das ist ein anderer Kontinent."
                                      : "Ehrlich gesagt ist mir das zu weit (für mich " + MinutenText(minuten) + ").";
        if (!ort.empty())
            s = "Nach " + ort + " ist es mir zu weit (für mich " + MinutenText(minuten) + ").";
        s += " Komm du zu mir: " + OrtText(bot) + " – oder schlag einen Treffpunkt dazwischen vor.";
        return s;
    }

    // Zustand in sw_verbindlichkeit aus der Beschreibung („gehalten …“, „gebrochen …“, „gelöst …“, „versetzt …“)
    char const* ZustandAus(std::string const& wie)
    {
        if (wie.rfind("gehalten", 0) == 0)
            return "gehalten";
        if (wie.rfind("gebrochen", 0) == 0)
            return "gebrochen";
        if (wie.rfind("gelöst", 0) == 0)
            return "abgesagt";
        if (wie.rfind("versetzt", 0) == 0 || wie.rfind("Einladung nicht angenommen", 0) == 0)
            return "versetzt";
        return "verfallen";
    }

    void Ende(Verabredung const& v, char const* wie)
    {
        if (LogAn())
            LOG_INFO("module", "[SW Verbindlichkeiten] {} ↔ {} ({}{}) – {} nach {} min", v.botName, v.spielerName, ArtName(v.art),
                     v.terminZeit ? ", Termin" : "", wie, (Jetzt() - v.start) / 60);
        DbZustand(v.id, ZustandAus(wie), wie);
    }

    // Flüstern im Namen eines Bots – auch wenn er gerade nicht online ist (Erinnerung an einen Termin)
    void FluesternVon(uint32 botGuid, std::string const& botName, Player* an, std::string const& text)
    {
        if (!SpielerImSpiel(an))
            return;
        if (Player* bot = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(botGuid)))
            if (bot->IsInWorld())
            {
                bot->Whisper(text, LANG_UNIVERSAL, an);
                return;
            }
        WorldPacket data;
        ChatHandler::BuildChatPacket(data, CHAT_MSG_WHISPER, LANG_UNIVERSAL, ObjectGuid::Create<HighGuid::Player>(botGuid),
                                     an->GetGUID(), text, 0, botName);
        an->SendDirectMessage(&data);
    }

    // Bot gibt dem Spieler die Führung und folgt ihm (wie AcceptInvitationAction)
    void AlsBegleiter(Player* bot, Player* spieler)
    {
        Group* g = bot->GetGroup();
        if (!g || !g->IsMember(spieler->GetGUID()))
            return;
        if (g->GetLeaderGUID() == bot->GetGUID())
        {
            g->ChangeLeader(spieler->GetGUID());
            g->SendUpdate();
        }
        PlayerbotAI* ai = GET_PLAYERBOT_AI(bot);
        if (!ai)
            return;
        if (sRandomPlayerbotMgr.IsRandomBot(bot))
            ai->SetMaster(spieler);
        ai->ResetStrategies();
        ai->ChangeStrategy("+follow,-lfg,-bg", BOT_STATE_NON_COMBAT);
        ai->Reset();
    }

    // ein Schritt für eine Verabredung; false = beendet (austragen)
    bool Schritt(Verabredung& v, uint32 jetzt)
    {
        Player* bot = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(v.bot));
        if (!bot || !bot->IsInWorld())
        {
            Ende(v, "Bot nicht mehr da");
            return false;
        }
        Player* spieler = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(v.spieler));
        if (!SpielerImSpiel(spieler))
        {
            // SW-587: Termin an einem festen Ort – der Bot geht trotzdem hin und wartet
            if (v.terminZeit && v.ortFest && SwVerbindlichkeit::An() &&
                SwSchalter::GiltKonto(SwVerbindlichkeit::SCHALTER, v.konto))
            {
                if (jetzt > v.frist)
                {
                    Ende(v, "versetzt (Spieler nicht gekommen)");
                    std::lock_guard<std::mutex> lock(g_mx);
                    ++g_versetzt;
                    return false;
                }
                bool const amOrt = bot->GetMapId() == v.map && bot->GetExactDist2d(v.x, v.y) < ANKUNFT;
                if (amOrt || bot->IsInFlight() || bot->GetTransport() || bot->IsInCombat() || !bot->IsAlive())
                {
                    if (amOrt)
                        SwSchiff::ReiseAbbrechen(bot);
                    return true;
                }
                if (jetzt >= v.naechstePlanung && !SwSchiff::Unterwegs(bot))
                {
                    v.naechstePlanung = jetzt + 30;
                    SwSchiff::Reisen(bot, v.map, v.x, v.y, v.z, "Verabredung", true);
                }
                return true;
            }
            Ende(v, "Spieler nicht mehr online");
            SwSchiff::ReiseAbbrechen(bot);
            return false;
        }

        // Schalter „verbindlichkeiten“ gilt für diesen Spieler nicht mehr (aus/Notbremse): still beenden
        if (!SwVerbindlichkeit::Gilt(spieler))
        {
            Ende(v, "Schalter aus");
            SwSchiff::ReiseAbbrechen(bot);
            return false;
        }

        // SW-587: am Treffpunkt gewartet, der Spieler kam nicht
        if (jetzt > v.frist && v.ortFest && v.phase == PH_ANREISE && bot->GetMapId() == v.map &&
            bot->GetExactDist2d(v.x, v.y) < ANKUNFT)
        {
            Fluestern(bot, spieler, "Ich hab in " + v.ort + " auf dich gewartet – vielleicht ein andermal.");
            Ende(v, "versetzt (am Treffpunkt gewartet)");
            std::lock_guard<std::mutex> lock(g_mx);
            ++g_versetzt;
            return false;
        }

        // Frist verpasst: ehrlich absagen
        if (jetzt > v.frist)
        {
            Fluestern(bot, spieler,
                      "Tut mir leid, ich schaff es nicht rechtzeitig – ich hänge in " + OrtText(bot) +
                          " fest. Komm du zu mir, wenn du magst.");
            Ende(v, "gebrochen (Frist)");
            std::lock_guard<std::mutex> lock(g_mx);
            ++g_gebrochen;
            return false;
        }

        // schon zusammen in einer Gruppe?
        Group* g = bot->GetGroup();
        bool const zusammen = g && g->IsMember(spieler->GetGUID());

        if (v.phase == PH_ANREISE || v.phase == PH_EINLADEN)
        {
            if (zusammen)
            {
                AlsBegleiter(bot, spieler);
                if (v.art == ART_DUELL)
                {
                    v.phase = PH_DUELL;
                    v.frist = std::max(v.frist, jetzt + 600);
                    return true;
                }
                Ende(v, "gehalten (in der Gruppe)");
                std::lock_guard<std::mutex> lock(g_mx);
                ++g_gehalten;
                return false;
            }
        }

        if (v.phase == PH_ANREISE)
        {
            // Ziel: Treffpunkt oder der Spieler selbst
            uint32 zmap = v.ortFest ? v.map : spieler->GetMapId();
            float zx = v.ortFest ? v.x : spieler->GetPositionX();
            float zy = v.ortFest ? v.y : spieler->GetPositionY();
            float zz = v.ortFest ? v.z : spieler->GetPositionZ();

            bool const spielerDa = bot->GetMapId() == spieler->GetMapId() && bot->GetExactDist2d(spieler) < ANKUNFT;
            bool const amOrt = bot->GetMapId() == zmap && bot->GetExactDist2d(zx, zy) < ANKUNFT;
            if (spielerDa || (!v.ortFest && amOrt))
            {
                SwSchiff::ReiseAbbrechen(bot);
                v.phase = PH_EINLADEN;
                v.frist = std::max(v.frist, jetzt + 240);
                if (LogAn())
                    LOG_INFO("module", "[SW Verbindlichkeiten] {} ist bei {} angekommen ({} min)", v.botName, v.spielerName,
                             (jetzt - v.start) / 60);
                return true;
            }
            if (amOrt)
            {
                // am Treffpunkt: warten (einmal Bescheid geben)
                if (!v.gemeldet)
                {
                    v.gemeldet = jetzt;
                    Fluestern(bot, spieler, "Ich bin in " + v.ort + " und warte auf dich.");
                }
                return true;
            }
            // Spieler in einer Instanz oder im Flug: abwarten, nicht dorthin planen
            if (!v.ortFest && (spieler->GetMap()->Instanceable() || spieler->IsInFlight()))
                return true;
            if (bot->IsInFlight() || bot->GetTransport() || bot->IsInCombat() || !bot->IsAlive())
                return true;

            bool const unterwegs = SwSchiff::Unterwegs(bot);
            bool const zielGewandert = !v.ortFest && (v.planMap != zmap || std::hypot(v.planX - zx, v.planY - zy) > 250.0f);
            if (jetzt < v.naechstePlanung || (unterwegs && !zielGewandert))
                return true;
            v.naechstePlanung = jetzt + 30;
            if (SwSchiff::Reisen(bot, zmap, zx, zy, zz, "Verabredung", true))
            {
                v.planMap = zmap;
                v.planX = zx;
                v.planY = zy;
                v.wegFehler = 0;
                return true;
            }
            // kein Navi-Weg (kurze Strecke unter Reisen.MinDistanz, Händler der Handelsgilden, kein Netz): gleich in die
            // Gruppe – das Folgen bringt ihn dann hin
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} – kein Navi-Weg zu {} ({:.0f} yd), lädt gleich ein", v.botName,
                         v.spielerName, bot->GetMapId() == zmap ? bot->GetExactDist2d(zx, zy) : -1.0f);
            v.phase = PH_EINLADEN;
            v.frist = std::max(v.frist, jetzt + 240);
            return true;
        }

        if (v.phase == PH_EINLADEN)
        {
            if (v.eingeladen && jetzt - v.eingeladen > 180)
            {
                Fluestern(bot, spieler, v.bitte ? "Ich hab hier auf deine Einladung gewartet – vielleicht ein andermal."
                                                : "Na gut, dann ein andermal.");
                Ende(v, "Einladung nicht angenommen");
                return false;
            }
            if (!v.eingeladen)
            {
                v.eingeladen = jetzt;
                Group* sg = spieler->GetGroup();
                bool const nah = bot->GetMapId() == spieler->GetMapId() && bot->GetExactDist2d(spieler) < ANKUNFT;
                if (!sg && EinladungSchicken(bot, spieler))
                {
                    // Bot hat seine Bot-Gruppe verlassen und den Spieler eingeladen – die Einladung liegt beim Spieler
                    v.bitte = false;
                    Fluestern(bot, spieler,
                              !nah ? "Ich hab dir eine Gruppeneinladung geschickt – nimm an, dann komme ich zu dir."
                              : v.art == ART_DUELL ? "Da bin ich! Nimm die Gruppeneinladung an, dann legen wir los."
                                                   : "Da bin ich! Ich hab dir eine Gruppeneinladung geschickt.");
                }
                else if (!sg)
                {
                    // SW-586: Einladung kam nicht an – ehrlich sagen und um seine Einladung bitten (Annahme über Erwartet)
                    v.bitte = true;
                    Fluestern(bot, spieler,
                              nah ? "Da bin ich! Meine Einladung kommt bei dir irgendwie nicht an – lad du mich bitte in die "
                                    "Gruppe ein, ich nehme sofort an."
                                  : "Meine Einladung kommt bei dir nicht an – lad du mich in die Gruppe ein, dann komme ich zu dir.");
                    if (LogAn())
                        LOG_INFO("module", "[SW Verbindlichkeiten] {} – Einladung an {} kam nicht an{}", v.botName,
                                 v.spielerName, spieler->IsGameMaster() ? " (GM-Modus)" : "");
                }
                else
                {
                    if (bot->GetGroup())
                        bot->RemoveFromGroup();
                    Fluestern(bot, spieler, nah ? "Da bin ich! Lad mich in deine Gruppe ein."
                                                : "Lad mich in deine Gruppe ein, dann komme ich zu dir.");
                }
                if (LogAn())
                    LOG_INFO("module", "[SW Verbindlichkeiten] {} {} {} ein", v.botName,
                             spieler->GetGroup() || v.bitte ? "bittet" : "lädt", v.spielerName);
                return true;
            }
            if (!v.erinnert && jetzt - v.eingeladen > 75)
            {
                v.erinnert = true;
                bool liegt = spieler->GetGroupInvite() && spieler->GetGroupInvite()->GetLeaderGUID() == bot->GetGUID();
                if (!spieler->GetGroup() && !liegt && !v.bitte)
                {
                    liegt = EinladungSchicken(bot, spieler);  // noch einmal versuchen
                    v.bitte = !liegt;
                }
                Fluestern(bot, spieler,
                          spieler->GetGroup() || v.bitte ? "Ich steh hier – lad mich in die Gruppe ein, wenn du so weit bist."
                                                         : "Die Gruppeneinladung steht noch!");
            }
            return true;
        }

        if (v.phase == PH_DUELL)
        {
            if (bot->duel)
            {
                v.duellLief = true;
                return true;
            }
            if (v.duellLief)
            {
                Ende(v, "gehalten (Duell ausgetragen)");
                std::lock_guard<std::mutex> lock(g_mx);
                ++g_gehalten;
                return false;
            }
            if (v.gefordert)
            {
                if (jetzt - v.gefordert > 90)
                {
                    Ende(v, "gehalten (Duell gefordert, nicht angenommen)");
                    std::lock_guard<std::mutex> lock(g_mx);
                    ++g_gehalten;
                    return false;
                }
                return true;
            }
            if (spieler->duel || bot->IsInCombat() || spieler->IsInCombat() || !bot->IsAlive() || !spieler->IsAlive() ||
                !bot->IsWithinDistInMap(spieler, 25.0f))
                return true;
            bot->SetSelection(spieler->GetGUID());
            bot->CastSpell(spieler, ZAUBER_DUELL, false);
            v.gefordert = jetzt;
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} fordert {} zum Duell", v.botName, v.spielerName);
            return true;
        }
        return false;
    }

    // SW-587: Termine – rechtzeitig einloggen, erinnern, zur Losgehzeit in eine laufende Verabredung verwandeln
    void TermineTakt(uint32 jetzt)
    {
        static uint32 naechster = 0;
        if (jetzt < naechster)
            return;
        naechster = jetzt + 15;

        std::vector<Termin> liste;
        {
            std::lock_guard<std::mutex> lock(g_mx);
            liste = g_termine;
        }
        uint32 const warte = TerminWarteMinuten() * 60;
        for (Termin& t : liste)
        {
            // 0 = behalten, 1 = gelöst (aus der Liste)
            bool weg = false;
            Player* sp = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(t.spieler));
            if (!SpielerImSpiel(sp))
                sp = nullptr;
            Player* bot = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(t.bot));
            if (bot && !bot->IsInWorld())
                bot = nullptr;
            uint32 const los = Losgehen(t);

            if (!SwSchalter::GiltKonto(SwVerbindlichkeit::SCHALTER, t.konto))
            {
                DbZustand(t.id, "verfallen", "Schalter aus");
                weg = true;
            }
            else if (jetzt > t.zeit + warte)
            {
                // nie losgegangen: Spieler nicht da → versetzt; Bot nicht da/verhindert → gebrochen
                if (!sp)
                {
                    DbZustand(t.id, "versetzt", "Spieler nicht online");
                    std::lock_guard<std::mutex> lock(g_mx);
                    ++g_versetzt;
                }
                else
                {
                    FluesternVon(t.bot, t.botName, sp,
                                 "Tut mir leid, ich hab es zu unserem Termin nicht geschafft. Ein andermal?");
                    DbZustand(t.id, "gebrochen", "nicht losgekommen");
                    std::lock_guard<std::mutex> lock(g_mx);
                    ++g_gebrochen;
                }
                if (LogAn())
                    LOG_INFO("module", "[SW Verbindlichkeiten] Termin {} ↔ {} {} verstrichen ({})", t.botName, t.spielerName,
                             ZeitText(t.zeit, jetzt), sp ? "Bot kam nicht los" : "Spieler nicht online");
                weg = true;
            }
            else
            {
                // rechtzeitig einloggen und online halten (bis Termin + Wartezeit + Gruppe)
                if (!t.eingeloggt && jetzt + 300 >= los)
                {
                    t.eingeloggt = true;
                    sRandomPlayerbotMgr.SwKeepOnline(t.bot, std::max<uint32>(t.zeit + warte + 1800 - jetzt, 600),
                                                      "Termin");
                }
                // Erinnerung 10 min vorher
                if (!t.erinnert && sp && jetzt + 600 >= t.zeit)
                {
                    t.erinnert = true;
                    FluesternVon(t.bot, t.botName, sp,
                                 "Denk an unseren Termin um " + Uhrzeit(Lokal(t.zeit)) +
                                     (t.ort.empty() ? std::string(" – ich komme zu dir.") : " in " + t.ort + "."));
                }
                // losgehen
                if (jetzt >= los && bot && (OrtFest(t.art) || sp))
                {
                    uint32 const bg = t.bot;
                    bool belegt = false;
                    {
                        std::lock_guard<std::mutex> lock(g_mx);
                        auto it = g_v.find(bg);
                        belegt = it != g_v.end() && it->second.spieler != t.spieler;
                    }
                    bool const fest = !bot->GetMap() || bot->GetMap()->Instanceable() || belegt;
                    if (fest)
                    {
                        // hängt noch fest: bis zum Termin abwarten, dann ehrlich absagen
                        if (jetzt >= t.zeit)
                        {
                            if (sp)
                                FluesternVon(t.bot, t.botName, sp,
                                             "Tut mir leid, ich hänge noch in " + OrtText(bot) +
                                                 " fest und schaffe unseren Termin nicht.");
                            DbZustand(t.id, "gebrochen", belegt ? "mit jemand anderem unterwegs" : "in Instanz/Schlachtfeld");
                            std::lock_guard<std::mutex> lock(g_mx);
                            ++g_gebrochen;
                            weg = true;
                        }
                    }
                    else
                    {
                        Verabredung v;
                        v.id = t.id;
                        v.bot = t.bot;
                        v.spieler = t.spieler;
                        v.konto = t.konto;
                        v.botName = t.botName;
                        v.spielerName = t.spielerName;
                        v.art = t.art;
                        v.ortFest = OrtFest(t.art);
                        v.ort = t.ort;
                        v.map = t.map;
                        v.x = t.x;
                        v.y = t.y;
                        v.z = t.z;
                        v.minuten = Minuten(bot, v.ortFest ? t.map : sp->GetMapId(), v.ortFest ? t.x : sp->GetPositionX(),
                                            v.ortFest ? t.y : sp->GetPositionY());
                        v.start = jetzt;
                        v.terminZeit = t.zeit;
                        v.frist = std::max(t.zeit + warte, jetzt + std::min<uint32>(v.minuten, 60) * 120 + 300);
                        {
                            std::lock_guard<std::mutex> lock(g_mx);
                            g_v[bg] = v;
                        }
                        DbZustand(t.id, "unterwegs", "losgegangen");
                        if (sp)
                            FluesternVon(t.bot, t.botName, sp,
                                         v.ortFest ? "Ich mach mich jetzt auf den Weg nach " + v.ort + "."
                                                   : std::string("Ich mach mich jetzt auf den Weg zu dir."));
                        if (LogAn())
                            LOG_INFO("module", "[SW Verbindlichkeiten] Termin {} ↔ {} ({}{}{}, {}): losgegangen, ~{} min",
                                     t.botName, t.spielerName, ArtName(t.art), t.ort.empty() ? "" : " ", t.ort,
                                     ZeitText(t.zeit, jetzt), v.minuten);
                        weg = true;
                    }
                }
            }

            std::lock_guard<std::mutex> lock(g_mx);
            auto it = std::find_if(g_termine.begin(), g_termine.end(), [&t](Termin const& x) { return x.id == t.id; });
            if (it == g_termine.end())
                continue;  // inzwischen abgesagt
            if (weg)
                g_termine.erase(it);
            else
            {
                uint32 const tag = it->erinnertTag;  // Login-Erinnerung kann parallel gesetzt worden sein
                *it = t;
                it->erinnertTag = std::max(tag, t.erinnertTag);
            }
        }
    }

    // SW-587: Tabelle anlegen und offene Verbindlichkeiten laden (Start)
    void Laden()
    {
        CharacterDatabase.DirectExecute(
            "CREATE TABLE IF NOT EXISTS sw_verbindlichkeit ("
            "id INT UNSIGNED NOT NULL PRIMARY KEY, "
            "bot INT UNSIGNED NOT NULL, spieler INT UNSIGNED NOT NULL, konto INT UNSIGNED NOT NULL DEFAULT 0, "
            "bot_name VARCHAR(12) NOT NULL DEFAULT '', spieler_name VARCHAR(12) NOT NULL DEFAULT '', "
            "art VARCHAR(12) NOT NULL DEFAULT '', ort VARCHAR(64) NOT NULL DEFAULT '', "
            "map SMALLINT UNSIGNED NOT NULL DEFAULT 0, x FLOAT NOT NULL DEFAULT 0, y FLOAT NOT NULL DEFAULT 0, "
            "z FLOAT NOT NULL DEFAULT 0, "
            "termin INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Unix-Zeit des Termins, bei sofortigen Zusagen die Zusage', "
            "minuten SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Reisezeit bei der Zusage', "
            "frist INT UNSIGNED NOT NULL DEFAULT 0, "
            "erstellt INT UNSIGNED NOT NULL DEFAULT 0, geaendert INT UNSIGNED NOT NULL DEFAULT 0, "
            "zustand VARCHAR(12) NOT NULL DEFAULT 'offen' COMMENT 'offen unterwegs gehalten gebrochen versetzt abgesagt verfallen', "
            "grund VARCHAR(64) NOT NULL DEFAULT '', "
            "KEY zustand (zustand), KEY bot (bot), KEY spieler (spieler)"
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT 'SW-585 Bots Verbindlichkeiten (mod-sw-verbindlichkeiten)'");

        uint32 const jetzt = Jetzt();
        uint32 const warte = TerminWarteMinuten() * 60;
        uint32 naechste = 1;
        if (QueryResult r = CharacterDatabase.Query("SELECT MAX(id) FROM sw_verbindlichkeit"))
            naechste = (*r)[0].Get<uint32>() + 1;

        // Abgelaufenes schließen, der Rest wird wieder zum Termin (auch eine unterbrochene sofortige Zusage)
        CharacterDatabase.DirectExecute(
            "UPDATE sw_verbindlichkeit SET zustand = 'verfallen', grund = 'Neustart', geaendert = UNIX_TIMESTAMP() "
            "WHERE zustand IN ('offen', 'unterwegs') AND GREATEST(frist, termin + {}) < {}",
            warte, jetzt);
        std::vector<Termin> neu;
        if (QueryResult r = CharacterDatabase.Query(
                "SELECT id, bot, spieler, konto, bot_name, spieler_name, art, ort, map, x, y, z, termin, minuten "
                "FROM sw_verbindlichkeit WHERE zustand IN ('offen', 'unterwegs') ORDER BY termin"))
        {
            do
            {
                Field* f = r->Fetch();
                Termin t;
                t.id = f[0].Get<uint32>();
                t.bot = f[1].Get<uint32>();
                t.spieler = f[2].Get<uint32>();
                t.konto = f[3].Get<uint32>();
                t.botName = f[4].Get<std::string>();
                t.spielerName = f[5].Get<std::string>();
                std::string const art = f[6].Get<std::string>();
                for (uint8 a = ART_KOMMEN; a <= ART_DUNGEON; ++a)
                    if (art == ArtName(a))
                        t.art = a;
                t.ort = f[7].Get<std::string>();
                t.map = f[8].Get<uint32>();
                t.x = f[9].Get<float>();
                t.y = f[10].Get<float>();
                t.z = f[11].Get<float>();
                t.zeit = std::max(f[12].Get<uint32>(), jetzt);
                t.minuten = f[13].Get<uint32>();
                if (t.art != ART_KEINE)
                    neu.push_back(t);
            } while (r->NextRow());
        }
        {
            std::lock_guard<std::mutex> lock(g_mx);
            g_termine = neu;
            g_naechsteId = naechste;
            g_geladen = true;
        }
        LOG_INFO("server.loading", ">> [SW Verbindlichkeiten] {} offene Verbindlichkeiten geladen", neu.size());
    }

    void Takt()
    {
        static uint32 naechster = 0;
        uint32 const jetzt = Jetzt();
        if (jetzt < naechster)
            return;
        naechster = jetzt + 2;

        if (!g_naechsterBericht)
            g_naechsterBericht = jetzt + 3600;
        if (jetzt >= g_naechsterBericht)
        {
            g_naechsterBericht = jetzt + 3600;
            std::lock_guard<std::mutex> lock(g_mx);
            if (g_zugesagt || g_zuWeit || g_verhindert || g_versetzt || g_termin)
                LOG_INFO("module",
                         "[SW Verbindlichkeiten] Stunde – {} zugesagt ({} Termine), {} gehalten, {} gebrochen, {} versetzt, "
                         "{} gelöst, {} zu weit abgesagt, {} verhindert, {} laufen, {} Termine offen",
                         g_zugesagt, g_termin, g_gehalten, g_gebrochen, g_versetzt, g_geloest, g_zuWeit, g_verhindert,
                         g_v.size(), g_termine.size());
            g_zugesagt = g_gehalten = g_gebrochen = g_geloest = g_zuWeit = g_verhindert = g_versetzt = g_termin = 0;
        }

        bool termine = false;
        {
            std::lock_guard<std::mutex> lock(g_mx);
            termine = !g_termine.empty();
        }
        if (termine)
            TermineTakt(jetzt);

        std::vector<Verabredung> liste;
        {
            std::lock_guard<std::mutex> lock(g_mx);
            if (g_v.empty())
                return;
            liste.reserve(g_v.size());
            for (auto const& [guid, v] : g_v)
                liste.push_back(v);
        }
        for (Verabredung& v : liste)
        {
            bool const weiter = Schritt(v, jetzt);
            std::lock_guard<std::mutex> lock(g_mx);
            auto it = g_v.find(v.bot);
            if (it == g_v.end() || it->second.start != v.start)
                continue;  // inzwischen gelöst oder ersetzt
            if (weiter)
                it->second = v;
            else
                g_v.erase(it);
        }
    }

    class SwVerbindlichkeitWorldScript : public WorldScript
    {
    public:
        SwVerbindlichkeitWorldScript()
            : WorldScript("SwVerbindlichkeitWorldScript", {WORLDHOOK_ON_UPDATE, WORLDHOOK_ON_STARTUP})
        {
        }

        void OnStartup() override { Laden(); }

        void OnUpdate(uint32 /*diff*/) override
        {
            if (SwVerbindlichkeit::An())
                Takt();
            else
            {
                // Enable = 0 zur Laufzeit: laufende Verbindlichkeiten fallen weg, der Wille arbeitet wieder
                std::lock_guard<std::mutex> lock(g_mx);
                g_v.clear();
                g_lage.clear();
            }
        }
    };

    class SwVerbindlichkeitPlayerScript : public PlayerScript
    {
    public:
        SwVerbindlichkeitPlayerScript()
            : PlayerScript("SwVerbindlichkeitPlayerScript", {PLAYERHOOK_ON_LOGOUT, PLAYERHOOK_ON_LOGIN})
        {
        }

        // SW-587: Erinnerung beim Einloggen am Termintag
        void OnPlayerLogin(Player* player) override
        {
            if (!SwVerbindlichkeit::Gilt(player))
                return;
            uint32 const jetzt = Jetzt();
            uint32 const heute = TagNummer(Lokal(jetzt));
            uint32 const sg = player->GetGUID().GetCounter();
            std::vector<Termin> erinnern;
            {
                std::lock_guard<std::mutex> lock(g_mx);
                for (Termin& t : g_termine)
                    if (t.spieler == sg && t.zeit > jetzt && TagNummer(Lokal(t.zeit)) == heute && t.erinnertTag != heute)
                    {
                        t.erinnertTag = heute;
                        erinnern.push_back(t);
                    }
            }
            for (Termin const& t : erinnern)
                FluesternVon(t.bot, t.botName, player,
                             "Nicht vergessen: heute um " + Uhrzeit(Lokal(t.zeit)) +
                                 (t.ort.empty() ? std::string(", da komme ich zu dir.") : " in " + t.ort + ". Ich bin da!"));
        }

        void OnPlayerLogout(Player* player) override
        {
            uint32 const guid = player->GetGUID().GetCounter();
            std::lock_guard<std::mutex> lock(g_mx);
            g_v.erase(guid);
            g_lage.erase(guid);
        }
    };
}

namespace SwVerbindlichkeit
{
    using Entscheidung = SwVerbindlichkeitHaken::Entscheidung;

    bool An() { return Opt("Enable", 1) != 0; }

    bool Gilt(Player const* spieler) { return An() && spieler && SwSchalter::Gilt(SCHALTER, spieler); }

    std::string Lage(Player* bot, Player* spieler, std::string const& nachricht, bool direkt)
    {
        if (!bot || !spieler || bot == spieler || !Gilt(spieler) || !IsRealPlayer(spieler) || IsRealPlayer(bot))
            return std::string();
        if (!sRandomPlayerbotMgr.IsRandomBot(bot))
            return std::string();
        uint32 const bg = bot->GetGUID().GetCounter();
        bool verabredet = false;
        std::string mitWem;
        uint8 art = 0;
        Verabredung stand;  // SW-586: Stand der laufenden Verabredung für die Lage
        {
            std::lock_guard<std::mutex> lock(g_mx);
            auto it = g_v.find(bg);
            if (it != g_v.end())
            {
                verabredet = true;
                mitWem = it->second.spielerName;
                art = it->second.art;
                stand = it->second;
            }
        }
        // SW-587: Termine dieses Bots
        uint32 const jetzt = Jetzt();
        std::vector<Termin> termine;
        {
            std::lock_guard<std::mutex> lock(g_mx);
            for (Termin const& t : g_termine)
                if (t.bot == bg)
                    termine.push_back(t);
        }
        bool const terminMitIhm = std::any_of(termine.begin(), termine.end(), [spieler](Termin const& t)
                                              { return t.spieler == spieler->GetGUID().GetCounter(); });
        // SW-615: auch beim Flüstern (direkt) nur mit Anlass – sonst bot die KI zu jedem Thema ungefragt etwas an
        (void)direkt;
        if (!verabredet && !terminMitIhm && !Passend(nachricht))
            return std::string();

        std::string const sn = spieler->GetName();
        uint32 const maxMin = uint32(std::max(1, Opt("MaxMinuten", 15)));
        std::ostringstream s;
        s << "\n[Verabredungen – wichtig, das Zeichen am Ende sieht niemand]\n";
        s << "Was du wirklich tun kannst: zu " << sn << " kommen und in die Gruppe gehen, dich an einem Ort treffen, "
             "ein Duell (1v1) austragen, bei einer Quest oder einem Dungeon helfen. Alles andere versprichst du nicht "
             "(kein Handel per Chat, kein Gold verschenken, nichts herbeizaubern, kein Teleport).\n";
        s << "Deine Lage: du bist in " << OrtText(bot) << ".";
        std::string const absicht = SwWille::AbsichtVon(bg);
        if (!absicht.empty())
            s << " Gerade: " << absicht << ".";
        s << "\n";
        {
            // SW-587: Datum und Uhrzeit, damit die KI „morgen 20 Uhr“ in ein festes Datum umsetzen kann
            std::tm const j = Lokal(jetzt);
            std::tm const m = Lokal(jetzt + 86400);
            std::tm const u = Lokal(jetzt + 2 * 86400);
            s << "Jetzt ist " << Wochentag(j.tm_wday) << ", " << Datum(j) << ", " << Uhrzeit(j) << " Uhr (morgen = "
              << Wochentag(m.tm_wday) << " " << Datum(m) << ", übermorgen = " << Wochentag(u.tm_wday) << " " << Datum(u)
              << ").\n";
        }
        if (!termine.empty())
        {
            s << "Deine Termine: ";
            for (size_t i = 0; i < termine.size(); ++i)
                s << (i ? "; " : "") << ZeitText(termine[i].zeit, jetzt) << " mit " << termine[i].spielerName
                  << (termine[i].ort.empty() ? std::string(" (du kommst zu ihm)") : " in " + termine[i].ort);
            s << ". Daran hältst du dich.\n";
        }

        uint32 const zumSpieler = spieler->GetMap() && !spieler->GetMap()->Instanceable()
                                      ? Minuten(bot, spieler->GetMapId(), spieler->GetPositionX(), spieler->GetPositionY())
                                      : 999;
        float abstand = 0.0f;
        bool const zusammen = SchonZusammen(bot, spieler, &abstand);
        bool const gruppe = bot->GetGroup() && bot->GetGroup()->IsMember(spieler->GetGUID());
        if (zusammen)
            // SW-615: sonst schrieb die KI „bin gleich bei dir“, obwohl sie daneben stand
            s << (gruppe ? "Du bist schon mit " + sn + " in einer Gruppe, und " : std::string()) << sn << " steht gerade "
              << uint32(abstand) << " Meter neben dir. Du musst nicht kommen und sagst auch nicht, dass du gleich kommst – "
              << "du bist schon da.\n";
        else if (spieler->GetMap() && !spieler->GetMap()->Instanceable())
            s << (gruppe ? "Du bist mit " + sn + " in einer Gruppe, aber nicht am selben Ort. " : std::string()) << sn
              << " ist in " << OrtText(spieler) << ". Zu " << sn << " zu reisen dauert für dich " << MinutenText(zumSpieler)
              << ".\n";

        std::string const hindernis = Hindernis(bot, spieler);
        if (!hindernis.empty() && !(verabredet && mitWem == sn))
            s << "Gerade unmöglich: " << hindernis << ". Sag ab und nenne den Grund.\n";

        std::vector<Kandidat> kand = Treffpunkte(bot, spieler, nachricht);
        if (!kand.empty())
        {
            s << "Genannte Treffpunkte (Reisezeit für dich): ";
            for (size_t i = 0; i < kand.size(); ++i)
                s << (i ? ", " : "") << kand[i].name << " (" << MinutenText(kand[i].minuten)
                  << (kand[i].minuten > maxMin ? " – zu weit" : "") << ")";
            s << ".\n";
            std::lock_guard<std::mutex> lock(g_mx);
            LageCache& c = g_lage[bg];
            c.spieler = spieler->GetGUID().GetCounter();
            c.zeit = Jetzt();
            c.kandidaten = kand;
        }

        // SW-587: genannte Dungeons mit Urteil
        std::vector<Dungeon> dung = DungeonsIn(nachricht);
        if (!dung.empty())
        {
            s << "Genannte Dungeons: ";
            std::vector<std::string> namen;
            for (size_t i = 0; i < dung.size(); ++i)
            {
                std::string const h = DungeonHindernis(bot, dung[i]);
                s << (i ? ", " : "") << dung[i].name;
                if (h.empty())
                {
                    uint32 const min = Minuten(bot, dung[i].emap, dung[i].ex, dung[i].ey);
                    s << " (passt zu dir, Eingang für dich " << MinutenText(min) << " entfernt)";
                }
                else
                    s << " (geht nicht: " << h << ")";
                namen.push_back(dung[i].name);
            }
            s << ".\n";
            std::lock_guard<std::mutex> lock(g_mx);
            LageCache& c = g_lage[bg];
            c.spieler = spieler->GetGUID().GetCounter();
            c.zeit = jetzt;
            c.dungeons = namen;
        }

        if (verabredet && mitWem == sn)
        {
            s << "Du bist mit " << sn << " schon verabredet (" << ArtName(art)
              << ") und bist dabei, dein Wort zu halten. Bläst " << sn << " es ab, hänge [absage] an.\n";
            // SW-586: wo die Verabredung gerade steht – sonst rät die KI (z. B. „Einladung in die Gilde?“)
            s << "Stand: ";
            if (stand.phase == PH_ANREISE)
                s << (stand.ortFest ? "du bist auf dem Weg nach " + stand.ort + " (oder wartest dort)"
                                    : "du bist auf dem Weg zu " + sn);
            else if (stand.phase == PH_EINLADEN && stand.bitte)
                s << "du bist bei " << sn << ", deine Gruppeneinladung kam bei " << sn
                  << " nicht an. Du hast gebeten, dass " << sn << " dich in die Gruppe einlädt – du nimmst sofort an";
            else if (stand.phase == PH_EINLADEN && stand.eingeladen)
                s << "du bist bei " << sn << " und hast eine Gruppeneinladung geschickt, die auf Annahme wartet. Kommt "
                  << "sie nicht an, soll " << sn << " dich einladen – du nimmst an";
            else if (stand.phase == PH_DUELL)
                s << "ihr seid in einer Gruppe, gleich kommt das Duell";
            else
                s << "du bist gleich da";
            s << ".\n";
        }
        else if (verabredet)
            s << "Du bist schon mit " << mitWem << " verabredet – dafür sagst du " << sn << " ab.\n";

        s << "Regel: Mehr als " << maxMin
          << " Minuten Reise sagst du nicht zu. Dann sag ehrlich, dass es dir zu weit ist, nenne deinen Ort mit "
             "Koordinaten und schlag vor, dass "
          << sn << " zu dir kommt oder ihr euch an einem Ort dazwischen trefft.\n";
        s << "Sagst du zu – auch wenn " << sn
          << " einem Vorschlag von dir zustimmt, z. B. deinem 1v1 –, beginne deine Antwort mit GENAU EINEM dieser "
             "Zeichen (ganz am Anfang, vor dem ersten Wort): [zusage:kommen] [zusage:helfen] [zusage:duell] "
             "[zusage:treffen:ORT]. Beispiel: „[zusage:duell] Klar, ich komm zu dir!“. Sagst du ab oder bläst "
          << sn
          << " ab, beginne mit [absage]. Bei normalem Plaudern ohne Verabredung kein Zeichen. Versprich nur, was du mit dem "
             "Zeichen auch wirklich tust.\n";
        // SW-615: nichts ungefragt anbieten
        s << "Biete von dir aus nichts an, wenn " << sn
          << " nicht danach fragt – geht es um etwas anderes, beantworte nur das (ohne Zeichen).\n";
        // SW-586: „Einladung“ meint hier die Gruppe
        s << "„Einladung“ heißt hier immer Gruppeneinladung, nie Gilde. Bittet " << sn
          << " dich um eine Einladung oder darum, zu kommen, und du willst, sag mit [zusage:kommen] zu – das Einladen "
             "macht der Server für dich.\n";
        // SW-587 Termine und Dungeons
        s << "Für einen Dungeon: [zusage:dungeon:NAME] – nur, wenn er oben als passend steht; ihr trefft euch am Eingang "
             "und geht zusammen hinein.\n";
        s << "Für später (Termin): hänge an das Zeichen @TT.MM. HH:MM an, z. B. [zusage:treffen:Orgrimmar@"
          << Datum(Lokal(jetzt + 86400)) << " 20:00] oder [zusage:dungeon:Flammenschlund@" << Datum(Lokal(jetzt + 86400))
          << " 20:00]. Höchstens " << TerminMaxTage() << " Tage im Voraus, mindestens " << TerminAbstandMinuten() / 60
          << " Stunden Abstand zu deinen anderen Terminen, Reise bis " << TerminMaxMinuten()
          << " Minuten. Ohne genaue Uhrzeit frag nach, statt zuzusagen. Will " << sn
          << " einen Termin absagen, beginne mit [absage].\n";
        return s.str();
    }

    std::string KennzeichenLoesen(std::string& text)
    {
        std::string erg;
        for (;;)
        {
            std::string const klein = Klein(text);
            size_t a = klein.find("[zusage:");
            size_t const b = klein.find("[absage");
            if (a == std::string::npos || (b != std::string::npos && b < a))
                a = b;
            if (a == std::string::npos)
                break;
            size_t const e = klein.find(']', a);
            std::string const innen = e == std::string::npos ? klein.substr(a + 1) : klein.substr(a + 1, e - a - 1);
            // Groß-/Kleinschreibung des Ortes erhalten
            std::string const original = e == std::string::npos ? text.substr(a + 1) : text.substr(a + 1, e - a - 1);
            if (erg.empty())
                erg = innen.rfind("zusage:", 0) == 0 ? "zusage:" + original.substr(7) : innen;
            text.erase(a, e == std::string::npos ? std::string::npos : e - a + 1);
        }
        // abgeschnittener Rest am Ende („… Wo? [z“ – Antwort am Tokenlimit gekappt): weg damit
        {
            size_t const auf = text.rfind('[');
            if (auf != std::string::npos && text.find(']', auf) == std::string::npos && text.size() - auf <= 24)
            {
                std::string const rest = Klein(text.substr(auf));
                if (std::string("[zusage:").rfind(rest.substr(0, std::min<size_t>(rest.size(), 8)), 0) == 0 ||
                    std::string("[absage]").rfind(rest.substr(0, std::min<size_t>(rest.size(), 8)), 0) == 0)
                    text.erase(auf);
            }
        }
        // doppelte Leerzeichen und Leerzeichen vor Satzzeichen nach dem Herauslösen
        std::string out;
        out.reserve(text.size());
        for (char c : text)
        {
            if (c == ' ' && !out.empty() && out.back() == ' ')
                continue;
            out.push_back(c);
        }
        while (!out.empty() && out.back() == ' ')
            out.pop_back();
        text = out;
        return erg;
    }

    Entscheidung Pruefen(Player* bot, Player* spieler, std::string const& kennzeichen, std::string& text)
    {
        Entscheidung e;
        if (!bot || !spieler || kennzeichen.empty() || !Gilt(spieler) || !IsRealPlayer(spieler) || IsRealPlayer(bot) ||
            !sRandomPlayerbotMgr.IsRandomBot(bot))
            return e;

        if (kennzeichen.rfind("absage", 0) == 0)
        {
            e.loesen = true;
            return e;
        }
        if (kennzeichen.rfind("zusage:", 0) != 0)
            return e;
        std::string rest = kennzeichen.substr(7);
        // SW-587: Termin hinter „@“
        std::string zeitText;
        if (size_t const at = rest.find('@'); at != std::string::npos)
        {
            zeitText = Trim(rest.substr(at + 1));
            rest = rest.substr(0, at);
        }
        std::string const restKlein = Klein(rest);
        std::string ortWunsch;
        if (restKlein.rfind("treffen", 0) == 0)
        {
            e.art = ART_TREFFEN;
            if (rest.size() > 8)
                ortWunsch = Trim(rest.substr(8));
        }
        else if (restKlein.rfind("dungeon", 0) == 0)
        {
            e.art = ART_DUNGEON;
            if (rest.size() > 8)
                ortWunsch = Trim(rest.substr(8));
        }
        else if (restKlein.rfind("duell", 0) == 0)
            e.art = ART_DUELL;
        else if (restKlein.rfind("helfen", 0) == 0)
            e.art = ART_HELFEN;
        else
            e.art = ART_KOMMEN;

        uint32 const bg = bot->GetGUID().GetCounter();
        uint32 const jetzt = Jetzt();
        // SW-615: „kommen“/„helfen“ ohne Termin, obwohl beide schon zusammen sind – nichts einzutragen, die Antwort bleibt
        if (zeitText.empty() && (e.art == ART_KOMMEN || e.art == ART_HELFEN) && SchonZusammen(bot, spieler))
        {
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} → {} ({}): schon zusammen – nichts eingetragen", bot->GetName(),
                         spieler->GetName(), ArtName(e.art));
            e.art = ART_KEINE;
            return e;
        }
        auto absagen = [&](std::string const& antwort, char const* grund)
        {
            text = antwort;
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} sagt {} ab ({}{}): {}", bot->GetName(), spieler->GetName(),
                         ArtName(e.art), zeitText.empty() ? "" : ", Termin", grund);
            std::lock_guard<std::mutex> lock(g_mx);
            ++g_verhindert;
            e.art = ART_KEINE;
            e.zeit = 0;
        };

        if (!zeitText.empty())
        {
            uint32 const z = ZeitLesen(zeitText, jetzt);
            if (!z)
            {
                absagen("Wann genau? Sag mir Tag und Uhrzeit, dann merk ich mir das.", "Zeit unklar");
                return e;
            }
            if (z + 300 < jetzt)
            {
                absagen("Die Zeit ist doch schon vorbei – wann denn genau?", "Zeit vorbei");
                return e;
            }
            if (z > jetzt + TerminMaxTage() * 86400)
            {
                absagen("So weit im Voraus verspreche ich lieber nichts – frag mich näher dran nochmal.", "zu weit im Voraus");
                return e;
            }
            if (z > jetzt + 20 * 60)
                e.zeit = z;  // sonst: gleich, wie eine sofortige Zusage
        }

        if (e.zeit)
        {
            // Termin: was der Bot gerade tut, ist bis dahin egal – es zählen Fraktion und seine anderen Termine
            if (bot->GetTeamId() != spieler->GetTeamId())
            {
                absagen("Das wird nichts – wir gehören verschiedenen Fraktionen an.", "Fraktion");
                return e;
            }
            uint32 const abstand = TerminAbstandMinuten() * 60;
            std::string belegt;
            {
                std::lock_guard<std::mutex> lock(g_mx);
                for (Termin const& t : g_termine)
                    if (t.bot == bg && t.spieler != spieler->GetGUID().GetCounter() &&
                        (t.zeit > e.zeit ? t.zeit - e.zeit : e.zeit - t.zeit) < abstand)
                        belegt = ZeitText(t.zeit, jetzt) + " bin ich schon mit " + t.spielerName + " verabredet";
            }
            if (!belegt.empty())
            {
                absagen("Da geht es nicht – " + belegt + ". Wie wäre es zu einer anderen Zeit?", "Termin belegt");
                return e;
            }
        }
        std::string const hindernis = e.zeit ? std::string() : Hindernis(bot, spieler);
        if (!hindernis.empty())
        {
            // „du bist …“ aus Sicht des Bots als „ich bin …“
            std::string grund = hindernis;
            if (grund.rfind("du bist", 0) == 0)
                grund = "ich bin" + grund.substr(7);
            text = "Hm, wird gerade nichts – " + grund + ".";
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} sagt {} ab ({}): {}", bot->GetName(), spieler->GetName(),
                         ArtName(e.art), grund);
            std::lock_guard<std::mutex> lock(g_mx);
            ++g_verhindert;
            e.art = ART_KEINE;
            return e;
        }

        // Ziel bestimmen
        bool zielGefunden = false;
        if (e.art == ART_DUNGEON)
        {
            std::vector<Dungeon> kand = DungeonsIn(ortWunsch);
            if (kand.empty())
            {
                // Name nur in der letzten Nachricht des Spielers
                std::vector<std::string> namen;
                {
                    std::lock_guard<std::mutex> lock(g_mx);
                    auto it = g_lage.find(bg);
                    if (it != g_lage.end() && it->second.spieler == spieler->GetGUID().GetCounter() &&
                        jetzt - it->second.zeit < 600)
                        namen = it->second.dungeons;
                }
                for (std::string const& n : namen)
                {
                    std::vector<Dungeon> d = DungeonsIn(n);
                    kand.insert(kand.end(), d.begin(), d.end());
                }
            }
            if (kand.empty())
            {
                absagen("Welchen Dungeon meinst du genau?", "Dungeon unbekannt");
                return e;
            }
            Dungeon const& d = kand[0];
            std::string h = DungeonHindernis(bot, d);
            if (!h.empty())
            {
                for (auto const& [du, ich] : {std::pair<char const*, char const*>{"bist du", "bin ich"},
                                              {"kennst du", "kenne ich"}})
                    if (size_t const p = h.find(du); p != std::string::npos)
                        h.replace(p, std::string(du).size(), ich);
                absagen(d.name + " kann ich dir nicht versprechen – " + h + ".", "Dungeon passt nicht");
                return e;
            }
            e.map = d.emap;
            e.x = d.ex;
            e.y = d.ey;
            e.z = d.ez;
            e.ort = d.name;
            zielGefunden = true;
        }
        if (e.art == ART_TREFFEN)
        {
            std::vector<Kandidat> kand;
            {
                std::lock_guard<std::mutex> lock(g_mx);
                auto it = g_lage.find(bg);
                if (it != g_lage.end() && it->second.spieler == spieler->GetGUID().GetCounter() &&
                    Jetzt() - it->second.zeit < 600)
                    kand = it->second.kandidaten;
            }
            if (!ortWunsch.empty())
            {
                // Ort aus dem Kennzeichen auch unabhängig von der letzten Nachricht auflösen
                std::vector<Kandidat> direkt = Treffpunkte(bot, spieler, ortWunsch);
                kand.insert(kand.end(), direkt.begin(), direkt.end());
            }
            std::string const w = Klein(ortWunsch);
            Kandidat const* wahl = nullptr;
            for (Kandidat const& k : kand)
            {
                std::string const kn = Klein(k.name);
                if (!w.empty() && (kn.find(w) != std::string::npos || w.find(kn) != std::string::npos))
                {
                    wahl = &k;
                    break;
                }
            }
            if (!wahl && kand.size() == 1)
                wahl = &kand[0];
            if (wahl)
            {
                e.map = wahl->map;
                e.x = wahl->x;
                e.y = wahl->y;
                e.z = wahl->z;
                e.ort = wahl->name;
                zielGefunden = true;
            }
            else
                e.art = ART_KOMMEN;  // Ort unbekannt: zum Spieler
        }
        if (!zielGefunden)
        {
            e.map = spieler->GetMapId();
            e.x = spieler->GetPositionX();
            e.y = spieler->GetPositionY();
            e.z = spieler->GetPositionZ();
        }

        e.minuten = Minuten(bot, e.map, e.x, e.y);
        uint32 const maxMin = e.zeit ? TerminMaxMinuten() : uint32(std::max(1, Opt("MaxMinuten", 15)));
        if (e.minuten > maxMin)
        {
            text = ZuWeitText(bot, e.minuten, e.ort);
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} → {} ({}{}{}): zu weit ({} min) – Absage mit Ort", bot->GetName(),
                         spieler->GetName(), ArtName(e.art), e.ort.empty() ? "" : " ", e.ort, e.minuten);
            std::lock_guard<std::mutex> lock(g_mx);
            ++g_zuWeit;
            e.art = ART_KEINE;
            e.zeit = 0;
            return e;
        }
        e.eintragen = true;
        return e;
    }

    void Uebernehmen(Player* bot, Player* spieler, Entscheidung const& e)
    {
        if (!bot || !spieler)
            return;
        uint32 const bg = bot->GetGUID().GetCounter();
        uint32 const sg = spieler->GetGUID().GetCounter();
        if (e.loesen)
        {
            std::lock_guard<std::mutex> lock(g_mx);
            auto it = g_v.find(bg);
            if (it != g_v.end() && it->second.spieler == sg)
            {
                Ende(it->second, "gelöst (abgesagt)");
                g_v.erase(it);
                ++g_geloest;
                SwSchiff::ReiseAbbrechen(bot);
                return;
            }
            // SW-587: sonst den nächsten Termin mit diesem Spieler
            auto t = g_termine.end();
            for (auto i = g_termine.begin(); i != g_termine.end(); ++i)
                if (i->bot == bg && i->spieler == sg && (t == g_termine.end() || i->zeit < t->zeit))
                    t = i;
            if (t != g_termine.end())
            {
                if (LogAn())
                    LOG_INFO("module", "[SW Verbindlichkeiten] Termin {} ↔ {} {} abgesagt", t->botName, t->spielerName,
                             ZeitText(t->zeit, Jetzt()));
                DbZustand(t->id, "abgesagt", "im Chat abgesagt");
                g_termine.erase(t);
                ++g_geloest;
            }
            return;
        }
        if (!e.eintragen)
            return;

        uint32 const jetzt = Jetzt();
        uint32 const konto = spieler->GetSession() ? spieler->GetSession()->GetAccountId() : 0;
        if (e.zeit)
        {
            // SW-587: Termin – der Bot reist erst rechtzeitig los
            Termin t;
            t.bot = bg;
            t.spieler = sg;
            t.konto = konto;
            t.botName = bot->GetName();
            t.spielerName = spieler->GetName();
            t.art = e.art;
            t.ort = e.ort;
            t.map = e.map;
            t.x = e.x;
            t.y = e.y;
            t.z = e.z;
            t.zeit = e.zeit;
            t.minuten = e.minuten;
            uint32 const abstand = TerminAbstandMinuten() * 60;
            {
                std::lock_guard<std::mutex> lock(g_mx);
                // derselbe Spieler, ähnliche Zeit: der neue Termin ersetzt den alten (verschoben, anderer Ort)
                for (auto i = g_termine.begin(); i != g_termine.end();)
                    if (i->bot == bg && i->spieler == sg && (i->zeit > t.zeit ? i->zeit - t.zeit : t.zeit - i->zeit) < abstand)
                    {
                        DbZustand(i->id, "abgesagt", "ersetzt");
                        i = g_termine.erase(i);
                    }
                    else
                        ++i;
                t.id = g_geladen ? g_naechsteId++ : 0;
                g_termine.push_back(t);
                ++g_zugesagt;
                ++g_termin;
            }
            DbNeu(t.id, t.bot, t.spieler, t.konto, t.botName, t.spielerName, t.art, t.ort, t.map, t.x, t.y, t.z, t.zeit,
                  t.minuten, t.zeit + TerminWarteMinuten() * 60, "offen");
            if (LogAn())
                LOG_INFO("module", "[SW Verbindlichkeiten] {} sagt {} einen Termin zu: {}{}{} {} (~{} min Reise)", t.botName,
                         t.spielerName, ArtName(t.art), t.ort.empty() ? "" : " in ", t.ort, ZeitText(t.zeit, jetzt),
                         t.minuten);
            return;
        }

        Verabredung v;
        v.bot = bg;
        v.spieler = sg;
        v.botName = bot->GetName();
        v.spielerName = spieler->GetName();
        v.art = e.art;
        v.ortFest = OrtFest(e.art);
        v.konto = konto;
        v.ort = e.ort;
        v.map = e.map;
        v.x = e.x;
        v.y = e.y;
        v.z = e.z;
        v.minuten = e.minuten;
        v.start = jetzt;
        v.frist = jetzt + e.minuten * 2 * 60 + uint32(std::max(0, Opt("FristZugabeMinuten", 5))) * 60;
        if (v.ortFest)
            v.frist += 600;  // am Treffpunkt auf den Spieler warten
        {
            std::lock_guard<std::mutex> lock(g_mx);
            auto it = g_v.find(bg);
            if (it != g_v.end() && it->second.spieler == sg)
            {
                // neue Zusage an denselben Spieler ersetzt die alte (z. B. erst kommen, dann Treffpunkt)
                v.phase = it->second.phase == PH_DUELL ? PH_ANREISE : it->second.phase;
                v.eingeladen = it->second.eingeladen;
                DbZustand(it->second.id, "abgesagt", "ersetzt");
            }
            v.id = g_geladen ? g_naechsteId++ : 0;
            g_v[bg] = v;
            ++g_zugesagt;
        }
        DbNeu(v.id, v.bot, v.spieler, v.konto, v.botName, v.spielerName, v.art, v.ort, v.map, v.x, v.y, v.z, jetzt,
              v.minuten, v.frist, "unterwegs");
        if (LogAn())
            LOG_INFO("module", "[SW Verbindlichkeiten] {} sagt {} zu: {}{}{} (~{} min, Frist {} min)", v.botName, v.spielerName,
                     ArtName(v.art), v.ort.empty() ? "" : " in ", v.ort, v.minuten, (v.frist - jetzt) / 60);
    }

    bool Aktiv(uint32 botGuid)
    {
        std::lock_guard<std::mutex> lock(g_mx);
        return g_v.find(botGuid) != g_v.end();
    }

    // SW-651 (Jetzt-Blatt, Schalter echt-stimme): laufende Zusage, sonst nächster Termin – in wenigen Worten
    std::string Kurz(uint32 botGuid)
    {
        uint32 const jetzt = Jetzt();
        std::lock_guard<std::mutex> lock(g_mx);
        auto it = g_v.find(botGuid);
        if (it != g_v.end())
        {
            Verabredung const& v = it->second;
            switch (v.art)
            {
                case ART_KOMMEN: return "du kommst zu " + v.spielerName;
                case ART_HELFEN: return "du hilfst " + v.spielerName;
                case ART_DUELL: return "Duell mit " + v.spielerName;
                case ART_TREFFEN: return "Treffen mit " + v.spielerName + (v.ort.empty() ? "" : " in " + v.ort);
                case ART_DUNGEON: return v.ort + " mit " + v.spielerName;
                default: return "";
            }
        }
        Termin const* naechster = nullptr;
        for (Termin const& t : g_termine)
            if (t.bot == botGuid && (!naechster || t.zeit < naechster->zeit))
                naechster = &t;
        if (!naechster)
            return "";
        return "Termin " + ZeitText(naechster->zeit, jetzt) + " mit " + naechster->spielerName +
               (naechster->ort.empty() ? "" : " (" + naechster->ort + ")");
    }

    bool Erwartet(uint32 botGuid, uint32 spielerGuid)
    {
        std::lock_guard<std::mutex> lock(g_mx);
        auto it = g_v.find(botGuid);
        return it != g_v.end() && it->second.spieler == spielerGuid;
    }

    bool MussOnline(uint32 botGuid)
    {
        uint32 const jetzt = Jetzt();
        std::lock_guard<std::mutex> lock(g_mx);
        if (g_v.find(botGuid) != g_v.end())
            return true;
        for (Termin const& t : g_termine)
            if (t.bot == botGuid && jetzt + 300 >= Losgehen(t))
                return true;
        return false;
    }

    bool Freihalten(uint32 botGuid, uint32 andererGuid)
    {
        uint32 const jetzt = Jetzt();
        std::lock_guard<std::mutex> lock(g_mx);
        auto it = g_v.find(botGuid);
        if (it != g_v.end() && (!andererGuid || it->second.spieler != andererGuid))
            return true;
        return BaldigerTermin(botGuid, andererGuid, jetzt) != nullptr;
    }

    bool Konsole(std::string const& args)
    {
        std::istringstream in(args);
        std::string a, b, c;
        in >> a >> b;
        std::getline(in, c);
        c = Trim(c);
        if (a == "termine")
        {
            // SW-587: offene Termine
            std::lock_guard<std::mutex> lock(g_mx);
            uint32 const jetzt = Jetzt();
            LOG_INFO("module", "[SW Verbindlichkeiten] {} Termine offen", g_termine.size());
            for (Termin const& t : g_termine)
                LOG_INFO("module", "[SW Verbindlichkeiten]   #{} {} → {} {}{}{} {} (Reise ~{} min, los {})", t.id, t.botName,
                         t.spielerName, ArtName(t.art), t.ort.empty() ? "" : " ", t.ort, ZeitText(t.zeit, jetzt),
                         t.minuten, ZeitText(Losgehen(t), jetzt));
            return true;
        }
        if (a.empty() || a == "status")
        {
            std::lock_guard<std::mutex> lock(g_mx);
            LOG_INFO("module", "[SW Verbindlichkeiten] {} Verabredungen laufen", g_v.size());
            uint32 const jetzt = Jetzt();
            for (auto const& [g, v] : g_v)
                LOG_INFO("module", "[SW Verbindlichkeiten]   {} → {} {}{}{} Phase {} seit {} min, Frist noch {} min", v.botName,
                         v.spielerName, ArtName(v.art), v.ort.empty() ? "" : " ", v.ort, v.phase,
                         (jetzt - v.start) / 60, v.frist > jetzt ? (v.frist - jetzt) / 60 : 0);
            return true;
        }
        Player* bot = ObjectAccessor::FindPlayerByName(a, false);
        Player* spieler = ObjectAccessor::FindPlayerByName(b, false);
        if (!bot || !spieler)
        {
            LOG_INFO("module", "[SW Verbindlichkeiten] wort <Bot> <Spieler> kommen|helfen|duell|treffen:<Ort>|dungeon:<Name>"
                               "[@TT.MM. HH:MM]|absage – wort termine – wort status");
            return false;
        }
        std::string kennzeichen = c == "absage" ? "absage" : "zusage:" + (c.empty() ? std::string("kommen") : c);
        std::string text = "(Konsole)";
        Entscheidung const e = Pruefen(bot, spieler, kennzeichen, text);
        if (text != "(Konsole)")
            LOG_INFO("module", "[SW Verbindlichkeiten] Konsole – {} würde sagen: {}", bot->GetName(), text);
        SwVerbindlichkeit::Uebernehmen(bot, spieler, e);
        return true;
    }

    void AddScripts()
    {
        SwVerbindlichkeitHaken::Funktionen& f = SwVerbindlichkeitHaken::Tafel();
        f.lage = &Lage;
        f.kennzeichenLoesen = &KennzeichenLoesen;
        f.pruefen = &Pruefen;
        f.uebernehmen = &Uebernehmen;
        f.aktiv = &Aktiv;
        f.erwartet = &Erwartet;
        f.konsole = &Konsole;
        f.mussOnline = &MussOnline;
        f.freihalten = &Freihalten;
        f.kurz = &Kurz;  // SW-651
        new SwVerbindlichkeitWorldScript();
        new SwVerbindlichkeitPlayerScript();
    }
}
