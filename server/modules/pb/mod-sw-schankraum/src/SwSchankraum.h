/*
 * mod-sw-schankraum (SW-704, C5a): Brücke zwischen Spiel und Schankraum über den Redis-Bus.
 * Vertrag: docs/schankraum-bruecke.md (ADR 0029/0030).
 *
 * Ablauf
 *   Spiel → Schankraum: PlayerScript-Haken (Gildenchat, Spielkanal) kopieren die Nachricht echter Spieler in eine
 *     Warteschlange (Mutex, nichts weiter). Der Redis-Thread schreibt sie als JSON per RPUSH nach sw:schankraum:aus
 *     und kürzt die Liste mit LTRIM auf 2000 Einträge.
 *   Schankraum → Spiel: derselbe Thread holt alle Eingang.Ms Millisekunden LPOP sw:schankraum:ein 50 und legt die
 *     zerlegten Zeilen in eine zweite Warteschlange. Der Weltthread (WorldScript::OnUpdate) liefert sie als
 *     Systemnachricht aus (Gilde grün, Kanal hellorange), Text "[Schankraum] <von>: <text>".
 *
 * Thread-Regeln: g_… der Warteschlangen nur unter ihrem Mutex (Blatt-Sperren, darunter wird nichts anderes
 * aufgerufen). Der Weltthread ruft nie Redis auf und wartet nie darauf. Ohne Redis oder mit Enable = 0 geschieht
 * nichts, die Hooks kehren sofort zurück.
 *
 * C5b (SW-745): Flüstern – Antwort im Spiel per `.sr <Name> <Text>` (art "fluestern" nach aus), Chat-Direktnachrichten
 *   kommen als art "fluestern" (oder Rückmeldung "hinweis") mit dem Spielkonto als Ziel. Anwesenheit – An-/Abmeldung
 *   echter Spieler und alle 60 s die volle Liste als art "anwesend". Beides hinter eigenen Schaltern.
 *
 * SW-759 Gebietskanäle: Kern-Haken Channel::SwGesagt (Kern-Patch 0017) meldet jede Nachricht in „Allgemein – <Gebiet>“
 *   und „Handel – Stadt“ von Spielern und Bots als art "gebiet" (mit Gebiet, Kanalart, bot). Zeilen "gebiet" aus dem
 *   Schankraum gehen als Systemnachricht an die echten Spieler der Fraktion in diesem Kanal (Handel: alle Städte).
 * SW-758 Flüstern an Bots: Zeile "botfluestern" → im Spiel flüstert der Hauptcharakter, ist er nicht im Spiel, nimmt
 *   pbc das Flüstern über SwSchankraumHaken an; die Antwort kommt als art "botantwort" zurück.
 *
 * Schalter: SwSchankraum.* in conf/mod_sw_schankraum.conf.dist. Log: Kategorie "module", "mod-sw-schankraum: …".
 */
#ifndef SW_SCHANKRAUM_H
#define SW_SCHANKRAUM_H

#include "Define.h"
#include <string>
#include <vector>

namespace SwSchankraum
{
    enum class Art : uint8 { Gilde, Kanal, Fluestern, Anwesend, Hinweis, Gebiet, BotFluestern, BotAntwort };
    enum Kanalart : uint8 { KANAL_ALLGEMEIN = 1, KANAL_HANDEL = 2 };   // ChatChannels.dbc: 1 General, 2 Trade

    // Eine Nachricht aus dem Spiel (Weltthread → Redis-Thread)
    struct Aus
    {
        uint64 ms = 0;
        uint32 guid = 0, konto = 0, gilde = 0;
        uint8 rasse = 0, klasse = 0, geschlecht = 0, fraktion = 0;   // fraktion: 0 Allianz, 1 Horde
        uint8 stufe = 0;            // SW-747: für „Im Spiel: Name (Stufe)“
        Art art = Art::Gilde;       // Gilde, Kanal, Fluestern (text = "<Name> <Text>" aus .sr), Anwesend
        bool online = false, voll = false;   // Anwesend: an/ab; voll = Teil der Minutenliste
        uint32 zone = 0;            // Gebiet: Zone des Sprechers
        uint8 kanalart = 0;         // Gebiet: KANAL_ALLGEMEIN/KANAL_HANDEL
        bool bot = false;           // Gebiet: Sprecher ist ein Bot (kopflose Sitzung)
        uint32 ziel = 0;            // BotAntwort: Hauptcharakter (GUID), an den der Bot antwortet
        bool hinweis = false;       // BotAntwort: Systemhinweis statt Antwort des Bots
        std::string name, kanal, text;
    };

    // Eine Zeile aus dem Schankraum (Redis-Thread → Weltthread)
    struct Ein
    {
        Art art = Art::Gilde;       // Gilde, Kanal, Fluestern, Hinweis
        uint32 gilde = 0;
        uint32 konto = 0;           // Fluestern/Hinweis: Spielkonto des Empfängers
        uint8 fraktion = 0;
        uint32 zone = 0;            // Gebiet: Zone (0 bei Handel = alle Städte)
        uint8 kanalart = 0;         // Gebiet
        uint32 bot = 0, absender = 0;   // BotFluestern: GUID des Bots und des Hauptcharakters
        std::string kanal, von, text;
    };

    void Start();                       // Konfiguration lesen, Thread starten (WorldScript::OnStartup)
    void Stop();                        // Thread beenden (OnShutdown)
    bool An();                          // Hauptschalter an und Redis verbunden (für die Hooks, ohne Sperre)
    bool Aktiv();                       // Hauptschalter an (Redis kann gerade fehlen)
    bool GildeSpiegeln();
    bool BotsSpiegeln();
    bool Fluestern();                   // SwSchankraum.Fluestern
    bool Anwesenheit();                 // SwSchankraum.Anwesenheit
    bool KanalGespiegelt(std::string const& name);   // Name in SwSchankraum.Kanaele (Groß/Klein egal)
    std::vector<std::string> const& Beitritt();      // Kanäle, denen echte Spieler beim Anmelden beitreten (leer = aus)
    bool Gebiete();                     // SwSchankraum.Gebiete (SW-759)
    bool BotFluestern();                // SwSchankraum.BotFluestern (SW-758)

    void Abgeben(Aus&& a);              // Weltthread: nur kopieren; wird verworfen, wenn Redis fehlt oder die Schlange voll ist
    bool Abholen(std::vector<Ein>& ziel);   // Weltthread: übernimmt, was der Thread aus Redis geholt hat

    void AddScripts();
    void AddHandel();   // SW-824, SwSchankraumHandel.cpp
}

#endif
