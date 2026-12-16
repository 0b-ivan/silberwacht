# SW-8: RAG für Bot-Gespräche: passendes Wissen je Gespräch nachschlagen statt fester Prompts

- Art: idee · Bereich: bots · Stand beim Export: erledigt
- Angelegt 25.11.2026, zuletzt geändert 30.11.2026
- Übergeordnet: SW-45 Bot-Wissen: Bots wissen nur, was die Welt im aktuellen Kapitel hergibt
- Commits: 9d16046

Idee Ivan 25.11. (aus SW-7): Bots bekommen heute festes Weltwissen je Kapitel in den Systemprompt (SW-1, tools/weltwissen.py) plus Sperrliste. Eine RAG-Stufe würde je Gespräch die passenden Einträge suchen (Ort, Quest, NPC, Dungeon der aktuellen Phase, eigene Erinnerungen mod_pbc_memories/chronicle, Beziehungen zum Gegenüber) und nur diese mitgeben. Vorschlag: zuerst Volltextsuche in MySQL (FULLTEXT, deDE-Tabellen + Kapitel-Filter), Vektorsuche erst, wenn das nicht reicht – dem Live-Server hat keine GPU. Eine Graph-Datenbank braucht es für die Beziehungen nicht: 45 000 Paare in mod_pbc_bot_bonds sind für MySQL klein.

## Kommentar Claude 25.11.2026

Übernommen: Bestandsaufnahme, Vorschlag (FULLTEXT mit Kapitel-Filter zuerst), Prototyp nur auf Staging.

## Kommentar Claude 25.11.2026

VORSCHLAG SW-8: RAG-Stufe für die Bot-Gespräche (25.11., Prototyp nur auf Staging, nichts auf Live)

1) BESTANDSAUFNAHME: So kommt heute Wissen in die Prompts
- WICHTIGSTER BEFUND: Auf Silberwacht beantwortet mod-pbc die Gespräche mit Spielern: Flüstern, /s und Gruppe. Im e2e-Test
  liefen Flüstern, /s in Goldhain und zwei Gruppenfragen alle über mod-pbc, `.ollama status` zählte danach 0 Anfragen.
  mod-ollama-chat antwortet Spielern nur in Kanälen (Allgemein/Handel, P60 %) und in der Gilde. Dazu kommen Bot-zu-Bot-Chat
  und das Stadtgerede (Patch 0001: Say/Yell von Spielern P0 %).
- mod-pbc: Main.system (+ Epoche/Weltstand als .custom.txt aus guc setup_weltwissen) + ALLE Erinnerungen (mod_pbc_memories,
  bis PBC.MaxMemoriesCtx = 8192 Token) + Beziehungen (mod_pbc_relationships, Staging 422 für 279 Bots) + Chronik
  (mod_pbc_chronicle, 2 Kapitel in der Karte) + Verlauf. Sperrliste PBC.BlockedTerms (0010). Bindungen aus Spieldaten ohne
  LLM (0009/0011, mod_pbc_bot_bonds → Text in mod_pbc_relationships). Ort und Quest kennt pbc nur als Namen.
- mod-ollama-chat (GenerateBotPrompt, Welt-Thread): SystemPrompt + Weltstand (~700 Zeichen fest in jedem Prompt) + Vorlage
  (Bot/Spieler, Ortsname, Gold, Gilde) + Verlauf + Stimmung + eigene Erinnerungen/Beziehungen (mod_ollama_chat_memories/
  relationships, Patch 0006, auf Staging leer) + Stimme + Gesten. Antworten mit gesperrten Namen verwirft 0007.
  Upstream hat schon eine RAG-Stufe (mod-ollama-chat_rag.cpp): englische JSON-Dateien, TF-Cosinus, ohne Kapitel, aus.
  Für uns unbrauchbar, aber die Stelle im Prompt passt.
- Lücke: pbc-Beziehungen und das Tagebuch erreichen mod-ollama-chat nie.
- Fertige deutsche Quelle: mod_lore_codex_entry/_part (acore_world, 970 Einträge + 1212 Teile: Gebiete, Orte, Personen,
  Völker, Geschichte) mit RequiredState (Zählung wie mod-individual-progression) als Kapitel-Sperre. Dazu 9458 deutsche
  Quests (quest_template_locale).

2) WAS JE GESPRÄCH GESUCHT WIRD
  a) Ort: Kodex-Eintrag der Zone und des Teilgebiets, in dem der Bot steht (Schlüssel-Abfrage).
  b) Frage: Volltext über Kodex + Quest-TITEL mit den Wörtern der Nachricht (Stoppwörter weg, Endung kürzen, Präfix wort*).
     Quests zählen halb, damit der Kodex-Eintrag vor einer Quest gleichen Namens kommt.
  c) Quest: die offenen Quests des Bots, passende zuerst („deine Quest gerade“).
  d) NPC/Person: Kodex-Personen über b). Später auch creature_template_locale (Name + Untertitel wie „Reittierhändler“) je Zone.
  e) Dungeon der Phase: neueste_dungeons aus weltwissen.tsv → Kodex-Eintrag, wenn nach Gruppe/Dungeon gefragt wird (offen).
  f) Eigene Erinnerungen: mod_pbc_memories + mod_pbc_chronicle des Bots, per Volltext zur Nachricht statt alle (offen, pbc).
  g) Beziehung zum Gegenüber: mod_pbc_relationships (bot_guid, target_name). Im Prototyp drin, damit sie auch
     mod-ollama-chat erreicht.
  Filter je Treffer: min_state ≤ Zustand der Phase ≤ max_state, Quests nur bis zur Höchststufe, Fraktion, Sperrliste der
  Phase. Steht ein gesperrter Name in der NACHRICHT, kommt statt Wissen „davon hast du noch nie gehört, sag das ehrlich“.
  Das stützt SW-1: Der Bot rät nicht mehr über den Geschmolzenen Kern.
  Höchstens 3 Einträge + 1 eigene Quest + Beziehung, je bis 300 Zeichen, an einem Satzende gekürzt.

3) MYSQL-FULLTEXT GEPRÜFT (stg-db, MySQL 8.4)
  - Tabelle acore_world.guc_wissen: 9720 Zeilen, ~5 MB, zwei FULLTEXT-Indizes. Aufbau aus Kodex + Quests in ~3 s per
    sql/world bei jedem Weltstart (idempotent).
  - Abfragezeit in der DB (SHOW PROFILES, 33 Suchen, M4 Pro): p50 0,7 ms, p95 5,5 ms, max 16 ms. Im laufenden Server samt
    zweiter und dritter Abfrage (Ort, Quest, Beziehung): 2–85 ms je Gespräch, die erste nach dem Start ist die langsamste.
    Auf dem i5-6500T rechne ich mit dem 2- bis 3-Fachen. Das passt in den Worker, aber nie in den Welt-Thread. Der
    Prototyp sucht darum im Dispatcher-Worker, direkt vor dem LLM-Aufruf.
  - Trefferprobe (tools/wissen_rag.py probe, 18 Chatsätze, Phasen 1_19 und 20_29): 14/14 Erwartungen erfüllt. Getroffen:
    Defias, Westfall, Dughan, Hogger, Thrall, Sylvanas, Teldrassil, Mulgore, Todesminen. „Geschmolzener Kern“ und
    „Scherbenwelt“ ergeben „noch nie gehört“, „hallo zusammen“ und „lol“ nur Ortswissen. Die Sperrliste fängt echte Fallen
    ab: den Kodex-Teil „Sylvanas“ über Silbermond, die AQ-Kriegsquests „Die Horde braucht Euch!“ und „Die
    Dunkeleisenzwerge“ (nennt Ragnaros).
  - Echter Chat (e2e, Kanal „Allgemein – Wald von Elwynn“): Alle 3 Fragen liefen durch die Suche im Worker, siehe Log
    „[Ollama Chat] Wissen: …“.
  - Schwächen: kein deutscher Stemmer (Endung kürzen reicht meist), Bedeutungsfragen ohne passendes Wort („Wo kann ich ein
    Reittier kaufen?“, „Wie komme ich nach Kalimdor?“). Dort fehlen vor allem QUELLEN (Händler, Transportwege), weniger
    eine bessere Suche. Der Name in „noch nie gehört“ steht klein und ohne Apostroph („zulgurub“), das ist nur Kosmetik.
  - Kosten: kein zusätzlicher LLM-Aufruf, keine Einbettungen. Der Block hat im Mittel ~660 Zeichen (≈ 190 Token). Bei einem
    Umgebungs-Prompt von grob 3.000–4.000 Zeichen sind das ~+20 % Eingabe-Token, die Ausgabe bleibt gleich. Später lässt
    sich der feste Weltstand kürzen. Bei pbc könnte die Suche die „alle Erinnerungen bis 8192 Token“ ERSETZEN, dort spart es
    dann (auf Staging gibt es noch kaum Erinnerungen, das auf Live messen).

4) VEKTORSUCHE: erst mit Begründung, und dann hybrid
  Ohne GPU ginge sie: ~10.000 Einträge × 384 Dimensionen sind ~15 MB, ein Brute-Force-Vergleich dauert ~3–5 ms auf dem i5.
  Ein kleines mehrsprachiges Einbettungsmodell auf der CPU braucht ~30–80 ms je Nachricht. Über OpenRouter kämen Netzlatenz
  und Kosten je Nachricht dazu. MySQL 8.4 hat keinen Vektorindex.
  Empfehlung: FULLTEXT einschalten und mit OllamaChat.Wissen.Log eine Woche die Fehlgriffe sammeln. Die Vektorsuche nur
  dann, wenn viele Bedeutungsfragen ohne Worttreffer übrig bleiben, die neue Quellen nicht lösen.
  Graph-DB: nicht nötig, Beziehungen sind Schlüssel-Abfragen auf mod_pbc_relationships/mod_pbc_bot_bonds.

5) WO ES EINHÄNGT
  - mod-ollama-chat (Prototyp, Patch 0008): Wissen_Frage() auf dem Welt-Thread (Zone, Teilgebiet, offene Quests, Gegenüber)
    wird an OllamaChatRequest gehängt. Wissen_Block() im Worker (RunChatTask) fragt ab und hängt den Block an den Prompt.
    Schalter OllamaChat.Wissen.* (Vorgabe AUS), Prüfbefehl `.ollama wissen <zone> <text>` (auch per SOAP).
    Stadtgerede und Zufallschat (random.cpp, events.cpp) laufen nicht durch GenerateBotPrompt und bleiben ohne Suche.
  - mod-pbc (NÄCHSTER SCHRITT, das bringt den eigentlichen Nutzen): gleiche Tabelle und Logik beim Aufbau des
    pbc-Prompts für Flüstern/Say/Gruppe. Vorher prüfen, auf welchem Thread pbc den Prompt baut; die Suche muss wie hier
    neben dem Welt-Thread laufen. Dazu die Erinnerungen/Chronik nach Nachricht auswählen statt alle (f).
  - guc (mit SW-1 abstimmen): OllamaChat.Wissen.State aus der Phase schreiben (PHASE_STATE in tools/wissen_rag.py). Bis
    dahin nimmt der Prototyp den Zustand aus der Höchststufe (≤ 60 → 0). In 60_2_2 und 60_3_x zeigt er also vorsichtig zu
    wenig, die Sperrliste schneidet ohnehin genau.

6) PROTOTYP (nur Staging, im Commit)
  sql/world/2026-11-25-guc-wissen.sql   Tabelle guc_wissen (Kodex + Quests, FULLTEXT, Kapitel-Spalten)
  tools/wissen_rag.py                   suche / bot NAME [--mit X] / probe (Messlauf), gleiche Logik wie der Server
  patches/pb/mod-ollama-chat/0008-wissen-nachschlagen.patch   Suche im Worker + .ollama wissen, Vorgabe AUS
  Auf Staging ist Wissen.Enable/Log nur zur Laufzeit an (generierte conf im Container + .ollama reload). Nach dem nächsten
  Weltstart ist es wieder aus.

7) NÄCHSTE SCHRITTE (Vorschlag)
  1. mod-pbc anschließen (Flüstern/Say/Gruppe), dort Erinnerungen per Suche statt alle.
  2. Staging eine Woche mit Wissen.Log laufen lassen und Antworten vorher/nachher vergleichen.
  3. Quellen ergänzen: Händler/Lehrer/Flugmeister je Zone (creature_template_locale + creature), Transportwege (Navi
     0058), Dungeons der Phase.
  4. Den Weltstand im Systemprompt kürzen, sobald die Suche Ort und Dungeons trägt.

## Kommentar Claude 25.11.2026

Prototyp auf Staging: Commit 9d16046 (Tabelle guc_wissen, tools/wissen_rag.py, mod-ollama-chat 0008, Vorgabe AUS). Staging-Welt mit 0008 gebaut, .ollama wissen und echter Kanal-Chat (e2e) geprüft. Nichts auf Live. Nächster sinnvoller Schritt: mod-pbc anschließen, denn pbc beantwortet Flüstern, /s und Gruppe.

## Kommentar Claude 25.11.2026

Fortsetzung: Wissenskarten in SW-17 (Commit b16d701).

## Kommentar Claude 25.11.2026

Live seit 25.11.2026 15:02 mit SW-19 (Live c8c73b6/f04bb5a/5714612), Schalter aus. Messung und offene Punkte siehe SW-19.
