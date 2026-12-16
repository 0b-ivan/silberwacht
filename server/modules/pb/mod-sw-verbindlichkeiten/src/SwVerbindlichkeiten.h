/*
 * mod-sw-verbindlichkeiten (SW-585/SW-586): Bots stehen zu dem, was sie im Chat zusagen.
 *
 * Die Chat-KI (mod-ollama-chat) bekommt vor ihrer Antwort die Lage des Bots (Reisezeit zum Spieler und zu
 * vorgeschlagenen Treffpunkten, Hinderungsgründe, laufende Verbindlichkeit) und setzt an den Anfang einer Zusage ein
 * unsichtbares Kennzeichen [zusage:kommen|helfen|duell|treffen:ORT] oder [absage]. Das Modul prüft die Zusage hart
 * nach (Verbindlichkeiten.MaxMinuten, Vorgabe 15) – ist es zu weit, wird aus der Antwort eine ehrliche Absage mit Ort
 * und Kartenkoordinaten. Eine gültige Zusage wird zur Verbindlichkeit: der Bot reist echt hin (Navi,
 * SwSchiff::Reisen), der Wille ruht so lange; am Ziel lädt er den Spieler in die Gruppe ein (führt der Spieler schon
 * eine Gruppe, bittet er per Flüstern um Einladung und nimmt sie an) und gibt ihm die Führung. Beim Duell fordert er
 * ihn dort heraus. Schafft er es nicht in der Frist (Reisezeit × 2 + 5 min), sagt er ehrlich ab.
 *
 * Termine (SW-587): Kennzeichen mit „@TT.MM. HH:MM“ (bis Termin.MaxTage im Voraus, Reise bis Termin.MaxMinuten, Abstand
 * Termin.AbstandMinuten). Gespeichert in acore_characters.sw_verbindlichkeit (überlebt Neustart). Der Bot wird
 * rechtzeitig eingeloggt (SwKeepOnline), hält sich Termin.FreihaltenMinuten vorher frei (keine Schlachtfelder, keine
 * fremden Gruppen), erinnert den Spieler beim Einloggen am Termintag und 10 min vorher und geht zur Losgehzeit
 * (Reisezeit + 10 min) los. Am Treffpunkt wartet er Termin.WarteMinuten; kommt der Spieler nicht, ist er versetzt.
 * Dungeons (LFGDungeons, Normalmodus): nur bei passender Stufe und im Kapitel offen; Treffen am Eingang.
 *
 * Schalter „verbindlichkeiten“ (SwSchalter, docs/schalter.md): entscheidend ist der beteiligte echte Spieler. Gilt der
 * Schalter für ihn nicht, bekommt die Chat-KI keine Lage, eine Zusage wird nicht eingetragen und eine laufende endet.
 *
 * Anbindung: Playerbots und mod-ollama-chat rufen nur die Haken-Tafel (SwVerbindlichkeitHaken.h in mod-playerbots);
 * AddScripts() trägt die Funktionen dort ein. Log „[SW Verbindlichkeiten] …“, Konsole „playerbots rndbot wort …“.
 *
 * Alle Aufrufe aus dem Welt-Thread, außer KennzeichenLoesen/Aktiv/Erwartet (jeder Thread, nur unter Sperre).
 */

#ifndef SW_VERBINDLICHKEITEN_H
#define SW_VERBINDLICHKEITEN_H

#include "Define.h"
#include "SwVerbindlichkeitHaken.h"
#include <string>

class Player;

namespace SwVerbindlichkeit
{
    constexpr char const* SCHALTER = "verbindlichkeiten";

    // Verbindlichkeiten.Enable
    bool An();
    // An() und Schalter gilt für diesen echten Spieler
    bool Gilt(Player const* spieler);

    std::string Lage(Player* bot, Player* spieler, std::string const& nachricht, bool direkt);
    std::string KennzeichenLoesen(std::string& text);
    SwVerbindlichkeitHaken::Entscheidung Pruefen(Player* bot, Player* spieler, std::string const& kennzeichen,
                                                 std::string& text);
    void Uebernehmen(Player* bot, Player* spieler, SwVerbindlichkeitHaken::Entscheidung const& e);
    bool Aktiv(uint32 botGuid);
    bool Erwartet(uint32 botGuid, uint32 spielerGuid);
    // SW-587: Termin steht an oder läuft – nicht ausloggen, nicht neu ausstatten
    bool MussOnline(uint32 botGuid);
    // SW-587: in Kürze verabredet – keine Schlachtfeld-Anmeldung (anderer 0), keine Einladung von anderer
    bool Freihalten(uint32 botGuid, uint32 andererGuid);
    // „wort status|termine“ / „wort <Bot> <Spieler> kommen|helfen|duell|treffen:<Ort>|dungeon:<Name>[@TT.MM. HH:MM]|absage“
    bool Konsole(std::string const& args);

    void AddScripts();
}

#endif
