#!/usr/bin/env bash
# „Stunde null“: den laufenden Silberwacht-Stack in den Zustand eines frisch aufgesetzten Servers bringen –
# läuft auf der VM im Repo-Ordner. Danach mit werkzeuge/sw-nullpunkt.sh einfrieren.
#
#   werkzeuge/sw-stunde-null.sh vorbereiten [--chars-behalten] [--konten ADM,IVAN,…] [--wp-user admin,ivan]
#                                          [--ohne-sicherung] [--logs-behalten] [--ja] [--nur-db]
#                                          [--spieler-zuruecksetzen] [--ehrenhalle-zuruecksetzen] [--arbeitsbrett-zuruecksetzen]
#       1. Sicherung „vor-stunde-null-<datum>“ mit sw-nullpunkt.sh (Dienste bleiben danach stehen)
#       2. Spiel: alle Accounts außer --konten löschen (Bots, Testkonten, Spieler), alle Charaktere außer den
#          AH-Bot-Vorlagen 2/3/4 (und mit --chars-behalten denen der behaltenen Konten), alle Erfolge, Post,
#          Auktionen, Gilden, Gruppen, Nemesis, Chroniken, Codex, Belagerungs-/Feed-Verlauf, uptime …
#          Playerbots-Zustand (random_bots, Caches) leeren – Bots werden beim nächsten Start NEU erschaffen.
#       3. Website: Zeitungsausgaben und Tavernen-Beiträge samt Bildern, Statistik-Tabellen, Ruhmespunkte,
#          Kommentare, Feed-Zeiger, Transients; WordPress-Nutzer außer --wp-user. Seiten, Shop, Einstellungen,
#          Schalter und Theme bleiben (die Seite ist „fertig eingerichtet, noch kein Tag gelaufen“).
#       4. Dashboard-Verlauf, Server-Logs (ohne --logs-behalten), alte Begleiter-Karten (vorher in den Kartenpool gelegt)
#       5. Spieler hinter den Bots (Datenbank sw_spieler, SW-87): bleiben mit Identität, Gedächtnis und Beziehungen
#          (Erinnerungen gelten danach als „vor dem Neustart“, stand.welt + 1); mit --spieler-zuruecksetzen wird sw_spieler geleert.
#          Ihre Spuren auf der Website (acore_cms) gehen in beiden Fällen mit Punkt 3.
#       6. Ehrenhalle (wp_sw_eh_*, SW-338): bleibt immer, auch beim Weltbeginn (stille) – vorher friert ihr Takt die letzten
#          Ruheständler ein; nur mit --ehrenhalle-zuruecksetzen wird sie geleert.
#       7. Arbeitsbrett (wp_sw_ag*, SW-494) gehört zum Betrieb, nicht zur Welt: bleibt immer, auch beim Weltbeginn (stille),
#          samt den Quellen, mit denen es abgleicht (sw_meldung, gm_ticket – sonst fingen deren Nummern wieder bei 1 an und
#          das Brett hielte neue Meldungen/GM-Tickets für schon eingelesen). Offene GM-Tickets werden geschlossen (type=2,
#          „Charakter gelöscht“). Nur mit --arbeitsbrett-zuruecksetzen (Werkzustand, SW-493) geht alles zusammen.
#         --nur-db   nur das SQL ausführen, nichts anhalten/sichern/löschen (Test gegen eine Kopie:
#                    SW_SN_MYSQL="docker exec -i -e MYSQL_PWD=x probe mysql -uroot")
#   werkzeuge/sw-stunde-null.sh werkzustand [--sofort --admin=ADM --wp-admin=admin] [--phase=1_19] [--nullpunkte-loeschen] [--nur-pool]
#                                         [--zeigen] [--ja] [--bedenkzeit=<s>] [--abbruch-datei=<pfad>] [--von=<wer>]
#       Werkzustand (SW-498, Epic SW-493): wie frisch ausgeliefert. Seit SW-2 (12.12.) ohne --sofort: ALLE Konten gehen
#       (nur SOAPADMIN/AHBOT bleiben), die Welt bleibt aus (keine Bots, keine Spielzeit), und die Website zeigt den
#       Einrichtungsassistenten (dienste/cms/sw-einrichtung.php). Er braucht den Einrichtungscode (einrichtung-code), legt
#       den Admin an und löst mit „Fertig“ den Auftrag einrichtung aus → einrichtung-abschliessen eröffnet die Welt.
#       --sofort: wie bis SW-2 – je ein Admin (Spiel + Website) bleibt, die Welt startet gleich, ohne Assistent. Register prüfen → Sicherung vor-werkzustand-<datum> (+ arbeitsbrett.sql) → auf Wunsch
#       ältere Nullpunkte löschen → komplett mit Spieler-, Ehrenhalle- und Arbeitsbrett-Zurücksetzen; zusätzlich gehen alle
#       Neuigkeiten-Beiträge, Shop-Bestellungen, Client-Berichte, Brett-Anhänge, der Kostenverlauf, sw_spieler zählt ab Welt 1
#       → Startphase (Vorgabe 1_19) → Nullpunkt werkzustand-<datum> → Selbsttest. --zeigen: nur sagen, was passieren würde.
#       --bedenkzeit: vorher warten, mit Ansage im Spiel (10/5/2/1 Min.); liegt dann die --abbruch-datei vor, passiert nichts.
#       Rückfrage: Servernamen (blogname) eintippen. Noch nicht dabei: Tag 1/Prolog WC3 (SW-499), Website-Vorlage (SW-503).
#   werkzeuge/sw-stunde-null.sh einrichtung-code
#       Den Einrichtungscode zeigen, solange der Assistent offen ist (steht nur auf dem Host, <ablage>/einrichtung/code).
#   werkzeuge/sw-stunde-null.sh einrichtung-abschliessen --code=<code> [--admin=<KONTO>]
#       Vom Auftrag einrichtung (Website, „Fertig“): Code prüfen, Einstellungen anwenden, Welt eröffnen (Stack starten,
#       Bots erschaffen, Karten, Weltbeginn, Nullpunkt werkzustand-<datum>), Selbsttest, Assistent schließen.
#   werkzeuge/sw-stunde-null.sh register [--vorschlag]
#       Klassen-Register prüfen (dienste/werkzustand/register.tsv, SW-496): Jede Tabelle der sieben Datenbanken, jedes Volume
#       des Projekts und jeder Ordner unter data/ und pbc/ braucht eine Klasse. vorbereiten (und damit komplett) bricht ab,
#       wenn etwas fehlt – neue Tabellen werden nie mehr still geleert oder behalten. --vorschlag: fehlende als Register-Zeilen.
#   werkzeuge/sw-stunde-null.sh karten [--nur-pool] [--frei] [--jobs N] [--limit N] [--force]
#       Begleiter-Karten + Persönlichkeiten für alle Bots ohne Karte (werkzeuge/pbc_cards.py, läuft auf dem VM-Host) und
#       Karten verwaister Namen entfernen. Zuerst aus dem Kartenpool server/pbc/pool (eine Karte hängt nur an Rasse, Klasse,
#       Geschlecht und Persönlichkeit, nicht am Namen), nur der Rest über OpenRouter; neue Karten wandern in den Pool.
#       --nur-pool: ganz ohne OpenRouter (fehlt etwas, bekommt ein Bot eine schon vergebene Karte seines Fachs).
#       --frei: Persönlichkeit darf der Karte folgen (Stunde null). Braucht laufende Datenbank.
#   werkzeuge/sw-stunde-null.sh pool
#       Karten der jetzigen Bots in den Kartenpool legen und seine Größe zeigen (vorbereiten tut das selbst vor dem Löschen).
#   werkzeuge/sw-stunde-null.sh stille [--ja] [--zeigen] [--seit=<unixzeit>]
#       „Weltbeginn“: alles, was seit dem Start nebenbei entstand (Bots erschaffen, warmgelaufen), verschwindet aus der
#       Geschichte – Ereignis-Feed, Chroniken/Erinnerungen der Begleiter, Chat-Gedächtnis, Codex-Funde, Nemesis, Bestien,
#       Ansage-Tabellen, Dashboard-Verlauf, Website-Statistiken/Zeiger. Erfolge und Stufen der Charaktere bleiben (Spielstand),
#       die Website zählt aber nur noch ab jetzt (Option sw_weltbeginn: Zeitung, Bestenliste, Zeitstrahl). Legt die Neuigkeit
#       „Die Welt ist neu entstanden“ an; die erste Zeitungsausgabe wird eine leise „Erste Ausgabe“. Braucht laufende Datenbank + CMS.
#   werkzeuge/sw-stunde-null.sh komplett [--name stunde-null] [--ja] [--phase=<ziel>] [Optionen von vorbereiten]
#       --phase=<ziel>: Neubeginn auf einer früheren Phase (z. B. 1_19 = Prolog ab Stufe 1), zwischen vorbereiten und Start
#       Alles in einem Rutsch: vorbereiten → docker compose up -d → warten, bis Playerbots die Bots erschaffen
#       hat (Charakterzahl 3 Minuten unverändert, höchstens 45 Minuten; danach ein zweiter Start, weil Playerbots dann
#       Charaktere nachlegt) → karten --frei [--nur-pool] → Spieler-Karten (wp sw-spieler karten, SW-77) → stille → sw-nullpunkt.sh sichern <name>.
#       Dauer etwa 20–40 Minuten; Spielserver und Website stehen am Anfang und am Ende je einige Minuten.
#
# Ablauf für den Nullpunkt (von Hand, entspricht komplett):
#   werkzeuge/sw-stunde-null.sh vorbereiten        docker compose up -d        (Bots werden erschaffen, ~1500 Chars)
#   werkzeuge/sw-stunde-null.sh karten             werkzeuge/sw-stunde-null.sh stille
#   werkzeuge/sw-nullpunkt.sh sichern stunde-null
set -euo pipefail
cd "$(dirname "$0")/.."
repo="$(pwd)"
die() { echo "[x] $*" >&2; exit 1; }
# Fortschritt für die Tabula-rasa-Seite (setzt werkzeuge/sw-tabularasa.sh): log-Zeilen → $SW_FORTSCHRITT,
# Zwischenstände (Zähler) → $SW_FORTSCHRITT.detail (eine Zeile, wird überschrieben)
fortschritt() { [ -n "${SW_FORTSCHRITT:-}" ] || return 0; printf '%s\t%s\n' "$(date +%H:%M:%S)" "$*" >> "$SW_FORTSCHRITT" 2>/dev/null || true; }
detail() { [ -n "${SW_FORTSCHRITT:-}" ] || return 0; printf '%s\n' "$*" > "$SW_FORTSCHRITT.detail" 2>/dev/null || true; }
log() { echo "==> $*"; fortschritt "$*"; }
warn() { echo "[!] $*" >&2; }
envval() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1; }

pass="$(envval SW_DB_PASS)"; pass="${pass:-ascent}"
# Container über compose finden (Live sw-db/sw-cms, Staging stg-db/stg-cms) – wie sw-erweiterung.sh
# Name statt ID: bleibt gleich, wenn compose den Container neu erzeugt; einmal ermitteln (q läuft sehr oft)
ctr() { local c; c="$(docker compose ps -a --format '{{.Name}}' "$1" 2>/dev/null | head -1)"; echo "${c:-$2}"; }
db_ctr="$(ctr db sw-db)"
ablage="${SW_NULLPUNKT_DIR:-$(cd .. && pwd)/nullpunkt}"   # wie sw-nullpunkt.sh
if [ -n "${SW_SN_MYSQL:-}" ]; then
  # shellcheck disable=SC2086
  mysqlc() { $SW_SN_MYSQL "$@"; }
else
  mysqlc() { docker exec -i -e MYSQL_PWD="$pass" "$db_ctr" mysql -uroot "$@"; }
fi
q() { mysqlc -N -B -e "SET SESSION group_concat_max_len=1000000; $1"; }
dienste="world auth cms dashboard register map"
# Volumes nach Compose-Projekt wie sw-nullpunkt.sh (Live sw_*, Staging sw-staging_* – dort gibt es noch alte sw_*)
projekt="$(docker compose config 2>/dev/null | sed -n 's/^name: //p' | head -1)"; projekt="${projekt:-sw}"
pool="$repo/pbc/pool"   # Kartenpool (werkzeuge/pbc_cards.py); bleibt bei Zurücksetzen und Stunde null liegen
# nach Dienstname (compose), nicht Containername – der Weltcontainer heißt seit 15.11.2026 silberwald-world
laeuft() { docker compose ps --status running --services 2>/dev/null | grep -qx "$1"; }
sqlliste() { local x out=""; for x in "$@"; do out="$out${out:+,}'$x'"; done; echo "$out"; }  # a b → 'a','b'
# AQ-Kriegsanstrengung auf null: Das Modul (mod-war-effort) schreibt nur per UPDATE in die vorhandenen Zeilen je
# Fraktion – deshalb Zähler nullen statt leeren; das Protokoll der Bot-Abgaben gehört zur Geschichte und geht.
aq_null_sql() {
  echo "UPDATE wareffort SET bandages01=0, bandages02=0, bandages03=0, food01=0, food02=0, food03=0, herbs01=0, herbs02=0,
    herbs03=0, metals01=0, metals02=0, metals03=0, leather01=0, leather02=0, leather03=0;"
  echo "TRUNCATE TABLE wareffort_bot;"
}

# ------------------------------------------------------------------ Tabellen-Klassifikation
# Was geleert wird, steht im Klassen-Register dienste/werkzustand/register.tsv (SW-496/497): Tabellen der Klassen spiel und
# geschichte gehen, betrieb nur mit --arbeitsbrett-zuruecksetzen, erbe nur mit --ehrenhalle-/--spieler-zuruecksetzen;
# alles andere (software, stamm, ki, einstellung, zeitalter, gemischt) bleibt. Die Listen hier regeln nur noch Sonderfälle.
# Zeilen der behaltenen Charaktere bleiben (Spalte guid / owner_guid / owner), Rest geht
CH_GUID="characters character_account_data character_achievement character_achievement_progress character_action
  character_aura character_brew_of_the_month character_declinedname character_equipmentsets character_gifts
  character_glyphs character_homebind character_inventory character_queststatus character_queststatus_daily
  character_queststatus_monthly character_queststatus_rewarded character_queststatus_seasonal
  character_queststatus_weekly character_reforging character_reputation character_settings character_skills
  character_spell character_spell_cooldown character_stats character_talent mod_lore_codex_discovered
  mod_lore_codex_discovered_part sw_laufstrecke sw_laufstrecke_tag sw_laufstrecke_gebiet"
CH_OWNER_GUID="item_instance"
CH_OWNER="character_pet character_pet_declinedname"
CH_PET="pet_aura pet_spell pet_spell_cooldown"            # über character_pet.id
CH_ACCOUNT="account_data account_tutorial account_instance_times"   # Spalte accountId, behaltene Konten
# Nachschlagewerk, das nur in acore_characters liegt: KI-Tipps der Wissensdatenbank (werkzeuge/wdb_ki_tipps.py, ~24 000
# Tipps, über OpenRouter bezahlt) bleiben; Tipps von Spielern (quelle='spieler') gehen mit deren Konten
CH_WISSEN="sw_wdb_tipp"
# Übrige Tabellen von acore_auth, acore_playerbots, acore_dashboard und acore_world: allein nach Register (reg_tabellen).
# Geschichte, die beim Warmlaufen (Bots erschaffen, erste Minuten) entsteht und zum Weltbeginn verschwindet (stille)
CH_RAUSCHEN="sw_livemap_feed sw_livemap_siege_history sw_sensenmann sw_stufenaufstieg sw_anmeldungen sw_gebiete
  mod_pbc_chronicle mod_pbc_history mod_pbc_history_owners mod_pbc_memories mod_pbc_relationships mod_pbc_data mod_pbc_bot_bonds
  mod_ollama_chat_history mod_ollama_chat_memories mod_ollama_chat_relationships mod_ollama_chat_bot_player_sentiments
  mod_lore_codex_bot_seen mod_lore_codex_discovered mod_lore_codex_discovered_part
  character_nemesis character_nemesis_monthly_kills character_nemesis_contract character_nemesis_kill_log mod_beast_seen mod_beast_box mod_beast_dex
  mod_beast_reward_claim log_arena_fights log_arena_memberstats log_encounter log_money recovery_item characters_npcbot_logs
  bugreport lag_reports pvpstats_battlegrounds pvpstats_players gm_ticket gm_survey gm_subsurvey
  sw_pfad sw_pfad_grob"
CMS_LEEREN="wp_mycred_log wp_woocommerce_sessions wp_actionscheduler_logs wp_acore_login_history wp_comments wp_commentmeta"
# Zustand in wp_options (Feed-Zeiger, Startzeiten, Tages-/Wochenstände, Caches); Versionen/Schalter bleiben
CMS_OPTIONEN="sw_bs_feed_id sw_bs_start sw_fk_ehre sw_fk_feed_id sw_fk_moral sw_gd_feed_id sw_gd_start
  sw_iv_hist sw_kg_mk sw_ruhm_start sw_sb_botd sw_sb_botd_hist sw_tav_day sw_tav_seeded sw_wa_feed_id
  sw_wa_konten sw_wa_prog sw_zeitung_letzte sw_zs_feed_id sw_zs_since sw_bo_basket sw_ruhm_feed_id
  sw_dc_marks sw_dc_log sw_wdb_last"
CMS_USERMETA="mycred_default mycred_default_total mycred_default_history mycred_rank mycred_rank_ids
  sw_playtime_seen sw_tav_name sw_tav_lastpost sw_werbecode sw_game_account_pending _woocommerce_persistent_cart_1"   # Warenkorb: SW-743
# dazu per Muster: sw_rt_* (Rätsel-Antworten), sw_fa_* (Fest-Mitmachaktionen)
# Datenbank sw_spieler (Spieler hinter den Bots, SW-87). Ohne --spieler-zuruecksetzen bleiben diese Tabellen (Kopf der Spieler);
# kosten (Token-Verlauf fürs Budget) bleibt immer. Alles andere dort (Zwischenspeicher, offene Fragen, Artikelkarten, Kalender,
# Ruhm …, auch neue, hier unbekannte Tabellen) gehört zur alten Welt und wird geleert. Spalten-Vertrag für spätere Tabellen:
# echt.echt_konto = acore_auth.account.id (SW-84) – Einträge zu gelöschten echten Konten verschwinden.
SP_BEHALTEN="stand spieler gedaechtnis zustand beziehung echt"
# Immer stehen bleiben (auch mit --spieler-zuruecksetzen): kosten (Stunde null; der Werkzustand leert sie unten eigens) und alles,
# was das Register in sw_spieler als ki/stamm/software/einstellung führt – Kartenpool (SW-77), Lebensstil-Vorlagen plan_vorlage …
# SW-733: vorher stand hier eine feste Liste, plan_vorlage (Klasse ki) ging beim Werkzustand verloren.
SP_IMMER="kosten $(for k in ki stamm software einstellung; do python3 werkzeuge/werkzustand.py liste "$k" --art tabelle; done 2>/dev/null \
  | awk -F'\t' '$1=="sw_spieler"{printf "%s ", $2}')"
[[ " $SP_IMMER " == *" karten_pool "* ]] || SP_IMMER="$SP_IMMER karten_pool plan_vorlage"   # Register nicht lesbar: alte Liste + Vorlagen
sp_da() { [ "$(q "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='sw_spieler'")" = 1 ]; }
sp_tabellen() { q "SELECT table_name FROM information_schema.tables WHERE table_schema='sw_spieler'" | tr '\n' ' '; }
sp_hat_spalte() { [ "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='sw_spieler' AND table_name='$1' AND column_name='$2'")" = 1 ]; }
# SQL für Stunde null (vorbereiten): $1 = 1 → alles zurücksetzen. Läuft NACH dem Löschen der Konten (acore_auth).
spieler_sql() {
  local zurueck="$1" t
  sp_da || return 0
  echo "USE sw_spieler;"
  for t in $(sp_tabellen); do
    [[ " $SP_IMMER " == *" $t "* ]] && continue
    if [ "$zurueck" = 1 ]; then
      [ "$t" = stand ] || echo "TRUNCATE TABLE \`$t\`;"
    else
      [[ " $SP_BEHALTEN " == *" $t "* ]] || echo "TRUNCATE TABLE \`$t\`;"
    fi
  done
  # die Welt zählt immer weiter: Erinnerungen der alten Welt (welt < neu) heißen danach „vor dem Neustart“
  echo "UPDATE stand SET v = CAST(v AS UNSIGNED) + 1 WHERE k = 'welt';"
  [ "$zurueck" = 1 ] && return 0
  # Bots und ihre Charaktere sind gleich weg: Konten werden nach dem Neuerschaffen neu zugeteilt (SW-77), Charakter-Bezüge gelöscht
  sp_hat_spalte spieler konto && echo "UPDATE spieler SET konto = NULL;"
  sp_hat_spalte gedaechtnis guid && echo "UPDATE gedaechtnis SET guid = 0;"
  sp_hat_spalte zustand geld && echo "UPDATE zustand SET geld = NULL, fenster_bis = 0;"   # Gold der alten Charaktere gilt nicht mehr
  sp_hat_spalte echt echt_konto && echo "DELETE FROM echt WHERE echt_konto NOT IN (SELECT id FROM acore_auth.account);"
  return 0
}
# Weltbeginn (stille): was die Spieler beim Warmlaufen erlebt haben (aktuelle Welt, ab --seit), und alles außerhalb der
# Behalten-Liste (Zwischenspeicher …) verschwindet. Die Spieler selbst und ihre Erinnerungen an frühere Welten bleiben.
spieler_stille_sql() {
  local seit="$1" t
  sp_da || return 0
  echo "USE sw_spieler;"
  for t in $(sp_tabellen); do
    [[ " $SP_BEHALTEN $SP_IMMER " == *" $t "* ]] || echo "TRUNCATE TABLE \`$t\`;"
  done
  if sp_hat_spalte gedaechtnis welt; then
    echo "DELETE FROM gedaechtnis WHERE welt = (SELECT CAST(v AS UNSIGNED) FROM stand WHERE k = 'welt')$([ "$seit" -gt 0 ] && echo " AND seit >= FROM_UNIXTIME($seit)");"
  fi
  return 0
}

# ------------------------------------------------------------------ Klassen-Register (SW-496)
REGISTER_DBS="acore_auth acore_characters acore_world acore_playerbots acore_dashboard acore_cms sw_spieler"
register_ist() {  # Ist-Stand als „art<TAB>ort<TAB>name“ für werkzeuge/werkzustand.py
  local d
  q "SELECT 'tabelle', table_schema, table_name FROM information_schema.tables
     WHERE table_schema IN ($(sqlliste $REGISTER_DBS)) AND table_name NOT LIKE '\\_sn\\_%'"
  docker volume ls --format '{{.Name}}' 2>/dev/null | sed -n "s/^${projekt}_\(.*\)/volume\t-\t\1/p"
  for d in data/*/ pbc/*/; do [ -d "$d" ] && printf 'ordner\t-\t%s\n' "${d%/}"; done
  return 0
}
register_pruefen() {  # [--vorschlag] – Rückgabe 1, wenn etwas ohne Klasse ist
  command -v python3 >/dev/null || { warn "python3 fehlt – Klassen-Register nicht geprüft."; return 1; }
  register_ist | python3 werkzeuge/werkzustand.py pruefen "$@"
}
# Klassen, die geleert werden: spiel, geschichte; betrieb nur mit --arbeitsbrett-zuruecksetzen (erbe regeln die Aufrufer)
leer_klassen() { echo "spiel geschichte$([ "$AG_ZURUECK" = 1 ] && echo ' betrieb')"; }
reg_tabellen() {  # <db> <klasse…> → vorhandene Tabellen dieser Klassen laut Register, durch Leerzeichen getrennt
  local db="$1" da k t; shift
  da=" $(q "SELECT table_name FROM information_schema.tables WHERE table_schema='$db'" | tr '\n' ' ') "
  for k in "$@"; do python3 werkzeuge/werkzustand.py liste "$k" --art tabelle; done | awk -F'\t' -v d="$db" '$1==d{print $2}' |
    while read -r t; do [[ "$da" == *" $t "* ]] && printf '%s ' "$t"; done
  return 0
}

# ------------------------------------------------------------------ vorbereiten
# Zustand der Website (ohne Nutzer/Beiträge): Ruhm, Kommentare, Sitzungen, Statistik-Tabellen, Zeiger, Transients
EH_ZURUECK=0   # 1 = Ehrenhalle (wp_sw_eh_*) mit leeren – nur vorbereiten --ehrenhalle-zuruecksetzen
WZ=0           # 1 = Werkzustand (SW-498): zusätzlich Website-Beiträge, Shop, Client-Berichte, Brett-Anhänge, Kosten
AG_ZURUECK=0   # 1 = Arbeitsbrett (wp_sw_ag*) samt sw_meldung/gm_ticket mit leeren – nur vorbereiten --arbeitsbrett-zuruecksetzen
cms_zustand_sql() {  # erwartet USE acore_cms
  local t
  [ "$AG_ZURUECK" = 1 ] && echo "DELETE FROM wp_options WHERE option_name='sw_ag_ticket_bis';"
  echo "DELETE FROM wp_usermeta WHERE meta_key IN ($(sqlliste $CMS_USERMETA)) OR meta_key LIKE 'sw\\_rt\\_%' OR meta_key LIKE 'sw\\_fa\\_%';"
  echo "UPDATE wp_posts SET comment_count=0;"
  # Term-Zähler (Kategorie Tageszeitung usw.) nach SQL-Löschungen neu zählen – sonst glaubt WordPress, es gäbe noch Ausgaben
  echo "UPDATE wp_term_taxonomy tt SET count=(SELECT COUNT(*) FROM wp_term_relationships tr JOIN wp_posts p ON p.ID=tr.object_id
    WHERE tr.term_taxonomy_id=tt.term_taxonomy_id AND p.post_status='publish') WHERE tt.taxonomy IN ('category','post_tag');"
  for t in $CMS_LEEREN; do echo "TRUNCATE TABLE \`$t\`;"; done
  echo "DELETE FROM wp_options WHERE option_name IN ($(sqlliste $CMS_OPTIONEN))
    OR option_name LIKE 'sw\\_wdb\\_cache%' OR option_name LIKE 'sw\\_wa\\_an\\_seit%'
    OR option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%';"
  if [ "$WZ" = 1 ]; then   # SW-510: Laufzustand, Verläufe, Caches, Kosten der Website (dienste/werkzustand/wp-optionen.tsv)
    local exakt praefix p
    exakt="$(python3 werkzeuge/werkzustand.py optionen zustand | grep -v '\*$' | tr '\n' ' ')"
    praefix="$(python3 werkzeuge/werkzustand.py optionen zustand | sed -n 's/\*$//p')"
    [ -n "${exakt// /}" ] || die "dienste/werkzustand/wp-optionen.tsv nicht lesbar."
    printf "DELETE FROM wp_options WHERE option_name IN (%s)" "$(sqlliste $exakt)"
    for p in $praefix; do printf " OR option_name LIKE '%s%%'" "$(echo "$p" | sed 's/_/\\\\_/g')"; done
    echo ";"
    echo "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('sw_weltbeginn', UNIX_TIMESTAMP(), 'yes')
    ON DUPLICATE KEY UPDATE option_value = VALUES(option_value);"
    # Bildarchiv bleibt (KI-Vorrat), aber ohne Nutzungsverlauf („zuletzt gedruckt“, „wie oft“)
    echo "DELETE FROM wp_postmeta WHERE meta_key IN ('_sw_ba_zuletzt','_sw_ba_anzahl','sw_bild_zuletzt','sw_bild_gedruckt');"
    # Verwaltung: Laufzustand (Weltstatistik, letzte Läufe) – die Schalter bleiben
    echo "DELETE FROM acore_dashboard.sw_plan_settings WHERE k LIKE 'weltstat\\_%' OR k IN ('nacht_letzte','nacht_aussetzen',
    'sicherung_letzte','spuk_letzte','spuk_jetzt','spuk_abbrechen','host_lebenszeichen');"
  fi
  # Tabellen der Website-Funktionen (wp_sw_*) nach Register: Statistik, Zeiger, Stimmen gehen (geschichte/spiel); vom Admin
  # angelegte Umfragen (einstellung), Arbeitsbrett und Client-Berichte (betrieb) bleiben; die Ehrenhalle (erbe) nur ohne
  # --ehrenhalle-zuruecksetzen (SW-353). Übrige WordPress-Tabellen regeln CMS_LEEREN und die Beitragslöschung.
  for t in $(reg_tabellen acore_cms $(leer_klassen) $([ "$EH_ZURUECK" = 1 ] && echo erbe)); do
    # if statt „[ … ] && echo“: sonst gibt die Funktion beim letzten Eintrag ohne Werkzustand 1 zurück, und set -e beendet
    # das Skript wortlos – die Eröffnung nach dem Einrichtungsassistenten brach so in Phase 5 ab (SW-783)
    case "$t" in wp_sw_*) echo "TRUNCATE TABLE \`$t\`;" ;; *) if [ "$WZ" = 1 ]; then echo "TRUNCATE TABLE \`$t\`;"; fi ;; esac
  done
}

vorbereiten() {
  local chars_behalten=0 konten="ADM,IVAN,SOAPADMIN,AHBOT,MEDVIDEC" wpuser="admin,ivan,medvidec" sicherung=1 logs_behalten=0 ja=0 nur_db=0 sp_zurueck=0
  while [ $# -gt 0 ]; do
    case "$1" in
      --chars-behalten) chars_behalten=1 ;;
      --konten) konten="$2"; shift ;;
      --wp-user) wpuser="$2"; shift ;;
      --ohne-sicherung) sicherung=0 ;;
      --logs-behalten) logs_behalten=1 ;;
      --ja) ja=1 ;;
      --nur-db) nur_db=1 ;;
      --spieler-zuruecksetzen) sp_zurueck=1 ;;
      --ehrenhalle-zuruecksetzen) EH_ZURUECK=1 ;;
      --arbeitsbrett-zuruecksetzen) AG_ZURUECK=1 ;;
      --werkzustand) WZ=1 ;;   # zum Probieren mit --nur-db; sonst setzt der Befehl werkzustand das selbst
      *) die "Unbekannte Option: $1" ;;
    esac; shift
  done
  [ -f .env ] || [ "$nur_db" = 1 ] || die "Keine .env im Repo."
  local konten_sql wp_sql
  # shellcheck disable=SC2086
  konten_sql="$(sqlliste $(echo "$konten" | tr ',a-z' ' A-Z'))"
  # shellcheck disable=SC2086
  wp_sql="$(sqlliste $(echo "$wpuser" | tr ',' ' '))"
  [ -n "$wp_sql" ] || wp_sql="''"   # Werkzustand mit Assistent (SW-2): kein Website-Nutzer bleibt

  q 'SELECT 1' >/dev/null 2>&1 || die "Datenbank nicht erreichbar (Dienst db läuft? SW_SN_MYSQL richtig?)."
  log "Klassen-Register prüfen (SW-496)"
  register_pruefen || die "Tabellen/Volumes/Ordner ohne Klasse – erst in dienste/werkzustand/register.tsv eintragen (Vorschlag: werkzeuge/sw-stunde-null.sh register --vorschlag)."
  local n_acc n_keep n_chars guids
  n_acc="$(q 'SELECT COUNT(*) FROM acore_auth.account')"
  n_keep="$(q "SELECT COUNT(*) FROM acore_auth.account WHERE username IN ($konten_sql)")"
  n_chars="$(q 'SELECT COUNT(*) FROM acore_characters.characters')"
  if [ "$chars_behalten" = 1 ]; then
    guids="$(q "SELECT IFNULL(GROUP_CONCAT(guid),'') FROM acore_characters.characters WHERE guid IN (2,3,4)
               OR account IN (SELECT id FROM acore_auth.account WHERE username IN ($konten_sql))")"
  else
    guids="$(q "SELECT IFNULL(GROUP_CONCAT(guid),'') FROM acore_characters.characters WHERE guid IN (2,3,4)")"
  fi
  [ -n "$guids" ] || { warn "Keine AH-Bot-Vorlagen (GUID 2/3/4) gefunden – der Eluna-AH-Bot braucht sie!"; guids=0; }
  local n_guids; n_guids="$(echo "$guids" | tr ',' '\n' | grep -c . || true)"

  # acore_characters: Klassen spiel/geschichte (laut Register) gehen ganz – außer den Tabellen, in denen die Zeilen der
  # behaltenen Charaktere/Konten bleiben (CH_GUID … CH_ACCOUNT, CH_WISSEN; die laufen über bewahren)
  local alle leeren="" reg_leer bewahrt t
  alle="$(q "SELECT table_name FROM information_schema.tables WHERE table_schema='acore_characters'" | tr '\n' ' ')"
  reg_leer=" $(reg_tabellen acore_characters $(leer_klassen)) "
  bewahrt=" $(echo $CH_GUID $CH_OWNER_GUID $CH_OWNER $CH_PET $CH_ACCOUNT $CH_WISSEN) "
  for t in $alle; do [[ "$reg_leer" == *" $t "* ]] && [[ "$bewahrt" != *" $t "* ]] && leeren="$leeren $t"; done
  local auth_leeren pb_leeren dash_leeren welt_leeren
  auth_leeren="$(reg_tabellen acore_auth $(leer_klassen) | tr ' ' '\n' | awk 'NF && $0 != "account" && $0 != "account_access"' | tr '\n' ' ')"
  pb_leeren="$(reg_tabellen acore_playerbots $(leer_klassen))"
  dash_leeren="$(reg_tabellen acore_dashboard $(leer_klassen))"
  welt_leeren="$(reg_tabellen acore_world $(leer_klassen))"

  echo "Stunde null vorbereiten:"
  echo "    Accounts: $n_acc → $n_keep ($konten)"
  echo "    Charaktere: $n_chars → $n_guids (GUID $guids)$([ "$chars_behalten" = 1 ] && echo ' inkl. eigene' || echo ', nur AH-Bot-Vorlagen')"
  echo "    WordPress-Nutzer bleiben: $wpuser"
  if sp_da; then
    local n_sp n_ged
    n_sp="$(q 'SELECT COUNT(*) FROM sw_spieler.spieler' 2>/dev/null || echo 0)"
    n_ged="$(q 'SELECT COUNT(*) FROM sw_spieler.gedaechtnis' 2>/dev/null || echo 0)"
    if [ "$sp_zurueck" = 1 ]; then echo "    Spieler hinter den Bots: ZURÜCKSETZEN – $n_sp Spieler, $n_ged Erinnerungen weg (Token-Verlauf bleibt)"
    else echo "    Spieler hinter den Bots bleiben: $n_sp Spieler, $n_ged Erinnerungen (danach „vor dem Neustart“; Konten werden neu zugeteilt)"; fi
  fi
  echo "    acore_characters ganz geleert (Register: $(leer_klassen)):$(echo "$leeren" | wc -w | tr -d ' ') Tabellen"
  echo "    Dazu nach Register: acore_auth:$(echo " $auth_leeren" | sed 's/ $//')"
  echo "                        acore_playerbots:$(echo " $pb_leeren" | sed 's/ $//')"
  echo "                        acore_dashboard:$(echo " $dash_leeren" | sed 's/ $//')"
  [ -z "${welt_leeren// /}" ] || echo "                        acore_world:$(echo " $welt_leeren" | sed 's/ $//')"
  [ "$nur_db" = 1 ] && echo "    --nur-db: nur SQL, nichts anhalten/sichern, keine Dateien"
  [ "$sicherung" = 1 ] && [ "$nur_db" = 0 ] && echo "    Vorher: sw-nullpunkt.sh sichern vor-stunde-null-$(date +%Y%m%d-%H%M)"
  if [ "$AG_ZURUECK" = 1 ]; then echo "    Arbeitsbrett: ZURÜCKSETZEN – Karten, Kommentare, Anhänge, Meldungen und GM-Tickets weg"
  else echo "    Arbeitsbrett bleibt (samt sw_meldung, gm_ticket; offene GM-Tickets werden geschlossen)"; fi
  if [ "$EH_ZURUECK" = 1 ]; then echo "    Ehrenhalle: ZURÜCKSETZEN – alle Tafeln, Büsten und Standbilder weg"
  else echo "    Ehrenhalle bleibt (vorher werden die letzten Ruheständler eingefroren)"; fi
  echo "    AQ-Kriegsanstrengung: Zähler auf null, Protokoll der Bot-Abgaben leer"
  echo "    Bots: werden beim nächsten Start neu erschaffen (danach: $0 karten)"
  if [ "$ja" = 0 ]; then
    [ -t 0 ] || die "Keine Konsole für die Rückfrage – mit --ja bestätigen."
    read -r -p "Weiter? Zum Bestätigen 'Nullpunkt' eingeben: " a
    [ "$a" = Nullpunkt ] || [ "$a" = nullpunkt ] || die "Abgebrochen."
  fi

  if [ "$nur_db" = 0 ]; then
    # Ehrenhalle: Ruheständler seit dem letzten Stundentakt einfrieren, solange ihre Charaktere noch da sind (SW-353)
    if [ "$EH_ZURUECK" = 0 ] && laeuft cms; then
      log "Ehrenhalle: letzte Ruheständler einfrieren"
      docker exec -i -u www-data "$(ctr cms sw-cms)" wp sw-ehrenhalle takt 2>/dev/null \
        || warn "Ehrenhalle-Takt übersprungen (Funktion aus oder Fehler) – die Tafeln bis zum letzten Stundentakt bleiben."
    fi
    if [ "$sicherung" = 1 ]; then
      werkzeuge/sw-nullpunkt.sh sichern "vor-stunde-null-$(date +%Y%m%d-%H%M)" --stehen-lassen
    else
      local d gestoppt=""
      for d in $dienste; do laeuft "$d" && gestoppt="$gestoppt $d"; done
      # shellcheck disable=SC2086
      [ -z "$gestoppt" ] || { log "Dienste anhalten:$gestoppt"; docker compose stop $gestoppt; }
    fi
    for d in $dienste; do laeuft "$d" && die "sw-$d läuft noch – Abbruch."; done
    # Karten der alten Bots aufheben, solange ihre Rasse/Klasse/Persönlichkeit noch in der Datenbank steht
    if [ -d daten/charaktere ]; then
      log "Begleiter-Karten in den Kartenpool legen"
      pool_einlagern || warn "Einlagern in den Kartenpool fehlgeschlagen – die Karten sind trotzdem in der Sicherung."
    fi
  fi

  # ---------------------------------------------------------------- Bilder der zu löschenden Beiträge merken
  local post_ids dateien=""
  local wz_posts=""
  [ "$WZ" = 1 ] && wz_posts=" OR post_type IN ('post','revision','shop_order_placehold','oembed_cache','customize_changeset')
      OR post_status='auto-draft'
      OR (post_type='attachment' AND ID IN (SELECT post_id FROM acore_cms.wp_postmeta WHERE meta_key='_sw_ba_von'))
      OR (post_type='attachment' AND ID IN (SELECT post_id FROM acore_cms.wp_postmeta WHERE meta_key='sw_bild_typ')
          AND ID NOT IN (SELECT post_id FROM acore_cms.wp_postmeta WHERE meta_key='_sw_ba'))"
  post_ids="$(q "SELECT IFNULL(GROUP_CONCAT(ID),'0') FROM acore_cms.wp_posts WHERE post_type='sw_taverne'$wz_posts
      OR (post_type='post' AND post_status='auto-draft')
      OR ID IN (SELECT tr.object_id FROM acore_cms.wp_term_relationships tr
                JOIN acore_cms.wp_term_taxonomy tt ON tt.term_taxonomy_id=tr.term_taxonomy_id
                JOIN acore_cms.wp_terms t ON t.term_id=tt.term_id WHERE t.slug='tageszeitung')")"
  post_ids="$(q "SELECT GROUP_CONCAT(ID) FROM acore_cms.wp_posts WHERE ID IN ($post_ids)
      OR (post_parent IN ($post_ids) AND post_type IN ('attachment','revision'))")"
  post_ids="${post_ids:-0}"; [ "$post_ids" != NULL ] || post_ids=0
  dateien="$(q "SELECT meta_value FROM acore_cms.wp_postmeta WHERE meta_key='_wp_attached_file' AND post_id IN ($post_ids)")"

  # ---------------------------------------------------------------- SQL erzeugen
  local sql; sql="$(mktemp)"
  {
    echo "SET FOREIGN_KEY_CHECKS=0; SET SQL_SAFE_UPDATES=0;"
    echo "USE acore_auth;"
    echo "DELETE FROM account WHERE username NOT IN ($konten_sql);"
    echo "DELETE FROM account_access WHERE id NOT IN (SELECT id FROM account);"
    for t in $auth_leeren; do echo "TRUNCATE TABLE \`$t\`;"; done
    echo "UPDATE account SET last_login=NULL, last_ip='127.0.0.1', online=0, totaltime=0, failed_logins=0;"

    echo "USE acore_characters;"
    bewahren() { # <tabelle> <where>
      echo "DROP TABLE IF EXISTS \`_sn_$1\`; CREATE TABLE \`_sn_$1\` LIKE \`$1\`;"
      echo "INSERT INTO \`_sn_$1\` SELECT * FROM \`$1\` WHERE $2;"
      echo "TRUNCATE TABLE \`$1\`; INSERT INTO \`$1\` SELECT * FROM \`_sn_$1\`; DROP TABLE \`_sn_$1\`;"
    }
    for t in $CH_GUID;       do [[ " $alle " == *" $t "* ]] && bewahren "$t" "guid IN ($guids)"; done
    # Gegenstände nur, wenn sie in Taschen/am Körper sind – der AH-Bot hat zehntausende verwaiste Zeilen
    for t in $CH_OWNER_GUID; do [[ " $alle " == *" $t "* ]] && bewahren "$t" "owner_guid IN ($guids) AND guid IN (SELECT item FROM character_inventory)"; done
    for t in $CH_OWNER;      do [[ " $alle " == *" $t "* ]] && bewahren "$t" "owner IN ($guids)"; done
    for t in $CH_PET;        do [[ " $alle " == *" $t "* ]] && bewahren "$t" "guid IN (SELECT id FROM character_pet)"; done
    for t in $CH_ACCOUNT;    do [[ " $alle " == *" $t "* ]] && bewahren "$t" "accountId IN (SELECT id FROM acore_auth.account)"; done
    for t in $CH_WISSEN;     do [[ " $alle " == *" $t "* ]] && bewahren "$t" "quelle='ki'"; done
    for t in $leeren;        do echo "TRUNCATE TABLE \`$t\`;"; done
    echo "UPDATE characters SET online=0;"
    if [ "$AG_ZURUECK" = 0 ] && [[ " $alle " == *" gm_ticket "* ]]; then
      echo "UPDATE gm_ticket SET type=2 WHERE type=0;"   # Charaktere sind weg; Nummern laufen weiter (Arbeitsbrett, SW-494)
    fi
    aq_null_sql

    echo "USE acore_playerbots;"
    for t in $pb_leeren; do echo "TRUNCATE TABLE \`$t\`;"; done

    echo "USE acore_dashboard;"
    for t in $dash_leeren; do echo "TRUNCATE TABLE \`$t\`;"; done

    echo "USE acore_world;"
    for t in $welt_leeren; do echo "TRUNCATE TABLE \`$t\`;"; done

    echo "USE acore_cms;"
    echo "DELETE um FROM wp_usermeta um JOIN wp_users u ON u.ID=um.user_id WHERE u.user_login NOT IN ($wp_sql);"
    echo "DELETE FROM wp_users WHERE user_login NOT IN ($wp_sql);"
    # SW-733: Seiten, Produkte, Ränge … gelöschter Nutzer gehören danach dem ältesten verbliebenen Nutzer (sonst Autor-ID ins Leere;
    # ohne verbliebenen Nutzer 0, der Einrichtungsassistent legt den Admin erst später an)
    echo "UPDATE wp_posts SET post_author = COALESCE((SELECT MIN(ID) FROM wp_users), 0) WHERE post_author <> 0 AND post_author NOT IN (SELECT ID FROM wp_users);"
    echo "DELETE FROM wp_postmeta WHERE post_id IN ($post_ids);"
    echo "DELETE FROM wp_term_relationships WHERE object_id IN ($post_ids);"
    echo "DELETE FROM wp_posts WHERE ID IN ($post_ids);"
    cms_zustand_sql
    spieler_sql "$sp_zurueck"
    if [ "$WZ" = 1 ] && sp_da; then   # Werkzustand: Welt 1, Kostenverlauf (betrieb) weg; der Kartenpool (ki) bleibt
      echo "USE sw_spieler;"
      echo "UPDATE stand SET v = '1' WHERE k = 'welt';"
      [[ " $(sp_tabellen) " == *" kosten "* ]] && echo "TRUNCATE TABLE kosten;"
    fi
    echo "SET FOREIGN_KEY_CHECKS=1;"
  } > "$sql"

  log "SQL ausführen ($(grep -c . "$sql") Anweisungen)"
  mysqlc < "$sql"
  rm -f "$sql"

  if [ "$nur_db" = 0 ]; then
    if [ -n "$dateien" ]; then
      log "Bilder löschen ($(echo "$dateien" | grep -c .) Anhänge samt Vorschaubildern)"
      # foo.jpg → foo.jpg und foo-123x456.jpg im selben Ordner
      echo "$dateien" | docker run --rm -i -v "${projekt}_cms:/v" alpine sh -c '
        cd /v/wp-content/uploads 2>/dev/null || exit 0
        while IFS= read -r f; do [ -n "$f" ] || continue
          d="$(dirname "$f")"; b="$(basename "$f")"; e="${b##*.}"; s="${b%.*}"
          rm -f -- "$f"; find "$d" -maxdepth 1 -name "$s-[0-9]*x[0-9]*.$e" -delete 2>/dev/null; done'
    fi
    if [ "$WZ" = 1 ]; then
      log "Werkzustand: Client-Berichte (${projekt}_clientberichte) und Anhänge des Arbeitsbretts leeren"
      docker run --rm -v "${projekt}_clientberichte:/v" alpine sh -c 'find /v -mindepth 1 -delete' 2>/dev/null || true
      docker run --rm -v "${projekt}_cms:/v" alpine sh -c 'd=/v/wp-content/sw-aufgaben; [ -d "$d" ] && find "$d" -mindepth 1 ! -name index.php -delete; true'
      log "Werkzustand: Shop-Logs (uploads/wc-logs) und Vorschaubild-Cache (uploads/sw-og) leeren"
      docker run --rm -v "${projekt}_cms:/v" alpine sh -c 'cd /v/wp-content/uploads 2>/dev/null || exit 0
        [ -d wc-logs ] && find wc-logs -type f -name "*.log" -delete; [ -d sw-og ] && find sw-og -type f ! -name index.php ! -name .htaccess -delete; true'
    fi
    if [ "$logs_behalten" = 0 ]; then
      log "Server-Logs leeren (${projekt}_logs)"
      docker run --rm -v "${projekt}_logs:/v" alpine sh -c 'find /v -type f -delete'
    fi
    if [ -d daten/charaktere ]; then
      log "Alte Begleiter-Karten entfernen ($(find daten/charaktere -name '*.card.txt' | wc -l | tr -d ' '), liegen im Kartenpool)"
      find daten/charaktere -name '*.card.txt' -delete
    fi
  fi

  echo
  log "Stunde null vorbereitet."
  echo "    Accounts: $(q 'SELECT COUNT(*) FROM acore_auth.account')   Charaktere: $(q 'SELECT COUNT(*) FROM acore_characters.characters')   WP-Beiträge: $(q "SELECT COUNT(*) FROM acore_cms.wp_posts WHERE post_type='post'")"
  [ "$nur_db" = 1 ] && return 0
  cat <<EOF
Weiter:
  docker compose up -d                          Bots werden erschaffen (docker compose logs -f world); dauert einige Minuten
  werkzeuge/sw-stunde-null.sh karten --frei       Begleiter-Karten für die neuen Bots (Kartenpool, Rest OpenRouter)
  werkzeuge/sw-nullpunkt.sh sichern stunde-null   einfrieren – danach jederzeit: sw-nullpunkt.sh zurueck stunde-null
EOF
}

# ------------------------------------------------------------------ karten
# Umgebung für werkzeuge/pbc_cards.py in $1 (leeres Temp-Verzeichnis): daten/charaktere → Repo, mysql-Wrapper auf den DB-Container;
# mit $2=key auch der OpenRouter-Schlüssel aus dem Volume <projekt>_pbc
pbc_umgebung() {
  local home="$1"
  [ -f werkzeuge/pbc_cards.py ] || die "werkzeuge/pbc_cards.py fehlt."
  command -v python3 >/dev/null || die "python3 fehlt auf dem Host."
  q 'SELECT 1' >/dev/null 2>&1 || die "Datenbank (Dienst db) nicht erreichbar."
  mkdir -p "$home/pbc" daten/charaktere "$pool"
  ln -s "$repo/pbc/characters" "$home/pbc/characters"
  if [ "${2:-}" = key ]; then
    ( umask 077; docker run --rm -v "${projekt}_pbc:/p:ro" alpine sh -c 'cat /p/openrouter.key 2>/dev/null' > "$home/pbc/openrouter.key" ) || true
  fi
  # mysql-Wrapper: pbc_cards.py ruft <mysql> --defaults-extra-file=… auf; wir reichen an den DB-Container durch
  cat > "$home/mysql" <<EOF
#!/usr/bin/env bash
args=(); for a in "\$@"; do case "\$a" in --defaults-extra-file=*) ;; *) args+=("\$a");; esac; done
exec docker exec -i -e MYSQL_PWD='$pass' $db_ctr mysql -uroot "\${args[@]}"
EOF
  chmod 700 "$home/mysql"
}

# Karten der jetzigen Bots in den Kartenpool legen (nichts vergeben, kein OpenRouter)
pool_einlagern() {
  local home; home="$(mktemp -d)"
  trap 'rm -rf "${home:-}"' RETURN
  pbc_umgebung "$home"
  python3 -u -I werkzeuge/pbc_cards.py --home "$home" --mysql "$home/mysql" --cnf /dev/null --pool "$pool" --einlagern
}

karten() {
  local nur_pool=0 a
  for a in "$@"; do [ "$a" = --nur-pool ] && nur_pool=1; done
  local home; home="$(mktemp -d)"
  trap 'rm -rf "${home:-}"' RETURN   # nur für diese Funktion; ein EXIT-Trap mit lokaler Variable bricht am Skriptende (set -u)
  if [ "$nur_pool" = 1 ]; then
    pbc_umgebung "$home"
  else
    pbc_umgebung "$home" key
    if [ ! -s "$home/pbc/openrouter.key" ]; then
      if [[ "$projekt" == *staging* ]]; then
        # Staging hat keinen Schlüssel: sonst scheitert jeder Aufruf (HTTP 401), Bots blieben ohne Karte (SW-783: 1691 Fehler, 8 min)
        warn "openrouter.key im Volume ${projekt}_pbc fehlt/leer – nur Kartenpool, fehlende Karten werden doppelt vergeben."
        nur_pool=1
        set -- "$@" --nur-pool
      else
        # Live: fehlender Schlüssel ist ein Fehler (oder das Volume war nicht lesbar) – nicht still auf doppelte Karten ausweichen
        warn "openrouter.key im Volume ${projekt}_pbc fehlt/leer – es gibt nur Karten aus dem Kartenpool; danach '$0 karten' mit Schlüssel."
      fi
    fi
  fi
  local n; n="$(q "SELECT COUNT(*) FROM acore_characters.characters c JOIN acore_auth.account a ON a.id=c.account WHERE a.username LIKE 'RNDBOT%' AND c.guid NOT IN (2,3,4)")"
  log "Karten für bis zu $n Bots (vorhandene bleiben; erst Kartenpool, $([ "$nur_pool" = 1 ] && echo 'ohne OpenRouter' || echo "Rest über ${SW_PBC_MODEL:-deepseek/deepseek-v4-flash}"))"
  local zaehler=""
  if [ -n "${SW_FORTSCHRITT:-}" ]; then
    ( while :; do detail "Karten: $(find daten/charaktere -name '*.card.txt' 2>/dev/null | wc -l | tr -d ' ') von etwa $n geschrieben"; sleep 10; done ) &
    zaehler=$!
  fi
  python3 -u -I werkzeuge/pbc_cards.py --home "$home" --mysql "$home/mysql" --cnf /dev/null --pool "$pool" \
    --model "${SW_PBC_MODEL:-deepseek/deepseek-v4-flash}" "$@" \
    || warn "Nicht alle Karten erzeugt – '$0 karten' nochmal ausführen holt die fehlenden nach."
  [ -z "$zaehler" ] || { kill "$zaehler" 2>/dev/null || true; wait "$zaehler" 2>/dev/null || true; detail ""; }
  # Karten ohne Charakter (alte Bots) entfernen
  local namen weg=0 f b
  namen="$(q 'SELECT name FROM acore_characters.characters')"
  for f in daten/charaktere/*.card.txt; do
    [ -e "$f" ] || break
    b="$(basename "$f" .card.txt)"
    grep -qx -- "$b" <<<"$namen" || { rm -f -- "$f"; weg=$((weg+1)); }
  done
  log "Karten: $(find daten/charaktere -name '*.card.txt' | wc -l | tr -d ' ') vorhanden, $weg verwaiste entfernt"
  echo "    Geladen werden sie beim nächsten Weltstart (oder SOAP: ollama reload + chars reload)."
}

# ------------------------------------------------------------------ stille (Weltbeginn)
stille() {
  local ja=0 zeigen=0 a seit=0
  for a in "$@"; do case "$a" in --ja) ja=1 ;; --zeigen) zeigen=1 ;; --seit=*) seit="${a#--seit=}" ;; *) die "Unbekannte Option: $a" ;; esac; done
  [[ "$seit" =~ ^[0-9]+$ ]] || die "--seit braucht eine Unix-Zeit: $seit"
  q 'SELECT 1' >/dev/null 2>&1 || die "Datenbank nicht erreichbar."
  local alle t da="" n_feed n_chron n_zeitung warm_ids=""
  alle=" $(q "SELECT table_name FROM information_schema.tables WHERE table_schema='acore_characters'" | tr '\n' ' ') "
  # nur, was laut Register auch gehen darf (z. B. bleiben sw_meldung/gm_ticket als Quellen des Arbeitsbretts, SW-494)
  local reg_leer; reg_leer=" $(reg_tabellen acore_characters $(leer_klassen)) "
  for t in $CH_RAUSCHEN; do [[ "$reg_leer" == *" $t "* ]] && da="$da $t"; done
  n_feed="$(q 'SELECT COUNT(*) FROM acore_characters.sw_livemap_feed' 2>/dev/null || echo 0)"
  n_chron="$(q 'SELECT COUNT(*) FROM acore_characters.mod_pbc_chronicle' 2>/dev/null || echo 0)"
  n_zeitung="$(q "SELECT COUNT(*) FROM acore_cms.wp_posts p JOIN acore_cms.wp_term_relationships tr ON tr.object_id=p.ID
    JOIN acore_cms.wp_term_taxonomy tt ON tt.term_taxonomy_id=tr.term_taxonomy_id JOIN acore_cms.wp_terms te ON te.term_id=tt.term_id
    WHERE te.slug='tageszeitung' AND p.post_type='post'" 2>/dev/null || echo 0)"
  # SW 20.11.2026: Der Zeitungs-Takt läuft beim Warmlaufen mit und schrieb in der Stunde null eine Ausgabe aus den
  # Warmlauf-Daten. Mit --seit (komplett übergibt seinen Start) gehören Ausgaben ab diesem Zeitpunkt zum Warmlaufen.
  if [ "$seit" -gt 0 ]; then
    warm_ids="$(q "SET time_zone='+00:00'; SELECT IFNULL(GROUP_CONCAT(p.ID SEPARATOR ' '),'') FROM acore_cms.wp_posts p
      JOIN acore_cms.wp_term_relationships tr ON tr.object_id=p.ID JOIN acore_cms.wp_term_taxonomy tt ON tt.term_taxonomy_id=tr.term_taxonomy_id
      JOIN acore_cms.wp_terms te ON te.term_id=tt.term_id
      WHERE te.slug='tageszeitung' AND p.post_type='post' AND p.post_date_gmt >= FROM_UNIXTIME($seit)" 2>/dev/null || true)"
    if [ -n "$warm_ids" ]; then n_zeitung=$(( n_zeitung - $(echo "$warm_ids" | wc -w) )); fi
  fi
  echo "Weltbeginn (stille):"
  echo "    Geschichte seit dem Start verschwindet: Feed $n_feed Einträge, Tagebücher $n_chron Kapitel, dazu:$(echo "$da" | fold -s -w 100 | sed '2,$s/^/        /')"
  echo "    Website: Statistiken, Zeiger, Ruhm, Transients leer; Option sw_weltbeginn = jetzt; Neuigkeit „Die Welt ist neu entstanden“"
  echo "    AQ-Kriegsanstrengung zurück auf null (auch Abgaben der Bots beim Warmlaufen)"
  sp_da && echo "    Spieler hinter den Bots: Erinnerungen aus dem Warmlaufen (aktuelle Welt) und Zwischenspeicher weg; Spieler und ältere Erinnerungen bleiben"
  [ -z "$warm_ids" ] || echo "    Zeitungsausgaben aus dem Warmlaufen (seit $(date -d "@$seit" '+%H:%M' 2>/dev/null || echo "$seit")): $warm_ids"
  echo "    Bleibt: Charaktere mit Stufen, Erfolgen, Ausrüstung, Quests; Auktionshaus; Karten und Persönlichkeiten"
  [ "$n_zeitung" = 0 ] || warn "$n_zeitung Zeitungsausgabe(n) vorhanden – die „Erste Ausgabe“ gibt es nur ohne vorhandene Ausgaben."
  if [ "$ja" = 0 ] && [ "$zeigen" = 0 ]; then
    [ -t 0 ] || die "Keine Konsole für die Rückfrage – mit --ja bestätigen."
    read -r -p "Weiter? Zum Bestätigen 'Nullpunkt' eingeben: " a
    [ "$a" = Nullpunkt ] || [ "$a" = nullpunkt ] || die "Abgebrochen."
  fi
  local sql; sql="$(mktemp)"
  {
    echo "SET FOREIGN_KEY_CHECKS=0; SET SQL_SAFE_UPDATES=0;"
    echo "USE acore_characters;"
    for t in $da; do echo "TRUNCATE TABLE \`$t\`;"; done
    aq_null_sql
    echo "USE acore_dashboard;"
    for t in $(reg_tabellen acore_dashboard $(leer_klassen)); do echo "TRUNCATE TABLE \`$t\`;"; done
    echo "USE acore_world;"
    for t in $(reg_tabellen acore_world $(leer_klassen)); do echo "TRUNCATE TABLE \`$t\`;"; done
    echo "USE acore_cms;"
    cms_zustand_sql
    echo "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('sw_weltbeginn', UNIX_TIMESTAMP(), 'yes')
      ON DUPLICATE KEY UPDATE option_value=UNIX_TIMESTAMP();"
    spieler_stille_sql "$seit"
    echo "SET FOREIGN_KEY_CHECKS=1;"
  } > "$sql"
  if [ "$zeigen" = 1 ]; then echo; echo "--- SQL (--zeigen, nichts ausgeführt):"; cat "$sql"; rm -f "$sql"; return 0; fi
  if [ -n "$warm_ids" ]; then
    if laeuft cms; then
      log "Zeitungsausgaben aus dem Warmlaufen löschen: $warm_ids"
      local wpd="docker exec -i -u www-data $(ctr cms sw-cms) wp" id anh
      for id in $warm_ids; do
        anh="$($wpd post list --post_type=attachment --post_parent="$id" --format=ids 2>/dev/null || true)"
        # shellcheck disable=SC2086
        [ -z "$anh" ] || $wpd post delete $anh --force >/dev/null 2>&1 || warn "Anhänge von $id nicht gelöscht."
        $wpd post delete "$id" --force >/dev/null 2>&1 || warn "Ausgabe $id nicht gelöscht."
      done
    else
      warn "CMS läuft nicht – Zeitungsausgaben aus dem Warmlaufen ($warm_ids) bleiben stehen."
    fi
  fi
  log "Weltbeginn: Geschichte leeren ($(grep -c . "$sql") Anweisungen)"
  mysqlc < "$sql"; rm -f "$sql"
  log "Server-Logs leeren (${projekt}_logs)"
  docker run --rm -v "${projekt}_logs:/v" alpine sh -c 'find /v -type f -delete' 2>/dev/null || warn "${projekt}_logs nicht geleert."
  if laeuft cms; then
    log "Neuigkeit „Die Welt ist neu entstanden“ anlegen"
    local wp="docker exec -i -u www-data $(ctr cms sw-cms) wp" alt
    alt="$($wp post list --post_type=post --name=die-welt-ist-neu-entstanden --field=ID --post_status=any 2>/dev/null | head -1 || true)"
    [ -z "$alt" ] || $wp post delete "$alt" --force >/dev/null 2>&1 || true
    $wp post create - --post_type=post --post_status=publish --post_name=die-welt-ist-neu-entstanden \
      --post_title="Die Welt ist neu entstanden" --post_date="$(date '+%Y-%m-%d %H:%M:%S')" >/dev/null <<'HTML' || warn "Neuigkeit konnte nicht angelegt werden."
<!-- wp:paragraph -->
<p>Heute ist Tag eins. Silberwacht beginnt von vorn: keine Legenden, keine Rekorde, keine alten Rechnungen. Jeder, der heute durch die Tore von Sturmwind oder Orgrimmar tritt, fängt klein an – mit einem rostigen Schwert, einer Handvoll Kupfer und einer Welt, die noch niemand kennt.</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p>Die ersten Geschichten werden jetzt geschrieben. Nicht von Helden, sondern von denen, die heute ihren ersten Wolf erlegen, ihre erste Quest abliefern und zum ersten Mal den Zeppelin besteigen. Was aus ihnen wird, erzählen der <em>Azeroth-Build</em> und die Sonntagsausgabe des <em>Azeroth-Kurier</em> – leise anfangend.</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph -->
<p>Bestenlisten, Zeitstrahl, Gedenkstätte und Kopfgeldbrett sind noch leer. Das ist kein Fehler, das ist der Anfang.</p>
<!-- /wp:paragraph -->
HTML
  else
    warn "CMS (Dienst cms) läuft nicht – Neuigkeit nicht angelegt (später: stille erneut)."
  fi
  log "Weltbeginn gesetzt: $(date '+%d.%m.%Y %H:%M'). Die erste Zeitungsausgabe wird eine leise „Erste Ausgabe“."
}

# ------------------------------------------------------------------ komplett
warten_bots() {  # bis Playerbots fertig erschaffen hat: Charakterzahl > 3 und $ruhe Sekunden unverändert
  local max="${SW_SN_WARTEN_MAX:-2700}" ruhe="${SW_SN_WARTEN_RUHE:-180}" t=0 n alt="" still=0
  log "Warten, bis Playerbots die Bots erschaffen hat (Charakterzahl $ruhe s lang gleich, höchstens $((max / 60)) min)"
  while [ "$t" -lt "$max" ]; do
    sleep 30; t=$((t + 30))
    laeuft world || die "Weltserver läuft nicht mehr – Abbruch (docker compose logs world)."
    n="$(q 'SELECT COUNT(*) FROM acore_characters.characters' 2>/dev/null || echo '')"
    if [ -n "$n" ] && [ "$n" = "$alt" ] && [ "$n" -gt 3 ]; then still=$((still + 30)); else still=0; fi
    alt="$n"
    printf '    %4d s  Charaktere: %s\n' "$t" "${n:-?}"
    detail "Charaktere bisher: ${n:-?} · seit $still s unverändert (fertig bei $ruhe s) · $((t / 60)) min gewartet"
    [ "$still" -lt "$ruhe" ] || { detail ""; log "Bots erschaffen: $n Charaktere"; return 0; }
  done
  detail ""
  warn "Zeit um ($((max / 60)) min) – mache mit ${alt:-?} Charakteren weiter."
}

komplett() {
  local name="stunde-null" ja=0 a rest=() karten_opt=() phase="" nur_vorbereiten=0
  for a in "$@"; do
    case "$a" in
      --nur-vorbereiten) nur_vorbereiten=1 ;;   # SW-2: Werkzustand mit Assistent – Phase 2–6 erst nach „Fertig“ (eroeffnen)
      --name=*) name="${a#--name=}" ;;
      --phase=*) phase="${a#--phase=}" ;;   # Neubeginn auf einer früheren Phase, z. B. Prolog 1_19 (sw-erweiterung.sh neubeginn)
      --ja) ja=1; rest+=("$a") ;;
      --nur-db) die "--nur-db passt nicht zu komplett." ;;
      --nur-pool) karten_opt+=(--nur-pool) ;;
      *) rest+=("$a") ;;
    esac
  done
  [[ "$name" =~ ^[A-Za-z0-9._-]+$ ]] || die "Name nur aus Buchstaben, Ziffern, Punkt, Strich: $name"
  [ ! -e "$ablage/$name" ] || die "Nullpunkt „$name“ gibt es schon – erst: werkzeuge/sw-nullpunkt.sh loeschen $name"
  [ -x werkzeuge/sw-nullpunkt.sh ] || die "werkzeuge/sw-nullpunkt.sh fehlt."
  command -v python3 >/dev/null || die "python3 fehlt auf dem Host (für karten)."
  # SW-733: neubeginn (sw-erweiterung.sh) braucht GNU-sed – sonst Abbruch erst NACH dem Leeren (Mac-Host, 11.12.)
  [ -z "$phase" ] || sed --version 2>/dev/null | grep -q GNU \
    || die "Kein GNU-sed (macOS?) – mit --phase bräche komplett nach dem Leeren ab. Auf Staging im Container stg-auftraege starten."
  local start; start="$(date +%s)"
  log "Phase 1/6: Vorbereiten – Sicherung vor-stunde-null, Datenbanken leeren, Dateien aufräumen (Ziel: Nullpunkt „$name“)"
  vorbereiten ${rest[@]+"${rest[@]}"}
  if [ -n "$phase" ]; then
    log "Neubeginn auf Phase $phase (Fortschritts-SQL wird beim Start ab Bracket_0 neu eingespielt)"
    werkzeuge/sw-erweiterung.sh neubeginn "$phase" --ja
  fi
  # SW-719: der Chat (Schankraum) beginnt mit der Welt neu – Nachrichten, Uploads und Gilden-Rollen weg, Haupthalle bleibt.
  # Konten bleiben bei Stunde null (ADR 0030); nur der Werkzustand (WZ=1) löscht sie mit --konten.
  if [ -x werkzeuge/schankraum_leeren.sh ]; then
    local sr_opt=(); [ "$WZ" = 1 ] && sr_opt=(--konten)
    log "Schankraum leeren (Nachrichten, Uploads; Haupthalle bleibt; Konten: $([ "$WZ" = 1 ] && echo weg || echo bleiben))"
    werkzeuge/schankraum_leeren.sh --ja ${sr_opt[@]+"${sr_opt[@]}"} || warn "Schankraum nicht geleert – von Hand: werkzeuge/schankraum_leeren.sh --ja ${sr_opt[*]-}"
  fi
  [ "$nur_vorbereiten" = 1 ] && return 0
  eroeffnen "--name=$name" ${karten_opt[@]+"${karten_opt[@]}"} $([ -n "$phase" ] && echo --phase-neu)
}

eroeffnen() {  # Phase 2–6: Stack starten, Bots, Karten, Weltbeginn, Nullpunkt – nach komplett-Vorbereitung oder Assistent (SW-2)
  local name="" a karten_opt=() phase_neu=0
  for a in "$@"; do
    case "$a" in
      --name=*) name="${a#--name=}" ;; --nur-pool) karten_opt+=(--nur-pool) ;; --phase-neu) phase_neu=1 ;;
      *) die "eroeffnen: unbekannte Option $a" ;;
    esac
  done
  [[ "$name" =~ ^[A-Za-z0-9._-]+$ ]] || die "eroeffnen: Name fehlt oder ungültig: $name"
  [ ! -e "$ablage/$name" ] || die "Nullpunkt „$name“ gibt es schon – erst: werkzeuge/sw-nullpunkt.sh loeschen $name"
  local start; start="$(date +%s)"
  log "Phase 2/6: Stack starten"
  # nur die angehaltenen Dienste: ein nacktes `up -d` erzeugt auf Staging den Auftragscontainer (stg-auftraege),
  # in dem dieses Skript läuft, neu, sobald sich seine Konfiguration geändert hat – und bricht damit sich selbst ab
  # shellcheck disable=SC2086
  docker compose up -d $dienste
  if [ "$phase_neu" = 1 ]; then
    # web liefert phase.txt/bracket.txt aus SW_PHASE (Caddy-Umgebung) – nach dem Neubeginn neu erstellen,
    # sonst meldet die Website weiter die alte Phase (Staging 21.11.2026); das CMS hat sie 1 Std. gemerkt
    docker compose up -d --force-recreate --no-deps web
    docker compose exec -T cms wp transient delete sw_wg_phase --allow-root >/dev/null 2>&1 || true
  fi
  log "Phase 3/6: Playerbots erschafft die Bots"
  warten_bots
  # Beobachtet 10.11.: beim ersten Start entstanden 1283 Charaktere, beim zweiten Start 417 weitere (10–11 je Konto).
  # Deshalb einmal neu starten und erneut warten, bis die Zahl steht – sonst fehlen den Nachzüglern die Karten.
  local n1 n2
  n1="$(q 'SELECT COUNT(*) FROM acore_characters.characters')"
  log "Weltserver einmal neu starten – Playerbots legt beim zweiten Start meist weitere Charaktere nach"
  docker compose restart world
  warten_bots
  n2="$(q 'SELECT COUNT(*) FROM acore_characters.characters')"
  log "Charaktere nach dem zweiten Start: $n1 → $n2"
  # --frei: die Bots sind frisch und der Weltbeginn (Phase 5) löscht ihr Chat-Gedächtnis – ihre Persönlichkeit darf
  # also der Pool-Karte folgen, das spart OpenRouter
  if [ ${#karten_opt[@]} -gt 0 ]; then log "Phase 4/6: Begleiter-Karten aus dem Kartenpool (ohne OpenRouter)"
  else log "Phase 4/6: Begleiter-Karten aus dem Kartenpool, Rest über OpenRouter"; fi
  karten --frei ${karten_opt[@]+"${karten_opt[@]}"}
  # SW-77: Spieler hinter den Bots – vorhandene Spieler den neuen Konten zuteilen, fehlende aus dem Kartenpool (sw_spieler.karten_pool);
  # nur wenn die Website-Funktion „spieler“ geladen ist (sonst gibt es den Befehl nicht). --nur-pool: ohne Modell.
  if laeuft cms; then
    log "Phase 4/6: Spieler hinter den Bots zuteilen bzw. aus dem Kartenpool anlegen"
    docker compose exec -T cms wp --allow-root sw-spieler karten ${karten_opt[@]+"${karten_opt[@]}"} \
      || warn "Spieler-Karten übersprungen (Funktion „spieler“ aus oder Fehler) – später: wp sw-spieler karten"
  fi
  log "Phase 5/6: Weltbeginn – Geschichte des Warmlaufens löschen, Neuigkeit anlegen"
  stille --ja "--seit=$start"
  log "Phase 6/6: Einfrieren als Nullpunkt „$name“ (Dienste stehen dabei einige Minuten)"
  werkzeuge/sw-nullpunkt.sh sichern "$name"
  # SW-733: Phase, Öffnungszeitpunkt und Bot-Overrides dazu – dann ist der Nullpunkt ein vollständiger Rückweg
  # (werkzeuge/sw-erweiterung.sh zurueck bzw. Verwaltung) und nicht nur Datenbanken + Volumes
  werkzeuge/sw-erweiterung.sh rueckweg-merken "$name" || warn "Phase/Bot-Overrides nicht im Nullpunkt – Rücksprung nur per sw-nullpunkt.sh"
  log "Fertig nach $(( ($(date +%s) - start) / 60 )) min. Zurück jederzeit: werkzeuge/sw-nullpunkt.sh zurueck $name"
}

# ------------------------------------------------------------------ Werkzustand (SW-498)
np_namen() { local n; for n in "$ablage"/*/; do [ -f "$n/MANIFEST" ] && basename "$n"; done; return 0; }
optionen_ohne_klasse() {  # sw_*-Optionen ohne Eintrag in dienste/werkzustand/wp-optionen.tsv (SW-510)
  q "SELECT option_name FROM acore_cms.wp_options WHERE option_name LIKE 'sw\\_%'" 2>/dev/null \
    | python3 werkzeuge/werkzustand.py optionen-pruefen | tr '\n' ' ' | sed 's/ $//'
  return 0
}
wz_selbsttest() {  # <admin> <wp-admin> – Rückgabe = Zahl der Fehler
  local admin="$1" wpadmin="$2" fehler=0 x d
  ok()   { echo "    [ok] $*"; fortschritt "Selbsttest ok: $*"; }
  nein() { echo "    [!!] $*"; fortschritt "Selbsttest FEHLER: $*"; fehler=$((fehler + 1)); }
  x="$(q "SELECT IFNULL(GROUP_CONCAT(username),'') FROM acore_auth.account WHERE username NOT LIKE 'RNDBOT%'
          AND username NOT IN ('$admin','SOAPADMIN','AHBOT')")"
  [ -z "$x" ] && ok "Spielkonten: nur $admin, SOAPADMIN, AHBOT und Bots" || warn "weitere Spielkonten (beim Start entstanden?): $x"
  x="$(q "SELECT COUNT(*) FROM acore_characters.characters c JOIN acore_auth.account a ON a.id=c.account WHERE a.username='$admin'")"
  [ "$x" = 0 ] && ok "Admin $admin ohne Charaktere" || nein "Admin $admin hat $x Charakter(e)"
  x="$(q "SELECT IFNULL(GROUP_CONCAT(user_login),'') FROM acore_cms.wp_users")"
  [ "$x" = "$wpadmin" ] && ok "Website-Nutzer: nur $wpadmin" || nein "Website-Nutzer: $x"
  for d in acore_cms.wp_sw_ag acore_cms.wp_sw_eh_tafel acore_characters.sw_meldung acore_characters.gm_ticket acore_cms.wp_comments $(sp_da && echo sw_spieler.gedaechtnis); do
    x="$(q "SELECT COUNT(*) FROM $d" 2>/dev/null || echo -)"
    case "$x" in 0|-) ok "$d leer" ;; *) nein "$d hat $x Zeilen" ;; esac
  done
  if sp_da; then
    x="$(q "SELECT v FROM sw_spieler.stand WHERE k='welt'")"; [ "$x" = 1 ] && ok "sw_spieler: Welt 1" || nein "sw_spieler: Welt $x"
  fi
  x="$(q "SELECT COUNT(*) FROM acore_cms.wp_posts WHERE post_type='post' AND post_status='publish'")"
  [ "$x" -le 1 ] && ok "Neuigkeiten: $x (nur „Die Welt ist neu entstanden“)" || nein "Neuigkeiten: $x Beiträge"
  register_pruefen >/dev/null && ok "Klassen-Register vollständig" || nein "Klassen-Register: Tabellen ohne Klasse"
  x="$(q "SELECT IFNULL(GROUP_CONCAT(option_name),'') FROM acore_cms.wp_options WHERE option_name IN ('sw_erw_plan','sw_build_themen_hist','sw_so_kosten','sw_wa_plan','sw_dc_marks')")"
  [ -z "$x" ] && ok "Website-Verläufe leer (Zeitung, Kosten, Wochenaufgaben, Erweiterungsplan)" || warn "Website-Verläufe schon wieder da (Funktionen liefen nach dem Start?): $x"
  x="$(optionen_ohne_klasse)"
  [ -z "$x" ] && ok "Website-Optionen alle eingestuft" || warn "Website-Optionen ohne Klasse (stehen gelassen): $x"
  for d in world auth cms; do laeuft "$d" && ok "Dienst $d läuft" || nein "Dienst $d läuft nicht"; done
  x="$(docker compose exec -T cms wp --allow-root option get blogname 2>/dev/null || true)"
  [ -n "$x" ] && ok "Website antwortet ($x)" || nein "Website antwortet nicht (wp option get blogname)"
  return "$fehler"
}
werkzustand() {
  local ja=0 zeigen=0 phase="1_19" admin="ADM" wpadmin="admin" np_loeschen=0 a karten_opt=() n bedenkzeit=0 abbruch="" von="" sofort=0
  for a in "$@"; do
    case "$a" in
      --sofort) sofort=1 ;;   # ohne Einrichtungsassistent (Verhalten bis SW-2)
      --bedenkzeit=*) bedenkzeit="${a#--bedenkzeit=}" ;; --abbruch-datei=*) abbruch="${a#--abbruch-datei=}" ;; --von=*) von="${a#--von=}" ;;
      --ja) ja=1 ;; --zeigen) zeigen=1 ;; --nullpunkte-loeschen) np_loeschen=1 ;; --nur-pool) karten_opt+=(--nur-pool) ;;
      --phase=*) phase="${a#--phase=}" ;; --admin=*) admin="${a#--admin=}" ;; --wp-admin=*) wpadmin="${a#--wp-admin=}" ;;
      *) die "Unbekannte Option: $a" ;;
    esac
  done
  admin="$(echo "$admin" | tr a-z A-Z)"
  [[ "$admin" =~ ^[A-Z0-9]+$ ]] || die "--admin: nur Buchstaben/Ziffern: $admin"
  [[ "$wpadmin" =~ ^[A-Za-z0-9._@-]+$ ]] || die "--wp-admin ungültig: $wpadmin"
  [[ "$bedenkzeit" =~ ^[0-9]+$ ]] || die "--bedenkzeit in Sekunden: $bedenkzeit"
  [[ "$phase" =~ ^[0-9_]+$ ]] || die "--phase ungültig: $phase"
  q 'SELECT 1' >/dev/null 2>&1 || die "Datenbank nicht erreichbar."
  [ -e "$ablage/einrichtung" ] && die "Ein Einrichtungsassistent ist schon offen ($ablage/einrichtung) – erst abschließen."
  # SW-733: Die Teilskripte (sw-erweiterung.sh neubeginn) brauchen GNU-sed. Mit BSD-sed (Mac-Host) brach der Werkzustand am 11.12.
  # nach dem Leeren aller Datenbanken ab – Staging stand leer ohne Startphase. Darum vor jeder Änderung prüfen.
  if ! sed --version 2>/dev/null | grep -q GNU; then
    local wo="docker exec stg-auftraege bash -c 'cd $repo && werkzeuge/sw-stunde-null.sh werkzustand …'"
    [ "$zeigen" = 1 ] && warn "Kein GNU-sed – so würde der Werkzustand abbrechen. Auf Staging im Auftrags-Container: $wo" \
      || die "Kein GNU-sed (macOS?) – der Werkzustand bräche mittendrin ab. Auf Staging im Auftrags-Container starten: $wo"
  fi
  [ "$sofort" = 1 ] || { admin=""; wpadmin=""; }
  [ "$sofort" = 0 ] || [ "$(q "SELECT COUNT(*) FROM acore_auth.account WHERE username='$admin'")" = 1 ] \
    || die "Spielkonto $admin gibt es nicht. GM-Konten: $(q "SELECT GROUP_CONCAT(a.username) FROM acore_auth.account a JOIN acore_auth.account_access aa ON aa.id=a.id WHERE aa.gmlevel>=3")"
  [ "$sofort" = 0 ] || [ "$(q "SELECT COUNT(*) FROM acore_cms.wp_users WHERE user_login='$wpadmin'")" = 1 ] \
    || die "Website-Nutzer $wpadmin gibt es nicht. Administratoren: $(q "SELECT GROUP_CONCAT(u.user_login) FROM acore_cms.wp_users u JOIN acore_cms.wp_usermeta m ON m.user_id=u.ID AND m.meta_key='wp_capabilities' AND m.meta_value LIKE '%administrator%'")"
  local datum sich ziel servername alte=""
  datum="$(date +%Y%m%d-%H%M)"; sich="vor-werkzustand-$datum"; ziel="werkzustand-$datum"
  servername="$(q "SELECT option_value FROM acore_cms.wp_options WHERE option_name='blogname'")"
  for n in $(np_namen); do alte="$alte $n"; done

  echo "Werkzustand für „$servername“ – die Welt beginnt neu (Tag 1):"
  if [ "$sofort" = 1 ]; then
    echo "    Bleiben: Spielkonto $admin (ohne Charaktere), SOAPADMIN, AHBOT (AH-Bot-Vorlagen); Website-Nutzer $wpadmin"
  else
    echo "    Bleiben: nur SOAPADMIN und AHBOT – ALLE Admins gehen. Danach bleibt die Welt aus, und die Website zeigt den"
    echo "             Einrichtungsassistenten (Code: werkzeuge/sw-stunde-null.sh einrichtung-code). Er legt den neuen Admin an."
  fi
  echo "    Bleiben auch: Software, Stammdaten, KI-Vorräte (Kartenpool, WDB-Tipps), Einstellungen, Seiten/Shop-Aufbau (bis SW-503)"
  echo "    Gehen: alle anderen Konten und Charaktere, Spielgeschehen, Weltgeschichte, Ehrenhalle, Spieler hinter den Bots,"
  echo "           Arbeitsbrett samt Meldungen/GM-Tickets/Anhängen, Client-Berichte, Kostenverlauf, Neuigkeiten, Shop-Bestellungen, Logs"
  echo "    Startphase: $phase · danach Nullpunkt „$ziel“, vorher Sicherung „$sich“ (+ arbeitsbrett.sql)"
  echo "    Ältere Nullpunkte ($(echo "$alte" | wc -w | tr -d ' ')):$([ -n "$alte" ] && for n in $alte; do printf ' %s (%s)' "$n" "$(du -sh "$ablage/$n" 2>/dev/null | cut -f1)"; done)"
  if [ "$np_loeschen" = 1 ]; then echo "      → werden gelöscht (nur „$sich“ bleibt als Rückweg)"; else echo "      → bleiben (löschen mit --nullpunkte-loeschen)"; fi
  n="$(optionen_ohne_klasse)"
  [ -z "$n" ] || echo "    Website-Optionen ohne Klasse (bleiben stehen – in dienste/werkzustand/wp-optionen.tsv eintragen): $n"
  echo "    Noch nicht dabei: Prolog/Tag 1 nach Warcraft III (SW-499), Website aus der Vorlage (SW-503)"
  [ "$zeigen" = 1 ] && { register_pruefen || true; return 0; }
  if [ "$ja" = 0 ]; then
    [ -t 0 ] || die "Keine Konsole für die Rückfrage – mit --ja bestätigen."
    read -r -p "Zum Bestätigen den Servernamen „$servername“ eintippen: " a
    [ "$(echo "$a" | tr A-Z a-z)" = "$(echo "$servername" | tr A-Z a-z)" ] || die "Abgebrochen."
    if [ -n "$alte" ] && [ "$np_loeschen" = 0 ]; then
      read -r -p "Ältere Nullpunkte auch löschen? (ja/nein): " a; [ "$a" = ja ] && np_loeschen=1
    fi
  fi
  if [ "$bedenkzeit" -gt 0 ]; then   # SW-507: Bedenkzeit mit Ansage im Spiel, Abbruch über die Verwaltung
    local ende rest m angesagt=""
    ende=$(( $(date +%s) + bedenkzeit ))
    log "Bedenkzeit $(( (bedenkzeit + 59) / 60 )) Min.${von:+ (ausgelöst von $von)} – Abbruch in der Verwaltung → Sicherungen"
    while :; do
      if [ -n "$abbruch" ] && [ -f "$abbruch" ]; then
        log "Abgebrochen von $(sed -n 's/^nutzer=//p' "$abbruch" | head -1) – nichts wurde verändert."
        sh werkzeuge/soap.sh "announce Das Zurücksetzen der Welt wurde abgebrochen. Alles bleibt, wie es ist." >/dev/null 2>&1 || true
        return 3
      fi
      rest=$(( ende - $(date +%s) )); [ "$rest" -le 0 ] && break
      m=$(( (rest + 59) / 60 ))
      if [ "$m" != "$angesagt" ] && [[ " 10 5 2 1 " == *" $m "* ]]; then
        angesagt="$m"
        sh werkzeuge/soap.sh "announce Achtung: In $m Minute$([ "$m" = 1 ] || echo n) beginnt die Welt von vorn. Alle Charaktere und Fortschritte gehen verloren." >/dev/null 2>&1 || true
      fi
      detail "Bedenkzeit: noch $(( rest / 60 )):$(printf '%02d' $(( rest % 60 ))) – Abbruch in der Verwaltung möglich"
      sleep 5
    done
    if [ -n "$abbruch" ] && [ -f "$abbruch" ]; then log "Abgebrochen in letzter Sekunde – nichts wurde verändert."; return 3; fi
  fi
  local start; start="$(date +%s)"
  log "Werkzustand 1/6: Klassen-Register prüfen"
  register_pruefen || die "Tabellen/Volumes/Ordner ohne Klasse – erst ins Register eintragen."
  log "Werkzustand 2/6: Sicherung „$sich“ (Dienste bleiben danach stehen)"
  werkzeuge/sw-nullpunkt.sh sichern "$sich" --stehen-lassen
  {
    echo "-- Arbeitsbrett, Meldungen, GM-Tickets, Kostenverlauf vor dem Werkzustand ($datum). Anhänge: Volume cms in dieser Sicherung."
    echo "USE acore_cms;";       docker exec -e MYSQL_PWD="$pass" "$db_ctr" mysqldump -uroot --single-transaction acore_cms wp_sw_ag wp_sw_ag_log wp_sw_ag_datei
    echo "USE acore_characters;"; docker exec -e MYSQL_PWD="$pass" "$db_ctr" mysqldump -uroot --single-transaction acore_characters sw_meldung gm_ticket sw_ticket_meta sw_bot_meldung
    if sp_da; then echo "USE sw_spieler;"; docker exec -e MYSQL_PWD="$pass" "$db_ctr" mysqldump -uroot --single-transaction sw_spieler kosten; fi
  } > "$ablage/$sich/arbeitsbrett.sql" 2>/dev/null || warn "arbeitsbrett.sql unvollständig – das Brett steckt trotzdem im Dump von acore_cms."
  log "Arbeitsbrett als Datei: $ablage/$sich/arbeitsbrett.sql ($(du -h "$ablage/$sich/arbeitsbrett.sql" | cut -f1))"
  if [ "$np_loeschen" = 1 ]; then
    log "Werkzustand 3/6: ältere Nullpunkte löschen"
    for n in $alte; do [ "$n" = "$sich" ] || werkzeuge/sw-nullpunkt.sh loeschen "$n" --ja; done
  else
    log "Werkzustand 3/6: ältere Nullpunkte bleiben"
  fi
  log "Werkzustand 4/6: Stunde null mit allem (Konten, Spieler, Ehrenhalle, Arbeitsbrett), Startphase $phase"
  WZ=1
  if [ "$sofort" = 0 ]; then
    komplett --ja --nur-vorbereiten "--name=$ziel" "--phase=$phase" --konten "SOAPADMIN,AHBOT" --wp-user "" --ohne-sicherung \
      --spieler-zuruecksetzen --ehrenhalle-zuruecksetzen --arbeitsbrett-zuruecksetzen ${karten_opt[@]+"${karten_opt[@]}"}
    log "Werkzustand 5/6: Einrichtungsassistent öffnen – die Welt bleibt aus, bis er abgeschlossen ist"
    einrichtung_oeffnen "$ziel" "$phase" ${karten_opt[@]+"${karten_opt[@]}"}
    log "Werkzustand 6/6: Selbsttest (stille Welt)"
    if wz_selbsttest_still; then
      log "Werkzustand vorbereitet nach $(( ($(date +%s) - start) / 60 )) min. Jetzt die Website öffnen und den Assistenten durchgehen."
      log "Einrichtungscode: werkzeuge/sw-stunde-null.sh einrichtung-code"
    else warn "Werkzustand vorbereitet, aber Selbsttest mit Fehlern (siehe oben). Rückweg: werkzeuge/sw-nullpunkt.sh zurueck $sich"; return 1; fi
    return 0
  fi
  komplett --ja "--name=$ziel" "--phase=$phase" --konten "$admin,SOAPADMIN,AHBOT" --wp-user "$wpadmin" --ohne-sicherung \
    --spieler-zuruecksetzen --ehrenhalle-zuruecksetzen --arbeitsbrett-zuruecksetzen ${karten_opt[@]+"${karten_opt[@]}"}
  log "Werkzustand 5/6: Tag 1 – Prolog nach Warcraft III folgt mit SW-499, Website-Vorlage mit SW-503"
  log "Werkzustand 6/6: Selbsttest"
  if wz_selbsttest "$admin" "$wpadmin"; then log "Werkzustand fertig nach $(( ($(date +%s) - start) / 60 )) min – alle Prüfungen bestanden."
  else warn "Werkzustand fertig, aber Selbsttest mit Fehlern (siehe oben). Rückweg: werkzeuge/sw-nullpunkt.sh zurueck $sich"; return 1; fi
}

# ------------------------------------------------------------------ Einrichtungsassistent (SW-2, Konzept Werkzustand Abschnitt 12)
# Zustand auf dem Host: <ablage>/einrichtung/{code,zustand} (nur hier lesbar). Die Website sieht nur
# <ablage>/auftraege/einrichtung.offen (Prüfsumme des Codes, Phase) – solange die Datei liegt, zeigt jede Seite den Assistenten.
ei_dir="$ablage/einrichtung"
ei_offen="$ablage/auftraege/einrichtung.offen"
ei_norm() { echo "$1" | tr a-z A-Z | tr -cd 'A-Z0-9'; }
ei_hash() { SW_C="$(ei_norm "$1")" python3 -c 'import hashlib,os; print(hashlib.sha256(os.environ["SW_C"].encode()).hexdigest())'; }
ei_wert() { sed -n "s/^$1=//p" "$ei_dir/zustand" 2>/dev/null | head -1; }

einrichtung_oeffnen() {  # <nullpunkt-name> <phase> [--nur-pool]
  local ziel="$1" phase="$2" nur_pool=0 code
  [ "${3:-}" = --nur-pool ] && nur_pool=1
  [ -d "$ablage/auftraege" ] || die "Auftragsordner fehlt: $ablage/auftraege (werkzeuge/sw-tabularasa.sh installieren)"
  rm -f "$ablage/bots-wellen.tsv"   # alter Wellenplan gilt nicht für die neue Welt
  code="$(python3 -c 'import secrets; a="ABCDEFGHJKMNPQRSTUVWXYZ23456789"; c="".join(secrets.choice(a) for _ in range(12)); print(c[:4]+"-"+c[4:8]+"-"+c[8:])')"
  ( umask 077; mkdir -p "$ei_dir"; printf '%s\n' "$code" > "$ei_dir/code"
    printf 'ziel=%s\nphase=%s\nnur_pool=%s\nseit=%s\n' "$ziel" "$phase" "$nur_pool" "$(date +%Y-%m-%dT%H:%M:%S%z)" > "$ei_dir/zustand" )
  einrichtung_zeitalter "$phase"
  ( umask 002; printf 'hash=%s\nphase=%s\nseit=%s\n' "$(ei_hash "$code")" "$phase" "$(date +%Y-%m-%dT%H:%M:%S%z)" > "$ei_offen.tmp"; mv "$ei_offen.tmp" "$ei_offen" )
  # Nur die Website: keine Welt, kein Auth, keine Bots. web liefert die Phase aus SW_PHASE → neu erstellen.
  docker compose up -d --no-deps cms
  docker compose up -d --force-recreate --no-deps web
  docker compose exec -T cms wp transient delete sw_wg_phase --allow-root >/dev/null 2>&1 || true
  log "Einrichtungsassistent offen. Code steht in $ei_dir/code (nur auf dem Host)."
}

einrichtung_zeitalter() {  # <phase> – Bereitschaft der Zeitalter und heutigen Stand für den Assistenten ablegen (SW-2 Stufe 2)
  local phase="$1" maps mm="" k n typ BRACKETS_FEST=""
  eval "$(sed -n '/^BRACKETS_FEST="/,/"$/p' werkzeuge/sw-erweiterung.sh)"
  # Wegenetz-Kacheln je Kontinent: der Kartenordner hängt nur im Weltcontainer – einmal kurz mit dessen Einhängepunkten ansehen
  maps="$(docker compose run --rm --no-deps -T --entrypoint ls world /sw/data/mmaps 2>/dev/null || true)"
  if [ -n "$maps" ]; then
    for k in 000 001 530 571; do n="$(echo "$maps" | grep -c "^$k" || true)"; mm="$mm${mm:+,}$k=$n"; done
  else warn "Wegenetz nicht prüfbar (Weltcontainer-Einhängepunkt) – der Assistent zeigt die Zeitalter ohne diese Prüfung."; fi
  python3 dienste/verwalter/einrichtung.py zeitalter --brackets "$BRACKETS_FEST" --kapitel server/lua_scripts/Wissensdatenbank/Kapitel.lua \
    --verlauf "$ablage/erweiterung-verlauf.tsv" ${mm:+--mmaps "$mm"} --portal client/portal > "$ei_dir/zeitalter.json" \
    || die "Zeitalter-Prüfung fehlgeschlagen (dienste/verwalter/einrichtung.py)."
  typ="$(envval SW_GAME_TYPE)"; [ -n "$typ" ] || typ="$(sed -n 's/^GameType *= *\([0-9]*\).*/\1/p' server/konfig/worldserver.conf | head -1)"
  ( umask 002
    cp "$ei_dir/zeitalter.json" "$ablage/auftraege/einrichtung.zeitalter.json"
    # heutiger Stand als Vorgabe für die Felder (keine Geheimnisse: Name, Adresse, Typ, Phase)
    printf 'realm_name=%s\nrealm_adresse=%s\nrealm_typ=%s\nphase=%s\n' "$(envval SW_REALM_NAME)" \
      "$( [ -n "$(envval SW_REALM_PUBLIC_ADDRESS)" ] && envval SW_REALM_PUBLIC_ADDRESS || envval SW_REALM_ADDRESS)" "${typ:-1}" "$phase" \
      > "$ablage/auftraege/einrichtung.stand"
    # Stufe 3: Hardware für den Bot-Vorschlag (Docker sieht die Kerne/den Speicher, die die Welt bekommt), Obergrenze,
    # vorhandene Dienste – nur ja/nein, nie Schlüssel
    printf 'cpu=%s\nram_mb=%s\nbots_grenze=%s\nki_schluessel_da=%s\nsprachchat=%s\nsprachchat_port=%s\nschankraum_da=%s\nfernhandel_ab=%s\n' \
      "$(docker info --format '{{.NCPU}}' 2>/dev/null)" "$(( $(docker info --format '{{.MemTotal}}' 2>/dev/null || echo 0) / 1048576 ))" \
      "$(x="$(envval SW_BOTS_MAX_GRENZE)"; echo "${x:-1500}")" "$([ -n "$(envval OPENROUTER_API_KEY)" ] && echo 1 || echo 0)" "$(envval SW_VOICE)" "$(envval SW_VOICE_PORT)" \
      "$(grep -q '^SW_SCHANKRAUM_' .env 2>/dev/null && echo 1 || echo 0)" 30 >> "$ablage/auftraege/einrichtung.stand" )
  log "Zeitalter geprüft: $(grep -c '"bereit": true' "$ei_dir/zeitalter.json") bereit, $(grep -c '"bereit": false' "$ei_dir/zeitalter.json") nicht bereit"
}

einrichtung_pruefen() {  # <einstellungen-datei> → ei_geprueft (bereinigte k=v-Zeilen), ändert nichts
  ei_geprueft=""
  [ -f "$1" ] || { log "Keine Einstellungen mitgeschickt – es bleibt beim Stand des Werkzustands."; return 0; }
  ei_geprueft="$(python3 dienste/verwalter/einrichtung.py einstellungen "$1" --zeitalter "$ei_dir/zeitalter.json" \
    --bots-grenze "$(x="$(envval SW_BOTS_MAX_GRENZE)"; echo "${x:-1500}")")" || die "Einstellungen abgelehnt (siehe oben)."
  ei_einst="$1"
  echo "$ei_geprueft" | sed 's/^/    /'
}

einrichtung_anwenden() {  # nach einrichtung_pruefen – Rückgabe über ei_phase_neu (1 = Zeitalter gewechselt), ei_website_url
  local k v x
  [ -n "$ei_geprueft" ] || return 0
  while IFS='=' read -r k v; do
    case "$k" in
      realm_name)    python3 dienste/verwalter/einrichtung.py env-setzen .env SW_REALM_NAME "$v"; log "Realm-Name: $v" ;;
      realm_adresse) python3 dienste/verwalter/einrichtung.py env-setzen .env SW_REALM_PUBLIC_ADDRESS "$v"; log "Spiel-Adresse: $v" ;;
      website_url)   ei_website_url="$v" ;;   # erst ganz am Ende umstellen, sonst verliert der Browser die Fortschrittsseite
      realm_typ)     python3 dienste/verwalter/einrichtung.py env-setzen .env SW_GAME_TYPE "$v"
                     log "Realm-Typ: $(case "$v" in 0) echo PvE ;; 1) echo PvP ;; 6) echo RP ;; 8) echo RP-PvP ;; esac)" ;;
      phase)
        if [ "$v" != "$(envval SW_PHASE)" ]; then
          log "Startzeitalter: $(envval SW_PHASE) → $v"
          werkzeuge/sw-erweiterung.sh neubeginn "$v" --ja
          ei_phase_neu=1
        else log "Startzeitalter: $v (wie vorbereitet)"; fi ;;
      wechsel)
        if [ "$v" = nie ]; then date +%Y-%m-%dT%H:%M:%S%z > "$ablage/zeitalter-fest"; log "Zeitalter bleibt fest (Wechsel gesperrt: $ablage/zeitalter-fest)"
        else rm -f "$ablage/zeitalter-fest"; log "Zeitalterwechsel: $([ "$v" = auto ] && echo 'automatisch nach Plan' || echo 'von Hand')"; fi ;;
      bots_zahl)           ei_bots_zahl="$v" ;;
      bots_wellen_stunden) ei_wellen_h="$v" ;;
      ki_schluessel)
        if [ "$v" = aus ]; then python3 dienste/verwalter/einrichtung.py env-setzen .env OPENROUTER_API_KEY ""; log "KI-Schlüssel entfernt (Bots ohne OpenRouter)"
        else
          # der Schlüssel steht nur in der Einstellungsdatei (0600) – nie im Log; geprüft hat ihn dienste/verwalter/einrichtung.py
          x="$(sed -n 's/^ki_schluessel=//p' "$ei_einst" | head -1)"
          [[ "$x" =~ ^sk-or-[A-Za-z0-9_-]{16,200}$ ]] || die "KI-Schlüssel ungültig."
          python3 dienste/verwalter/einrichtung.py env-setzen .env OPENROUTER_API_KEY "$x"; x=""; log "KI-Schlüssel gesetzt (OpenRouter)"
        fi ;;
      ki_tagesgrenze) python3 dienste/verwalter/einrichtung.py env-setzen .env KI_TAGESGRENZE "$v"
                      log "KI-Kostengrenze: $([ "$v" = 0 ] && echo keine || echo "$v US-\$ am Tag (KI-Weiche)")" ;;
      sprachchat)
        python3 dienste/verwalter/einrichtung.py env-setzen .env SW_VOICE "$v"
        if [ "$v" = 1 ] && [ -z "$(envval SW_VOICE_ADDRESS)" ]; then
          python3 dienste/verwalter/einrichtung.py env-setzen .env SW_VOICE_ADDRESS "$(envval SW_REALM_PUBLIC_ADDRESS)"
        fi
        log "Sprachchat: $([ "$v" = 1 ] && echo an || echo aus)" ;;
      schankraum)
        if [ "$v" = 1 ] && ! grep -q '^SW_SCHANKRAUM_' .env; then
          warn "Schankraum gewählt, aber auf diesem Server nicht eingerichtet – von Hand: werkzeuge/schankraum_einrichten.sh"
        fi ;;
    esac
  done <<< "$ei_geprueft"
  # Bots, Systeme, Wirtschaft: in die Einstellungstabelle (Laufzeit-Schlüssel und Startwerte Conf:*, server/entrypoint.sh)
  if echo "$ei_geprueft" | grep -q -E '^(bots_|sys_|rate_|ah_|startgold|haendler|echte_nachfrage|verbaende|vorraete|verzaubern|aufschlag|herstellen|respawn_nachfrage)'; then
    python3 dienste/verwalter/einrichtung.py sql <<< "$ei_geprueft" | mysqlc || die "Bot- und Wirtschaftswerte nicht gespeichert."
    log "Bots, Systeme und Wirtschaft gespeichert ($(python3 dienste/verwalter/einrichtung.py sql <<< "$ei_geprueft" | grep -c INSERT) Werte, sw_bot_einstellung)"
  fi
}

bot_wellen() {  # jede Minute aus werkzeuge/sw-nachtneustart.sh: Bots.Max nach Plan ($ablage/bots-wellen.tsv: Zeit<TAB>Zahl)
  local plan="$ablage/bots-wellen.tsv" jetzt soll="" letzte t n ist
  [ -f "$plan" ] || return 0
  jetzt="$(date +%s)"
  while IFS=$'\t' read -r t n; do
    [[ "$t" =~ ^[0-9]+$ && "$n" =~ ^[0-9]+$ ]] || continue
    letzte="$t"; [ "$t" -le "$jetzt" ] && soll="$n"
  done < "$plan"
  [ -n "$soll" ] || return 0
  ist="$(q "SELECT wert FROM acore_characters.sw_bot_einstellung WHERE schluessel='Bots.Max'")"
  if [ "$ist" != "$soll" ]; then
    q "INSERT INTO acore_characters.sw_bot_einstellung (schluessel, wert, von) VALUES ('Bots.Max', '$soll', 'Einrichtung Welle')
       ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)" >/dev/null
    echo "Bot-Welle: Bots.Max $ist → $soll"
  fi
  [ "${letzte:-0}" -gt "$jetzt" ] || { rm -f "$plan"; echo "Bot-Wellen: alle angekommen ($soll)"; }
}

wz_selbsttest_still() {  # nach Werkzustand mit Assistent: keine Admins, keine Welt, Website zeigt den Assistenten
  local fehler=0 x d
  ok()   { echo "    [ok] $*"; fortschritt "Selbsttest ok: $*"; }
  nein() { echo "    [!!] $*"; fortschritt "Selbsttest FEHLER: $*"; fehler=$((fehler + 1)); }
  x="$(q "SELECT IFNULL(GROUP_CONCAT(username),'') FROM acore_auth.account WHERE username NOT IN ('SOAPADMIN','AHBOT')")"
  [ -z "$x" ] && ok "Spielkonten: nur SOAPADMIN, AHBOT" || nein "weitere Spielkonten: $x"
  # die AH-Bot-Vorlagen (Konto AHBOT) bleiben absichtlich (vorbereiten, Punkt 2) – kein Fund (SW-783)
  x="$(q "SELECT COUNT(*) FROM acore_characters.characters c LEFT JOIN acore_auth.account a ON a.id = c.account WHERE IFNULL(a.username,'') <> 'AHBOT'")"
  d="$(q "SELECT COUNT(*) FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account WHERE a.username = 'AHBOT'")"
  [ "$x" = 0 ] && ok "keine Charaktere außer $d AH-Bot-Vorlage(n)" || nein "$x Charaktere (außer den AH-Bot-Vorlagen)"
  x="$(q "SELECT COUNT(*) FROM acore_cms.wp_users")"; [ "$x" = 0 ] && ok "keine Website-Nutzer" || nein "$x Website-Nutzer"
  for d in world auth; do laeuft "$d" && nein "Dienst $d läuft (Welt soll stillstehen)" || ok "Dienst $d aus"; done
  laeuft cms && ok "Dienst cms läuft" || nein "Dienst cms läuft nicht"
  [ -f "$ei_offen" ] && [ -s "$ei_dir/code" ] && ok "Assistent offen (Code auf dem Host)" || nein "Assistent nicht offen"
  register_pruefen >/dev/null && ok "Klassen-Register vollständig" || nein "Klassen-Register: Tabellen ohne Klasse"
  return "$fehler"
}

einrichtung_code() {
  [ -s "$ei_dir/code" ] || die "Kein Einrichtungsassistent offen."
  cat "$ei_dir/code"
}

einrichtung_abschliessen() {  # --code=<code> [--admin=<KONTO>] [--einstellungen=<datei>]
  local a code="" admin="" ziel phase nur_pool x einst=""
  ei_phase_neu=0; ei_website_url=""; ei_bots_zahl=""; ei_wellen_h=0; ei_einst=""
  for a in "$@"; do
    case "$a" in --code=*) code="${a#--code=}" ;; --admin=*) admin="${a#--admin=}" ;; --einstellungen=*) einst="${a#--einstellungen=}" ;;
      *) die "Unbekannte Option: $a" ;; esac
  done
  [ -s "$ei_dir/code" ] || die "Kein Einrichtungsassistent offen."
  [ -n "$code" ] && [ "$(ei_hash "$code")" = "$(ei_hash "$(cat "$ei_dir/code")")" ] || die "Einrichtungscode passt nicht – abgelehnt."
  ziel="$(ei_wert ziel)"; phase="$(ei_wert phase)"; nur_pool="$(ei_wert nur_pool)"
  admin="$(echo "$admin" | tr a-z A-Z)"
  [[ "$admin" =~ ^[A-Z0-9]{3,16}$ ]] || die "Admin-Konto fehlt oder ungültig: $admin"
  x="$(q "SELECT MAX(aa.gmlevel) FROM acore_auth.account a JOIN acore_auth.account_access aa ON aa.id=a.id WHERE a.username='$admin'")"
  [ "$x" = 3 ] || die "Spielkonto $admin fehlt oder ist kein GM 3 (der Assistent legt es vor dem Auftrag an)."
  x="$(q "SELECT COUNT(*) FROM acore_cms.wp_users WHERE user_login='$(echo "$admin" | tr A-Z a-z)'")"
  [ "$x" = 1 ] || die "Website-Nutzer $(echo "$admin" | tr A-Z a-z) fehlt."
  log "Einrichtung 1/3: Einstellungen prüfen und anwenden (Admin $admin)"
  einrichtung_pruefen "$einst"
  # alles geprüft, bevor sich etwas ändert – auch das Ziel des Nullpunkts (eroeffnen bräche sonst erst nach den Änderungen ab)
  [ ! -e "$ablage/$ziel" ] || die "Nullpunkt „$ziel“ gibt es schon – nichts wurde verändert. Erst: werkzeuge/sw-nullpunkt.sh loeschen $ziel"
  einrichtung_anwenden
  log "Einrichtung 2/3: Welt eröffnen"
  eroeffnen "--name=$ziel" $([ "$nur_pool" = 1 ] && echo --nur-pool) $([ "$ei_phase_neu" = 1 ] && echo --phase-neu)
  if [ -n "$ei_bots_zahl" ]; then
    python3 dienste/verwalter/einrichtung.py wellen --zahl "$ei_bots_zahl" --stunden "${ei_wellen_h:-0}" --start "$(date +%s)" > "$ablage/bots-wellen.tsv"
    log "Bots: $ei_bots_zahl, $([ "${ei_wellen_h:-0}" = 0 ] && echo 'alle sofort' || echo "in Wellen über $ei_wellen_h Stunden (werkzeuge/sw-nachtneustart.sh, jede Minute)")"
    bot_wellen || true
  fi
  # KI-Weiche übernimmt Kostengrenze/Schlüssel nur beim Neuerzeugen (nur wo sie läuft)
  if laeuft ki; then docker compose up -d --no-deps ki >/dev/null 2>&1 || warn "KI-Weiche nicht neu gestartet"; fi
  log "Einrichtung 3/3: Selbsttest"
  rm -f "$ei_offen" "$ablage/auftraege/einrichtung.zeitalter.json" "$ablage/auftraege/einrichtung.stand"; rm -rf "$ei_dir"
  docker compose exec -T cms wp --allow-root option delete sw_einrichtung_entwurf >/dev/null 2>&1 || true
  if [ -n "$ei_website_url" ] && [ "$ei_website_url" != "$(docker compose exec -T cms wp --allow-root option get home 2>/dev/null | tr -d '\r')" ]; then
    docker compose exec -T cms wp --allow-root option update home "$ei_website_url" >/dev/null \
      && docker compose exec -T cms wp --allow-root option update siteurl "$ei_website_url" >/dev/null \
      && log "Website-Adresse: $ei_website_url" || warn "Website-Adresse nicht umgestellt – von Hand: wp option update home/siteurl"
  fi
  if wz_selbsttest "$admin" "$(echo "$admin" | tr A-Z a-z)"; then log "Die Welt ist eröffnet – Tag 1 beginnt."
  else warn "Welt eröffnet, aber Selbsttest mit Fehlern (siehe oben)."; return 1; fi
}

case "${1:-}" in
  einrichtung-code) shift; einrichtung_code ;;
  einrichtung-abschliessen) shift; einrichtung_abschliessen "$@" ;;
  bot-wellen) shift; bot_wellen ;;
  werkzustand) shift; werkzustand "$@" ;;
  vorbereiten) shift; vorbereiten "$@" ;;
  karten)      shift; karten "$@" ;;
  pool)        shift; pool_einlagern ;;
  register)    shift; register_pruefen "$@" ;;
  stille)     shift; stille "$@" ;;
  komplett)    shift; komplett "$@" ;;
  *) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
