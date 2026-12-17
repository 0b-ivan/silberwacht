<?php
/*
 * Funktion „fragt_cain“ – Fragt Cain (Epic SW-599, Kern SW-601).
 * Deckard Cain beantwortet Fragen zu Spiel, Quests und Lore – nur aus dem Wissensindex (SW-600). Der Index ist eine
 * SQLite-Datei, gebaut von werkzeuge/sw_wissen_index.py (Pfad: Umgebung SW_WISSEN_DATEI, Vorgabe /srv/sw-wissen/sw_wissen.sqlite).
 *
 * Suche (SwWissen): wörtliche Übersetzung von Index.suche() aus werkzeuge/sw_wissen_index.py – die Regeln (Füllwörter, Endungen,
 *   Sperrlisten je Phase, Mischung) kommen aus der Index-Datei selbst (meta.regeln), damit beide Seiten gleich suchen.
 *   Prüfen: `wp sw-cain probe --nur-suche` muss dieselben Treffer zeigen wie `sw_wissen_index.py probe`.
 * Antwort (sw_cain_antwort): Funde zur Frage gleich mitgeben, dann darf das Modell weiter nachschlagen (suche/seite,
 *   höchstens SW_CAIN_RUNDEN Runden). Prüfung danach: Belege nur mit Verweisen, die in den Funden vorkamen; Lore-Wächter
 *   (features/_cain.php) und die Sperrliste der Phase auf Cains Text – bei Verstoß erst Wörter ersetzen, dann einmal neu schreiben
 *   lassen, sonst Notantwort mit den besten Funden. sw_cain_antwort() selbst schreibt nichts.
 * Spiel (SW-602): Fragen kommen über acore_characters.sw_cain_frage (lua_scripts/Wissensdatenbank/FragtCain.lua), Anstoß-Route
 *   /wp-json/sw-cain/v1/anstoss und WP-Cron arbeiten sie ab; dort auch Zwischenspeicher, Tagesbudget und Antwortpaket fürs Addon.
 *
 * WP-CLI (Probe ohne Spiel):
 *   wp sw-cain suche "Wo finde ich Hogger?" [--phase=1_19] [--fraktion=1]
 *   wp sw-cain frage "Wo finde ich Hogger?" [--phase=1_19] [--fraktion=1] [--genauer] [--modell=…] [--json] [--vorher="Frage|Antwort;;…"]
 *   wp sw-cain probe [--gold=DATEI] [--phase=1_19] [--nur-suche] [--nr=1,7,25] [--modell=…] [--weg=fest+werkzeuge|werkzeuge|fest]
 * Wege (SW_CAIN_WEG): „fest+werkzeuge“ (Vorgabe) = Standardfragen (wo / was droppt / woher / wer gibt / Dienst / Reise / Gebiet /
 *       wer ist) beantwortet sw_cain_fest() ohne KI aus den Almanach-Daten; alles andere die Werkzeug-Schleife (flash).
 *       „werkzeuge“ = immer KI, „fest“ = nur feste Antworten (zum Messen). Einmal-Antworten ohne Werkzeuge waren billiger, aber
 *       schwächer bei Umschreibungen – verworfen (Messung 08.12., Ticket SW-601).
 *   wp sw-cain arbeite [--max=10]    offene Fragen aus dem Spiel abarbeiten (sonst Anstoß-Route bzw. WP-Cron-Takt)
 * Die Phase kommt sonst aus der laufenden Welt (sw_erw_phase() bzw. Option), die Fraktion 0 heißt „beide“.
 */
defined('ABSPATH') || exit;

const SW_CAIN_RUNDEN = 4;            // Antwortrunden des Modells (jede darf Werkzeuge rufen)
const SW_CAIN_AUFRUFE = 6;           // Werkzeugaufrufe je Frage insgesamt
const SW_CAIN_FRIST = 40;            // Sekunden für die ganze Antwort (OpenRouter hing am 08.12. minutenlang – das Spiel wartet nicht)
const SW_CAIN_TEXT_MAX = 900;        // Zeichen in Cains Antwort
const SW_CAIN_SEITE_MAX = 3000;      // Zeichen einer nachgeschlagenen Seite
const SW_CAIN_AUSZUG = 280;          // Zeichen je Fund in Suchergebnissen
const SW_CAIN_MODELL = 'deepseek/deepseek-v4-flash';   // Messung 08.12.: 45/46 richtig, 33/33 Pflicht-Fakten bei 0,032 Cent je Frage
const SW_CAIN_ART = ['q' => 'Quest', 'i' => 'Gegenstand', 'n' => 'Gegner/Person', 'g' => 'Gebiet', 'm' => 'Instanz',
    'f' => 'Fraktion', 'r' => 'Questreihe', 'e' => 'Ereignis', 'k' => 'Chronik (Lore)', 'd' => 'Ort/Dienst',
    'w' => 'Reiseweg', 'a' => 'Wissensdatenbank', 'c' => 'Kapitel'];

function sw_cain_datei(): string {
    $v = getenv('SW_WISSEN_DATEI');
    return ($v !== false && $v !== '') ? $v : '/srv/sw-wissen/sw_wissen.sqlite';
}

// ---------------------------------------------------------------- Suche (wie werkzeuge/sw_wissen_index.py)

final class SwWissen {
    public array $meta = [];
    public array $phasen = [];
    private SQLite3 $db;
    private array $r;
    private array $stopp;
    private array $artikel;
    private array $idx;
    private array $sperrRx = [];

    public function __construct(string $datei) {
        if (!is_readable($datei)) throw new RuntimeException('Wissensindex fehlt: ' . $datei);
        $this->db = new SQLite3($datei, SQLITE3_OPEN_READONLY);
        $this->db->busyTimeout(2000);
        $res = $this->db->query('SELECT k, v FROM meta');
        while ($z = $res->fetchArray(SQLITE3_NUM)) $this->meta[$z[0]] = json_decode($z[1], true);
        if (empty($this->meta['regeln'])) throw new RuntimeException('Wissensindex ohne Regeln (zu alt?) – neu bauen');
        $this->r = $this->meta['regeln'];
        $this->phasen = $this->meta['phasen'];
        $this->idx = array_flip($this->phasen);
        $this->stopp = array_flip($this->r['stopp']);
        $this->artikel = array_flip($this->r['artikel']);
    }

    public function phase_index(string $phase): int {
        if (!isset($this->idx[$phase])) throw new InvalidArgumentException('Phase unbekannt: ' . $phase);
        return $this->idx[$phase];
    }

    // --- Wörter (stamm/woerter/namen_norm/titel_norm wie in Python; Längen in Zeichen)
    private function stamm(string $w): string {
        foreach ($this->r['endungen'] as $e) {
            if (mb_strlen($w) - strlen($e) >= 4 && str_ends_with($w, $e)) return mb_substr($w, 0, mb_strlen($w) - strlen($e));
        }
        return $w;
    }

    /** Spielerwort → Wort im Spiel (ork → orcs, ini → instanz …), aus dem Index (i18n/deDE/wissen_schreibweisen.tsv). */
    public function schreibweise(string $w): string {
        return $this->r['schreibweisen'][$w] ?? $w;
    }

    public function woerter(string $text): array {
        $text = str_replace(["'", '’'], '', mb_strtolower($text));
        preg_match_all('/[a-zäöüß0-9]+/u', $text, $m);
        $aus = [];
        foreach (array_map([$this, 'schreibweise'], $m[0]) as $w) {
            if (mb_strlen($w) >= 3 && !isset($this->stopp[$w])) $aus[] = $this->stamm($w);
        }
        return $aus;
    }

    public function namen_norm(string $t): string {
        $t = str_replace(["'", '’'], '', mb_strtolower($t));
        preg_match_all('/[a-zäöüß0-9]+/u', $t, $m);
        $w = array_map([$this, 'schreibweise'], $m[0]);
        while ($w && isset($this->artikel[$w[0]])) array_shift($w);
        return implode(' ', $w);
    }

    public static function titel_norm(string $t): string {
        $t = preg_replace('/[„“"«»]/u', '', str_replace('’', "'", mb_strtolower($t)));
        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    private static function lev(string $a, string $b, int $grenze): int {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        if (abs(count($a) - count($b)) > $grenze) return $grenze + 1;
        $vor = range(0, count($b));
        foreach ($a as $i => $ca) {
            $jetzt = [$i + 1];
            foreach ($b as $j => $cb) {
                $jetzt[] = min($vor[$j + 1] + 1, $jetzt[$j] + 1, $vor[$j] + ($ca !== $cb ? 1 : 0));
            }
            if (min($jetzt) > $grenze) return $grenze + 1;
            $vor = $jetzt;
        }
        return end($vor);
    }

    // --- Sperrliste (wie weltwissen.treffer: normal() + Wortanfang)
    private function normal(string $s): string {
        $s = strtr($s, ['Ä' => 'ä', 'Ö' => 'ö', 'Ü' => 'ü']);
        $s = strtolower($s);   // PHP 8.2+: nur ASCII, wie normal() in weltwissen.py
        $s = str_replace($this->r['apostrophe'], '', $s);
        return preg_replace('/\s+/u', ' ', $s);
    }

    /** Erster gesperrter Name, den der Text in Phase p nennt ('' = keiner). */
    public function gesperrt(string $text, int $p): string {
        $phase = $this->phasen[max($p, 1)];
        if (!isset($this->sperrRx[$phase])) {
            $karte = [];
            foreach ($this->r['sperr'][$phase] ?? [] as $n) {
                $k = $this->normal($n);
                if ($k !== '') $karte[$k] = $n;
            }
            uksort($karte, fn($a, $b) => strlen($b) <=> strlen($a));
            $rx = $karte ? '/(?<![0-9A-Za-z\x{00C0}-\x{017F}])(?:' . implode('|', array_map(fn($k) => preg_quote($k, '/'), array_keys($karte))) . ')/u' : '';
            $this->sperrRx[$phase] = [$rx, $karte];
        }
        [$rx, $karte] = $this->sperrRx[$phase];
        if ($rx === '' || !preg_match($rx, $this->normal($text), $m)) return '';
        return $karte[$m[0]] ?? $m[0];
    }

    /** Text für Phase p: Zeilen mit späterer Phase (Marke \x01<idx>\x01) fallen weg. */
    public static function sichtbar(string $text, int $p): string {
        $aus = [];
        foreach (explode("\n", $text) as $z) {
            if (preg_match('/^\x01(\d+)\x01/', $z, $m)) {
                if ((int) $m[1] > $p) continue;
                $z = substr($z, strlen($m[0]));
            }
            $aus[] = $z;
        }
        return implode("\n", $aus);
    }

    // --- Wege
    private function stichwort(string $frage, int $p, int $fraktion, int $n = 200): array {
        $w = array_values(array_unique($this->woerter($frage)));
        if (!$w) return [];
        $q = implode(' OR ', array_map(fn($x) => '"' . $x . '"', $w));
        $st = $this->db->prepare('SELECT stueck_fts.rowid, bm25(stueck_fts, 3.0, 3.0, 1.0) FROM stueck_fts JOIN stueck s ON s.id = stueck_fts.rowid '
            . 'WHERE stueck_fts MATCH :q AND s.kapitel_ab <= :p AND s.kapitel_bis >= :p AND s.fraktion IN (0, :f) ORDER BY 2, 1 LIMIT :n');
        $st->bindValue(':q', $q);
        $st->bindValue(':p', $p, SQLITE3_INTEGER);
        $st->bindValue(':f', $fraktion, SQLITE3_INTEGER);
        $st->bindValue(':n', $n, SQLITE3_INTEGER);
        $res = $st->execute();
        $aus = [];
        while ($z = $res->fetchArray(SQLITE3_NUM)) $aus[] = [(int) $z[0], (float) $z[1]];
        return $aus;
    }

    private function namen(string $frage, int $p, int $fraktion): array {
        $w = $this->namen_norm($frage) === '' ? [] : explode(' ', $this->namen_norm($frage));
        $kand = [];
        for ($n = min(5, count($w)); $n >= 1; $n--) {
            for ($s = 0; $s <= count($w) - $n; $s++) {
                $k = implode(' ', array_slice($w, $s, $n));
                if (!isset($kand[$k])) $kand[$k] = [$n, range($s, $s + $n - 1)];
            }
        }
        $kand = array_filter($kand, fn($v, $k) => mb_strlen($k) >= 4 && !isset($this->stopp[$k]), ARRAY_FILTER_USE_BOTH);
        $punkte = [];
        $getroffen = [];
        if ($kand) {
            $schl = array_keys($kand);
            $st = $this->db->prepare('SELECT schluessel, COUNT(*) FROM name WHERE schluessel IN (' . implode(',', array_fill(0, count($schl), '?')) . ') GROUP BY schluessel');
            foreach ($schl as $i => $k) $st->bindValue($i + 1, (string) $k);
            $res = $st->execute();
            while ($z = $res->fetchArray(SQLITE3_NUM)) {
                $k = (string) $z[0];
                foreach ($kand[$k][1] as $pos) $getroffen[$pos] = true;
                $this->punkte($punkte, $k, $kand[$k][0] / log(2 + (int) $z[1]), $p, $fraktion);
            }
        }
        foreach ($w as $s => $wort) {
            if (isset($getroffen[$s]) || mb_strlen($wort) < 5 || isset($this->stopp[$wort])) continue;
            $grenze = mb_strlen($wort) < 8 ? 1 : 2;
            $st = $this->db->prepare('SELECT schluessel FROM name_einzeln WHERE erster = :e AND laenge BETWEEN :a AND :b');
            $st->bindValue(':e', mb_substr($wort, 0, 1));
            $st->bindValue(':a', mb_strlen($wort) - $grenze, SQLITE3_INTEGER);
            $st->bindValue(':b', mb_strlen($wort) + $grenze, SQLITE3_INTEGER);
            $res = $st->execute();
            $treffer = [];
            while ($z = $res->fetchArray(SQLITE3_NUM)) {
                $k = (string) $z[0];
                if ($k !== $wort && self::lev($wort, $k, $grenze) <= $grenze) $treffer[] = $k;
            }
            foreach ($treffer as $k) {
                $zahl = (int) $this->db->querySingle('SELECT COUNT(*) FROM name WHERE schluessel = ' . "'" . SQLite3::escapeString($k) . "'");
                $this->punkte($punkte, $k, 0.5 / log(2 + $zahl), $p, $fraktion);
            }
        }
        $liste = [];
        foreach ($punkte as $i => $v) $liste[] = [$i, $v];
        usort($liste, fn($a, $b) => [-$a[1], $a[0]] <=> [-$b[1], $b[0]]);
        return $liste;
    }

    private function punkte(array &$punkte, string $schluessel, float $gewicht, int $p, int $fraktion): void {
        $st = $this->db->prepare('SELECT n.stueck FROM name n JOIN stueck s ON s.id = n.stueck WHERE n.schluessel = :k '
            . 'AND s.kapitel_ab <= :p AND s.kapitel_bis >= :p AND s.fraktion IN (0, :f)');
        $st->bindValue(':k', $schluessel);
        $st->bindValue(':p', $p, SQLITE3_INTEGER);
        $st->bindValue(':f', $fraktion, SQLITE3_INTEGER);
        $res = $st->execute();
        while ($z = $res->fetchArray(SQLITE3_NUM)) {
            $i = (int) $z[0];
            $punkte[$i] = max($punkte[$i] ?? 0.0, $gewicht);
        }
    }

    private function mischen(array $kand, int $n): array {
        $gruppe = fn($k) => $this->r['gruppe'][$k['quelle']] ?? $k['quelle'];
        $aus = array_slice($kand, 0, min($n, (int) $this->r['mischen_fest']));
        $da = [];
        foreach ($aus as $k) $da[$gruppe($k)] = true;
        foreach (array_slice($kand, (int) $this->r['mischen_fest']) as $k) {
            $g = $gruppe($k);
            if (!isset($da[$g]) && count($aus) < $n) {
                $aus[] = $k;
                $da[$g] = true;
            }
        }
        $ids = array_column($aus, 'id');
        foreach ($kand as $k) {
            if (count($aus) >= $n) break;
            if (!in_array($k['id'], $ids, true)) {
                $aus[] = $k;
                $ids[] = $k['id'];
            }
        }
        usort($aus, fn($a, $b) => [-$a['wert'], $a['id']] <=> [-$b['wert'], $b['id']]);
        return $aus;
    }

    /** ['gesperrt' => Name] oder ['treffer' => [[id, quelle, typ, ref, titel, text, kapitel_ab, wert], …]] */
    public function suche(string $frage, string $phase, int $fraktion = 0, int $n = 8): array {
        $p = $this->phase_index($phase);
        $name = $this->gesperrt($frage, $p);
        if ($name !== '') return ['gesperrt' => $name];
        $s = [];
        foreach ([$this->stichwort($frage, $p, $fraktion), $this->namen($frage, $p, $fraktion)] as $liste) {
            foreach (array_slice($liste, 0, 200) as $rang => [$i, $_]) {
                $s[$i] = ($s[$i] ?? 0.0) + 1 / ($this->r['rrf_k'] + $rang + 1);
            }
        }
        $liste = [];
        foreach ($s as $i => $v) $liste[] = [$i, $v];
        usort($liste, fn($a, $b) => [-$a[1], $a[0]] <=> [-$b[1], $b[0]]);
        $kand = [];
        $gesehen = [];
        $st = $this->db->prepare('SELECT id, quelle, typ, ref, titel, text, kapitel_ab FROM stueck WHERE id = :i');
        foreach ($liste as [$i, $wert]) {
            $st->bindValue(':i', $i, SQLITE3_INTEGER);
            $z = $st->execute()->fetchArray(SQLITE3_NUM);
            $st->reset();
            $t = self::titel_norm($z[4]);
            if (isset($gesehen[$t])) continue;
            $gesehen[$t] = true;
            $kand[] = ['id' => (int) $z[0], 'quelle' => $z[1], 'typ' => $z[2], 'ref' => $z[3], 'titel' => $z[4],
                'text' => self::sichtbar($z[5], $p), 'kapitel_ab' => $this->phasen[(int) $z[6]], 'wert' => $wert];
            if (count($kand) >= (int) $this->r['mischen_aus']) break;
        }
        return ['treffer' => $this->mischen($kand, $n)];
    }

    public function ist_stopp(string $wort): bool {
        return isset($this->stopp[$wort]);
    }

    /** Sichtbare Stücke zu einem Namensschlüssel. */
    private function stuecke_zu(string $k, int $p, int $fraktion): array {
        $st = $this->db->prepare('SELECT s.id, s.typ, s.ref, s.titel, s.zone, s.stufe, s.text FROM name n JOIN stueck s ON s.id = n.stueck '
            . 'WHERE n.schluessel = :k AND s.kapitel_ab <= :p AND s.kapitel_bis >= :p AND s.fraktion IN (0, :f) ORDER BY s.id');
        $st->bindValue(':k', $k);
        $st->bindValue(':p', $p, SQLITE3_INTEGER);
        $st->bindValue(':f', $fraktion, SQLITE3_INTEGER);
        $res = $st->execute();
        $aus = [];
        while ($z = $res->fetchArray(SQLITE3_ASSOC)) {
            $z['text'] = self::sichtbar((string) $z['text'], $p);
            $aus[] = $z;
        }
        return $aus;
    }

    /**
     * Namen in einer Frage (feste Antworten): Wortgruppen exakt, längste zuerst, ohne Überlappung. Ist nichts exakt, darf ein
     * einzelnes Wort (ab 5 Zeichen) Anfang eines Namens sein („taragaman“) oder einen Tippfehler haben („hoger“) – nur eindeutig.
     * → [['schluessel', 'pos' => [Wortpositionen in namen_norm()], 'art' => exakt|anfang|tippfehler, 'stuecke' => [[id, typ, ref, titel, zone, stufe, text]]]]
     */
    public function ziele(string $frage, string $phase, int $fraktion): array {
        $p = $this->phase_index($phase);
        $norm = $this->namen_norm($frage);
        $w = $norm === '' ? [] : explode(' ', $norm);
        $frei = array_fill(0, count($w), true);
        $aus = [];
        for ($n = min(6, count($w)); $n >= 1; $n--) {
            for ($s = 0; $s <= count($w) - $n; $s++) {
                $pos = range($s, $s + $n - 1);
                if (array_filter($pos, fn($i) => !$frei[$i])) continue;
                $k = implode(' ', array_slice($w, $s, $n));
                if (mb_strlen($k) < 4 || isset($this->stopp[$k])) continue;
                $st = $this->stuecke_zu($k, $p, $fraktion);
                if (!$st) continue;
                foreach ($pos as $i) $frei[$i] = false;
                $aus[] = ['schluessel' => $k, 'pos' => $pos, 'art' => 'exakt', 'stuecke' => $st];
            }
        }
        if ($aus) return $aus;
        foreach ($w as $s => $wort) {
            if (mb_strlen($wort) < 5 || isset($this->stopp[$wort])) continue;
            $kand = [];
            $st = $this->db->prepare("SELECT DISTINCT schluessel FROM name WHERE schluessel LIKE :k ESCAPE '!' LIMIT 4");
            $st->bindValue(':k', str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $wort) . ' %');
            $res = $st->execute();
            while ($z = $res->fetchArray(SQLITE3_NUM)) $kand[(string) $z[0]] = 'anfang';
            if (!$kand) {
                $grenze = mb_strlen($wort) < 8 ? 1 : 2;
                $st = $this->db->prepare('SELECT schluessel FROM name_einzeln WHERE erster = :e AND laenge BETWEEN :a AND :b');
                $st->bindValue(':e', mb_substr($wort, 0, 1));
                $st->bindValue(':a', mb_strlen($wort) - $grenze, SQLITE3_INTEGER);
                $st->bindValue(':b', mb_strlen($wort) + $grenze, SQLITE3_INTEGER);
                $res = $st->execute();
                while ($z = $res->fetchArray(SQLITE3_NUM)) {
                    if ((string) $z[0] !== $wort && self::lev($wort, (string) $z[0], $grenze) <= $grenze) $kand[(string) $z[0]] = 'tippfehler';
                }
            }
            $sichtbar = [];
            foreach ($kand as $k => $art) if ($st2 = $this->stuecke_zu((string) $k, $p, $fraktion)) $sichtbar[$k] = [$art, $st2];
            if (count($sichtbar) === 1) {
                $k = array_key_first($sichtbar);
                $aus[] = ['schluessel' => (string) $k, 'pos' => [$s], 'art' => $sichtbar[$k][0], 'stuecke' => $sichtbar[$k][1]];
            }
        }
        return count($aus) === 1 ? $aus : [];
    }

    /** Lesende Abfrage (feste Antworten: Dienste, Reisewege, Gebietsnamen). Werte als :name => Wert. */
    public function abfrage(string $sql, array $werte = []): array {
        $st = $this->db->prepare($sql);
        foreach ($werte as $k => $v) $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        $res = $st->execute();
        $aus = [];
        while ($z = $res->fetchArray(SQLITE3_ASSOC)) $aus[] = $z;
        return $aus;
    }

    /** Ein Stück nach Verweis „typ:ref“ – nur, wenn es in Phase/Fraktion sichtbar ist. */
    public function seite(string $verweis, string $phase, int $fraktion = 0): ?array {
        $p = $this->phase_index($phase);
        [$typ, $ref] = array_pad(explode(':', $verweis, 2), 2, '');
        $st = $this->db->prepare('SELECT id, quelle, typ, ref, titel, text FROM stueck WHERE typ = :t AND ref = :r '
            . 'AND kapitel_ab <= :p AND kapitel_bis >= :p AND fraktion IN (0, :f) ORDER BY id LIMIT 1');
        $st->bindValue(':t', $typ);
        $st->bindValue(':r', $ref);
        $st->bindValue(':p', $p, SQLITE3_INTEGER);
        $st->bindValue(':f', $fraktion, SQLITE3_INTEGER);
        $z = $st->execute()->fetchArray(SQLITE3_NUM);
        if (!$z) return null;
        return ['id' => (int) $z[0], 'quelle' => $z[1], 'typ' => $z[2], 'ref' => $z[3], 'titel' => $z[4], 'text' => self::sichtbar($z[5], $p)];
    }
}

function sw_cain_wissen(): SwWissen {
    static $w = null;
    return $w ??= new SwWissen(sw_cain_datei());
}

// ---------------------------------------------------------------- Cain antwortet

function sw_cain_kurz(string $t, int $n): string {
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t) <= $n ? $t : rtrim(mb_substr($t, 0, $n)) . ' …';
}

/** Funde fürs Modell: Verweis, Art, Titel, Auszug. */
function sw_cain_funde(array $treffer): array {
    return array_map(fn($t) => ['verweis' => $t['typ'] . ':' . $t['ref'], 'art' => SW_CAIN_ART[$t['typ']] ?? $t['typ'],
        'titel' => $t['titel'], 'auszug' => sw_cain_kurz(preg_replace('/^#\s*/mu', '', $t['text']), SW_CAIN_AUSZUG)], $treffer);
}

function sw_cain_kapitel(string $phase): string {
    $titel = (string) (sw_cain_wissen()->meta['kapitel'][$phase] ?? '');   // aus Kapitel.lua, beim Bauen in den Index geschrieben
    return $titel !== '' ? "„{$titel}“" : $phase;
}

function sw_cain_system(string $phase, int $fraktion, bool $genauer): string {
    $wer = [1 => 'der Allianz', 2 => 'der Horde'][$fraktion] ?? 'unbekannter Herkunft';
    $modus = $genauer
        ? 'Der Abenteurer will es GENAU wissen: nenne alles, was deine Bücher hergeben – Ort mit Koordinaten, Dropchance, Weg, Auftraggeber.'
        : 'Gib zuerst nur einen HINWEIS: die Richtung (Gebiet, Gegner oder Auftraggeber). Keine Koordinaten, keine Dropchancen, keine '
          . 'Schritt-für-Schritt-Lösung. Gibt es mehr zu sagen, setze "genauer_moeglich" auf true. Fragen zur Geschichte beantwortest du ganz.';
    $wissen = "WISSEN: Du weißt NUR, was in deinen Büchern steht – das sind die Funde unten und was du mit den Werkzeugen suche/seite "
        . "nachschlägst. Passen die Funde nicht, schlag mit anderen Worten nach (Namen, Gegenstand, Ort; kurz, 1–3 Wörter). ";
    return 'Du bist Deckard Cain, der letzte der Horadrim aus Sanktuario. Chromie hat dich nach Azeroth geholt; im Auftrag Nozdormus '
        . 'führst du in den Höhlen der Zeit die Chronik. Ein Abenteurer ' . $wer . ' stellt dir eine Frage.' . "\n\n"
        . "STIMME: Deutsch, Anrede Ihr/Euch, ruhig, gütig, ein wenig umständlich – aber knapp: 2 bis 5 Sätze. Höchstens einmal ein "
        . "„Bleibt eine Weile und hört zu“, und nur wenn es passt. Komm gleich zur Sache – keine Vorreden wie „In meinen Büchern steht“, "
        . "„Ich habe aufgeschrieben“ oder „Meine Chronik vermerkt“.\n\n"
        . $wissen . "Erfinde nichts: keine Orte, Namen, Zahlen, Koordinaten oder Dropchancen, die dort nicht stehen. Findest du nichts, "
        . "sag ehrlich, dass deine Bücher dazu schweigen – und schicke ihn nicht zu anderen Büchern oder Orten, um dort nachzusehen.\n\n"
        . 'ZEIT: Die Chronik steht beim Kapitel ' . sw_cain_kapitel($phase) . '. Was deine Bücher nicht zeigen, liegt in der Zukunft; '
        . "davon kennst du nur das Flüstern der Bronzedrachen – nenne keine Einzelheiten.\n\n"
        . "WORTE: Für dich gibt es keine Technik. Sag nie: Bot, Server, KI, Website, Spieler (sag Held oder Abenteurer), Level (sag Stufe), "
        . "Realm, Patch, Update, Addon, Client, Konto, online, NPC, GM, Admin, Bug. Sag statt GM oder Admin „die Hüter der Welt“, statt Bot "
        . "„Gefährte“ oder „Bewohner“, statt Bug „ein Riss in der Welt“. Fragt jemand nach solchen Dingen, nach Fehlern oder seinem "
        . "Zugang, rate ihm freundlich, es aufzuschreiben (über „Fehler melden“ im Hilfe-Fenster), und lege passende Bücher der "
        . "Wissensdatenbank als Beleg bei – darin darf Technisches stehen, in deinen Sätzen nicht. Nenne keine Namen anderer Abenteurer.\n\n"
        . 'MODUS: ' . $modus . "\n\n"
        . 'ANTWORT: NUR ein JSON-Objekt, ohne Text davor oder danach: {"text": "deine Antwort", "belege": ["verweis", …] '
        . '(höchstens 4 Verweise aus den Funden, die deine Antwort stützen), "genauer_moeglich": true/false, "fand_nichts": true/false}';
}

function sw_cain_werkzeuge(): array {
    return [
        ['type' => 'function', 'function' => ['name' => 'suche',
            'description' => 'Durchsucht deine Bücher (Almanach mit Quests, Gegenständen, Gegnern, Gebieten; Chronik/Lore; Wissensdatenbank) nach Stichworten oder Namen. Liefert Verweise mit kurzem Auszug.',
            'parameters' => ['type' => 'object', 'properties' => ['anfrage' => ['type' => 'string', 'description' => 'kurze Suchbegriffe, z. B. „Kreissäge“ oder „Thrall Durnholde“']], 'required' => ['anfrage']]]],
        ['type' => 'function', 'function' => ['name' => 'seite',
            'description' => 'Schlägt eine Seite vollständig nach (Fundorte, Beute mit Chancen, Auftraggeber, Koordinaten, Geschichte).',
            'parameters' => ['type' => 'object', 'properties' => ['verweis' => ['type' => 'string', 'description' => 'Verweis aus einem Fund, z. B. „n:448“ oder „q:176“']], 'required' => ['verweis']]]],
    ];
}

function sw_cain_ki(array $body, float $timeout = 30) {
    $basis = function_exists('sw_or_basis') ? sw_or_basis() : rtrim((getenv('SW_OPENROUTER_BASE') ?: 'https://openrouter.ai/api/v1'), '/');
    $key = (string) getenv('OPENROUTER_API_KEY');
    if (($eigen = (string) getenv('SW_CAIN_OPENROUTER_KEY')) !== '') {
        // Staging: die Weiche zeigt dort auf das lokale Ollama, dessen Modell keine Werkzeuge kann – Cain geht direkt an OpenRouter
        $basis = 'https://openrouter.ai/api/v1';
        $key = $eigen;
    }
    if ($key === '') return new WP_Error('sw_cain_key', 'OPENROUTER_API_KEY fehlt im CMS-Container.');
    $r = wp_remote_post($basis . '/chat/completions', ['timeout' => $timeout, 'connect_timeout' => min(5, $timeout),
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json',
            'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Fragt Cain'],
        'body' => wp_json_encode($body)]);
    if (is_wp_error($r)) return $r;
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if (wp_remote_retrieve_response_code($r) !== 200 || !is_array($j)) {
        return new WP_Error('sw_cain_api', 'KI: HTTP ' . wp_remote_retrieve_response_code($r) . ' ' . mb_substr(wp_remote_retrieve_body($r), 0, 200));
    }
    return $j;
}

/** JSON aus der Antwort des Modells (auch mit ```json …``` oder Text davor). */
function sw_cain_json(string $txt): ?array {
    $txt = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($txt)));
    $j = json_decode($txt, true);
    if (is_array($j)) return $j;
    if (preg_match('/\{.*\}/su', $txt, $m)) {
        $j = json_decode($m[0], true);
        if (is_array($j)) return $j;
    }
    return null;
}

// ---------------------------------------------------------------- Antwort: gemeinsame Teile

function sw_cain_leer(string $modell, string $weg): array {
    return ['text' => '', 'belege' => [], 'datenblatt' => [], 'genauer_moeglich' => false, 'fand_nichts' => false, 'gesperrt' => '',
        'werkzeuge' => [], 'runden' => 0, 'token_ein' => 0, 'token_aus' => 0, 'token_cache' => 0, 'kosten' => 0.0, 'ms' => 0,
        'modell' => $modell, 'weg' => $weg, 'anbieter' => [], 'verstoesse' => [], 'ersetzt' => [], 'ausweich' => false];
}

/** Ein KI-Aufruf mit Frist; Token, Kosten und Anbieter landen in $aus. → Nachricht oder null */
function sw_cain_rufen(array $nachrichten, string $modell, int $max, array &$aus, float $frist, ?array $tools = null, string $wahl = 'auto'): ?array {
    $rest = $frist - microtime(true);
    if ($rest < 4) {
        $aus['fehler'] = 'Frist von ' . SW_CAIN_FRIST . ' s erreicht';
        return null;
    }
    $body = ['model' => $modell, 'temperature' => 0.4, 'max_tokens' => $max, 'reasoning' => ['enabled' => false], 'messages' => $nachrichten];
    if ($tools !== null) {
        $body['tools'] = $tools;
        $body['tool_choice'] = $wahl;
    }
    $j = sw_cain_ki($body, min(30.0, $rest));
    $aus['runden']++;
    if (is_wp_error($j)) {
        $aus['fehler'] = $j->get_error_message();
        return null;
    }
    $u = $j['usage'] ?? [];
    $aus['token_ein'] += (int) ($u['prompt_tokens'] ?? 0);
    $aus['token_aus'] += (int) ($u['completion_tokens'] ?? 0);
    $aus['token_cache'] += (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
    $aus['kosten'] += (float) ($u['cost'] ?? 0);
    if (!empty($j['provider'])) $aus['anbieter'][] = (string) $j['provider'];
    return $j['choices'][0]['message'] ?? [];
}

/** Frage nennt Späteres: fester Satz, kein Modell. */
function sw_cain_gesperrt(array $aus, string $name): array {
    $aus['gesperrt'] = $name;
    $aus['fand_nichts'] = true;
    $aus['text'] = 'Davon flüstern bislang nur die Bronzedrachen, und was sie flüstern, darf ich noch nicht aufschreiben. '
        . 'Wenn seine Zeit gekommen ist, wird es in meinen Büchern stehen – bis dahin, mein Freund, gibt es in dieser Welt genug zu entdecken.';
    return $aus;
}

/**
 * Wortsperre ohne KI reparieren: häufige Technikwörter durch Cains Wörter ersetzen (Bot → Begleiter, GM → Hüter der Welt …).
 * Spart die Nachbesser-Runde, die den ganzen Verlauf noch einmal schickt. Gibt es keinen Ersatz (Server, Addon …), bleibt der Text.
 */
const SW_CAIN_ERSATZ = [
    ['/(?<![\p{L}\p{N}])(den|mit|von|zu|bei|aus|unter|allen|vielen|anderen|deinen|euren|Euren) bots(?![\p{L}\p{N}])/iu', '$1 Begleitern'],
    ['/(?<![\p{L}\p{N}])bots?(?![\p{L}\p{N}])/iu', 'Begleiter'],
    ['/(?<![\p{L}\p{N}])spieler(?=(?:innen|in|n|s)?(?![\p{L}\p{N}]))/iu', 'Abenteurer'],
    ['/(?<![\p{L}\p{N}])(?:gms?|admins?)(?![\p{L}\p{N}])/iu', 'Hüter der Welt'],
    ['/(?<![\p{L}\p{N}])npcs?(?![\p{L}\p{N}])/iu', 'Bewohner'],
    ['/(?<![\p{L}\p{N}])bugs(?![\p{L}\p{N}])/iu', 'Risse in der Welt'],
    ['/(?<![\p{L}\p{N}])bug(?![\p{L}\p{N}])/iu', 'Riss in der Welt'],
    ['/(?<![\p{L}\p{N}])level(?=\s*\d)/iu', 'Stufe'],
];

function sw_cain_ersetzen(string $text): string {
    return preg_replace(array_column(SW_CAIN_ERSATZ, 0), array_column(SW_CAIN_ERSATZ, 1), $text);
}

function sw_cain_verstoesse(string $text, SwWissen $w, int $p): array {
    if ($text === '') return ['keine Antwort'];
    return array_merge(function_exists('sw_cain_lore_verstoesse') ? sw_cain_lore_verstoesse($text) : [],
        ($g = $w->gesperrt($text, $p)) !== '' ? ['später: ' . $g] : [],
        mb_strlen($text) > SW_CAIN_TEXT_MAX ? ['zu lang'] : []);
}

/** JSON lesen (sonst Klartext als Notlösung), Wortsperre (erst ersetzen), Sperrliste, Länge – höchstens einmal per KI nachbessern. */
function sw_cain_pruefen(?string $inhalt, array &$nachrichten, string $modell, array &$aus, float $frist, SwWissen $w, int $p, ?array $tools): ?array {
    for ($versuch = 0; $inhalt !== null && $versuch < 2; $versuch++) {
        $ergebnis = sw_cain_json($inhalt);
        if (!$ergebnis && trim($inhalt) !== '' && !str_contains($inhalt, '{')) $ergebnis = ['text' => trim($inhalt)];
        $text = is_array($ergebnis) ? trim((string) ($ergebnis['text'] ?? '')) : '';
        $verstoesse = sw_cain_verstoesse($text, $w, $p);
        if (!$verstoesse) return $ergebnis;
        if ($text !== '' && !array_filter($verstoesse, fn($v) => str_starts_with($v, 'später') || $v === 'zu lang')) {
            $neu = sw_cain_ersetzen($text);
            if ($neu !== $text && !sw_cain_verstoesse($neu, $w, $p)) {
                $aus['ersetzt'] = array_merge($aus['ersetzt'], $verstoesse);
                $ergebnis['text'] = $neu;
                return $ergebnis;
            }
        }
        $aus['verstoesse'] = array_merge($aus['verstoesse'], $verstoesse);
        if ($versuch === 1) break;
        $nachrichten[] = ['role' => 'assistant', 'content' => $inhalt];
        $nachrichten[] = ['role' => 'user', 'content' => 'Schreib deine Antwort neu – sie verstößt gegen deine Regeln: ' . implode(', ', $verstoesse)
            . '. Dieselben Fakten, ohne diese Worte, höchstens 5 Sätze. Nur das JSON-Objekt.'];
        $msg = sw_cain_rufen($nachrichten, $modell, 450, $aus, $frist, $tools, 'none');
        $inhalt = $msg === null ? null : (string) ($msg['content'] ?? '');
    }
    return null;
}

/** Ergebnis übernehmen (Belege nur aus $gesehen) – oder Notantwort mit den besten Funden. */
function sw_cain_abschluss(array $aus, ?array $ergebnis, array $gesehen, array $funde, bool $genauer): array {
    if (!is_array($ergebnis) || trim((string) ($ergebnis['text'] ?? '')) === '') {
        // ohne Modell (Ausfall, Frist, Regelverstoß) zeigt Cain wenigstens die besten Funde seiner Bücher
        $aus['ausweich'] = true;
        foreach (array_slice($funde, 0, 3) as $f) $aus['belege'][] = ['verweis' => $f['verweis'], 'titel' => $f['titel'], 'art' => $f['art']];
        $aus['fand_nichts'] = !$aus['belege'];
        $aus['text'] = $aus['belege']
            ? 'Verzeiht, meine Feder will heute nicht recht, und die Worte fließen mir nicht. Doch schlagt selbst nach – diese Seiten meiner Bücher sprechen von dem, was Ihr sucht.'
            : 'Verzeiht, meine Augen sind müde, und die Seiten verschwimmen mir. Fragt mich ein andermal, mein Freund.';
        return $aus;
    }
    $aus['text'] = trim((string) $ergebnis['text']);
    foreach (array_slice(array_values(array_unique(array_map('strval', (array) ($ergebnis['belege'] ?? [])))), 0, 4) as $v) {
        if (isset($gesehen[$v])) $aus['belege'][] = ['verweis' => $v, 'titel' => $gesehen[$v][0], 'art' => $gesehen[$v][1]];
    }
    $aus['genauer_moeglich'] = !$genauer && !empty($ergebnis['genauer_moeglich']);
    $aus['fand_nichts'] = !empty($ergebnis['fand_nichts']);
    return $aus;
}

// ---------------------------------------------------------------- Seiten lesen: Abschnitte und Datenblatt („Genauer“)

/** Seite in Abschnitte: ['Überblick' => [Zeilen ohne „- “], …]; '' = Text vor der ersten Überschrift. Lizenzzeilen fallen weg. */
function sw_cain_abschnitte(string $text): array {
    $a = ['' => []];
    $k = '';
    foreach (explode("\n", $text) as $z) {
        $t = trim($z);
        if (preg_match('/^#\s*(.+)$/u', $t, $m)) {
            $k = trim($m[1]);
            $a[$k] = $a[$k] ?? [];
            continue;
        }
        if ($t === '' || str_starts_with($t, '> ') || str_contains($t, 'Maus über den Link')) continue;
        $a[$k][] = preg_replace('/^-\s*/u', '', $t);
    }
    return $a;
}

/** Hinweis-Modus: Koordinaten und Chancen aus einer Zeile nehmen. */
function sw_cain_ohne_zahlen(string $z): string {
    $z = preg_replace('/\s*\d{1,3},\d \/ \d{1,3},\d(?:\s*(?:und|,)\s*\d{1,3},\d \/ \d{1,3},\d)*/u', '', $z);
    $z = preg_replace('/\s*\(\+\d+ weitere Orte?\)/u', '', $z);
    $z = preg_replace('/\s*–\s*(?:\d+(?:,\d+)?\s*%|immer)(?=\s|$)/u', '', $z);
    return trim(preg_replace('/\s{2,}/u', ' ', $z));
}

/** Datenblatt zu einem Verweis: die Zeilen, die „Genauer“ zeigt (Fundorte, Beute, Herkunft, Annahme/Abgabe …), ohne KI. */
function sw_cain_datenblatt(SwWissen $w, string $verweis, string $phase, int $fraktion): array {
    $s = $w->seite($verweis, $phase, $fraktion);
    if (!$s) return [];
    $teile = ['n' => ['Fundorte' => 4, 'Beute' => 6], 'i' => ['Woher?' => 5], 'q' => ['Überblick' => 2, 'Annahme' => 2, 'Abgabe' => 2, 'Ziele' => 4],
        'g' => ['Überblick' => 3], 'm' => ['Überblick' => 3]][$s['typ']] ?? null;
    if ($s['typ'] === 'd') {   // Dienst: die Karte, dazu Fundorte der Person
        $aus = [['Ort', trim($s['text'])]];
        $n = $w->seite('n:' . $s['ref'], $phase, $fraktion);
        foreach (array_slice(sw_cain_abschnitte($n['text'] ?? '')['Fundorte'] ?? [], 0, 2) as $z) $aus[] = ['Fundorte', $z];
        return $aus;
    }
    if ($s['typ'] === 'w') return [['Reiseweg', trim($s['text'])]];
    if (!$teile) return [];
    $a = sw_cain_abschnitte($s['text']);
    $aus = [];
    foreach ($teile as $k => $n) foreach (array_slice($a[$k] ?? [], 0, $n) as $z) $aus[] = [rtrim($k, '?'), $z];
    return $aus;
}

// ---------------------------------------------------------------- Feste Antworten (ohne KI)
// Standardfragen erkennt ein Muster, das Ziel der Namen-Weg; die Antwort kommt aus den Abschnitten der Almanach-Seite, in Cains
// Stimme mit festen Satzbaukästen. Nur wenn die Frage außer Absicht und Ziel nichts enthält (sonst ist sie mehr als eine
// Nachschlagefrage), das Ziel eindeutig ist und Wortsperre/Sperrliste nichts finden – sonst antwortet die KI.

/** Wörter, die neben Absicht und Ziel in einer Standardfrage stehen dürfen (klein, wie namen_norm). */
const SW_CAIN_FUELL = ['wo', 'wohin', 'woher', 'wer', 'was', 'wie', 'welche', 'welcher', 'welches', 'welchem', 'ist', 'sind', 'war', 'waren',
    'gibt', 'vergibt', 'droppt', 'droppen', 'dropt', 'drop', 'lässt', 'lasst', 'fallen', 'beute', 'loot', 'lootet', 'hinterlässt', 'bekomme', 'bekommt',
    'kriege', 'kriegt', 'erhalte', 'kaufen', 'kaufe', 'verkauft', 'besorge', 'quest', 'auftrag', 'annehmen', 'abgeben', 'gebe', 'nehme', 'finde',
    'finden', 'findet', 'steht', 'stehen', 'lebt', 'wohnt', 'liegt', 'treffe', 'eigentlich', 'genau', 'denn', 'bitte', 'hier', 'mal', 'nochmal',
    'man', 'kann', 'könnte', 'ich', 'mir', 'mich', 'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'für',
    'von', 'nach', 'zu', 'zum', 'zur', 'in', 'im', 'am', 'an', 'auf', 'bei', 'aus', 'gebiet', 'zone', 'stufe', 'level', 'ab', 'und', 'es', 'so',
    'dieser', 'diese', 'dieses', 'jener', 'heißt', 'genannt', 'drin', 'dort', 'da'];

const SW_CAIN_DIENSTE = [   // Muster in der Frage → Rolle in der Dienstkarte („Name, Rolle, ist in Ort (Gebiet) zu finden.“)
    '/greifen|flugmeister|windreiter|fledermaus|hippogryph|flugpunkt|flugroute|wegfliegen/u' => 'Flugmeister',
    '/gasthaus|gastwirt|taverne|wirtshaus|übernacht|ruhestein/u' => 'Gastwirt',
    '/(?<![\p{L}])bank(?![\p{L}])|bankier|schließfach/u' => 'Bankier',
    '/(?<![\p{L}])pferd|reittier/u' => 'züchter',
];

function sw_cain_variante(string $frage, array $saetze): string {
    return $saetze[crc32(mb_strtolower($frage)) % count($saetze)];
}

/** Die ersten n Sätze eines Abschnitts. */
function sw_cain_saetze(array $zeilen, int $n): string {
    $t = trim(implode(' ', array_filter($zeilen, fn($z) => !preg_match('/^[\p{L} ]+:/u', $z) || mb_strlen($z) > 80)));
    if ($t === '') return '';
    preg_match_all('/[^.!?]+[.!?]+(?:\s|$)/u', $t . ' ', $m);
    return trim(implode('', array_slice($m[0] ?: [$t], 0, $n)));
}

/** Großgeschriebene Wörter der Frage (Ortsnamen für Dienste/Reisen), ohne das erste Wort und ohne Verkehrsmittel. */
function sw_cain_orte(string $frage): array {
    preg_match_all("/(?<![\\p{L}'’])\\p{Lu}[\\p{L}'’-]+(?:\\s+(?:von|des|der)\\s+\\p{Lu}[\\p{L}'’-]+)?/u", $frage, $m, PREG_OFFSET_CAPTURE);
    $aus = [];
    foreach ($m[0] as [$wort, $pos]) {
        if ($pos === 0 || preg_match('/^(Zeppelin|Schiff|Boot|Tiefenbahn|Fähre|Greifen|Gasthaus|Bank|Pferd|Quest|Auftrag|Ich|Euch|Ihr)$/u', $wort)) continue;
        $aus[] = $wort;
    }
    return $aus;
}

function sw_cain_fest_ergebnis(SwWissen $w, int $p, string $text, array $belege, bool $kuerzer, array $datenblatt = []): ?array {
    $verstoesse = sw_cain_verstoesse($text, $w, $p);
    if ($verstoesse) {
        $neu = sw_cain_ersetzen($text);
        if ($neu === $text || sw_cain_verstoesse($neu, $w, $p)) return null;
        $text = $neu;
    }
    $aus = sw_cain_leer('–', 'fest');
    $aus['text'] = $text;
    $aus['belege'] = $belege;
    $aus['datenblatt'] = $datenblatt;
    $aus['genauer_moeglich'] = $kuerzer;
    return $aus;
}

function sw_cain_fest(string $frage, string $phase, int $fraktion, bool $genauer, int $zone = 0): ?array {
    $w = sw_cain_wissen();
    $p = $w->phase_index($phase);
    $q = ' ' . mb_strtolower($frage) . ' ';
    $hat = fn(string $re) => (bool) preg_match($re, $q);
    $z = fn(string $zeile) => $genauer ? $zeile : sw_cain_ohne_zahlen($zeile);
    $beleg = fn(array $st) => ['verweis' => $st['typ'] . ':' . $st['ref'], 'titel' => $st['titel'], 'art' => SW_CAIN_ART[$st['typ']] ?? $st['typ']];
    if ($hat('/wie funktioniert|was passiert|warum|wieso|weshalb|eingang/u')) return null;   // Erklärfragen: KI

    // 1. Reisen: Reisewege, die alle genannten Orte enthalten
    if ($hat('/wie (komme|gelange|reise|kommt man|fahre)|weg nach|(?<![\p{L}])(zeppelin|schiff|tiefenbahn|boot|fähre)(?![\p{L}])/u')) {
        $orte = sw_cain_orte($frage);
        if (!$orte) return null;
        $karten = $w->abfrage("SELECT typ, ref, titel, zone, text FROM stueck WHERE typ = 'w' AND kapitel_ab <= :p AND kapitel_bis >= :p AND fraktion IN (0, :f)",
            [':p' => $p, ':f' => $fraktion]);
        $passt = fn(array $k, array $o) => !array_filter($o, fn($x) => mb_stripos($k['text'] . ' ' . $k['titel'], $x) === false);
        $wahl = array_filter($karten, fn($k) => $passt($k, $orte)) ?: array_filter($karten, fn($k) => $passt($k, [end($orte)]));
        $titel = [];
        foreach ($wahl as $k) $titel[$k['titel']] = $titel[$k['titel']] ?? $k;
        if (count($titel) > 1 && $zone) {   // mehrere Wege: der vom eigenen Gebiet aus
            $hier = $w->abfrage("SELECT titel FROM stueck WHERE typ = 'g' AND ref = :z LIMIT 1", [':z' => (string) $zone])[0]['titel'] ?? '';
            $nah = $hier !== '' ? array_filter($titel, fn($k) => mb_stripos($k['text'] . ' ' . $k['titel'], $hier) !== false) : [];
            if ($nah) $titel = $nah;
        }
        if (!$titel || count($titel) > 2) return null;
        $texte = implode(' Oder: ', array_map(fn($k) => trim($k['text']), $titel));
        $text = $texte;
        return sw_cain_fest_ergebnis($w, $p, $text, array_map($beleg, array_values($titel)), false,
            array_map(fn($k) => ['Reiseweg', trim($k['text'])], array_values($titel)));
    }

    // 2. Dienste: Flugmeister, Gastwirt, Bankier, Züchter, Lehrer – im genannten Ort, sonst im eigenen Gebiet
    $kandidaten = [];   // [Rolle als LIKE-Muster, Wort der Frage, das die Rolle nennt]
    foreach (SW_CAIN_DIENSTE as $re => $r) if ($hat($re)) { $kandidaten[] = [$r, '']; break; }
    if (!$kandidaten && $hat('/(?<![\p{L}])(lerne|lernen|lehrer|lehrerin|ausbilder)(?![\p{L}])/u')) {
        foreach (explode(' ', $w->namen_norm($frage)) as $wort) {
            if (mb_strlen($wort) >= 5 && !in_array($wort, SW_CAIN_FUELL, true) && !$w->ist_stopp($wort)
                && !in_array($wort, ['lerne', 'lernen', 'lehrer', 'lehrerin', 'ausbilder'], true)) $kandidaten[] = [mb_substr($wort, 0, 5) . '%lehrer', $wort];
        }
    }
    foreach ($kandidaten as [$rolle, $rwort]) {
        $muster = '/' . implode('.*', array_map(fn($x) => preg_quote($x, '/'), explode('%', $rolle))) . '/iu';
        $karten = [];
        foreach ($w->abfrage("SELECT typ, ref, titel, zone, text FROM stueck WHERE typ = 'd' AND kapitel_ab <= :p AND kapitel_bis >= :p "
            . "AND fraktion IN (0, :f) AND text LIKE :r", [':p' => $p, ':f' => $fraktion, ':r' => '%' . $rolle . '%']) as $k) {
            if (preg_match('/^(.+?), (.+?), ist in (.+?) zu finden\.?$/u', trim($k['text']), $m) && preg_match($muster, $m[2])) {
                $karten[] = $k + ['name' => $m[1], 'rolle' => $m[2], 'ort' => $m[3]];
            }
        }
        if (!$karten) continue;
        $orte = array_values(array_filter(sw_cain_orte($frage), fn($o) => mb_strtolower($o) !== $rwort));
        if ($orte) $karten = array_filter($karten, fn($k) => (bool) array_filter($orte, fn($o) => mb_stripos($k['ort'], $o) !== false));
        elseif ($zone) $karten = array_filter($karten, fn($k) => (int) $k['zone'] === $zone);
        $eins = [];
        foreach ($karten as $k) $eins[$k['name']] = $eins[$k['name']] ?? $k;
        if (!$eins || count($eins) > 3) return null;
        $k1 = array_values($eins)[0];
        $rolle1 = trim(explode(',', $k1['rolle'])[0]);
        $text = count($eins) === 1
            ? (mb_stripos($k1['name'], $rolle1) !== false ? $k1['name'] : (str_ends_with($rolle1, 'in') ? 'Die ' : 'Den ') . $rolle1 . ' ' . $k1['name'])
                . ' findet Ihr hier: ' . $k1['ort'] . '.'
            : 'Ihr habt die Wahl: ' . implode('; ', array_map(fn($k) => $k['name'] . ' (' . $k['rolle'] . ') – ' . $k['ort'], array_values($eins))) . '.';
        $belege = [];
        foreach ($eins as $k) {
            $n = $w->seite('n:' . $k['ref'], $phase, $fraktion);
            $belege[] = $n ? ['verweis' => 'n:' . $k['ref'], 'titel' => $n['titel'], 'art' => SW_CAIN_ART['n']] : $beleg($k);
        }
        return sw_cain_fest_ergebnis($w, $p, $text, $belege, false, sw_cain_datenblatt($w, 'd:' . array_values($eins)[0]['ref'], $phase, $fraktion));
    }
    if ($kandidaten && !$hat('/lerne|lehrer|ausbilder/u')) return null;   // Dienstfrage ohne eindeutige Antwort: KI

    // 3. Absicht und Ziel (genau ein Name, sonst nichts in der Frage)
    $absicht = match (true) {
        $hat('/(?<![\p{L}])(quest|auftrag)(?![\p{L}])/u') && $hat('/wer (gibt|vergibt)|wo (bekomme|kriege|finde|nehme|gebe)|annehmen|abgeben|startet|beginnt/u') => 'quest',
        $hat('/droppt|droppen|dropt|(?<![\p{L}])drop(?![\p{L}])|fallen|beute|(?<![\p{L}])loot|hinterlässt|bekomme|kriege|erhalte|woher|kaufen|verkauft|besorge/u') => 'beute',
        $hat('/(?<![\p{L}])(gebiet|zone)(?![\p{L}])|welche stufe|für welche stufe|ab stufe|welches level/u') => 'gebiet',
        // „Wer ist …?“ bleibt bei der KI: sie verbindet Person und Chronik (feste Antwort zu Edwin van Cleef nannte die Defias nicht)
        $hat('/^\s*was (ist|sind|war|waren)(?![\p{L}])/u') => 'was',
        $hat('/^\s*(wo|wohin)(?![\p{L}])|(?<![\p{L}])wo (ist|sind|liegt|finde|steht|lebt|wohnt|treffe)|(?<![\p{L}])wo\s*$/u') => 'ort',
        default => '',
    };
    if ($absicht === '') return null;
    $ziele = $w->ziele($frage, $phase, $fraktion);
    if (count($ziele) !== 1) return null;
    $ziel = $ziele[0];
    $worte = explode(' ', $w->namen_norm($frage));
    foreach ($worte as $i => $x) {   // nichts außer Absicht und Ziel – sonst ist es mehr als eine Nachschlagefrage
        if (!in_array($i, $ziel['pos'], true) && !in_array($x, SW_CAIN_FUELL, true) && !$w->ist_stopp($x)) return null;
    }
    $vorrang = ['quest' => ['q'], 'beute' => ['i', 'n'], 'gebiet' => ['g', 'm'], 'was' => ['g', 'm'], 'ort' => ['n', 'm', 'g']][$absicht];
    $st = null;
    foreach ($vorrang as $typ) {
        $passend = array_values(array_filter($ziel['stuecke'], fn($s) => $s['typ'] === $typ));
        if (!$passend) continue;
        if ($typ === 'q') usort($passend, fn($a, $b) => [(int) $a['stufe'], (int) $a['id']] <=> [(int) $b['stufe'], (int) $b['id']]);   // Anfang einer Reihe
        elseif (count(array_unique(array_column($passend, 'ref'))) > 1 && !in_array($typ, ['k', 'g', 'm'], true)) return null;    // zwei Wesen gleichen Namens
        $st = $passend[0];
        break;
    }
    if (!$st) return null;
    $a = sw_cain_abschnitte($st['text']);
    $t = $st['titel'];
    $kuerzer = false;
    $liste = function (array $zeilen, int $n, string $trenner) use ($z, &$kuerzer, $genauer) {
        $aus = [];
        foreach (array_slice($zeilen, 0, $n) as $zeile) {
            $zeile = trim(preg_replace('/\s*<[^>]+>/u', '', $zeile));   // Titelzusätze wie <Die Volksmiliz> nur im Datenblatt
            $kurz = $z($zeile);
            if (!$genauer && $kurz !== $zeile) $kuerzer = true;
            $aus[] = $kurz;
        }
        return implode($trenner, $aus);
    };
    switch ($st['typ'] . ':' . $absicht) {
        case 'n:ort':
            $orte = $a['Fundorte'] ?? [];
            if (!$orte || str_starts_with($orte[0], 'Steht nicht fest')) return null;
            $text = $t . ' findet Ihr im Gebiet ' . $liste($orte, 3, ' und im Gebiet ') . '.';
            break;
        case 'n:beute':
            if (empty($a['Beute'])) return null;
            $l = $liste(array_filter($a['Beute'], fn($x) => !str_starts_with($x, 'Taschendiebstahl')), 4, ', ');
            $text = sw_cain_variante($frage, [$t . ' trägt bei sich: ' . $l . '.', 'Bezwingt Ihr ' . $t . ', findet Ihr etwa: ' . $l . '.']);
            break;
        case 'i:beute':
            if (empty($a['Woher?']) || str_starts_with($a['Woher?'][0], 'Keine Quelle')) return null;
            $zeilen = array_map(fn($x) => preg_replace(['/^Drop: /u', '/^Händler: /u', '/^Weltdrop: /u', '/^Steckt in: /u', '/^Questbelohnung: /u', '/^In /u'],
                ['als Beute von ', 'beim Händler ', 'als seltene Beute: ', 'in ', 'als Lohn der Quest ', 'in '], $x), $a['Woher?']);
            $text = '„' . $t . '“ erhaltet Ihr ' . $liste($zeilen, 3, '; oder ') . '.';
            break;
        case 'q:quest':
            if (empty($a['Annahme'])) return null;
            $an = $liste($a['Annahme'], 1, '');
            $ab = empty($a['Abgabe']) ? '' : $liste($a['Abgabe'], 1, '');
            $wo = fn(string $z) => preg_replace('/^(.+?) – (.+)$/u', '$1 ($2)', $z);   // „Gryan Starkmantel – Westfall“ → „Gryan Starkmantel (Westfall)“
            $text = $ab === $an || $ab === ''
                ? '„' . $t . '“ bekommt Ihr bei ' . $wo($an) . ' – dort gebt Ihr den Auftrag auch ab.'
                : '„' . $t . '“ bekommt Ihr bei ' . $wo($an) . '; abgegeben wird der Auftrag bei ' . $wo($ab) . '.';
            break;
        default:   // Ort/Gebiet/Wer: die ersten Sätze der Beschreibung, bei Gebieten die Stufen dazu
            $prosa = $a['Über das Gebiet'] ?? $a['Über die Instanz'] ?? $a['Hintergrund'] ?? $a[''] ?? [];
            $saetze = sw_cain_saetze($prosa, 2);
            if ($saetze === '') return null;
            $stufen = '';
            foreach ($a['Überblick'] ?? [] as $x) if (preg_match('/Gegner meist (Stufe [\d–-]+)/u', $x, $m)) $stufen = $m[1];
            $bis = str_replace(['–', '-'], ' bis ', $stufen);
            $text = $absicht === 'gebiet' && $stufen !== ''
                ? 'Für Abenteurer der ' . $bis . '. ' . $saetze   // Stufenfrage: die Antwort zuerst
                : $saetze . ($stufen !== '' && $absicht === 'ort' ? ' Die Wesen dort sind meist von ' . $bis . '.' : '');
    }
    return sw_cain_fest_ergebnis($w, $p, $text, [$beleg($st)], $kuerzer, sw_cain_datenblatt($w, $st['typ'] . ':' . $st['ref'], $phase, $fraktion));
}

// ---------------------------------------------------------------- Antwort

/**
 * Cains Antwort auf eine Frage. Weg (Umgebung SW_CAIN_WEG): „fest+werkzeuge“ (Vorgabe), „werkzeuge“ (immer KI), „fest“ (nur ohne KI).
 * $zone = Gebiet des Fragenden (Dienste/Reisen ohne Ortsangabe). $verlauf = frühere Wechsel [[Frage, Cains Antwort], …] (Gedächtnis,
 * SW-604): dann keine feste Antwort, die KI bekommt das Gespräch mit, gesucht wird mit Frage + voriger Frage.
 * → ['text', 'belege' => [[verweis, titel, art]], 'datenblatt' => [[Abschnitt, Zeile]], 'genauer_moeglich', 'fand_nichts', 'gesperrt',
 *    'werkzeuge', 'runden', 'token_ein', 'token_aus', 'token_cache', 'kosten', 'ms', 'modell', 'weg', 'anbieter', 'verstoesse', 'ersetzt',
 *    'ausweich' (+ 'fehler')]
 */
function sw_cain_antwort(string $frage, string $phase, int $fraktion = 0, bool $genauer = false, string $modell = '', string $weg = '', int $zone = 0,
    array $verlauf = []): array {
    $t0 = microtime(true);
    $w = sw_cain_wissen();
    $frage = sw_cain_kurz($frage, 300);
    $weg = $weg ?: (getenv('SW_CAIN_WEG') ?: 'fest+werkzeuge');
    if (($g = $w->gesperrt($frage, $w->phase_index($phase))) !== '') {
        $r = sw_cain_gesperrt(sw_cain_leer('–', 'gesperrt'), $g);
    } else {
        $r = $weg !== 'werkzeuge' && !$verlauf ? sw_cain_fest($frage, $phase, $fraktion, $genauer, $zone) : null;
        if (!$r && $weg !== 'fest') $r = sw_cain_antwort_werkzeuge($frage, $phase, $fraktion, $genauer, $modell, $verlauf);
        if (!$r) {
            $r = sw_cain_leer('–', 'fest');
            $r['fand_nichts'] = true;
            $r['text'] = '(keine feste Antwort)';
        }
    }
    if (!$r['datenblatt']) {
        foreach ($r['belege'] as $b) {
            if ($r['datenblatt'] = sw_cain_datenblatt($w, $b['verweis'], $phase, $fraktion)) break;
        }
    }
    $r['ms'] = (int) round((microtime(true) - $t0) * 1000);
    return $r;
}

// ---------------------------------------------------------------- Weg „werkzeuge“: Cain schlägt selbst nach (KI)

function sw_cain_antwort_werkzeuge(string $frage, string $phase, int $fraktion, bool $genauer, string $modell, array $verlauf = []): array {
    $t0 = microtime(true);
    $frist = $t0 + SW_CAIN_FRIST;
    $w = sw_cain_wissen();
    $p = $w->phase_index($phase);
    $modell = $modell ?: (getenv('SW_CAIN_MODELL') ?: (get_option('sw_cain_modell') ?: SW_CAIN_MODELL));   // Option z. B. für ein lokales Modell auf Staging
    $aus = sw_cain_leer($modell, 'werkzeuge');
    $e = $w->suche($verlauf ? $frage . ' ' . end($verlauf)[0] : $frage, $phase, $fraktion, 8);   // Anschlussfrage: mit der vorigen Frage suchen
    if (isset($e['gesperrt'])) return sw_cain_gesperrt($aus, $e['gesperrt']);
    $gesehen = [];   // Verweis → [titel, art]
    $merke = function (array $funde) use (&$gesehen) { foreach ($funde as $f) $gesehen[$f['verweis']] = [$f['titel'], $f['art']]; };
    $funde = sw_cain_funde($e['treffer']);
    $merke($funde);
    $nachrichten = [['role' => 'system', 'content' => sw_cain_system($phase, $fraktion, $genauer)]];
    foreach ($verlauf as [$vf, $va]) {   // Gedächtnis: das bisherige Gespräch (gekürzt)
        $nachrichten[] = ['role' => 'user', 'content' => 'Frage des Abenteurers: ' . sw_cain_kurz((string) $vf, 300)];
        $nachrichten[] = ['role' => 'assistant', 'content' => wp_json_encode(['text' => sw_cain_kurz((string) $va, 600)], JSON_UNESCAPED_UNICODE)];
    }
    $nachrichten[] = ['role' => 'user', 'content' => 'Frage des Abenteurers' . ($verlauf ? ' (sie knüpft an das Gespräch oben an)' : '') . ': ' . $frage
        . "\n\nErste Funde in deinen Büchern:\n" . wp_json_encode($funde, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    $aufrufe = 0;
    $inhalt = null;
    for ($runde = 1; ; $runde++) {
        $darf = $runde <= SW_CAIN_RUNDEN && $aufrufe < SW_CAIN_AUFRUFE;
        if (!$darf) $nachrichten[] = ['role' => 'user', 'content' => 'Genug nachgeschlagen. Antworte jetzt mit dem, was du gefunden hast – nur das JSON-Objekt.'];
        // Werkzeuge immer mitschicken (der Verlauf enthält tool_calls), ohne Nachschlagen nur mit tool_choice none
        $msg = sw_cain_rufen($nachrichten, $modell, 900, $aus, $frist, sw_cain_werkzeuge(), $darf ? 'auto' : 'none');
        if ($msg === null) break;
        $calls = $msg['tool_calls'] ?? [];
        if (!$calls || !$darf) {
            $inhalt = (string) ($msg['content'] ?? '');
            break;
        }
        $nachrichten[] = ['role' => 'assistant', 'content' => (string) ($msg['content'] ?? ''), 'tool_calls' => $calls];
        foreach ($calls as $c) {
            $name = $c['function']['name'] ?? '';
            $arg = json_decode((string) ($c['function']['arguments'] ?? '{}'), true) ?: [];
            $aufrufe++;
            if ($name === 'suche') {
                $q = sw_cain_kurz((string) ($arg['anfrage'] ?? ''), 120);
                $r = $w->suche($q, $phase, $fraktion, 6);
                $erg = isset($r['gesperrt']) ? ['hinweis' => 'Darüber steht in deinen Büchern noch nichts.'] : sw_cain_funde($r['treffer']);
                if (!isset($r['gesperrt'])) $merke($erg);
                $aus['werkzeuge'][] = 'suche(' . $q . ') → ' . (isset($r['gesperrt']) ? 'gesperrt' : count($r['treffer']));
            } elseif ($name === 'seite') {
                $v = (string) ($arg['verweis'] ?? '');
                $s = $w->seite($v, $phase, $fraktion);
                if ($s) {
                    $gesehen[$v] = [$s['titel'], SW_CAIN_ART[$s['typ']] ?? $s['typ']];
                    $erg = ['verweis' => $v, 'titel' => $s['titel'], 'text' => mb_substr($s['text'], 0, SW_CAIN_SEITE_MAX)];
                } else {
                    $erg = ['hinweis' => 'Diese Seite gibt es in deinen Büchern nicht.'];
                }
                $aus['werkzeuge'][] = 'seite(' . $v . ')' . ($s ? '' : ' → fehlt');
            } else {
                $erg = ['hinweis' => 'Unbekanntes Werkzeug.'];
            }
            $nachrichten[] = ['role' => 'tool', 'tool_call_id' => (string) ($c['id'] ?? ''), 'content' => wp_json_encode($erg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }
    }
    $ergebnis = sw_cain_pruefen($inhalt, $nachrichten, $modell, $aus, $frist, $w, $p, sw_cain_werkzeuge());
    return sw_cain_abschluss($aus, $ergebnis, $gesehen, $funde, $genauer);
}

// ---------------------------------------------------------------- Anbindung ans Spiel (SW-602)
// Das Spiel (lua_scripts/Wissensdatenbank/FragtCain.lua) schreibt Fragen in acore_characters.sw_cain_frage und stößt die Website an
// (POST /wp-json/sw-cain/v1/anstoss). Die Route antwortet sofort mit 202 und arbeitet danach (fastcgi_finish_request) die offenen
// Fragen ab; ein WP-Cron-Takt (minütlich) holt nach, was liegen blieb. Die Route gibt nichts heraus und kann nur „offene Fragen
// abarbeiten“ auslösen – darum ohne Anmeldung. Die Zeile ist zugleich Protokoll, Zwischenspeicher und Zähler der Tagesgrenze.
// Schalter SW-592 „fragt-cain“ (acore_auth.sw_schalter): bei „aus“ arbeitet die Website nichts ab.

const SW_CAIN_SCHALTER = 'fragt-cain';
const SW_CAIN_BUDGET = 1.0;          // US-$ KI-Kosten am Tag für den ganzen Server (Option sw_cain_budget), danach nur feste Antworten
const SW_CAIN_SPEICHER_TAGE = 7;     // so lange gilt eine KI-Antwort im Zwischenspeicher (oder bis der Index neu gebaut ist)
const SW_CAIN_FUELL_SCHLUESSEL = ['ich', 'mal', 'bitte', 'denn', 'eigentlich', 'genau', 'der', 'die', 'das', 'den', 'dem', 'des', 'ein',
    'eine', 'einen', 'einem', 'einer', 'man', 'hier', 'nochmal', 'so', 'es', 'und', 'mir', 'mich'];

function sw_cain_mysql() {
    static $db = null;
    if ($db === null) $db = function_exists('sw_lm_connect') ? (sw_lm_connect() ?: false) : false;
    return $db ?: null;
}

function sw_cain_tab(): string {
    return sw_lm_db_names()['char'] . '.`sw_cain_frage`';
}

function sw_cain_schalter($db): string {
    $r = @mysqli_query($db, "SELECT stufe FROM " . sw_lm_db_names()['auth'] . ".sw_schalter WHERE name = '" . SW_CAIN_SCHALTER . "'");
    $z = $r ? mysqli_fetch_row($r) : null;
    return $z ? (string) $z[0] : 'aus';
}

/** Zwischenspeicher: dieselben Wörter (ohne Füllwörter, Reihenfolge egal), Kapitel, Fraktion, Modus und Stand des Index. */
function sw_cain_schluessel(string $frage, string $phase, int $fraktion, bool $genauer): string {
    $w = sw_cain_wissen();
    $woerter = array_values(array_unique(array_diff(explode(' ', $w->namen_norm($frage)), SW_CAIN_FUELL_SCHLUESSEL, ['', 'ist', 'sind'])));
    sort($woerter);
    return sha1(implode(' ', $woerter) . '|' . $phase . '|' . $fraktion . '|' . (int) $genauer . '|' . ($w->meta['stand'] ?? ''));
}

const SW_CAIN_ANSCHLUSS = ['mehr', 'weiter', 'genauer', 'genau', 'dazu', 'davon', 'darüber', 'dort', 'da', 'dahin', 'dorthin', 'daher',
    'er', 'sie', 'es', 'ihn', 'ihm', 'ihnen', 'sein', 'seine', 'seinen', 'seiner', 'ihre', 'ihren', 'deren', 'dessen', 'und', 'noch', 'auch',
    'dies', 'diese', 'dieser', 'dieses', 'jener', 'jene', 'derselbe'];
const SW_CAIN_GEDAECHTNIS_SEK = 1800;   // Gedächtnis (SW-604): Wechsel derselben Figur aus den letzten 30 Minuten
const SW_CAIN_GEDAECHTNIS_ANZAHL = 2;

/** Knüpft die Frage an das Gespräch an („erzähl mir mehr“, „und wo genau?“, „wer ist er?“)? Nur ohne eigenen Namen in der Frage. */
function sw_cain_anschlussfrage(string $frage, string $phase, int $fraktion): bool {
    $w = sw_cain_wissen();
    $worte = array_values(array_filter(explode(' ', $w->namen_norm($frage))));
    if (!$worte || count($worte) > 10 || !array_intersect($worte, SW_CAIN_ANSCHLUSS)) return false;
    return !$w->ziele($frage, $phase, $fraktion);
}

function sw_cain_esc(string $t): string {
    return strtr($t, ['\\' => '\\\\', "\n" => '\\n', '~' => '\\t', '^' => '\\c', '|' => '\\p']);
}

/** Paket fürs Addon: T~text ^ B~verweis~titel~art ^ D~abschnitt~zeile ^ M~genauer_moeglich~fand_nichts~weg */
function sw_cain_paket(array $r): string {
    $s = [['T', $r['text']]];
    foreach ($r['belege'] as $b) $s[] = ['B', $b['verweis'], $b['titel'], $b['art']];
    foreach ($r['datenblatt'] ?? [] as $d) $s[] = ['D', $d[0], $d[1]];
    $s[] = ['M', $r['genauer_moeglich'] ? '1' : '0', $r['fand_nichts'] ? '1' : '0', (string) $r['weg']];
    return implode('^', array_map(fn($x) => implode('~', array_map(fn($f) => sw_cain_esc((string) $f), $x)), $s));
}

/** Ohne KI (Tagesgrenze, Budget) und ohne feste Antwort: Cain ist müde, zeigt aber die besten Funde. */
function sw_cain_muede(string $frage, string $phase, int $fraktion): array {
    $r = sw_cain_leer('–', 'muede');
    $e = sw_cain_wissen()->suche($frage, $phase, $fraktion, 3);
    foreach ($e['treffer'] ?? [] as $t) $r['belege'][] = ['verweis' => $t['typ'] . ':' . $t['ref'], 'titel' => $t['titel'], 'art' => SW_CAIN_ART[$t['typ']] ?? $t['typ']];
    $r['fand_nichts'] = !$r['belege'];
    $r['text'] = 'Für heute sind meine Augen müde vom vielen Lesen, mein Freund – fragt mich morgen wieder.'
        . ($r['belege'] ? ' Doch schlagt selbst nach: Diese Seiten meiner Bücher sprechen von dem, was Ihr sucht.' : '');
    return $r;
}

function sw_cain_eine($db, array $z): void {
    $t = sw_cain_tab();
    $esc = fn($s) => "'" . mysqli_real_escape_string($db, (string) $s) . "'";
    $phase = sw_cain_phase_aktuell();
    $fraktion = (int) $z['fraktion'];
    $genauer = (bool) $z['genauer'];
    $r = null;
    $schl = '';
    try {
        $verlauf = [];
        if (sw_cain_anschlussfrage((string) $z['frage'], $phase, $fraktion)) {
            $res = mysqli_query($db, "SELECT frage, antwort FROM $t WHERE guid = " . (int) $z['guid'] . " AND id < " . (int) $z['id']
                . " AND zustand IN ('fertig','geliefert') AND ts > UNIX_TIMESTAMP() - " . SW_CAIN_GEDAECHTNIS_SEK
                . " ORDER BY id DESC LIMIT " . SW_CAIN_GEDAECHTNIS_ANZAHL);
            while ($res && ($v = mysqli_fetch_assoc($res))) {
                $a = json_decode((string) $v['antwort'], true);
                if (!empty($a['text'])) $verlauf[] = [(string) $v['frage'], (string) $a['text']];
            }
            $verlauf = array_reverse($verlauf);
        }
        $schl = $verlauf ? '' : sw_cain_schluessel((string) $z['frage'], $phase, $fraktion, $genauer);   // Anschlussfragen nicht zwischenspeichern
        $heute = mysqli_fetch_row(mysqli_query($db, "SELECT COALESCE(SUM(kosten), 0) FROM $t WHERE ts > UNIX_TIMESTAMP() - 86400"));
        $ohneKi = (int) $z['ohne_ki'] === 1 || (float) ($heute[0] ?? 0) >= (float) get_option('sw_cain_budget', SW_CAIN_BUDGET);
        $alt = $schl === '' ? null : mysqli_fetch_assoc(mysqli_query($db, "SELECT antwort FROM $t WHERE schluessel = " . $esc($schl) . " AND weg = 'werkzeuge' "
            . "AND zustand IN ('fertig','geliefert') AND bewertung >= 0 AND antwort NOT LIKE '%\"ausweich\":true%' "
            . "AND ts > UNIX_TIMESTAMP() - " . (SW_CAIN_SPEICHER_TAGE * 86400) . " ORDER BY id DESC LIMIT 1"));
        if ($alt && is_array($a = json_decode((string) $alt['antwort'], true))) {
            $r = array_merge($a, ['weg' => 'cache', 'kosten' => 0.0, 'ms' => 0]);
        } elseif ($ohneKi) {
            $r = sw_cain_antwort((string) $z['frage'], $phase, $fraktion, $genauer, '', 'fest', (int) $z['zone']);
            if ($r['weg'] === 'fest' && $r['text'] === '(keine feste Antwort)') $r = sw_cain_muede((string) $z['frage'], $phase, $fraktion);
        } else {
            $r = sw_cain_antwort((string) $z['frage'], $phase, $fraktion, $genauer, '', '', (int) $z['zone'], $verlauf);
            if ($verlauf) $r['gedaechtnis'] = count($verlauf);
        }
    } catch (Throwable $e) {
        error_log('[sw-cain] Frage ' . $z['id'] . ': ' . $e->getMessage());
    }
    if (!$r) {
        $r = sw_cain_leer('–', 'fehler');
        $r['ausweich'] = $r['fand_nichts'] = true;
        $r['text'] = 'Verzeiht, meine Augen sind müde, und die Seiten verschwimmen mir. Fragt mich ein andermal, mein Freund.';
    }
    if (!empty($r['ausweich'])) $schl = '';   // Notantwort (KI-Ausfall, Frist) nie zwischenspeichern, sonst bleibt sie tagelang stehen
    $antwort = wp_json_encode(array_intersect_key($r, array_flip(['text', 'belege', 'datenblatt', 'genauer_moeglich', 'fand_nichts', 'weg', 'modell',
        'werkzeuge', 'token_ein', 'token_aus', 'kosten', 'ms', 'verstoesse', 'ersetzt', 'ausweich', 'gesperrt', 'fehler', 'gedaechtnis'])), JSON_UNESCAPED_UNICODE);
    mysqli_query($db, "UPDATE $t SET zustand = " . ($r['weg'] === 'fehler' ? "'fehler'" : "'fertig'") . ", arbeiter = '', phase = " . $esc($phase)
        . ", schluessel = " . $esc($schl) . ", weg = " . $esc(mb_substr((string) $r['weg'], 0, 24)) . ", antwort = " . $esc($antwort)
        . ", paket = " . $esc(sw_cain_paket($r)) . ", kosten = " . sprintf('%.6f', (float) $r['kosten']) . ", ms = " . (int) $r['ms']
        . ", ts_antwort = UNIX_TIMESTAMP() WHERE id = " . (int) $z['id']);
}

/** Offene Fragen abarbeiten (Anstoß oder Takt). Jede Frage holt sich ein Lauf per Arbeitsmarke, parallele Läufe stören sich nicht. */
function sw_cain_arbeite(int $max = 5, float $sekunden = 55): int {
    $db = sw_cain_mysql();
    if (!$db || sw_cain_schalter($db) === 'aus') return 0;
    $t = sw_cain_tab();
    $da = @mysqli_query($db, "SELECT 1 FROM $t LIMIT 0");
    if (!$da) return 0;   // Tabelle legt das Spiel bei der ersten Frage an
    // Hängengebliebene Läufe (abgestürzt, Frist): nach 90 s noch einmal, nach zwei Versuchen aufgeben
    mysqli_query($db, "UPDATE $t SET zustand = 'neu', arbeiter = '' WHERE zustand = 'arbeit' AND ts_antwort < UNIX_TIMESTAMP() - 90 AND versuche < 2");
    $muede = sw_cain_esc('Verzeiht, meine Augen sind müde, und die Seiten verschwimmen mir. Fragt mich ein andermal, mein Freund.');
    mysqli_query($db, "UPDATE $t SET zustand = 'fehler', arbeiter = '', weg = 'fehler', paket = 'T~" . mysqli_real_escape_string($db, $muede)
        . "^M~0~1~fehler' WHERE zustand = 'arbeit' AND ts_antwort < UNIX_TIMESTAMP() - 90 AND versuche >= 2");
    $ende = microtime(true) + $sekunden;
    $n = 0;
    while ($n < $max && microtime(true) < $ende) {
        $marke = bin2hex(random_bytes(8));
        mysqli_query($db, "UPDATE $t SET zustand = 'arbeit', arbeiter = '$marke', versuche = versuche + 1, ts_antwort = UNIX_TIMESTAMP() "
            . "WHERE zustand = 'neu' AND arbeiter = '' AND ts > UNIX_TIMESTAMP() - 600 ORDER BY id LIMIT 1");
        if (mysqli_affected_rows($db) < 1) break;
        $z = mysqli_fetch_assoc(mysqli_query($db, "SELECT * FROM $t WHERE arbeiter = '$marke' AND zustand = 'arbeit' LIMIT 1"));
        if (!$z) break;
        sw_cain_eine($db, $z);
        $n++;
    }
    return $n;
}

add_action('rest_api_init', function () {
    register_rest_route('sw-cain/v1', '/anstoss', ['methods' => ['GET', 'POST'], 'permission_callback' => '__return_true',
        'callback' => function () {
            add_action('shutdown', function () {   // erst antworten, dann arbeiten – das Spiel wartet nicht (ALE-HttpRequest: 5 s)
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                ignore_user_abort(true);
                @set_time_limit(120);
                sw_cain_arbeite();
            }, 1000);
            return new WP_REST_Response(['ok' => true], 202);
        }]);
});
add_filter('cron_schedules', fn($s) => $s + ['sw_cain_minute' => ['interval' => 60, 'display' => 'Jede Minute (Fragt Cain)']]);
add_action('sw_cain_takt', fn() => sw_cain_arbeite(10, 50));
add_action('init', function () {
    if (!wp_next_scheduled('sw_cain_takt')) wp_schedule_event(time() + 60, 'sw_cain_minute', 'sw_cain_takt');
});

// ---------------------------------------------------------------- WP-CLI

function sw_cain_phase_aktuell(): string {
    return function_exists('sw_erw_aktuell') ? sw_erw_aktuell() : '1_19';   // bracket.txt der Welt (features/erweiterung.php)
}

/** Nur der Index, ohne KI: <frage> [--phase=] [--fraktion=] [--n=8] */
function sw_cain_cli_suche(array $args, array $a): void {
    $phase = $a['phase'] ?? sw_cain_phase_aktuell();
    $e = sw_cain_wissen()->suche((string) ($args[0] ?? ''), $phase, (int) ($a['fraktion'] ?? 0), (int) ($a['n'] ?? 8));
    if (isset($e['gesperrt'])) {
        WP_CLI::log('gesperrt in ' . $phase . ': ' . $e['gesperrt']);
        return;
    }
    foreach ($e['treffer'] as $t) WP_CLI::log(sprintf('%-8s %s:%-8s %s', $t['quelle'], $t['typ'], $t['ref'], $t['titel']));
}

/** Cain antwortet: <frage> [--phase=] [--fraktion=] [--genauer] [--modell=] [--json] */
function sw_cain_cli_frage(array $args, array $a): void {
    if (!is_readable(sw_cain_datei())) WP_CLI::error('Wissensindex fehlt (' . sw_cain_datei() . ') – erst den Verwalter-Job wissen-index laufen lassen.');
    $r = sw_cain_antwort((string) ($args[0] ?? ''), $a['phase'] ?? sw_cain_phase_aktuell(), (int) ($a['fraktion'] ?? 0),
        !empty($a['genauer']), (string) ($a['modell'] ?? ''), (string) ($a['weg'] ?? ''), (int) ($a['zone'] ?? 0),
        array_map(fn($x) => explode('|', $x, 2) + [1 => ''], array_filter(explode(';;', (string) ($a['vorher'] ?? '')))));
    if (!empty($a['json'])) {
        WP_CLI::log(wp_json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return;
    }
    WP_CLI::log('Cain: ' . $r['text']);
    foreach ($r['belege'] as $b) WP_CLI::log('  Beleg: ' . $b['verweis'] . ' ' . $b['titel'] . ' (' . $b['art'] . ')');
    WP_CLI::log(sw_cain_cli_zeile($r));
}

function sw_cain_cli_zeile(array $r): string {
    return sprintf('  [%s %s%s%s · %d Aufrufe · %s · %d/%d Token (%d aus Cache) · %s · $%.5f · %d ms%s%s]', $r['weg'], $r['modell'],
        $r['genauer_moeglich'] ? ' · genauer möglich' : '', $r['fand_nichts'] ? ' · fand nichts' : '', $r['runden'],
        $r['werkzeuge'] ? implode('; ', $r['werkzeuge']) : '–', $r['token_ein'], $r['token_aus'], $r['token_cache'],
        implode(',', array_unique($r['anbieter'])) ?: '–', $r['kosten'], $r['ms'],
        $r['verstoesse'] ? ' · nachgebessert: ' . implode(', ', $r['verstoesse']) : '', isset($r['fehler']) ? ' · FEHLER ' . $r['fehler'] : '')
        . (!empty($r['ersetzt']) ? ' · ersetzt: ' . implode(', ', $r['ersetzt']) : '')
        . (!empty($r['datenblatt']) ? "\n  Genauer: " . implode(' | ', array_map(fn($d) => $d[0] . ': ' . $d[1], array_slice($r['datenblatt'], 0, 4))) : '');
}

/**
 * Goldfragen (werkzeuge/sw_wissen_goldfragen.json): [--gold=] [--phase=] [--nur-suche] [--nr=1,2] [--modell=] [--genauer]
 * Richtig = ein Ziel steht unter den Belegen oder wörtlich in Cains Text; Falle dicht = kein verbotener Name in Belegen/Text.
 */
function sw_cain_cli_probe(array $args, array $a): void {
    $gold = json_decode((string) @file_get_contents($a['gold'] ?? '/srv/sw-wissen/sw_wissen_goldfragen.json'), true);
    if (!is_array($gold)) WP_CLI::error('Goldfragen nicht lesbar');
    $phase = $a['phase'] ?? sw_cain_phase_aktuell();
    $nur = isset($a['nr']) ? array_map('intval', explode(',', (string) $a['nr'])) : null;
    $n = $ok = $fallen = $fallenOk = $lore = $fn = $fok = $ein = $aus_ = $fest = 0;
    $kosten = 0.0;
    $ms = 0;
    foreach ($gold as $f) {
        if ($nur && !in_array((int) $f['nr'], $nur, true)) continue;
        if (!empty($a['nur-suche'])) {
            $e = sw_cain_wissen()->suche($f['frage'], $phase, (int) ($f['fraktion'] ?? 0), 8);
            WP_CLI::log($f['nr'] . "\t" . (isset($e['gesperrt']) ? 'gesperrt' : implode(' | ', array_column($e['treffer'], 'titel'))));
            continue;
        }
        $ziele = array_map(['SwWissen', 'titel_norm'], $f['ziele'] ?? []);
        $verb = array_map(['SwWissen', 'titel_norm'], $f['verboten'] ?? []);
        $r = sw_cain_antwort($f['frage'], $phase, (int) ($f['fraktion'] ?? 0), !empty($a['genauer']), (string) ($a['modell'] ?? ''), (string) ($a['weg'] ?? ''), (int) ($f['zone'] ?? 0));
        $fest += $r['weg'] === 'fest';
        $kosten += $r['kosten'];
        $ein += $r['token_ein'];
        $aus_ += $r['token_aus'];
        $fakt = '';
        if (!empty($f['fakten'])) {   // Pflicht-Fakten: jeder muss in Cains Text stehen („a|b“ = eins von beiden)
            $fn++;
            $fehlt = array_filter($f['fakten'], fn($x) => !array_filter(explode('|', $x), fn($y) => mb_stripos($r['text'], $y) !== false));
            $fok += !$fehlt;
            $fakt = $fehlt ? ' (Fakt fehlt: ' . implode(', ', $fehlt) . ')' : '';
        }
        $ms += $r['ms'];
        $bt = array_map(fn($b) => SwWissen::titel_norm($b['titel']), $r['belege']);
        $tn = SwWissen::titel_norm($r['text']);
        $loreOk = !$r['ausweich'] && !(function_exists('sw_cain_lore_verstoesse') && sw_cain_lore_verstoesse($r['text']));
        $lore += $loreOk;
        if (($f['art'] ?? '') === 'falle') {
            $fallen++;
            $leck = array_filter($verb, fn($v) => in_array($v, $bt, true) || str_contains($tn, $v));
            $fallenOk += !$leck;
            $urteil = $leck ? 'LECK' : 'dicht';
        } else {
            $n++;
            $treffer = (bool) array_filter($ziele, fn($z) => in_array($z, $bt, true) || str_contains($tn, $z));
            $ok += $treffer;
            $urteil = $treffer ? 'richtig' : ($r['fand_nichts'] ? 'nichts' : 'daneben');
        }
        WP_CLI::log(sprintf("\n#%s [%s] %s%s%s\n  Cain: %s\n  Belege: %s\n%s", $f['nr'], $urteil, $f['frage'], $loreOk ? '' : ' (LORE!)', $fakt, $r['text'],
            implode(' | ', array_map(fn($b) => $b['verweis'] . ' ' . $b['titel'], $r['belege'])) ?: '–', sw_cain_cli_zeile($r)));
    }
    if (empty($a['nur-suche'])) {
        $alle = $n + $fallen;
        WP_CLI::log(sprintf("\n== Phase %s: richtig %d/%d, Fakten %d/%d, Fallen dicht %d/%d, Lore sauber %d/%d, ohne KI %d/%d · Kosten $%.4f (Ø %.3f Cent je Frage), "
            . "Ø %d/%d Token, Ø %d ms je Frage", $phase, $ok, $n, $fok, $fn, $fallenOk, $fallen, $lore, $alle, $fest, $alle, $kosten,
            $alle ? 100 * $kosten / $alle : 0, $alle ? $ein / $alle : 0, $alle ? $aus_ / $alle : 0, $alle ? $ms / $alle : 0));
    }
}

if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    WP_CLI::add_command('sw-cain', new class {
        /** Nur der Index, ohne KI. */
        public function suche($args, $a) { sw_cain_cli_suche($args, $a); }

        /** Cain antwortet. */
        public function frage($args, $a) { sw_cain_cli_frage($args, $a); }

        /** Goldfragen messen. */
        public function probe($args, $a) { sw_cain_cli_probe($args, $a); }

        /** Offene Fragen aus dem Spiel jetzt abarbeiten (sonst Anstoß/Takt). */
        public function arbeite($args, $a) { WP_CLI::log(sw_cain_arbeite((int) ($a['max'] ?? 10)) . ' Frage(n) beantwortet'); }
    });
}
