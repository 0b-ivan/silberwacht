/*
 * mod-sw-schankraum – Redis-Thread (siehe SwSchankraum.h).
 *
 * Bewusst ohne Bibliothek (wie mod-sw-livemap, SW-688): ein kleiner RESP-Client über ein TCP-Socket.
 * Verbindungsaufbau höchstens 300 ms, Senden/Lesen höchstens 500 ms – und das nur in diesem Thread.
 * Fehlt Redis, verwirft der Thread die Warteschlange und versucht es alle 5 s neu; die Welt merkt davon nichts.
 */
#include "SwSchankraum.h"
#include "Config.h"
#include "DatabaseEnv.h"
#include "Field.h"
#include "Log.h"
#include "QueryResult.h"
#include "Util.h"
#include <algorithm>
#include <atomic>
#include <cerrno>
#include <chrono>
#include <condition_variable>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <mutex>
#include <string>
#include <thread>
#include <unordered_set>
#include <vector>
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

    constexpr char const* SCHLUESSEL_AUS = "sw:schankraum:aus";
    constexpr char const* SCHLUESSEL_EIN = "sw:schankraum:ein";
    constexpr size_t MAX_AUS = 500;     // Warteschlange Spiel → Redis (Weltthread kopiert nur, nie mehr als das)
    constexpr size_t MAX_EIN = 500;     // Warteschlange Redis → Spiel
    constexpr size_t MAX_ANTWORT = 65536;

    // Schützt gAus/gHalt (Blatt-Sperre: darunter wird nichts aufgerufen)
    std::mutex gMx;
    std::condition_variable gCv;
    std::vector<SwSchankraum::Aus> gAus;
    bool gHalt = false;
    // Schützt gEin (Blatt-Sperre)
    std::mutex gEinMx;
    std::vector<SwSchankraum::Ein> gEin;
    std::atomic<bool> gEinNeu{false};

    std::thread gThread;
    std::atomic<bool> gAktiv{false}, gVerbunden{false};
    // nach Start() nur gelesen
    bool gGilde = true, gBots = false, gFluestern = false, gAnwesenheit = false, gGebiete = false, gBotFluestern = false;
    std::unordered_set<std::string> gKanaele;   // klein geschrieben
    std::vector<std::string> gBeitritt;         // wie in der Konfiguration geschrieben; leer = kein Beitritt
    std::string gHost;
    uint16 gPort = 6379;
    uint32 gEingangMs = 500;

    std::string KleinSchreiben(std::string const& s)
    {
        std::wstring w;
        if (!Utf8toWStr(s, w))
            return {};
        wstrToLower(w);
        std::string r;
        if (!WStrToUtf8(w, r))
            return {};
        return r;
    }

    std::string Trim(std::string s)
    {
        size_t a = s.find_first_not_of(" \t\"");
        size_t b = s.find_last_not_of(" \t\"");
        return a == std::string::npos ? std::string() : s.substr(a, b - a + 1);
    }

    // Ungültiges UTF-8 (Client-Text ist nicht geprüft) → '?', damit das JSON gültig bleibt
    void Utf8Sauber(std::string const& in, std::string& out)
    {
        size_t i = 0;
        while (i < in.size())
        {
            unsigned char c = static_cast<unsigned char>(in[i]);
            size_t n = c < 0x80 ? 1 : (c >= 0xC2 && c <= 0xDF) ? 2 : (c >= 0xE0 && c <= 0xEF) ? 3 : (c >= 0xF0 && c <= 0xF4) ? 4 : 0;
            bool ok = n != 0 && i + n <= in.size();
            for (size_t k = 1; ok && k < n; ++k)
                ok = (static_cast<unsigned char>(in[i + k]) & 0xC0) == 0x80;
            if (ok && n == 3)
            {
                unsigned char c1 = static_cast<unsigned char>(in[i + 1]);
                if ((c == 0xE0 && c1 < 0xA0) || (c == 0xED && c1 >= 0xA0))   // zu kurz kodiert / Surrogate
                    ok = false;
            }
            if (ok && n == 4)
            {
                unsigned char c1 = static_cast<unsigned char>(in[i + 1]);
                if ((c == 0xF0 && c1 < 0x90) || (c == 0xF4 && c1 >= 0x90))
                    ok = false;
            }
            if (!ok)
            {
                out += '?';
                ++i;
                continue;
            }
            out.append(in, i, n);
            i += n;
        }
    }

    // JSON-String: " und \ maskiert, Steuerzeichen als \u00XX, UTF-8 unverändert
    void JsonText(std::string& out, std::string const& roh)
    {
        std::string s;
        s.reserve(roh.size());
        Utf8Sauber(roh, s);
        out += '"';
        for (char ch : s)
        {
            unsigned char c = static_cast<unsigned char>(ch);
            if (c == '"')
                out += "\\\"";
            else if (c == '\\')
                out += "\\\\";
            else if (c < 0x20 || c == 0x7F)
            {
                char b[8];
                std::snprintf(b, sizeof(b), "\\u%04x", unsigned(c));
                out += b;
            }
            else
                out += ch;
        }
        out += '"';
    }

    std::string JsonZeile(SwSchankraum::Aus const& a)
    {
        std::string j = "{\"v\":1,\"art\":\"";
        using SwSchankraum::Art;
        j += a.art == Art::Gilde ? "gilde" : a.art == Art::Kanal ? "kanal" : a.art == Art::Fluestern ? "fluestern"
             : a.art == Art::Gebiet ? "gebiet" : a.art == Art::BotAntwort ? "botantwort" : "anwesend";
        j += "\",\"t\":" + std::to_string(a.ms) + ",\"guid\":" + std::to_string(a.guid) + ",\"konto\":" + std::to_string(a.konto) +
             ",\"name\":";
        JsonText(j, a.name);
        j += ",\"rasse\":" + std::to_string(a.rasse) + ",\"klasse\":" + std::to_string(a.klasse) + ",\"geschlecht\":" +
             std::to_string(a.geschlecht) + ",\"stufe\":" + std::to_string(a.stufe) + ",\"fraktion\":" + std::to_string(a.fraktion) + ",\"gilde\":" +
             std::to_string(a.art == Art::Gilde ? a.gilde : 0) + ",\"kanal\":";
        JsonText(j, a.art == Art::Kanal || a.art == Art::Gebiet ? a.kanal : std::string());
        if (a.art == Art::Gebiet)
            j += ",\"zone\":" + std::to_string(a.zone) + ",\"kanalart\":\"" +
                 (a.kanalart == SwSchankraum::KANAL_HANDEL ? "handel" : "allgemein") + "\",\"bot\":" + (a.bot ? "1" : "0");
        if (a.art == Art::BotAntwort)
            j += ",\"ziel\":" + std::to_string(a.ziel) + ",\"hinweis\":" + (a.hinweis ? "1" : "0");
        if (a.art == Art::Anwesend)
            j += std::string(",\"online\":") + (a.online ? "1" : "0") + ",\"voll\":" + (a.voll ? "1" : "0");
        j += ",\"text\":";
        JsonText(j, a.text);
        j += '}';
        return j;
    }

    // RESP-Antwort (nur, was wir brauchen: + - : $ * _)
    struct Antwort
    {
        char typ = 0;
        bool leer = false;              // Null-Wert / Null-Array
        int64_t zahl = 0;
        std::string text;               // + - $
        std::vector<std::string> feld;  // *: Texte der Elemente
    };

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
            _puf.clear();
            _pos = 0;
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

        bool Senden(std::string const& buf)
        {
            size_t off = 0;
            while (off < buf.size())
            {
                ssize_t const w = ::send(_fd, buf.data() + off, buf.size() - off, MSG_NOSIGNAL);
                if (w <= 0)
                    return false;
                off += size_t(w);
            }
            return true;
        }

        // Liest genau eine Antwort; false bei Netz- oder Protokollfehler
        bool Lesen(Antwort& a, int tiefe = 0)
        {
            std::string z;
            if (tiefe > 2 || !Zeile(z) || z.empty())
                return false;
            a = Antwort();
            a.typ = z[0];
            switch (a.typ)
            {
                case '+':
                case '-':
                    a.text = z.substr(1);
                    return true;
                case ':':
                    a.zahl = std::strtoll(z.c_str() + 1, nullptr, 10);
                    return true;
                case '_':
                    a.leer = true;
                    return true;
                case '$':
                {
                    int64_t const n = std::strtoll(z.c_str() + 1, nullptr, 10);
                    if (n < 0)
                    {
                        a.leer = true;
                        return true;
                    }
                    return n <= int64_t(MAX_ANTWORT) && Bytes(size_t(n), a.text);
                }
                case '*':
                {
                    int64_t const n = std::strtoll(z.c_str() + 1, nullptr, 10);
                    if (n < 0)
                    {
                        a.leer = true;
                        return true;
                    }
                    if (n > 1000)
                        return false;
                    for (int64_t i = 0; i < n; ++i)
                    {
                        Antwort e;
                        if (!Lesen(e, tiefe + 1))
                            return false;
                        a.feld.push_back(e.leer ? std::string() : e.text);
                    }
                    return true;
                }
                default:
                    return false;
            }
        }

    private:
        bool Fuellen()
        {
            if (_pos > 4096 && _pos == _puf.size())
            {
                _puf.clear();
                _pos = 0;
            }
            char b[4096];
            ssize_t const r = ::recv(_fd, b, sizeof(b), 0);
            if (r <= 0)
                return false;
            _puf.append(b, size_t(r));
            return true;
        }

        bool Zeile(std::string& z)
        {
            for (;;)
            {
                size_t const p = _puf.find("\r\n", _pos);
                if (p != std::string::npos)
                {
                    z.assign(_puf, _pos, p - _pos);
                    _pos = p + 2;
                    return true;
                }
                if (_puf.size() - _pos > MAX_ANTWORT || !Fuellen())
                    return false;
            }
        }

        bool Bytes(size_t n, std::string& s)
        {
            while (_puf.size() - _pos < n + 2)
                if (!Fuellen())
                    return false;
            s.assign(_puf, _pos, n);
            _pos += n + 2;
            return true;
        }

        int _fd = -1;
        std::string _puf;
        size_t _pos = 0;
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

    // Konten der Bots (RNDBOT…), nur nötig bei SwSchankraum.Bots = 0; wie mod-sw-livemap (KontenLesen)
    std::unordered_set<uint32> BotKontenLesen()
    {
        std::unordered_set<uint32> ids;
        if (QueryResult r = LoginDatabase.Query("SELECT id FROM account WHERE username LIKE 'RNDBOT%'"))
        {
            do
            {
                ids.insert((*r)[0].Get<uint32>());
            } while (r->NextRow());
        }
        return ids;
    }

    // "art \t gilde \t kanal \t fraktion \t von \t text" → Ein; Steuerzeichen raus; ungültige Zeilen verworfen.
    // art fluestern/hinweis (C5b): Feld 2 ist das Spielkonto des Empfängers, kanal leer, fraktion 0.
    // art gebiet (SW-759): "gebiet \t <zone> \t allgemein|handel \t <fraktion> \t <von> \t <text>" (Handel: zone 0).
    // art botfluestern (SW-758): "botfluestern \t <Bot-GUID> \t <GUID Hauptcharakter> \t <fraktion> \t <Name> \t <text>".
    bool ZeileZerlegen(std::string const& z, SwSchankraum::Ein& e)
    {
        std::string t[6];
        size_t von = 0;
        for (int i = 0; i < 5; ++i)
        {
            size_t const p = z.find('\t', von);
            if (p == std::string::npos)
                return false;
            t[i] = z.substr(von, p - von);
            von = p + 1;
        }
        t[5] = z.substr(von);
        for (int i = 4; i < 6; ++i)
            for (char& c : t[i])
                if (static_cast<unsigned char>(c) < 0x20 || c == 0x7F)
                    c = ' ';
        if (t[4].empty() || t[5].empty())
            return false;
        using SwSchankraum::Art;
        if (t[0] == "gilde")
            e.art = Art::Gilde;
        else if (t[0] == "kanal")
            e.art = Art::Kanal;
        else if (t[0] == "fluestern" && gFluestern)
            e.art = Art::Fluestern;
        else if (t[0] == "hinweis" && gFluestern)
            e.art = Art::Hinweis;
        else if (t[0] == "gebiet" && gGebiete)
            e.art = Art::Gebiet;
        else if (t[0] == "botfluestern" && gBotFluestern)
            e.art = Art::BotFluestern;
        else
            return false;
        unsigned long const g = std::strtoul(t[1].c_str(), nullptr, 10);
        e.gilde = uint32(g);
        unsigned long const f = std::strtoul(t[3].c_str(), nullptr, 10);
        if (f > 1)
            return false;
        e.fraktion = uint8(f);
        if (e.art == Art::Gebiet)
        {
            e.zone = e.gilde;
            e.gilde = 0;
            e.kanalart = t[2] == "handel" ? SwSchankraum::KANAL_HANDEL : t[2] == "allgemein" ? SwSchankraum::KANAL_ALLGEMEIN : 0;
            if (!e.kanalart || (e.kanalart == SwSchankraum::KANAL_ALLGEMEIN && e.zone == 0))
                return false;
            e.von = t[4];
            e.text = t[5];
            return true;
        }
        if (e.art == Art::BotFluestern)
        {
            e.bot = e.gilde;
            e.gilde = 0;
            e.absender = uint32(std::strtoul(t[2].c_str(), nullptr, 10));
            if (!e.bot || !e.absender)
                return false;
            e.von = t[4];
            e.text = t[5];
            return true;
        }
        if (e.art == Art::Fluestern || e.art == Art::Hinweis)
        {
            e.konto = e.gilde;
            e.gilde = 0;
            if (e.konto == 0)
                return false;
        }
        else if (e.art == Art::Gilde ? e.gilde == 0 : t[2].empty())
            return false;
        e.kanal = t[2];
        e.von = t[4];
        e.text = t[5];
        return true;
    }

    void Schleife()
    {
        Verbindung v;
        bool gemeldet = false;       // Verlust/Fehlschlag schon gemeldet
        bool warnAntwort = false;    // Fehlerantwort von Redis schon gemeldet
        auto naechsterVersuch = Uhr::now();
        auto naechsteAbfrage = Uhr::now();
        std::unordered_set<uint32> botKonten;
        auto kontenStand = Uhr::time_point{};
        std::vector<SwSchankraum::Aus> aus;
        std::string puffer;
        std::string const kAus = SCHLUESSEL_AUS, kEin = SCHLUESSEL_EIN, rpush = "RPUSH", ltrim = "LTRIM", lpop = "LPOP",
                          vonLtrim = "-2000", bisLtrim = "-1", anzahl = "50";

        auto verlust = [&](char const* grund)
        {
            if (!gemeldet)
                LOG_WARN("module", "mod-sw-schankraum: Redis {}:{} {} – Brücke ruht, neuer Versuch alle 5 s", gHost, gPort, grund);
            gemeldet = true;
            gVerbunden = false;
            v.Zu();
            naechsterVersuch = Uhr::now() + std::chrono::seconds(5);
        };

        for (;;)
        {
            {
                std::unique_lock<std::mutex> l(gMx);
                auto const bis = v.Offen() ? naechsteAbfrage : naechsterVersuch;
                gCv.wait_until(l, bis, [] { return gHalt || !gAus.empty(); });
                if (gHalt)
                    break;
                aus.clear();
                aus.swap(gAus);
            }
            auto const jetzt = Uhr::now();

            if (!v.Offen())
            {
                aus.clear();   // ohne Redis wird nichts gesammelt
                if (jetzt < naechsterVersuch)
                    continue;
                if (!v.Auf(gHost, gPort))
                {
                    verlust("nicht erreichbar");
                    continue;
                }
                LOG_INFO("module", "mod-sw-schankraum: verbunden mit Redis {}:{} (Listen {} / {})", gHost, gPort, SCHLUESSEL_AUS,
                         SCHLUESSEL_EIN);
                gemeldet = false;
                gVerbunden = true;
                naechsteAbfrage = jetzt;
            }

            // Spiel → Redis
            if (!aus.empty())
            {
                if (!gBots && jetzt - kontenStand > std::chrono::minutes(5))
                {
                    botKonten = BotKontenLesen();
                    kontenStand = jetzt;
                }
                puffer.clear();
                int n = 0;
                for (auto const& a : aus)
                {
                    // Gebietskanäle (SW-759) und Bot-Antworten (SW-758) gehören gerade den Bots
                    if (!gBots && botKonten.count(a.konto) && a.art != SwSchankraum::Art::Gebiet && a.art != SwSchankraum::Art::BotAntwort)
                        continue;
                    std::string const j = JsonZeile(a);
                    Befehl(puffer, {&rpush, &kAus, &j});
                    ++n;
                }
                if (n > 0)
                {
                    Befehl(puffer, {&ltrim, &kAus, &vonLtrim, &bisLtrim});
                    bool ok = v.Senden(puffer);
                    for (int i = 0; ok && i < n + 1; ++i)
                    {
                        Antwort a;
                        ok = v.Lesen(a);
                        if (ok && a.typ == '-' && !warnAntwort)
                        {
                            warnAntwort = true;
                            LOG_WARN("module", "mod-sw-schankraum: Redis meldet beim Schreiben: {}", a.text);
                        }
                    }
                    if (!ok)
                    {
                        verlust("Schreiben fehlgeschlagen");
                        continue;
                    }
                }
            }

            // Redis → Spiel
            if (jetzt >= naechsteAbfrage)
            {
                naechsteAbfrage = jetzt + std::chrono::milliseconds(gEingangMs);
                puffer.clear();
                Befehl(puffer, {&lpop, &kEin, &anzahl});
                Antwort a;
                if (!v.Senden(puffer) || !v.Lesen(a))
                {
                    verlust("Lesen fehlgeschlagen");
                    continue;
                }
                if (a.typ == '-')
                {
                    if (!warnAntwort)
                    {
                        warnAntwort = true;
                        LOG_WARN("module", "mod-sw-schankraum: Redis meldet beim Lesen: {}", a.text);
                    }
                }
                else if (!a.leer)
                {
                    std::vector<SwSchankraum::Ein> neu;
                    if (a.typ == '*')
                    {
                        for (std::string const& z : a.feld)
                        {
                            SwSchankraum::Ein e;
                            if (ZeileZerlegen(z, e))
                                neu.push_back(std::move(e));
                        }
                    }
                    else if (a.typ == '$')
                    {
                        SwSchankraum::Ein e;
                        if (ZeileZerlegen(a.text, e))
                            neu.push_back(std::move(e));
                    }
                    if (!neu.empty())
                    {
                        std::lock_guard<std::mutex> l(gEinMx);
                        for (auto& e : neu)
                            if (gEin.size() < MAX_EIN)
                                gEin.push_back(std::move(e));
                        gEinNeu = true;
                    }
                }
            }
        }
        gVerbunden = false;
    }
}

namespace SwSchankraum
{
    void Start()
    {
        if (gThread.joinable())
            return;
        if (!sConfigMgr->GetOption<bool>("SwSchankraum.Enable", false))
        {
            LOG_INFO("module", "mod-sw-schankraum: aus (SwSchankraum.Enable = 0)");
            return;
        }
        gHost = sConfigMgr->GetOption<std::string>("SwSchankraum.Redis.Host", "redis");
        gPort = uint16(sConfigMgr->GetOption<uint32>("SwSchankraum.Redis.Port", 6379));
        gGilde = sConfigMgr->GetOption<bool>("SwSchankraum.Gilde", true);
        gBots = sConfigMgr->GetOption<bool>("SwSchankraum.Bots", false);
        gFluestern = sConfigMgr->GetOption<bool>("SwSchankraum.Fluestern", false);
        gAnwesenheit = sConfigMgr->GetOption<bool>("SwSchankraum.Anwesenheit", false);
        gGebiete = sConfigMgr->GetOption<bool>("SwSchankraum.Gebiete", false);
        gBotFluestern = sConfigMgr->GetOption<bool>("SwSchankraum.BotFluestern", false);
        gEingangMs = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("SwSchankraum.Eingang.Ms", 500), 100, 10000);
        gKanaele.clear();
        gBeitritt.clear();
        bool const beitritt = sConfigMgr->GetOption<bool>("SwSchankraum.Beitritt", false);
        std::string const liste = sConfigMgr->GetOption<std::string>("SwSchankraum.Kanaele", "Welt");
        size_t von = 0;
        while (von <= liste.size())
        {
            size_t p = liste.find(',', von);
            if (p == std::string::npos)
                p = liste.size();
            std::string const name = Trim(liste.substr(von, p - von));
            std::string const n = KleinSchreiben(name);
            if (!n.empty() && gKanaele.insert(n).second && beitritt)
                gBeitritt.push_back(name);
            von = p + 1;
        }
        if (gHost.empty())
        {
            LOG_INFO("module", "mod-sw-schankraum: aus (SwSchankraum.Redis.Host leer)");
            return;
        }
        gHalt = false;
        gAktiv = true;
        gThread = std::thread(Schleife);
        LOG_INFO("module", "mod-sw-schankraum: an – Redis {}:{}, Gilde {}, {} Kanal/Kanäle, Bots {}, Flüstern {}, Anwesenheit {}, "
                 "Gebiete {}, Bot-Flüstern {}, Beitritt {}, Eingang alle {} ms",
                 gHost, gPort, gGilde ? "ja" : "nein", gKanaele.size(), gBots ? "ja" : "nein", gFluestern ? "ja" : "nein",
                 gAnwesenheit ? "ja" : "nein", gGebiete ? "ja" : "nein", gBotFluestern ? "ja" : "nein",
                 gBeitritt.empty() ? "nein" : "ja", gEingangMs);
    }

    void Stop()
    {
        if (!gThread.joinable())
            return;
        gAktiv = false;
        {
            std::lock_guard<std::mutex> l(gMx);
            gHalt = true;
        }
        gCv.notify_one();
        gThread.join();
    }

    bool An() { return gAktiv && gVerbunden; }
    bool Aktiv() { return gAktiv; }
    bool GildeSpiegeln() { return gGilde; }
    bool BotsSpiegeln() { return gBots; }
    bool Fluestern() { return gFluestern; }
    bool Anwesenheit() { return gAnwesenheit; }
    bool Gebiete() { return gGebiete; }
    bool BotFluestern() { return gBotFluestern; }

    std::vector<std::string> const& Beitritt() { return gBeitritt; }

    bool KanalGespiegelt(std::string const& name)
    {
        return !gKanaele.empty() && gKanaele.count(KleinSchreiben(name)) > 0;
    }

    void Abgeben(Aus&& a)
    {
        if (!An())
            return;
        {
            std::lock_guard<std::mutex> l(gMx);
            if (gAus.size() >= MAX_AUS)
                return;
            gAus.push_back(std::move(a));
        }
        gCv.notify_one();
    }

    bool Abholen(std::vector<Ein>& ziel)
    {
        if (!gEinNeu.load(std::memory_order_relaxed))
            return false;
        std::lock_guard<std::mutex> l(gEinMx);
        gEinNeu = false;
        ziel.swap(gEin);
        gEin.clear();
        return !ziel.empty();
    }
}
