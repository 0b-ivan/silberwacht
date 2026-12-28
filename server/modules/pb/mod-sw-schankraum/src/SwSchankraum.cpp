/*
 * mod-sw-schankraum – Haken und Auslieferung im Weltthread (siehe SwSchankraum.h).
 *
 * Haken (Kern mod-playerbots/azerothcore-wotlk, ScriptDefines/PlayerScript.h):
 *   PLAYERHOOK_CAN_PLAYER_USE_GUILD_CHAT   OnPlayerCanUseChat(Player*, uint32 type, uint32 lang, std::string& msg, Guild*)
 *   PLAYERHOOK_CAN_PLAYER_USE_CHANNEL_CHAT OnPlayerCanUseChat(Player*, uint32 type, uint32 lang, std::string& msg, Channel*)
 * Aufgerufen aus WorldSession::HandleMessagechatOpcode (Handlers/ChatHandler.cpp), also nur für Nachrichten, die ein
 * Client (oder eine Bot-Sitzung über das Paket) schickt, kurz bevor Guild::BroadcastToGuild / Channel::Say sendet.
 * Beide Haken geben immer true zurück – sie verändern oder blockieren nichts.
 *
 * Auslieferung: Systemnachricht (CHAT_MSG_SYSTEM) an die Spieler, nicht über CHAT_MSG_GUILD/CHANNEL mit leerem
 * Absender – das zeigt der 3.3.5a-Client ohne Absender-GUID nicht sicher an. Bot-Sitzungen (IsHeadless) bekommen nichts.
 */
#include "SwSchankraum.h"
#include "Channel.h"
#include "ChannelMgr.h"
#include "Chat.h"
#include "ChatCommand.h"
#include "Guild.h"
#include "ObjectAccessor.h"
#include "Player.h"
#include "ScriptMgr.h"
#include "SwSchankraumHaken.h"
#include "WorldPacket.h"
#include "WorldSession.h"
#include <chrono>
#include <shared_mutex>
#include <string>
#include <unordered_map>
#include <vector>

namespace
{
    // Mitgliedschaft im Kanal: Channel::IsOn ist privat, eine öffentliche Prüfung (HasMember) gibt es bisher nur im
    // nicht committeten Voicechat-Patch 0009. Statt eines eigenen Core-Patches (der mit 0009 kollidieren würde) holt
    // eine explizite Template-Instanziierung den Zeiger auf IsOn – dort gilt die Zugriffsprüfung nicht (C++ [temp.spec]).
    // Sobald HasMember im Core committet ist: hierauf umstellen.
    struct SwKanalIsOn { using typ = bool (Channel::*)(ObjectGuid) const; friend typ SwHole(SwKanalIsOn); };
    template <typename Marke, typename Marke::typ Zeiger>
    struct SwZugriff { friend typename Marke::typ SwHole(Marke) { return Zeiger; } };
    template struct SwZugriff<SwKanalIsOn, &Channel::IsOn>;

    bool Mitglied(Channel const* k, ObjectGuid g) { return k && (k->*SwHole(SwKanalIsOn{}))(g); }

    constexpr char const* FARBE_GILDE = "|cff40ff40";
    constexpr char const* FARBE_KANAL = "|cffffc0c0";
    constexpr char const* FARBE_FLUESTERN = "|cffff80ff";   // wie Flüstern im Spiel
    constexpr uint32 LISTE_MS = 60000;                     // Anwesenheit: volle Liste alle 60 s
    constexpr size_t MAX_TEXT = 240;   // Bytes, wie die Brücke (sie kürzt auf 240 Zeichen)

    // Gemeinsame Prüfung der Haken: Schalter, Sprache, Text, Bot
    bool Spiegelbar(Player* p, uint32 lang, std::string const& msg)
    {
        if (!SwSchankraum::An() || !p || lang == LANG_ADDON || msg.empty())
            return false;
        WorldSession* s = p->GetSession();
        if (!s || !p->CanSpeak())   // stumm geschaltet: auch nicht im Schankraum
            return false;
        // Bots: Playerbots-Sitzungen sind kopflos; Konten RNDBOT* sortiert der Thread aus (Konten aus der Anmelde-DB)
        if (s->IsHeadless() && !SwSchankraum::BotsSpiegeln())
            return false;
        return true;
    }

    SwSchankraum::Aus Grundlage(Player* p, std::string const& msg)
    {
        SwSchankraum::Aus a;
        a.ms = uint64(std::chrono::duration_cast<std::chrono::milliseconds>(
                          std::chrono::system_clock::now().time_since_epoch()).count());
        a.guid = p->GetGUID().GetCounter();
        a.konto = p->GetSession()->GetAccountId();
        a.name = p->GetName();
        a.rasse = p->getRace();
        a.klasse = p->getClass();
        a.stufe = p->GetLevel();
        a.geschlecht = p->getGender();
        a.fraktion = p->GetTeamId() == TEAM_HORDE ? 1 : 0;
        a.text = msg;
        return a;
    }

    // Kürzt auf höchstens MAX_TEXT Bytes, nicht mitten in einem UTF-8-Zeichen
    std::string Kuerzen(std::string const& s)
    {
        if (s.size() <= MAX_TEXT)
            return s;
        size_t n = MAX_TEXT;
        while (n > 0 && (static_cast<unsigned char>(s[n]) & 0xC0) == 0x80)
            --n;
        return s.substr(0, n);
    }

    // Allein stehendes '|' verdoppeln (kein Farb-/Linkcode aus dem Chat), '||' bleibt
    std::string Pipes(std::string const& s)
    {
        std::string r;
        r.reserve(s.size() + 4);
        for (size_t i = 0; i < s.size(); ++i)
        {
            if (s[i] != '|')
                r += s[i];
            else if (i + 1 < s.size() && s[i + 1] == '|')
            {
                r += "||";
                ++i;
            }
            else
                r += "||";
        }
        return r;
    }

    class SwSchankraumSpieler : public PlayerScript
    {
    public:
        SwSchankraumSpieler()
            : PlayerScript("SwSchankraumSpieler", { PLAYERHOOK_CAN_PLAYER_USE_GUILD_CHAT, PLAYERHOOK_CAN_PLAYER_USE_CHANNEL_CHAT,
                                                    PLAYERHOOK_ON_LOGIN, PLAYERHOOK_ON_LOGOUT })
        {
        }

        // Anwesenheit (C5b): nur echte Spieler (Bot-Sitzungen kopflos, RNDBOT-Konten sortiert der Thread aus)
        static void Anwesend(Player* p, bool online)
        {
            if (!SwSchankraum::An() || !SwSchankraum::Anwesenheit() || !p || !p->GetSession() || p->GetSession()->IsHeadless())
                return;
            SwSchankraum::Aus a = Grundlage(p, std::string());
            a.art = SwSchankraum::Art::Anwesend;
            a.online = online;
            SwSchankraum::Abgeben(std::move(a));
        }

        // Gespiegelte Kanäle („Welt“) sind selbst angelegt, der Client betritt sie nicht von allein: echte Spieler beim
        // Anmelden hineinsetzen, sonst liest im Spiel niemand mit. Schreiben: siehe SwSchankraumPakete. Rechte (kein Besitzer, kein Passwort, keine
        // Beitrittsmeldungen): Tabelle channels_rights, sql/characters/2026-12-22-sw-weltkanal.sql
        static void KanaeleBetreten(Player* p)
        {
            if (!SwSchankraum::Aktiv() || !p || !p->GetSession() || p->GetSession()->IsHeadless())
                return;
            ChannelMgr* mgr = ChannelMgr::forTeam(p->GetTeamId());
            if (!mgr)
                return;
            for (std::string const& name : SwSchankraum::Beitritt())
                if (Channel* k = mgr->GetJoinChannel(name, 0))
                    if (!Mitglied(k, p->GetGUID()))
                        k->JoinChannel(p, "");
        }

        void OnPlayerLogin(Player* player) override
        {
            KanaeleBetreten(player);
            Anwesend(player, true);
        }
        void OnPlayerLogout(Player* player) override { Anwesend(player, false); }

        // Gildenchat (CHAT_MSG_GUILD; Offiziere und Addon-Text nicht)
        bool OnPlayerCanUseChat(Player* player, uint32 type, uint32 lang, std::string& msg, Guild* guild) override
        {
            if (type != CHAT_MSG_GUILD || !guild || !SwSchankraum::GildeSpiegeln() || !Spiegelbar(player, lang, msg))
                return true;
            SwSchankraum::Aus a = Grundlage(player, msg);
            a.art = SwSchankraum::Art::Gilde;
            a.gilde = guild->GetId();
            SwSchankraum::Abgeben(std::move(a));
            return true;
        }

        // Spielkanal aus SwSchankraum.Kanaele (CHAT_MSG_CHANNEL)
        bool OnPlayerCanUseChat(Player* player, uint32 type, uint32 lang, std::string& msg, Channel* channel) override
        {
            if (type != CHAT_MSG_CHANNEL || !channel || !Spiegelbar(player, lang, msg) ||
                !SwSchankraum::KanalGespiegelt(channel->GetName()))
                return true;
            SwSchankraum::Aus a = Grundlage(player, msg);
            a.art = SwSchankraum::Art::Kanal;
            a.kanal = channel->GetName();
            SwSchankraum::Abgeben(std::move(a));
            return true;
        }
    };

    // Der 3.3.5a-Client übernimmt einen Kanal nur, wenn er den Beitritt selbst angefragt hat. Das YOU_JOINED aus
    // KanaeleBetreten verwirft er (kein Eintrag in der Kanalliste, kein Schreiben), und ein /beitreten danach endete mit
    // „bereits im Channel“. Die Mitgliedschaft vom Anmelden bleibt (darüber kommt der Schankraum im Spiel an); fragt der
    // Client selbst an, bekommt er hier die Bestätigung, die ihm fehlt. Am echten Client geprüft (28.12.2026).
    class SwSchankraumPakete : public ServerScript
    {
    public:
        SwSchankraumPakete() : ServerScript("SwSchankraumPakete", { SERVERHOOK_CAN_PACKET_RECEIVE }) { }

        // CMSG_JOIN_CHANNEL läuft im Welt-Thread (PROCESS_THREADUNSAFE); alle anderen Pakete gehen sofort durch
        bool CanPacketReceive(WorldSession* session, WorldPacket const& packet) override
        {
            if (packet.GetOpcode() != CMSG_JOIN_CHANNEL || !SwSchankraum::Aktiv() || SwSchankraum::Beitritt().empty())
                return true;
            Player* p = session ? session->GetPlayer() : nullptr;
            if (!p || session->IsHeadless())
                return true;

            WorldPacket lesen(packet);   // Kopie: der Lesezeiger des Originals gehört dem Handler
            uint32 id;
            uint8 unbekannt1, unbekannt2;
            std::string name;
            lesen >> id >> unbekannt1 >> unbekannt2 >> name;
            if (id || !SwSchankraum::KanalGespiegelt(name))
                return true;

            ChannelMgr* mgr = ChannelMgr::forTeam(p->GetTeamId());
            Channel* k = mgr ? mgr->GetChannel(name, p, false) : nullptr;
            if (!Mitglied(k, p->GetGUID()))
                return true;   // noch nicht drin: normaler Beitritt

            WorldPacket data(SMSG_CHANNEL_NOTIFY, 1 + k->GetName().size() + 1 + 1 + 4 + 4);   // wie Channel::MakeYouJoined
            data << uint8(CHAT_YOU_JOINED_NOTICE) << k->GetName() << uint8(k->GetFlags()) << uint32(k->GetChannelId()) << uint32(0);
            session->SendPacket(&data);
            return false;
        }
    };

    uint64 JetztMs()
    {
        return uint64(std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::system_clock::now().time_since_epoch()).count());
    }

    // ------------------------------------------------------------------ SW-759 Gebietskanäle
    // Kern-Haken Channel::SwGesagt: jede Nachricht in „Allgemein – <Gebiet>“ und „Handel – Stadt“, von Spielern und Bots.
    // Läuft im Thread des Sprechers (Bots: Map-Thread) – hier nur kopieren, Abgeben sperrt kurz.
    void KanalGesagt(Channel const* k, Player* p, ObjectGuid /*guid*/, std::string const& text, uint32 lang)
    {
        if (!k || !p || lang == LANG_ADDON || text.empty() || !SwSchankraum::An() || !SwSchankraum::Gebiete())
            return;
        uint32 const id = k->GetChannelId();
        if (id != SwSchankraum::KANAL_ALLGEMEIN && id != SwSchankraum::KANAL_HANDEL)
            return;
        WorldSession* s = p->GetSession();
        if (!s || !p->IsInWorld())
            return;
        SwSchankraum::Aus a = Grundlage(p, text);
        a.art = SwSchankraum::Art::Gebiet;
        a.kanal = k->GetName();
        a.kanalart = uint8(id);
        a.zone = p->GetZoneId();
        a.bot = s->IsHeadless();
        SwSchankraum::Abgeben(std::move(a));
    }

    // ------------------------------------------------------------------ SW-758 Flüstern von der Website an Bots
    // Hauptcharakter (GUID) → Zeitpunkt des letzten Web-Flüsterns; nur Welt-Thread. Antworten von Bots an diese
    // Charaktere gehen 30 Minuten lang auch an die Website.
    std::unordered_map<uint32, uint64> gWebZiele;
    constexpr uint64 WEB_ZIEL_MS = 30 * 60 * 1000;

    void BotAntwortAbgeben(Player* bot, uint32 ziel, std::string const& text, bool hinweis, uint32 botGuid = 0, uint8 fraktion = 0)
    {
        SwSchankraum::Aus a;
        if (bot && bot->GetSession())
            a = Grundlage(bot, text);
        else
        {
            a.ms = JetztMs();
            a.guid = botGuid;
            a.fraktion = fraktion;
            a.text = text;
        }
        a.art = SwSchankraum::Art::BotAntwort;
        a.ziel = ziel;
        a.hinweis = hinweis;
        SwSchankraum::Abgeben(std::move(a));
    }

    // Eintrag in SwSchankraumHaken (pbc ruft das nach jedem Bot-Flüstern; auch wenn der Charakter im Spiel ist)
    void BotAntwort(Player* bot, uint32 ziel, std::string const& text)
    {
        auto it = gWebZiele.find(ziel);
        if (it == gWebZiele.end() || text.empty())
            return;
        if (JetztMs() - it->second > WEB_ZIEL_MS)
        {
            gWebZiele.erase(it);
            return;
        }
        BotAntwortAbgeben(bot, ziel, text, false);
    }

    void BotFluesternAusfuehren(SwSchankraum::Ein const& z)
    {
        Player* bot = ObjectAccessor::FindPlayer(ObjectGuid::Create<HighGuid::Player>(z.bot));
        WorldSession* bs = bot ? bot->GetSession() : nullptr;
        if (!bot || !bot->IsInWorld() || !bs || !bs->IsHeadless())
        {
            BotAntwortAbgeben(nullptr, z.absender, "ist gerade nicht in der Welt.", true, z.bot, z.fraktion);
            return;
        }
        if ((bot->GetTeamId() == TEAM_HORDE ? 1 : 0) != z.fraktion)
        {
            BotAntwortAbgeben(bot, z.absender, "gehört zur anderen Fraktion – flüstern geht nur in der eigenen.", true);
            return;
        }
        gWebZiele[z.absender] = JetztMs();
        if (!SwSchankraumHaken::WebFluestern(bot, z.absender, z.von, Kuerzen(z.text)))
        {
            gWebZiele.erase(z.absender);
            BotAntwortAbgeben(bot, z.absender, "antwortet gerade nicht.", true);
        }
    }

    struct Auslieferung
    {
        SwSchankraum::Art art = SwSchankraum::Art::Gilde;
        uint32 gilde = 0, konto = 0;
        Channel* kanal = nullptr;
        // SW-759 Gebiet: Kanäle mit dieser DBC-ID der Fraktion (Namen je Sprache verschieden), Zone bei Allgemein
        std::vector<Channel*> kanaele;
        uint32 zone = 0;
        TeamId team = TEAM_NEUTRAL;
        WorldPacket paket;
    };

    void Ausliefern(std::vector<SwSchankraum::Ein> const& zeilen)
    {
        std::vector<Auslieferung> aus;
        aus.reserve(zeilen.size());
        for (auto const& z : zeilen)
        {
            using SwSchankraum::Art;
            if (z.art == Art::BotFluestern)
            {
                if (SwSchankraum::BotFluestern())
                    BotFluesternAusfuehren(z);
                continue;
            }
            Auslieferung a;
            a.art = z.art;
            std::string text;
            if (z.art == Art::Gebiet)
            {
                if (!SwSchankraum::Gebiete())
                    continue;
                a.team = z.fraktion == 1 ? TEAM_HORDE : TEAM_ALLIANCE;
                a.zone = z.kanalart == SwSchankraum::KANAL_ALLGEMEIN ? z.zone : 0;
                if (ChannelMgr* mgr = ChannelMgr::forTeam(a.team))
                    for (auto const& [name, k] : mgr->GetChannels())
                        if (k && k->GetChannelId() == z.kanalart)
                            a.kanaele.push_back(k);
                if (a.kanaele.empty())
                    continue;
            }
            else if (z.art == Art::Fluestern || z.art == Art::Hinweis)
            {
                a.konto = z.konto;
                text = z.art == Art::Fluestern
                           ? std::string(FARBE_FLUESTERN) + "[Schankraum] " + Pipes(z.von) + " flüstert: " + Pipes(Kuerzen(z.text)) + "|r"
                           : std::string(FARBE_FLUESTERN) + "[Schankraum] " + Pipes(Kuerzen(z.text)) + "|r";
            }
            else if (z.art == Art::Gilde)
            {
                if (!SwSchankraum::GildeSpiegeln())
                    continue;
                a.gilde = z.gilde;
            }
            else
            {
                if (!SwSchankraum::KanalGespiegelt(z.kanal))
                    continue;
                ChannelMgr* mgr = ChannelMgr::forTeam(z.fraktion == 1 ? TEAM_HORDE : TEAM_ALLIANCE);
                a.kanal = mgr ? mgr->GetChannel(z.kanal, nullptr, false) : nullptr;   // pkt = false: kein Spieler nötig
                if (!a.kanal)
                    continue;
            }
            if (text.empty())
                text = std::string(z.art == Art::Gilde ? FARBE_GILDE : FARBE_KANAL) + "[Schankraum] " + Pipes(z.von) + ": " +
                       Pipes(Kuerzen(z.text)) + "|r";
            ChatHandler::BuildChatPacket(a.paket, CHAT_MSG_SYSTEM, LANG_UNIVERSAL, static_cast<WorldObject const*>(nullptr),
                                         static_cast<WorldObject const*>(nullptr), text);
            aus.push_back(std::move(a));
        }
        if (aus.empty())
            return;

        std::shared_lock<std::shared_mutex> lock(*HashMapHolder<Player>::GetLock());
        for (auto const& [guid, p] : ObjectAccessor::GetPlayers())
        {
            WorldSession* s = p ? p->GetSession() : nullptr;
            if (!p || !p->IsInWorld() || !s || s->PlayerLogout() || s->IsHeadless())
                continue;
            for (auto& a : aus)
            {
                bool an = false;
                if (a.art == SwSchankraum::Art::Gebiet)
                {
                    if (p->GetTeamId() == a.team && (!a.zone || p->GetZoneId() == a.zone))
                        for (Channel* k : a.kanaele)
                            if (Mitglied(k, p->GetGUID()))
                            {
                                an = true;
                                break;
                            }
                }
                else
                    an = a.art == SwSchankraum::Art::Gilde   ? p->GetGuildId() == a.gilde
                         : a.art == SwSchankraum::Art::Kanal ? Mitglied(a.kanal, p->GetGUID())
                                                             : s->GetAccountId() == a.konto;
                if (an)
                    p->SendDirectMessage(&a.paket);
            }
        }
    }

    class SwSchankraumWelt : public WorldScript
    {
    public:
        SwSchankraumWelt() : WorldScript("SwSchankraumWelt", { WORLDHOOK_ON_STARTUP, WORLDHOOK_ON_UPDATE, WORLDHOOK_ON_SHUTDOWN }) { }

        void OnStartup() override
        {
            SwSchankraum::Start();
            if (SwSchankraum::Aktiv() && SwSchankraum::Gebiete())
                Channel::SwGesagt() = &KanalGesagt;                      // Kern-Patch 0017
            if (SwSchankraum::Aktiv() && SwSchankraum::BotFluestern())
                SwSchankraumHaken::Tafel().botAntwort = &BotAntwort;    // pbc-Patch 0026
        }
        void OnShutdown() override { SwSchankraum::Stop(); }

        void OnUpdate(uint32 diff) override
        {
            if (!SwSchankraum::Aktiv())
                return;
            // Anwesenheit: volle Liste, damit die Brücke nach eigenem Neustart oder verlorener Abmeldung stimmt
            if (SwSchankraum::Anwesenheit() && (listeMs += diff) >= LISTE_MS)
            {
                listeMs = 0;
                ListeAbgeben();
            }
            std::vector<SwSchankraum::Ein> zeilen;
            if (SwSchankraum::Abholen(zeilen))
                Ausliefern(zeilen);
        }

    private:
        uint32 listeMs = 0;

        static void ListeAbgeben()
        {
            if (!SwSchankraum::An())
                return;
            std::vector<SwSchankraum::Aus> liste;
            {
                std::shared_lock<std::shared_mutex> lock(*HashMapHolder<Player>::GetLock());
                for (auto const& [guid, p] : ObjectAccessor::GetPlayers())
                {
                    WorldSession* s = p ? p->GetSession() : nullptr;
                    if (!p || !p->IsInWorld() || !s || s->PlayerLogout() || s->IsHeadless())
                        continue;
                    SwSchankraum::Aus a = Grundlage(p, std::string());
                    a.art = SwSchankraum::Art::Anwesend;
                    a.online = true;
                    a.voll = true;
                    liste.push_back(std::move(a));
                }
            }
            for (auto& a : liste)
                SwSchankraum::Abgeben(std::move(a));
        }
    };

    // .sr <Name> <Text> (C5b): Antwort an einen Schankraum-Nutzer; den Namen trennt die Brücke ab (Namen mit Leerzeichen
    // möglich). Sie meldet „An …“ oder einen Fehler als art hinweis zurück.
    using namespace Acore::ChatCommands;

    class SwSchankraumBefehle : public CommandScript
    {
    public:
        SwSchankraumBefehle() : CommandScript("SwSchankraumBefehle") { }

        ChatCommandTable GetCommands() const override
        {
            static ChatCommandTable befehle = { { "sr", HandleSr, SEC_PLAYER, Console::No } };
            return befehle;
        }

        static bool HandleSr(ChatHandler* handler, Tail rest)
        {
            Player* p = handler->GetSession() ? handler->GetSession()->GetPlayer() : nullptr;
            if (!p)
                return false;
            if (!SwSchankraum::An() || !SwSchankraum::Fluestern())
            {
                handler->SendSysMessage("Flüstern in den Schankraum ist gerade aus.");
                return true;
            }
            std::string text(rest);
            if (text.find_first_not_of(' ') == std::string::npos || text.find(' ') == std::string::npos)
            {
                handler->SendSysMessage("Flüstern in den Schankraum: .sr <Name> <Text>");
                return true;
            }
            if (!p->CanSpeak())
                return true;
            SwSchankraum::Aus a = Grundlage(p, text);
            a.art = SwSchankraum::Art::Fluestern;
            SwSchankraum::Abgeben(std::move(a));
            return true;
        }
    };
}

void SwSchankraum::AddScripts()
{
    new SwSchankraumSpieler();
    new SwSchankraumPakete();
    new SwSchankraumWelt();
    new SwSchankraumBefehle();
    AddHandel();   // SW-824
}
