# SPIRIT IPMR (Sprach-Codec des 3.3.5a-Clients)

Diese Dateien stammen aus einer öffentlichen Dekompilierung des WoW-3.3.5a-Clients
(„wowdecomp“, `Engine/Source/ComSat/SPIRIT/` und `ComSatSpirit.h`, hier aus
`STRHercules/wowdecomp`). Geändert sind nur die Include-Pfade und `spirit_sse.h`
(Ersatz der SSE-Befehle für ARM).

Der Code gehört Blizzard Entertainment bzw. SPIRIT DSP und hat keine Lizenz zur Weitergabe.
Er ist nur für diesen privaten Server gedacht: nicht veröffentlichen, nicht weitergeben.

mod-voicechat benutzt nur den Decoder, um die Sprache der Spieler für die Spracherkennung
(whisper) lesbar zu machen. Aufruf wie in `ComSatSoundCODEC.cpp`: ein Paket = 100 ms,
fünf 20-ms-Rahmen, 8 kHz, dekodiert solange `bits - verbraucht >= 72`.
