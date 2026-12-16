/*
 * SW-688: Weltkarte live über Redis – Schreib-Thread (siehe sw_karte_redis.h).
 *
 * Bewusst ohne Bibliothek: ein kleiner RESP-Schreiber über ein TCP-Socket (SET … PX, gebündelt in einem Rutsch).
 * Verbindungsaufbau höchstens 300 ms, Senden/Lesen höchstens 500 ms – und das nur in diesem Thread.
 * Konten der Bots (RNDBOT…) und Nachtspuk-Geister (SPUK + 10 Hex) liest der Thread alle 5 min aus der Anmelde-DB,
 * wie lua_scripts/Livemap.lua sie unterscheidet (SW_IsBot, SW_IsGeist).
 */
#include "sw_karte_redis.h"
#include "Config.h"
#include "DatabaseEnv.h"
#include "Field.h"
#include "QueryResult.h"
#include "Log.h"
#include <algorithm>
#include <atomic>
#include <cerrno>
#include <chrono>
#include <condition_variable>
#include <cstdio>
#include <cstring>
#include <mutex>
#include <string>
#include <thread>
#include <unordered_map>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <poll.h>
#include <sys/socket.h>
#include <sys/time.h>
#include <unistd.h>

namespace
{
    using Uhr = std::chrono::steady_clock;

    std::mutex gMx;
    std::condition_variable gCv;
    bool gNeu = false, gHalt = false;
    std::vector<SwKarteRedis::Punkt> gPunkte;
    std::vector<SwKarteRedis::Schiff> gSchiffe;
    std::vector<SwKarteRedis::Feld> gFelder;
    uint64 gStand = 0;
    std::thread gThread;
    std::atomic<bool> gAn{false};
    std::string gHost;
    uint16 gPort = 6379;
    uint32 gHaltenMs = 5000;

    class Verbindung
    {
    public:
        ~Verbindung() { Zu(); }
        bool Offen() const { return _fd >= 0; }
        void Zu()
        {
            if (_fd >= 0)
                ::close(_fd);
            _fd = -1;
        }

        bool Auf(std::string const& host, uint16 port)
        {
            Zu();
            addrinfo hints{};
            hints.ai_family = AF_UNSPEC;
            hints.ai_socktype = SOCK_STREAM;
            addrinfo* res = nullptr;
            if (getaddrinfo(host.c_str(), std::to_string(port).c_str(), &hints, &res) != 0 || !res)
                return false;
            for (addrinfo* a = res; a && _fd < 0; a = a->ai_next)
            {
                int s = ::socket(a->ai_family, a->ai_socktype | SOCK_CLOEXEC, a->ai_protocol);
                if (s < 0)
                    continue;
                int const fl = fcntl(s, F_GETFL, 0);
                fcntl(s, F_SETFL, fl | O_NONBLOCK);
                int r = ::connect(s, a->ai_addr, a->ai_addrlen);
                if (r != 0 && errno == EINPROGRESS)
                {
                    pollfd pf{s, POLLOUT, 0};
                    r = -1;
                    if (::poll(&pf, 1, 300) == 1)
                    {
                        int err = 0;
                        socklen_t l = sizeof(err);
                        if (getsockopt(s, SOL_SOCKET, SO_ERROR, &err, &l) == 0 && err == 0)
                            r = 0;
                    }
                }
                if (r != 0)
                {
                    ::close(s);
                    continue;
                }
                fcntl(s, F_SETFL, fl);
                timeval tv{0, 500000};
                setsockopt(s, SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof(tv));
                setsockopt(s, SOL_SOCKET, SO_SNDTIMEO, &tv, sizeof(tv));
                int eins = 1;
                setsockopt(s, IPPROTO_TCP, TCP_NODELAY, &eins, sizeof(eins));
                _fd = s;
            }
            freeaddrinfo(res);
            return _fd >= 0;
        }

        // Schickt den ganzen Puffer und liest „antworten“ einfache Antworten (+OK / -ERR …); false bei Fehler
        bool Senden(std::string const& buf, int antworten)
        {
            size_t off = 0;
            while (off < buf.size())
            {
                ssize_t const w = ::send(_fd, buf.data() + off, buf.size() - off, MSG_NOSIGNAL);
                if (w <= 0)
                    return false;
                off += size_t(w);
            }
            std::string rest;
            char b[256];
            bool ok = true;
            while (antworten > 0)
            {
                ssize_t const r = ::recv(_fd, b, sizeof(b), 0);
                if (r <= 0)
                    return false;
                rest.append(b, size_t(r));
                size_t p;
                while (antworten > 0 && (p = rest.find("\r\n")) != std::string::npos)
                {
                    if (rest[0] == '-')
                        ok = false;
                    rest.erase(0, p + 2);
                    --antworten;
                }
            }
            return ok;
        }

    private:
        int _fd = -1;
    };

    void Befehl(std::string& out, std::initializer_list<std::string const*> teile)
    {
        out += '*';
        out += std::to_string(teile.size());
        out += "\r\n";
        for (std::string const* t : teile)
        {
            out += '$';
            out += std::to_string(t->size());
            out += "\r\n";
            out += *t;
            out += "\r\n";
        }
    }

    bool GmInsel(uint32 map, float x, float y) { return map == 1 && x > 15000.0f && y > 15000.0f; }   // wie sw_lm_gm_insel()

    void Zahl(std::string& s, float v, char const* fmt)
    {
        char b[32];
        int const n = std::snprintf(b, sizeof(b), fmt, double(v));
        if (n > 0)
            s.append(b, size_t(std::min(n, int(sizeof(b) - 1))));
    }

    // 1 = Bot (RNDBOT…), 2 = Nachtspuk-Geist (SPUK + 10 Hex)
    std::unordered_map<uint32, uint8> KontenLesen()
    {
        std::unordered_map<uint32, uint8> art;
        if (QueryResult r = LoginDatabase.Query("SELECT id, UPPER(username) FROM account WHERE username LIKE 'RNDBOT%' OR username LIKE 'SPUK%'"))
        {
            do
            {
                Field* f = r->Fetch();
                std::string const n = f[1].Get<std::string>();
                bool geist = n.size() == 14 && n.compare(0, 4, "SPUK") == 0 &&
                             n.find_first_not_of("0123456789ABCDEF", 4) == std::string::npos;
                if (n.compare(0, 6, "RNDBOT") == 0)
                    art[f[0].Get<uint32>()] = 1;
                else if (geist)
                    art[f[0].Get<uint32>()] = 2;
            } while (r->NextRow());
        }
        return art;
    }

    void Schleife()
    {
        Verbindung v;
        std::unordered_map<uint32, uint8> konten = KontenLesen();
        auto kontenStand = Uhr::now();
        auto naechsterVersuch = Uhr::time_point{};
        bool gemeldet = false;
        std::string const kGast = "sw:karte:pos:gast", kAngemeldet = "sw:karte:pos:angemeldet", kGm = "sw:karte:pos:gm",
                          px = "PX", set = "SET", halten = std::to_string(gHaltenMs);
        std::string gast, angemeldet, gm, schiffe, puffer;
        for (;;)
        {
            std::vector<SwKarteRedis::Punkt> punkte;
            std::vector<SwKarteRedis::Schiff> sch;
            std::vector<SwKarteRedis::Feld> felder;
            uint64 stand;
            {
                std::unique_lock<std::mutex> l(gMx);
                gCv.wait(l, [] { return gNeu || gHalt; });
                if (gHalt)
                    break;
                punkte.swap(gPunkte);
                sch.swap(gSchiffe);
                felder.swap(gFelder);
                stand = gStand;
                gNeu = false;
            }
            auto const jetzt = Uhr::now();
            // Neue Bot-Konten (Playerbots legt sie beim Start an) spätestens nach 5 min, unbekannte kopflose nach 30 s
            bool unbekannt = false;
            for (auto const& p : punkte)
                if (p.kopflos && !konten.count(p.konto))
                {
                    unbekannt = true;
                    break;
                }
            if (jetzt - kontenStand > std::chrono::minutes(5) || (unbekannt && jetzt - kontenStand > std::chrono::seconds(30)))
            {
                konten = KontenLesen();
                kontenStand = jetzt;
            }
            if (!v.Offen())
            {
                if (jetzt < naechsterVersuch)
                    continue;
                if (!v.Auf(gHost, gPort))
                {
                    if (!gemeldet)
                        LOG_WARN("module", "mod-sw-livemap: Redis {}:{} nicht erreichbar – Live-Karte ohne Redis, neuer Versuch alle 5 s",
                                 gHost, gPort);
                    gemeldet = true;
                    naechsterVersuch = jetzt + std::chrono::seconds(5);
                    continue;
                }
                LOG_INFO("module", "mod-sw-livemap: Live-Karte schreibt nach Redis {}:{} (jede Sekunde)", gHost, gPort);
                gemeldet = false;
            }

            schiffe.clear();
            for (auto const& s : sch)
            {
                if (!schiffe.empty())
                    schiffe += ',';
                schiffe += '[' + std::to_string(s.guid) + ',' + std::to_string(s.entry) + ',' + std::to_string(s.map) + ',';
                Zahl(schiffe, s.x, "%.1f");
                schiffe += ',';
                Zahl(schiffe, s.y, "%.1f");
                schiffe += ',';
                Zahl(schiffe, s.o, "%.3f");
                schiffe += ',' + std::to_string(s.moving ? 1 : 0) + ',' + std::to_string(s.players) + ',' + std::to_string(s.period) +
                           ',' + std::to_string(s.progress) + ']';
            }
            std::string const kopf = "{\"t\":" + std::to_string(stand) + ",\"p\":[";
            gast = angemeldet = gm = kopf;
            bool eG = true, eA = true, eM = true;
            std::string z;
            auto anhaengen = [&z](std::string& ziel, bool& erst) {
                if (!erst)
                    ziel += ',';
                erst = false;
                ziel += z;
            };
            for (auto const& p : punkte)
            {
                z.clear();
                z += '[' + std::to_string(p.guid) + ',' + std::to_string(p.map) + ',';
                Zahl(z, p.x, "%.1f");
                z += ',';
                Zahl(z, p.y, "%.1f");
                z += ',' + std::to_string(p.zone) + ',' + std::to_string(p.area) + ',' + std::to_string(p.hp) + ',' +
                     std::to_string(p.fl) + ']';
                auto const k = konten.find(p.konto);
                uint8 const art = k == konten.end() ? 0 : k->second;
                bool const insel = GmInsel(p.map, p.x, p.y);
                anhaengen(gm, eM);
                if (insel)
                    continue;
                anhaengen(angemeldet, eA);
                if (art == 1 && p.kopflos)
                    anhaengen(gast, eG);
            }
            std::string const fuss = "],\"tr\":[" + schiffe + "]";
            gast += fuss;
            angemeldet += fuss;
            gm += fuss;

            // SW-694: Schlachtfelder und Arenen – Kopf für alle, Werte einzelner Figuren nur, wen die Sicht zeigt
            if (!felder.empty())
            {
                gast += ",\"bg\":[";
                angemeldet += ",\"bg\":[";
                gm += ",\"bg\":[";
                for (size_t i = 0; i < felder.size(); ++i)
                {
                    auto const& f = felder[i];
                    std::string k = (i ? ",{" : "{");
                    k += "\"m\":" + std::to_string(f.map) + ",\"i\":" + std::to_string(f.instanz) + ",\"ar\":" +
                         std::to_string(f.arena ? 1 : 0) + ",\"s\":" + std::to_string(f.status) + ",\"ab\":" +
                         std::to_string(f.startIn) + ",\"l\":" + std::to_string(f.laeuft) + ",\"r\":" + std::to_string(f.rest) +
                         ",\"e\":" + std::to_string(f.endet) + ",\"pa\":" + std::to_string(f.punkteA) + ",\"ph\":" +
                         std::to_string(f.punkteH) + ",\"px\":" + std::to_string(f.punkteMax) + ",\"w\":\"" +
                         (f.sieger ? std::string(1, f.sieger) : std::string()) + "\",\"sp\":[";
                    std::string sg = k, sa = k, sm = k;
                    bool eg = true, ea = true, em = true;
                    for (auto const& w : f.werte)
                    {
                        z = '[' + std::to_string(w.guid) + ',' + std::to_string(w.team) + ',' + std::to_string(w.kb) + ',' +
                            std::to_string(w.tode) + ',' + std::to_string(w.hk) + ',' + std::to_string(w.schaden) + ',' +
                            std::to_string(w.heilung) + ']';
                        auto const kk = konten.find(w.konto);
                        anhaengen(sm, em);
                        anhaengen(sa, ea);
                        if (kk != konten.end() && kk->second == 1 && w.kopflos)
                            anhaengen(sg, eg);
                    }
                    gast += sg + "]}";
                    angemeldet += sa + "]}";
                    gm += sm + "]}";
                }
                gast += ']';
                angemeldet += ']';
                gm += ']';
            }
            gast += '}';
            angemeldet += '}';
            gm += '}';

            puffer.clear();
            Befehl(puffer, {&set, &kGast, &gast, &px, &halten});
            Befehl(puffer, {&set, &kAngemeldet, &angemeldet, &px, &halten});
            Befehl(puffer, {&set, &kGm, &gm, &px, &halten});
            if (!v.Senden(puffer, 3))
            {
                LOG_WARN("module", "mod-sw-livemap: Schreiben nach Redis fehlgeschlagen – verbinde neu");
                v.Zu();
                gemeldet = true;
                naechsterVersuch = jetzt + std::chrono::seconds(5);
            }
        }
    }
}

namespace SwKarteRedis
{
    void Start()
    {
        if (gThread.joinable())
            return;
        gHost = sConfigMgr->GetOption<std::string>("SwLivemap.Redis.Host", "redis");
        gPort = uint16(sConfigMgr->GetOption<uint32>("SwLivemap.Redis.Port", 6379));
        gHaltenMs = std::max<uint32>(2000, sConfigMgr->GetOption<uint32>("SwLivemap.Redis.HaltenMs", 5000));
        if (!sConfigMgr->GetOption<bool>("SwLivemap.Redis.Enable", true) || gHost.empty())
        {
            LOG_INFO("module", "mod-sw-livemap: Live-Karte über Redis aus");
            return;
        }
        gHalt = false;
        gThread = std::thread(Schleife);
        gAn = true;
    }

    void Stop()
    {
        if (!gThread.joinable())
            return;
        gAn = false;
        {
            std::lock_guard<std::mutex> l(gMx);
            gHalt = true;
        }
        gCv.notify_one();
        gThread.join();
    }

    bool An() { return gAn; }

    void Abgeben(std::vector<Punkt>&& punkte, std::vector<Schiff>&& schiffe, std::vector<Feld>&& felder, uint64 ms)
    {
        {
            std::lock_guard<std::mutex> l(gMx);
            gPunkte = std::move(punkte);
            gSchiffe = std::move(schiffe);
            gFelder = std::move(felder);
            gStand = ms;
            gNeu = true;
        }
        gCv.notify_one();
    }
}
