/*
 * SW-688: Weltkarte live über Redis.
 *
 * Der Weltthread gibt jede Sekunde einen Schnappschuss aller Charaktere und Transporter ab (nur Zahlen kopieren, kein
 * SQL, kein Warten). Ein eigener Schreib-Thread baut daraus JSON und legt es in Redis ab:
 *   sw:karte:pos:gast        Bots außerhalb der GM-Insel (Gäste der Website)
 *   sw:karte:pos:angemeldet  alle Charaktere außerhalb der GM-Insel
 *   sw:karte:pos:gm          alle Charaktere
 * je {"t":<ms>,"p":[[guid,map,x,y,zone,area,hp,fl],…],"tr":[[guid,entry,map,x,y,o,faehrt,an_bord,periode,fortschritt],…]}
 * (fl: 1 = im Kampf, 2 = tot), SW-694 dazu "bg":[{m,i,ar,s,ab,l,r,e,pa,ph,px,w,sp:[[guid,team,kb,tode,hk,schaden,heilung],…]}]
 * je laufendem Schlachtfeld bzw. Arena (Gäste sehen nur die Werte der Bots), Ablauf nach SwLivemap.Redis.HaltenMs. Fehlt Redis, verwirft der Thread den Stand und
 * versucht es alle 5 s neu – die Welt merkt davon nichts. Gelesen von docker/cms/sw-takt.php (n=pos) und /livemap/pos.
 */
#pragma once

#include "Define.h"
#include <vector>

namespace SwKarteRedis
{
    struct Punkt
    {
        uint32 guid = 0, konto = 0, map = 0, zone = 0, area = 0;
        float x = 0, y = 0;
        uint8 hp = 0, fl = 0;
        bool kopflos = false;   // Sitzung ohne Client (Playerbots)
    };

    struct Schiff
    {
        uint32 guid = 0, entry = 0, map = 0, period = 0, progress = 0, players = 0;
        float x = 0, y = 0, o = 0;
        bool moving = false;
    };

    // SW-694: Schlachtfeld/Arena-Instanz, in der gerade jemand ist
    struct Wert
    {
        uint32 guid = 0, konto = 0, kb = 0, tode = 0, hk = 0, schaden = 0, heilung = 0;
        uint8 team = 0;   // 0 Allianz, 1 Horde
        bool kopflos = false;
    };
    struct Feld
    {
        uint32 map = 0, instanz = 0;
        uint8 status = 0;          // 2 wartet auf den Start, 3 läuft, 4 ist entschieden
        bool arena = false;
        int32 startIn = 0;         // ms bis zum Start (status 2)
        int32 laeuft = 0;          // ms seit dem Start (status 3)
        int32 rest = -1;           // ms bis zum Zeitende, -1 = ohne Zeitgrenze
        int32 endet = 0;           // ms, bis alle hinausgesetzt werden (status 4)
        int32 punkteA = -1, punkteH = -1, punkteMax = 0;   // -1 = kein Spielstand (Arena, Alterac, Strand …)
        char sieger = 0;           // 'A', 'H', 'N' (unentschieden) oder 0
        std::vector<Wert> werte;
    };

    void Start();   // Konfiguration lesen, Schreib-Thread starten (OnStartup)
    void Stop();    // Thread beenden (OnShutdown)
    bool An();
    // Weltthread: übergibt den Schnappschuss; ein noch nicht geschriebener älterer wird ersetzt
    void Abgeben(std::vector<Punkt>&& punkte, std::vector<Schiff>&& schiffe, std::vector<Feld>&& felder, uint64 ms);
}
