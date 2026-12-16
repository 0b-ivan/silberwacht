<?php
/*
 * Funktion „wissen“ – Wissensdatenbank ([sw_wissen] auf /wissen/).
 * Dieselben Artikel wie im Hilfe-Fenster im Spiel (Fragezeichen im Mikromenü → Wissensdatenbank). Quelle ist
 * lua_scripts/Wissensdatenbank/Artikel.lua (Lua-Tabelle WDB_DATA), im CMS-Container unter SW_WDB_DIR.
 * - Lesen: eigener kleiner Lua-Leser (nur Tabellen, Texte, Zahlen, true/false, Kommentare – kein Code). Das Ergebnis liegt in
 *   einer Option und wird nur neu gelesen, wenn sich Änderungszeit, Größe oder Inode der Datei ändern. Ist die Datei kaputt,
 *   bleibt wie im Spiel der letzte gültige Stand sichtbar; Admins sehen den Fehler.
 * - Seite: Suche (sofort im Browser, ohne Skript über ?s=), „Oft gefragt“, Kategorien, Artikel unter ?artikel=<slug>,
 *   `Befehl` als Code mit Kopier-Knopf.
 * - Server-Verwaltung → Wissensdatenbank (SW-807, REST sw/v1/vw/wissen, früher wp-admin): Artikel, Reihenfolge, Kategorien, Begrüßung, Sicherungen. Speichern schreibt
 *   Artikel.lua komplett neu (Kopfkommentar bleibt), vorher Sicherung in uploads/sw-wissen/ (letzte 10), atomar (tmp + rename),
 *   danach Rückprüfung mit dem eigenen Leser; bei Abweichung kommt die alte Datei zurück. Im Spiel gilt die Änderung sofort.
 * - /suche/ bekommt eine Gruppe „Wissensdatenbank“ über sw_wdb_su_group() (Aufruf in features/suche.php).
 */
defined('ABSPATH') || exit;

defined('SW_WDB_DIR') || define('SW_WDB_DIR', '/srv/wissensdatenbank');          // Git-Fassung (nur lesen)
defined('SW_WDB_EIGEN_DIR') || define('SW_WDB_EIGEN_DIR', '/srv/wdb-artikel');   // eigene Fassung (daten/wissen-artikel), schreibbar, das Spiel liest sie mit
const SW_WDB_KEEP = 10;   // so viele Sicherungen bleiben in uploads/sw-wissen/
const SW_WDB_MIN = 2;     // Mindestlänge eines Suchbegriffs
const SW_WDB_ICON = [
    'oft'   => 'spell_fire_flameshock',   // „Oft gefragt“ – Flamme wie im Hilfe-Fenster
    'neu'   => 'spell_holy_borrowedtime', // „Kürzlich aktualisiert“
    'buch'  => 'inv_misc_book_07',
    'spiel' => 'inv_misc_questionmark',
    // Standard-Symbole der Kategorien nach Position (eigene über „symbol“ in Artikel.lua bzw. im Editor)
    'kat'   => ['inv_misc_book_09', 'inv_misc_groupneedmore', 'inv_misc_gear_01', 'achievement_level_60',
                'inv_misc_note_06', 'inv_misc_map_01', 'inv_scroll_03', 'inv_misc_bag_10'],
];
// Kopfkommentar für eine neu angelegte Datei (sonst bleibt der vorhandene Kopf unverändert)
const SW_WDB_HEADER = <<<'LUA'
-- Inhalte der Wissensdatenbank (Hilfe-Fenster, Fragezeichen im Mikromenü).
-- Der Server schickt sie an das Client-Addon "Wissensdatenbank"; Wissensdatenbank.lua
-- liest diese Datei bei jeder Anfrage neu ein – Änderungen gelten ohne Neustart,
-- im Spiel genügt ein Klick auf "Oft gefragt".
--
-- Neuen Artikel anlegen: einen Block in "artikel" kopieren und anpassen.
--   kat / unter  = Nummer der Kategorie bzw. Unterkategorie aus "kategorien"
--   oft = true   = Startauswahl für "Oft gefragt" – welche Artikel dort wirklich stehen,
--                  ergibt sich aus Aufrufen und Suchen (Website + Spiel)
--   "Kürzlich aktualisiert" setzt die Website selbst, sobald sich ein Text ändert
--   (neu = true ist nur noch die Startauswahl für den allerersten Lauf)
--   stichworte   = zusätzliche Suchbegriffe
-- Im Text: "# Überschrift", "- Aufzählung", `Befehl` (wird blau hervorgehoben).
-- Platzhalter folgen der Höchststufe des Servers (Spiel und Website gleich), damit Texte in jeder Phase stimmen:
--   {stufe} = Höchststufe, {erweiterung} = aktuelle Erweiterung, {erlaubt} = alle freigeschalteten,
--   {gesperrt} = noch gesperrte, {welten} = bespielbare Kontinente. Bleibt ein Platzhalter leer
--   (z. B. {gesperrt}, wenn alles frei ist), fällt die ganze Zeile weg. Nie "Stufe 60" oder "Classic-Phase" fest schreiben.
LUA;

// ================================================================ Lua lesen
if (!class_exists('Sw_Wdb_Lua')) {
    /** Liest genau das Format von Artikel.lua: NAME = Wert; Werte sind Texte ("…", '…', [[…]], [==[…]==]), Zahlen,
     *  true/false/nil und Tabellen. Kommentare (-- und --[[ ]]) werden übersprungen. Kein Code, keine Ausdrücke. */
    final class Sw_Wdb_Lua {
        private string $s;
        private int $i = 0;
        private int $n;
        private int $depth = 0;

        private function __construct(string $src) {
            if (strncmp($src, "\xEF\xBB\xBF", 3) === 0) $src = substr($src, 3);
            if ($src !== '' && $src[0] === '#') {           // wie luaL_loadfile: erste Zeile mit # überspringen
                $nl = strpos($src, "\n");
                $src = $nl === false ? '' : substr($src, $nl);
            }
            $this->s = $src;
            $this->n = strlen($src);
        }

        /** Alle Zuweisungen der Datei als [NAME => Wert]; Tabellen werden PHP-Arrays (Listenplätze ab 1). */
        public static function parse(string $src): array {
            return (new self($src))->chunk();
        }

        /** Kommentare und Leerraum vor der ersten Anweisung (der Kopf der Datei). */
        public static function header(string $src): string {
            $p = new self($src);
            $p->skip();
            return substr($p->s, 0, $p->i);
        }

        private function fail(string $msg): never {
            $line = substr_count($this->s, "\n", 0, min($this->i, $this->n)) + 1;
            throw new RuntimeException('Zeile ' . $line . ': ' . $msg);
        }

        private function chunk(): array {
            $g = [];
            while (true) {
                $this->skip();
                if ($this->i >= $this->n) return $g;
                $name = $this->name();
                if (in_array($name, ['local', 'return', 'function', 'if', 'for', 'while'], true)) {
                    $this->fail('„' . $name . '“ wird hier nicht unterstützt – erwartet ist WDB_DATA = { … }');
                }
                $this->skip();
                $this->expectAssign();
                $v = $this->value();
                if ($v === null) unset($g[$name]); else $g[$name] = $v;
                $this->skip();
                if (($this->s[$this->i] ?? '') === ';') $this->i++;
            }
        }

        private function skip(): void {
            while ($this->i < $this->n) {
                $c = $this->s[$this->i];
                if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f" || $c === "\v") {
                    $this->i++;
                    continue;
                }
                if ($c === '-' && ($this->s[$this->i + 1] ?? '') === '-') {
                    $this->i += 2;
                    $lvl = $this->longOpen();
                    if ($lvl >= 0) {
                        $this->longBody($lvl, 'Kommentar');
                        continue;
                    }
                    $this->i += strcspn($this->s, "\r\n", $this->i);
                    continue;
                }
                return;
            }
        }

        /** Steht hier „[[“ oder „[==[“? Dann dahinter springen und die Ebene liefern, sonst -1 (ohne zu springen). */
        private function longOpen(): int {
            if (($this->s[$this->i] ?? '') !== '[') return -1;
            $j = $this->i + 1;
            while ($j < $this->n && $this->s[$j] === '=') $j++;
            if (($this->s[$j] ?? '') !== '[') return -1;
            $lvl = $j - $this->i - 1;
            $this->i = $j + 1;
            return $lvl;
        }

        private function longBody(int $lvl, string $was = 'Text'): string {
            $close = ']' . str_repeat('=', $lvl) . ']';
            $end = strpos($this->s, $close, $this->i);
            if ($end === false) $this->fail('Langer ' . $was . ' ohne Ende („' . $close . '“ fehlt)');
            $raw = substr($this->s, $this->i, $end - $this->i);
            $this->i = $end + strlen($close);
            // Wie Lua: ein Zeilenumbruch direkt nach der Klammer zählt nicht mit, alle Zeilenenden werden zu \n
            $raw = (string) preg_replace('/\A(?:\r\n|\n\r|\n|\r)/', '', $raw);
            return (string) preg_replace('/\r\n|\n\r|\r|\n/', "\n", $raw);
        }

        private function name(): string {
            if (!preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $this->s, $m, 0, $this->i)) {
                $ch = mb_substr(substr($this->s, $this->i, 4), 0, 1, 'UTF-8');
                $this->fail('Unerwartetes Zeichen „' . ($ch !== '' ? $ch : '?') . '“');
            }
            $this->i += strlen($m[0]);
            return $m[0];
        }

        private function expect(string $c): void {
            if (($this->s[$this->i] ?? '') !== $c) $this->fail('„' . $c . '“ erwartet');
            $this->i++;
        }

        private function expectAssign(): void {
            if (($this->s[$this->i] ?? '') !== '=' || ($this->s[$this->i + 1] ?? '') === '=') $this->fail('„=“ erwartet');
            $this->i++;
        }

        private function value(): mixed {
            $this->skip();
            $c = $this->s[$this->i] ?? '';
            if ($c === '') $this->fail('Wert erwartet, aber die Datei ist zu Ende');
            if ($c === '"' || $c === "'") return $this->shortStr();
            if ($c === '{') return $this->table();
            if ($c === '[') {
                $lvl = $this->longOpen();
                if ($lvl < 0) $this->fail('Unerwartetes „[“');
                return $this->longBody($lvl);
            }
            if ($c === '-' || $c === '.' || ctype_digit($c)) return $this->number();
            $w = $this->name();
            if ($w === 'true') return true;
            if ($w === 'false') return false;
            if ($w === 'nil') return null;
            $this->fail('„' . $w . '“ ist hier nicht erlaubt – nur Texte, Zahlen, true/false und Tabellen');
        }

        private function shortStr(): string {
            $q = $this->s[$this->i++];
            $out = '';
            while (true) {
                if ($this->i >= $this->n) $this->fail('Text ohne schließendes ' . $q);
                $c = $this->s[$this->i];
                if ($c === $q) {
                    $this->i++;
                    return $out;
                }
                if ($c === "\n" || $c === "\r") $this->fail('Zeilenumbruch in einem Text mit ' . $q . ' – für mehrzeilige Texte [[ … ]] verwenden');
                if ($c !== '\\') {
                    $len = strcspn($this->s, $q . "\\\r\n", $this->i);
                    $out .= substr($this->s, $this->i, $len);
                    $this->i += $len;
                    continue;
                }
                $e = $this->s[$this->i + 1] ?? '';
                $this->i += 2;
                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 't': $out .= "\t"; break;
                    case 'r': $out .= "\r"; break;
                    case 'a': $out .= "\x07"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\f"; break;
                    case 'v': $out .= "\v"; break;
                    case '\\': case '"': case "'": $out .= $e; break;
                    case "\n": case "\r":
                        $out .= "\n";
                        $nx = $this->s[$this->i] ?? '';
                        if (($nx === "\n" || $nx === "\r") && $nx !== $e) $this->i++;
                        break;
                    case 'x':
                        if (!preg_match('/\G[0-9A-Fa-f]{2}/', $this->s, $m, 0, $this->i)) $this->fail('\\x braucht zwei Hex-Ziffern');
                        $out .= chr((int) hexdec($m[0]));
                        $this->i += 2;
                        break;
                    case 'z':
                        $this->i += strspn($this->s, " \t\n\r\f\v", $this->i);
                        break;
                    case 'u':
                        if (!preg_match('/\G\{([0-9A-Fa-f]{1,6})\}/', $this->s, $m, 0, $this->i)) $this->fail('\\u{…} ungültig');
                        $ch = mb_chr((int) hexdec($m[1]), 'UTF-8');
                        if ($ch === false) $this->fail('\\u{' . $m[1] . '} ist kein gültiges Zeichen');
                        $out .= $ch;
                        $this->i += strlen($m[0]);
                        break;
                    default:
                        if ($e !== '' && ctype_digit($e)) {
                            preg_match('/\G\d{1,3}/', $this->s, $m, 0, $this->i - 1);
                            if ((int) $m[0] > 255) $this->fail('Escape \\' . $m[0] . ' ist zu groß');
                            $out .= chr((int) $m[0]);
                            $this->i += strlen($m[0]) - 1;
                            break;
                        }
                        $this->fail('Unbekannte Escape-Sequenz \\' . $e);
                }
            }
        }

        private function number(): int|float {
            $neg = false;
            if ($this->s[$this->i] === '-') {
                $neg = true;
                $this->i++;
                $this->skip();
            }
            if (preg_match('/\G0[xX]([0-9A-Fa-f]+)/', $this->s, $m, 0, $this->i)) {
                $v = hexdec($m[1]);
            } elseif (preg_match('/\G(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?/', $this->s, $m, 0, $this->i)) {
                $v = (ctype_digit($m[0]) && strlen(ltrim($m[0], '0')) <= 18) ? (int) $m[0] : (float) $m[0];
            } else {
                $this->fail('Zahl erwartet');
            }
            $this->i += strlen($m[0]);
            if (preg_match('/\G[A-Za-z0-9_.]/', $this->s, $mm, 0, $this->i)) $this->fail('Ungültige Zahl');
            return $neg ? -$v : $v;
        }

        private function table(): array {
            if (++$this->depth > 40) $this->fail('Tabellen zu tief verschachtelt');
            $this->i++;
            $t = [];
            $pos = 0;
            while (true) {
                $this->skip();
                $c = $this->s[$this->i] ?? '';
                if ($c === '') $this->fail('Tabelle ohne schließendes „}“');
                if ($c === '}') {
                    $this->i++;
                    break;
                }
                $save = $this->i;
                if ($c === '[' && $this->longOpen() < 0) {           // [schlüssel] = wert
                    $this->i++;
                    $k = $this->value();
                    $this->skip();
                    $this->expect(']');
                    $this->skip();
                    $this->expectAssign();
                    $v = $this->value();
                    if (is_float($k) && floor($k) === $k && abs($k) < 1e15) $k = (int) $k;
                    if (!is_int($k) && !is_string($k)) $this->fail('Ungültiger Schlüssel');
                    if ($v !== null) $t[$k] = $v; else unset($t[$k]);
                } else {
                    $this->i = $save;
                    $key = null;
                    if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $this->s, $m, 0, $this->i)) {   // name = wert?
                        $this->i += strlen($m[0]);
                        $this->skip();
                        if (($this->s[$this->i] ?? '') === '=' && ($this->s[$this->i + 1] ?? '') !== '=') {
                            $this->i++;
                            $key = $m[0];
                        } else {
                            $this->i = $save;
                        }
                    }
                    $v = $this->value();
                    if ($key !== null) {
                        if ($v !== null) $t[$key] = $v; else unset($t[$key]);
                    } else {
                        $pos++;
                        if ($v !== null) $t[$pos] = $v;
                    }
                }
                $this->skip();
                $c = $this->s[$this->i] ?? '';
                if ($c === ',' || $c === ';') {
                    $this->i++;
                    continue;
                }
                if ($c === '}') {
                    $this->i++;
                    break;
                }
                $this->fail('„,“ oder „}“ erwartet');
            }
            $this->depth--;
            return $t;
        }
    }
}

// ================================================================ Datenmodell
/** Lua-Liste wie ipairs: Plätze 1, 2, 3 … bis zur ersten Lücke. */
function sw_wdb_seq($t): array {
    if (!is_array($t)) return [];
    $out = [];
    for ($i = 1; array_key_exists($i, $t); $i++) $out[] = $t[$i];
    return $out;
}

function sw_wdb_str($v): string {
    if (is_string($v)) return $v;
    if (is_int($v) || is_float($v)) return (string) $v;
    return '';
}

function sw_wdb_int($v): int {
    if (is_int($v)) return $v;
    if (is_float($v) || (is_string($v) && is_numeric(trim($v)))) return (int) $v;
    return 0;
}

/** Felder einer Tabelle, die das Modell nicht kennt (bleiben beim Speichern erhalten). */
function sw_wdb_rest(array $t, array $known): array {
    $out = [];
    foreach ($t as $k => $v) {
        if (is_string($k) && in_array($k, $known, true)) continue;
        $out[$k] = $v;
    }
    return $out;
}

/** Aus den Zuweisungen der Datei das Modell bauen – feste Felder, feste Reihenfolge (damit === vergleichen kann). */
function sw_wdb_model(array $g): array {
    $d = $g['WDB_DATA'] ?? null;
    if (!is_array($d)) throw new RuntimeException('In der Datei fehlt die Tabelle WDB_DATA = { … }.');
    $m = ['motd' => sw_wdb_str($d['motd'] ?? ''), 'hinweis' => sw_wdb_str($d['hinweis'] ?? ''), 'kategorien' => [], 'artikel' => []];
    foreach (sw_wdb_seq($d['kategorien'] ?? null) as $k) {
        if (!is_array($k)) continue;
        $m['kategorien'][] = [
            'name' => sw_wdb_str($k['name'] ?? ''),
            'unter' => array_map('sw_wdb_str', sw_wdb_seq($k['unter'] ?? null)),
            'symbol' => sw_wdb_str($k['symbol'] ?? ''),
            'extra' => sw_wdb_rest($k, ['name', 'unter', 'symbol']),
        ];
    }
    foreach (sw_wdb_seq($d['artikel'] ?? null) as $a) {
        if (!is_array($a)) continue;
        $id = $a['id'] ?? null;
        $m['artikel'][] = [
            'id' => (is_int($id) || is_float($id) || (is_string($id) && is_numeric($id))) ? (int) $id : null,
            'titel' => sw_wdb_str($a['titel'] ?? ''),
            'kat' => sw_wdb_int($a['kat'] ?? 0),
            'unter' => sw_wdb_int($a['unter'] ?? 0),
            'oft' => ($a['oft'] ?? false) !== false,   // wie im Spiel: alles außer nil/false zählt
            'neu' => ($a['neu'] ?? false) !== false,
            'stichworte' => sw_wdb_str($a['stichworte'] ?? ''),
            'text' => sw_wdb_str($a['text'] ?? ''),
            'extra' => sw_wdb_rest($a, ['id', 'titel', 'kat', 'unter', 'oft', 'neu', 'stichworte', 'text']),
        ];
    }
    $m['extra'] = sw_wdb_rest($d, ['motd', 'hinweis', 'kategorien', 'artikel']);
    unset($g['WDB_DATA']);
    $m['globals'] = $g;
    return $m;
}

/** Modell zurück in die Lua-Form (Listen ab 1) – nur für sw_wdb_norm(). */
function sw_wdb_globals(array $m): array {
    $d = ['motd' => (string) ($m['motd'] ?? '')];
    if ((string) ($m['hinweis'] ?? '') !== '') $d['hinweis'] = (string) $m['hinweis'];
    $d['kategorien'] = [];
    foreach (array_values((array) ($m['kategorien'] ?? [])) as $i => $k) {
        $u = [];
        foreach (array_values((array) ($k['unter'] ?? [])) as $j => $x) $u[$j + 1] = (string) $x;
        $t = ['name' => (string) ($k['name'] ?? ''), 'unter' => $u];
        if ((string) ($k['symbol'] ?? '') !== '') $t['symbol'] = (string) $k['symbol'];
        $d['kategorien'][$i + 1] = $t + (array) ($k['extra'] ?? []);
    }
    $d['artikel'] = [];
    foreach (array_values((array) ($m['artikel'] ?? [])) as $i => $a) {
        $t = isset($a['id']) ? ['id' => (int) $a['id']] : [];
        $t += ['titel' => (string) ($a['titel'] ?? ''), 'kat' => (int) ($a['kat'] ?? 0), 'unter' => (int) ($a['unter'] ?? 0)];
        if (!empty($a['oft'])) $t['oft'] = true;
        if (!empty($a['neu'])) $t['neu'] = true;
        $t += ['stichworte' => (string) ($a['stichworte'] ?? ''), 'text' => (string) ($a['text'] ?? '')];
        $d['artikel'][$i + 1] = $t + (array) ($a['extra'] ?? []);
    }
    return ['WDB_DATA' => $d + (array) ($m['extra'] ?? [])] + (array) ($m['globals'] ?? []);
}

/** Modell in die kanonische Form bringen (dieselbe, die sw_wdb_parse() liefert). */
function sw_wdb_norm(array $m): array {
    return sw_wdb_model(sw_wdb_globals($m));
}

/** Lua-Quelltext → Modell (wirft RuntimeException mit Zeilennummer). */
function sw_wdb_parse(string $src): array {
    return sw_wdb_model(Sw_Wdb_Lua::parse($src));
}

// ================================================================ Lua schreiben
const SW_WDB_LUA_KEYWORDS = ['and', 'break', 'do', 'else', 'elseif', 'end', 'false', 'for', 'function', 'goto', 'if', 'in',
    'local', 'nil', 'not', 'or', 'repeat', 'return', 'then', 'true', 'until', 'while'];

/** Text in "…" – nur Escapes, die jedes Lua (5.1 bis 5.4, LuaJIT) versteht. */
function sw_wdb_lua_str(string $s): string {
    $out = '"';
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        $o = ord($c);
        if ($c === '\\') $out .= '\\\\';
        elseif ($c === '"') $out .= '\\"';
        elseif ($c === "\n") $out .= '\\n';
        elseif ($c === "\r") $out .= '\\r';
        elseif ($c === "\t") $out .= '\\t';
        elseif ($o < 32 || $o === 127) $out .= sprintf('\\%03d', $o);
        else $out .= $c;
    }
    return $out . '"';
}

/** Mehrzeiliger Text als [[ … ]] – mit so vielen = wie nötig, damit „]]“ im Text die Klammer nicht schließt
 *  (und ohne [[ im Text bei Ebene 0, weil Lua 5.1 das als verschachtelt ablehnt). */
function sw_wdb_lua_long(string $t): string {
    for ($n = 0; ; $n++) {
        $eq = str_repeat('=', $n);
        $close = ']' . $eq . ']';
        if ($n === 0 && str_contains($t, '[[')) continue;
        if (strpos($t . $close, $close) === strlen($t)) return '[' . $eq . "[\n" . $t . $close;
    }
}

function sw_wdb_lua_text(string $t): string {
    if ($t === '' || str_contains($t, "\r")) return sw_wdb_lua_str($t);   // \r überlebt keinen langen Text
    return sw_wdb_lua_long($t);
}

function sw_wdb_lua_key($k): string {
    if (is_int($k)) return '[' . $k . ']';
    $k = (string) $k;
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k) && !in_array($k, SW_WDB_LUA_KEYWORDS, true)) return $k;
    return '[' . sw_wdb_lua_str($k) . ']';
}

/** Beliebiger Wert (für unbekannte Felder, die erhalten bleiben). */
function sw_wdb_lua_val($v): string {
    if ($v === null) return 'nil';
    if (is_bool($v)) return $v ? 'true' : 'false';
    if (is_int($v)) return (string) $v;
    if (is_float($v)) {
        if (!is_finite($v)) return '0';
        $s = sprintf('%.17g', $v);
        return preg_match('/[.eEn]/', $s) ? $s : $s . '.0';
    }
    if (is_string($v)) return (str_contains($v, "\n") && !str_contains($v, "\r")) ? sw_wdb_lua_long($v) : sw_wdb_lua_str($v);
    if (is_array($v)) {
        $parts = [];
        $n = 1;
        foreach ($v as $k => $x) {
            if ($k === $n) {
                $parts[] = sw_wdb_lua_val($x);
                $n++;
                continue;
            }
            $parts[] = sw_wdb_lua_key($k) . ' = ' . sw_wdb_lua_val($x);
        }
        return $parts ? '{ ' . implode(', ', $parts) . ' }' : '{}';
    }
    return 'nil';
}

function sw_wdb_lua_list(array $l): string {
    return $l ? '{ ' . implode(', ', array_map(fn($x) => sw_wdb_lua_str((string) $x), $l)) . ' }' : '{}';
}

/** Modell → Artikel.lua (gleiches Layout wie die von Hand gepflegte Datei). */
function sw_wdb_to_lua(array $m, string $header = SW_WDB_HEADER): string {
    $header = rtrim($header);
    $o = ($header !== '' ? $header . "\n\n" : '') . "WDB_DATA = {\n";
    $o .= "\tmotd = " . sw_wdb_lua_str($m['motd']) . ",\n";
    if ($m['hinweis'] !== '') $o .= "\thinweis = " . sw_wdb_lua_str($m['hinweis']) . ",\n";

    $o .= "\n\tkategorien = {\n";
    $w = 0;
    foreach ($m['kategorien'] as $k) $w = max($w, mb_strlen(sw_wdb_lua_str($k['name']), 'UTF-8'));
    foreach ($m['kategorien'] as $k) {
        $name = sw_wdb_lua_str($k['name']);
        $o .= "\t\t{ name = " . $name . ',' . str_repeat(' ', $w - mb_strlen($name, 'UTF-8') + 1) . 'unter = ' . sw_wdb_lua_list($k['unter']);
        if ($k['symbol'] !== '') $o .= ', symbol = ' . sw_wdb_lua_str($k['symbol']);
        foreach ($k['extra'] as $key => $v) $o .= ', ' . sw_wdb_lua_key($key) . ' = ' . sw_wdb_lua_val($v);
        $o .= " },\n";
    }
    $o .= "\t},\n\n\tartikel = {\n";
    foreach ($m['artikel'] as $a) {
        $f = [];
        if ($a['id'] !== null) $f[] = 'id = ' . $a['id'];
        $f[] = 'kat = ' . $a['kat'];
        $f[] = 'unter = ' . $a['unter'];
        if ($a['oft']) $f[] = 'oft = true';
        if ($a['neu']) $f[] = 'neu = true';
        $o .= "\t\t{\n"
            . "\t\t\ttitel = " . sw_wdb_lua_str($a['titel']) . ",\n"
            . "\t\t\t" . implode(', ', $f) . ",\n"
            . "\t\t\tstichworte = " . sw_wdb_lua_str($a['stichworte']) . ",\n"
            . "\t\t\ttext = " . sw_wdb_lua_text($a['text']) . ",\n";
        foreach ($a['extra'] as $key => $v) $o .= "\t\t\t" . sw_wdb_lua_key($key) . ' = ' . sw_wdb_lua_val($v) . ",\n";
        $o .= "\t\t},\n";
    }
    $o .= "\t},\n";
    foreach ($m['extra'] as $key => $v) $o .= "\n\t" . sw_wdb_lua_key($key) . ' = ' . sw_wdb_lua_val($v) . ",\n";
    $o .= "};\n";
    foreach ($m['globals'] as $name => $v) {
        if (is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) $o .= "\n" . $name . ' = ' . sw_wdb_lua_val($v) . ";\n";
    }
    return $o;
}

/** Kopfkommentar einer vorhandenen Datei (oder der Standard-Kopf). */
function sw_wdb_header(string $src): string {
    $h = $src !== '' ? rtrim(Sw_Wdb_Lua::header($src)) : '';
    return $h !== '' ? $h : SW_WDB_HEADER;
}

// ================================================================ Laden mit Zwischenspeicher
/** Die Datei, die gelesen und gespeichert wird: die eigene Fassung in SW_WDB_EIGEN_DIR (beim ersten Zugriff aus der Git-Fassung kopiert),
 *  sonst – ohne eingebundenen Ordner – die Git-Fassung selbst. Das Spiel nimmt dieselbe Reihenfolge (Wissensdatenbank.lua). */
function sw_wdb_file(): string {
    static $pfad = null;
    if ($pfad === null) {
        $standard = SW_WDB_DIR . '/Artikel.lua';
        $eigen = SW_WDB_EIGEN_DIR . '/Artikel.lua';
        $pfad = $standard;
        if (is_dir(SW_WDB_EIGEN_DIR) && is_writable(SW_WDB_EIGEN_DIR)) {
            if (!is_file($eigen) && is_readable($standard)) @copy($standard, $eigen);
            if (is_file($eigen)) $pfad = $eigen;
        }
    }
    return (string) apply_filters('sw_wdb_file', $pfad);
}

/** Eigene Fassung durch die Git-Fassung ersetzen (neue Standard-Artikel aus einem Update übernehmen). Die bisherige Datei wird vorher gesichert. */
function sw_wdb_standard_wiederherstellen(): string {
    $standard = SW_WDB_DIR . '/Artikel.lua';
    $eigen = SW_WDB_EIGEN_DIR . '/Artikel.lua';
    if (!is_readable($standard)) return 'Die Git-Fassung ' . $standard . ' ist nicht lesbar.';
    if (!is_dir(SW_WDB_EIGEN_DIR) || !is_writable(SW_WDB_EIGEN_DIR)) return 'Der Ordner ' . SW_WDB_EIGEN_DIR . ' ist nicht eingebunden oder nicht beschreibbar.';
    $bdir = sw_wdb_backup_dir();
    if (is_file($eigen) && ($bdir === '' || !sw_wdb_backup((string) file_get_contents($eigen), $bdir))) return 'Die bisherige Fassung ließ sich nicht sichern – nichts geändert.';
    if (!sw_wdb_write_atomic($eigen, (string) file_get_contents($standard))) return 'Schreiben fehlgeschlagen – nichts geändert.';
    return '';
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-wissen standard', function () {
        $f = sw_wdb_standard_wiederherstellen();
        $f === '' ? WP_CLI::success('Eigene Fassung durch die Git-Fassung ersetzt (die vorherige liegt in uploads/sw-wissen).') : WP_CLI::error($f);
    });
}

function sw_wdb_opt(string $file): string {
    return 'sw_wdb_cache_' . substr(md5($file), 0, 10);
}

/**
 * Aktueller Stand: ['ok' => Datei gültig, 'data' => Modell oder null, 'error' => Text, 'mtime' => int, 'stale' => alter Stand].
 * Neu gelesen wird nur, wenn sich Änderungszeit, Größe oder Inode geändert haben.
 */
function sw_wdb_load(bool $fresh = false): array {
    static $memo = [];
    $file = sw_wdb_file();
    if (!$fresh && isset($memo[$file])) return $memo[$file];
    clearstatcache(true, $file);
    $opt = sw_wdb_opt($file);
    $st = @stat($file);
    if (!$st || !is_readable($file)) {
        $good = get_option($opt . '_gut');
        return $memo[$file] = ['ok' => false, 'data' => is_array($good) ? $good['data'] : null,
            'error' => 'Die Datei ' . $file . ' fehlt oder ist nicht lesbar.', 'mtime' => is_array($good) ? (int) $good['mtime'] : 0, 'stale' => is_array($good)];
    }
    $sig = $st['mtime'] . '|' . $st['size'] . '|' . $st['ino'];
    $c = get_option($opt);
    if (!is_array($c) || ($c['sig'] ?? '') !== $sig) {
        $src = @file_get_contents($file);
        $c = ['sig' => $sig, 'mtime' => (int) $st['mtime'], 'data' => null, 'error' => ''];
        try {
            if ($src === false) throw new RuntimeException('Die Datei lässt sich nicht lesen.');
            $c['data'] = sw_wdb_parse($src);
            update_option($opt . '_gut', ['data' => $c['data'], 'mtime' => $c['mtime']], false);
        } catch (Throwable $e) {
            $c['error'] = $e->getMessage();
            error_log('[sw-wissen] ' . $file . ': ' . $e->getMessage());
        }
        update_option($opt, $c, false);
    }
    if ($c['error'] === '') return $memo[$file] = ['ok' => true, 'data' => $c['data'], 'error' => '', 'mtime' => (int) $c['mtime'], 'stale' => false];
    $good = get_option($opt . '_gut');
    return $memo[$file] = ['ok' => false, 'data' => is_array($good) ? $good['data'] : null, 'error' => (string) $c['error'],
        'mtime' => is_array($good) ? (int) $good['mtime'] : 0, 'stale' => is_array($good)];
}

// ================================================================ Aufbereitung für die Seite
function sw_wdb_page_slug(): string {
    return defined('SW_SW_FEATURES') && !empty(SW_SW_FEATURES['wissen'][3]) ? (string) SW_SW_FEATURES['wissen'][3] : 'wissen';
}

function sw_wdb_url(string $slug = ''): string {
    return home_url('/' . sw_wdb_page_slug() . '/') . ($slug !== '' ? '?artikel=' . rawurlencode($slug) : '');
}

function sw_wdb_icon(string $name, string $class = 'sw-wdb-ico', string $alt = '', string $size = 'medium'): string {
    $px = $size === 'large' ? 56 : 36;
    return '<img class="' . esc_attr($class) . '" src="' . esc_url(home_url('/zam/images/wow/icons/' . $size . '/' . $name . '.jpg'))
        . '" alt="' . esc_attr($alt) . '" width="' . $px . '" height="' . $px . '" loading="lazy" decoding="async">';
}

function sw_wdb_kat_icon(array $m, int $kat): string {
    $sym = (string) ($m['kategorien'][$kat - 1]['symbol'] ?? '');
    if ($sym !== '' && preg_match('/^[a-z0-9_]+$/', $sym)) return $sym;
    $list = SW_WDB_ICON['kat'];
    return $kat >= 1 ? $list[($kat - 1) % count($list)] : 'inv_misc_note_06';
}

function sw_wdb_slug(string $title): string {
    $s = strtr(mb_strtolower($title, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = trim(substr(sanitize_title_with_dashes(remove_accents($s), '', 'save'), 0, 80), '-');
    return $s !== '' ? $s : 'artikel';
}

/** Für die Suche: klein, ohne Umlaute/Akzente (ä → a, ß → ss), Leerraum zusammengefasst. Gegenstück: fold() in wissen.js. */
function sw_wdb_fold(string $s): string {
    $s = strtr(mb_strtolower($s, 'UTF-8'), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
    return trim((string) preg_replace('/\s+/u', ' ', remove_accents($s)));
}

function sw_wdb_q(string $q): string {
    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($q))), 0, 60);
}

/** Suchwörter (gefaltet oder nur klein), höchstens 8. Gegenstück: words() in wissen.js. */
function sw_wdb_words(string $q, bool $fold = true): array {
    $w = preg_split('/[\s,;:!?"„“()\/]+/u', $fold ? sw_wdb_fold($q) : mb_strtolower($q, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_slice(array_values(array_unique($w)), 0, 8);
}

/** Text ohne Formatierung (für Suche und Ausschnitte). */
function sw_wdb_plain(string $text): string {
    $out = [];
    foreach (explode("\n", $text) as $l) {
        $l = trim($l);
        if ($l === '') continue;
        if (str_starts_with($l, '# ') || str_starts_with($l, '- ')) $l = substr($l, 2);
        $out[] = str_replace('`', '', $l);
    }
    return implode(' ', $out);
}

/** Erste Textzeile (keine Überschrift) als kurzer Anreißer. */
function sw_wdb_teaser(string $text, int $len = 110): string {
    foreach (explode("\n", $text) as $l) {
        $l = trim($l);
        if ($l === '' || str_starts_with($l, '# ')) continue;
        if (str_starts_with($l, '- ')) $l = substr($l, 2);
        return sw_wdb_cut(str_replace('`', '', $l), $len);
    }
    return '';
}

/** Artikel mit Slug, Pfad, Klartext und Suchfeldern (pro Aufruf einmal gebaut). */
/** Platzhalter ({stufe}, {erweiterung} …) für die Anzeige auflösen – gespeichert bleibt der Text mit Platzhaltern. */
function sw_wdb_ph(string $t): string {
    return function_exists('sw_wg_platzhalter') ? sw_wg_platzhalter($t) : $t;
}
/** SW-2: Artikel mit system = "belagerung" (lebensglut, seelenfaden, hueter) nur, solange das System an ist. */
function sw_wdb_system_an(array $a): bool {
    $sys = (string) ($a['extra']['system'] ?? $a['system'] ?? '');
    return $sys === '' || !function_exists('sw_system_an') || sw_system_an($sys);
}
function sw_wdb_view(array $m): array {
    static $memo = [];
    $key = md5(serialize($m['artikel']) . serialize($m['kategorien']) . serialize(get_option('sw_systeme', [])));
    if (isset($memo[$key])) return $memo[$key];
    $arts = [];
    $slugs = [];
    $ids = [];
    foreach ($m['artikel'] as $i => $a) {
        if (!sw_wdb_system_an($a)) continue;   // SW-2: Artikel eines abgeschalteten Bot-Systems
        $base = sw_wdb_slug($a['titel']);
        $slug = ctype_digit($base) ? $base . '-a' : $base;
        for ($n = 2; isset($slugs[$slug]); $n++) $slug = $base . '-' . $n;
        $slugs[$slug] = $i;
        $ids[$a['id'] ?? $i + 1] ??= $i;   // wie im Spiel: id oder Position
        $k = $m['kategorien'][$a['kat'] - 1] ?? null;
        $pfad = [(string) ($k['name'] ?? ''), $k ? (string) ($k['unter'][$a['unter'] - 1] ?? '') : ''];
        $a['text'] = sw_wdb_ph((string) $a['text']);
        $plain = sw_wdb_plain($a['text']);
        $arts[$i] = $a + ['nr' => $i + 1, 'slug' => $slug, 'pfad' => $pfad, 'plain' => $plain,
            'f' => [sw_wdb_fold($a['titel']), sw_wdb_fold($a['stichworte'] . ' ' . implode(' ', $pfad)), sw_wdb_fold($plain)]];
    }
    $arts = sw_wdb_rang_anwenden($arts);   // „Oft gefragt“ / „Kürzlich aktualisiert“ aus der Nutzung (siehe unten)
    return $memo[$key] = ['artikel' => $arts, 'slugs' => $slugs, 'ids' => $ids];
}

/** Frühere Artikel-Slugs → heutiger Slug, damit alte Links weiter funktionieren. */
const SW_WDB_ALTE_SLUGS = ['fraktionskrieg-und-stadtmoral' => 'fraktionskrieg'];   // SW-2

function sw_wdb_find_article(array $v, string $ref): ?array {
    if ($ref === '') return null;
    $ref = SW_WDB_ALTE_SLUGS[$ref] ?? $ref;
    if (isset($v['slugs'][$ref])) return $v['artikel'][$v['slugs'][$ref]];
    if (ctype_digit($ref) && isset($v['ids'][(int) $ref])) return $v['artikel'][$v['ids'][(int) $ref]];
    return null;
}

/** Der Artikel aus ?artikel= (oder null). */
function sw_wdb_current(): ?array {
    static $done = false, $a = null;
    if ($done) return $a;
    $done = true;
    $ref = sanitize_title(wp_unslash((string) ($_GET['artikel'] ?? '')));
    $st = sw_wdb_load();
    if ($ref === '' || !$st['data']) return null;
    return $a = sw_wdb_find_article(sw_wdb_view($st['data']), $ref);
}

/** Inline-Formatierung: `Befehl` → Code; Website-Pfade wie „/boerse/“ außerhalb von Code → Link (sw_wdb_weblinks). */
function sw_wdb_inline(string $s): string {
    $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $h = '';
    foreach (preg_split('/(`[^`]+`)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s] as $i => $t) {
        $h .= $i % 2 ? '<code class="sw-wdb-cmd">' . substr($t, 1, -1) . '</code>' : sw_wdb_weblinks($t);
    }
    return $h;
}

/** Artikeltext → HTML: „# Überschrift“, „- Aufzählung“, Leerzeile = neuer Absatz. Gegenstück: format() in wissen.js. */
function sw_wdb_format(string $text): string {
    $h = '';
    $list = false;
    $para = false;
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '# ')) {
            if ($para) $h .= '</p>';
            if ($list) $h .= '</ul>';
            $para = $list = false;
            if ($line !== '') $h .= '<h3>' . sw_wdb_inline(substr($line, 2)) . '</h3>';
            continue;
        }
        if (str_starts_with($line, '- ')) {
            if ($para) $h .= '</p>';
            $para = false;
            if (!$list) $h .= '<ul>';
            $list = true;
            $h .= '<li>' . sw_wdb_inline(substr($line, 2)) . '</li>';
            continue;
        }
        if ($list) $h .= '</ul>';
        $list = false;
        $h .= ($para ? '<br>' : '<p>') . sw_wdb_inline($line);
        $para = true;
    }
    if ($para) $h .= '</p>';
    if ($list) $h .= '</ul>';
    return $h;
}

/** Suche: alle Wörter müssen vorkommen; Titel zählt mehr als Stichworte, die mehr als Text. Gegenstück: find() in wissen.js. */
function sw_wdb_find(array $v, string $q, int $limit = 0): array {
    $words = sw_wdb_words($q);
    if (!$words || mb_strlen(sw_wdb_q($q)) < SW_WDB_MIN) return [];
    $raw = sw_wdb_words($q, false);
    $hits = [];
    foreach ($v['artikel'] as $a) {
        [$t, $w, $x] = $a['f'];
        $score = 0;
        foreach ($words as $wd) {
            $s = 0;
            $p = strpos($t, $wd);
            if ($p !== false) $s += ($p === 0 || $t[$p - 1] === ' ') ? 12 : 8;
            if (str_contains($w, $wd)) $s += 5;
            $c = substr_count($x, $wd);
            if ($c) $s += 1 + min($c, 3);
            if (!$s) continue 2;
            $score += $s;
        }
        if ($a['oft']) $score++;
        $hits[] = [$a, $score, sw_wdb_snippet($a['plain'], $raw)];
    }
    usort($hits, fn($x, $y) => [$y[1], $x[0]['nr']] <=> [$x[1], $y[0]['nr']]);
    return $limit ? array_slice($hits, 0, $limit) : $hits;
}

function sw_wdb_snippet(string $plain, array $words, int $len = 150): string {
    $pos = false;
    foreach ($words as $w) {
        $p = mb_stripos($plain, $w, 0, 'UTF-8');
        if ($p !== false && ($pos === false || $p < $pos)) $pos = $p;
    }
    if ($pos === false || $pos < 50) return sw_wdb_cut($plain, $len);
    $start = $pos - 40;
    $sp = mb_strpos($plain, ' ', $start, 'UTF-8');   // am Wortanfang beginnen
    if ($sp !== false && $sp < $pos) $start = $sp + 1;
    return '… ' . sw_wdb_cut(mb_substr($plain, $start, null, 'UTF-8'), $len);
}

/** Auf höchstens $len Zeichen kürzen, möglichst an einer Wortgrenze. Gegenstück: cut() in wissen.js. */
function sw_wdb_cut(string $s, int $len): string {
    if (mb_strlen($s, 'UTF-8') <= $len) return $s;
    $c = mb_substr($s, 0, $len - 1, 'UTF-8');
    $sp = mb_strrpos($c, ' ', 0, 'UTF-8');
    if ($sp !== false && $sp > $len * 0.6) $c = mb_substr($c, 0, $sp, 'UTF-8');
    return preg_replace('/[\s,;:\-–]+$/u', '', $c) . ' …';
}

/** Suchwörter im (schon escapten) Text markieren. */
function sw_wdb_mark(string $html, array $words): string {
    $words = array_filter($words, fn($w) => mb_strlen($w) >= SW_WDB_MIN);
    if (!$words) return $html;
    usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $re = '/(' . implode('|', array_map(fn($w) => preg_quote(htmlspecialchars($w, ENT_QUOTES, 'UTF-8'), '/'), $words)) . ')/iu';
    return (string) (preg_replace($re, '<mark>$1</mark>', $html) ?? $html);
}

// ================================================================ Seite /wissen/
function sw_wdb_badges(array $a, bool $long = false): string {
    $h = '';
    if ($a['neu']) {
        $h .= '<span class="sw-wdb-badge is-neu" title="Kürzlich aktualisiert">' . sw_wdb_icon(SW_WDB_ICON['neu'], 'sw-wdb-ico-xs')
            . ($long ? 'Kürzlich aktualisiert' : 'Aktualisiert') . '</span>';
    }
    return $h;
}

function sw_wdb_flame(): string {
    return sw_wdb_icon(SW_WDB_ICON['oft'], 'sw-wdb-ico-xs sw-wdb-flame', 'Oft gefragt');
}

function sw_wdb_search_form(string $q, bool $hero = true): string {
    return '<form class="sw-wdb-search' . ($hero ? '' : ' is-small') . '" role="search" method="get" action="' . esc_url(sw_wdb_url()) . '"' . ($hero ? ' data-wdb-search' : '') . '>'
        . '<label for="sw-wdb-q' . ($hero ? '' : '2') . '" class="sw-wdb-sr">In der Wissensdatenbank suchen</label>'
        . '<input id="sw-wdb-q' . ($hero ? '' : '2') . '" type="search" name="s" value="' . esc_attr($q) . '" maxlength="60" autocomplete="off" enterkeyhint="search" '
        . 'placeholder="Wonach suchst du?">'
        . '<button type="submit">Suchen</button></form>';
}

/** Beispiel-Suchen unter dem Suchfeld – nur Begriffe, die auch etwas finden. Ohne Skript normale Links (?s=). */
function sw_wdb_tipps(array $v): string {
    $out = [];
    foreach (['feststecken', 'Reiten', 'Bots', 'Sprachchat', 'GM', 'Gold'] as $w) {
        if (count($out) >= 4) break;
        if (sw_wdb_find($v, $w, 1)) $out[] = '<a href="' . esc_url(add_query_arg('s', $w, sw_wdb_url())) . '" data-wdb-tipp>' . esc_html($w) . '</a>';
    }
    $h = $out ? '<p class="sw-wdb-tipps">Zum Beispiel: ' . implode(' ', $out) . '</p>' : '';
    $qi = [];
    foreach (['Hogger', 'Leinenstoff', 'Kupfererz', 'Defias'] as $w) {
        $qi[] = '<a href="' . esc_url(add_query_arg('s', $w, sw_wdb_url())) . '" data-wdb-tipp>' . esc_html($w) . '</a>';
    }
    return $h . '<p class="sw-wdb-tipps">Quests &amp; Gegenstände: ' . implode(' ', $qi) . '</p>';
}

function sw_wdb_ingame(): string {
    return '<aside class="sw-wdb-ingame">' . sw_wdb_icon(SW_WDB_ICON['spiel'], 'sw-wdb-ico') . '<p><strong>Auch im Spiel:</strong> '
        . 'Fragezeichen im Mikromenü → Wissensdatenbank. Dort stehen dieselben Artikel – und über „Einen GM sprechen“ erreichst du direkt die Spielleitung. '
        . 'Den Almanach öffnest du im Questlog über „Almanach“, mit Alt-Klick auf Gegenstände oder mit <code class="sw-wdb-cmd">/almanach</code> und <code class="sw-wdb-cmd">/ih</code>.</p></aside>';
}

function sw_wdb_results_html(array $v, string $q): string {
    $q = sw_wdb_q($q);
    if (mb_strlen($q) < SW_WDB_MIN) return '<p class="sw-muted">Bitte mindestens ' . SW_WDB_MIN . ' Zeichen eingeben.</p>';
    $hits = sw_wdb_find($v, $q);
    if (!$hits) {
        return '<p class="sw-wdb-none">Nichts gefunden zu „' . esc_html($q) . '“. Versuch es mit einem anderen Wort – '
            . 'oder frag im Spiel über „Einen GM sprechen“ nach.</p>';
    }
    $raw = sw_wdb_words($q, false);
    $h = '<p class="sw-wdb-count">' . count($hits) . ' Artikel zu „' . esc_html($q) . '“</p><ol class="sw-wdb-hits">';
    foreach ($hits as [$a, , $snip]) {
        $h .= '<li><a href="' . esc_url(sw_wdb_url($a['slug'])) . '"><span class="sw-wdb-hit-t">' . ($a['oft'] ? sw_wdb_flame() : '')
            . sw_wdb_mark(esc_html($a['titel']), $raw) . '</span>' . sw_wdb_badges($a)
            . '<span class="sw-wdb-hit-p">' . esc_html(implode(' › ', array_filter($a['pfad'], 'strlen'))) . '</span>'
            . '<span class="sw-wdb-hit-s">' . sw_wdb_mark(esc_html($snip), $raw) . '</span></a></li>';
    }
    return $h . '</ol>';
}

function sw_wdb_item(array $a): string {
    return '<li><a href="' . esc_url(sw_wdb_url($a['slug'])) . '">' . ($a['oft'] ? sw_wdb_flame() : '') . esc_html($a['titel']) . '</a>'
        . sw_wdb_badges($a) . '</li>';
}

function sw_wdb_render_index(array $st, string $q): string {
    $m = $st['data'];
    $v = sw_wdb_view($m);
    $motd = $m['motd'] !== '' ? sw_wdb_ph($m['motd']) : 'Hilfe, Befehle und Server-Infos findest du hier.';
    $h = '<header class="sw-wdb-hero">' . sw_wdb_icon(SW_WDB_ICON['buch'], 'sw-wdb-ico-lg', '', 'large')
        . '<div class="sw-wdb-hero-t"><p class="sw-wdb-kicker">Hilfe-Center</p><p class="sw-wdb-motd">' . esc_html($motd) . '</p></div>'
        . sw_wdb_search_form($q) . sw_wdb_tipps($v) . '</header>';
    if ($m['hinweis'] !== '') $h .= '<p class="sw-wdb-hinweis" role="note"><strong>Hinweis:</strong> ' . esc_html(sw_wdb_ph($m['hinweis'])) . '</p>';

    $treffer = '';
    if ($q !== '') {
        $db = sw_wdb_hilfe_results_html($q);
        $treffer = ($db !== '' && mb_strlen($q) >= SW_WDB_MIN && !sw_wdb_find($v, $q, 1)) ? $db : sw_wdb_results_html($v, $q) . $db;
    }
    $h .= '<section class="sw-wdb-results" data-wdb-results aria-live="polite"' . ($q === '' ? ' hidden' : '') . '>' . $treffer . '</section>';

    $h .= '<div class="sw-wdb-browse" data-wdb-browse>';
    $oft = array_filter($v['artikel'], fn($a) => $a['oft']);
    uasort($oft, fn($x, $y) => [$x['platz'] ?: PHP_INT_MAX, $x['nr']] <=> [$y['platz'] ?: PHP_INT_MAX, $y['nr']]);
    if ($oft) {
        $h .= '<section class="sw-wdb-sec" aria-labelledby="wdb-oft"><h2 id="wdb-oft">' . sw_wdb_icon(SW_WDB_ICON['oft'], 'sw-wdb-ico-h') . 'Oft gefragt</h2>'
            . '<ul class="sw-wdb-oft">';
        foreach ($oft as $a) {
            $h .= '<li><a href="' . esc_url(sw_wdb_url($a['slug'])) . '">' . sw_wdb_icon(SW_WDB_ICON['oft'], 'sw-wdb-ico-xs sw-wdb-oft-ico')
                . '<strong>' . esc_html($a['titel']) . '</strong>' . sw_wdb_badges($a)
                . '<span class="sw-wdb-teaser">' . esc_html(sw_wdb_teaser($a['text'])) . '</span>'
                . '<span class="sw-wdb-hit-p">' . esc_html(implode(' › ', array_filter($a['pfad'], 'strlen'))) . '</span></a></li>';
        }
        $h .= '</ul></section>';
    }

    $h .= '<a class="sw-wdb-atlas-teaser" href="' . esc_url(sw_wdb_almanach_url()) . '">' . sw_wdb_icon('inv_misc_map_01', 'sw-wdb-ico')
        . '<span><strong>Almanach</strong><span>Alle Quests, Gegenstände, Gegner und Gebiete dieses Servers – mit Karten, Fundorten, Dropchancen und dem Azeroth-Atlas</span></span><span aria-hidden="true">→</span></a>';
    $h .= '<section class="sw-wdb-sec" aria-labelledby="wdb-themen"><h2 id="wdb-themen">Alle Themen</h2><div class="sw-wdb-cats">';
    $placed = [];
    foreach ($m['kategorien'] as $ki => $k) {
        $kn = $ki + 1;
        $in = array_filter($v['artikel'], fn($a) => $a['kat'] === $kn);
        $h .= '<article class="sw-wdb-cat" id="wdb-kat-' . $kn . '"><header>' . sw_wdb_icon(sw_wdb_kat_icon($m, $kn), 'sw-wdb-ico')
            . '<h3>' . esc_html($k['name']) . '</h3><span class="sw-wdb-n">' . count($in) . '</span></header>';
        if (!$in) $h .= '<p class="sw-muted">Noch keine Artikel.</p>';
        foreach ($k['unter'] as $ui => $un) {
            $list = array_filter($in, fn($a) => $a['unter'] === $ui + 1);
            if (!$list) continue;
            $h .= '<h4>' . esc_html($un) . '</h4><ul>';
            foreach ($list as $a) {
                $h .= sw_wdb_item($a);
                $placed[$a['nr']] = true;
            }
            $h .= '</ul>';
        }
        $rest = array_filter($in, fn($a) => !isset($placed[$a['nr']]));
        if ($rest) {
            $h .= '<ul>';
            foreach ($rest as $a) {
                $h .= sw_wdb_item($a);
                $placed[$a['nr']] = true;
            }
            $h .= '</ul>';
        }
        $h .= '</article>';
    }
    $lost = array_filter($v['artikel'], fn($a) => !isset($placed[$a['nr']]));
    if ($lost) {
        $h .= '<article class="sw-wdb-cat"><header>' . sw_wdb_icon('inv_misc_note_06', 'sw-wdb-ico') . '<h3>Sonstiges</h3><span class="sw-wdb-n">'
            . count($lost) . '</span></header><ul>';
        foreach ($lost as $a) $h .= sw_wdb_item($a);
        $h .= '</ul></article>';
    }
    $h .= '</div></section></div>';

    $h .= sw_wdb_ingame();
    if ($st['mtime']) {
        $h .= '<p class="sw-wdb-stand">Stand: ' . esc_html(wp_date('j. F Y', $st['mtime'])) . ' · ' . count($v['artikel']) . ' Artikel</p>';
    }

    // Daten für die Suche ohne Neuladen (wissen.js)
    $idx = ['base' => sw_wdb_url(), 'min' => SW_WDB_MIN, 'db' => rest_url('sw/v1/wissen/suche'),
        'ico' => ['oft' => home_url('/zam/images/wow/icons/medium/' . SW_WDB_ICON['oft'] . '.jpg'),
                  'neu' => home_url('/zam/images/wow/icons/medium/' . SW_WDB_ICON['neu'] . '.jpg')], 'a' => []];
    foreach ($v['artikel'] as $a) {
        $idx['a'][] = [$a['slug'], $a['titel'], implode(' › ', array_filter($a['pfad'], 'strlen')), $a['oft'] ? 1 : 0, $a['neu'] ? 1 : 0,
            $a['stichworte'] . ' ' . implode(' ', $a['pfad']), $a['plain']];
    }
    $h .= '<script type="application/json" id="sw-wdb-index">'
        . wp_json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    return $h;
}

function sw_wdb_render_article(array $st, array $a): string {
    $m = $st['data'];
    $v = sw_wdb_view($m);
    $base = sw_wdb_url();
    $h = '<nav class="sw-wdb-crumbs" aria-label="Pfad"><a href="' . esc_url($base) . '">Wissensdatenbank</a>';
    if ($a['pfad'][0] !== '') $h .= '<span aria-hidden="true">›</span><a href="' . esc_url($base . '#wdb-kat-' . $a['kat']) . '">' . esc_html($a['pfad'][0]) . '</a>';
    if ($a['pfad'][1] !== '') $h .= '<span aria-hidden="true">›</span><span>' . esc_html($a['pfad'][1]) . '</span>';
    $h .= '</nav>';

    $flags = '';
    if ($a['oft']) $flags .= '<span class="sw-wdb-badge is-oft">' . sw_wdb_icon(SW_WDB_ICON['oft'], 'sw-wdb-ico-xs') . 'Oft gefragt</span>';
    $flags .= sw_wdb_badges($a, true);
    $h .= '<article class="sw-wdb-art" data-wdb-slug="' . esc_attr($a['slug']) . '"><header class="sw-wdb-art-head">' . sw_wdb_icon(sw_wdb_kat_icon($m, $a['kat']), 'sw-wdb-ico-lg', '', 'large')
        . '<div><h2>' . esc_html($a['titel']) . '</h2>' . ($flags !== '' ? '<p class="sw-wdb-flags">' . $flags . '</p>' : '') . '</div></header>'
        . '<div class="sw-wdb-body">' . sw_wdb_format($a['text']) . '</div>' . sw_wdb_bilder($a) . (function_exists('sw_ba_wdb_artikel_leiste') ? sw_ba_wdb_artikel_leiste($a) : '') . sw_wdb_web_box($a) . '</article>';
    if (current_user_can('manage_options')) {
        $h .= '<p class="sw-wdb-edit"><a href="' . esc_url(sw_wdb_vw_url(['nr' => $a['nr'] - 1])) . '">Artikel bearbeiten</a></p>';
    }

    // Mehr aus derselben Unterkategorie (sonst Kategorie)
    $more = array_filter($v['artikel'], fn($x) => $x['nr'] !== $a['nr'] && $x['kat'] === $a['kat'] && $x['unter'] === $a['unter']);
    $label = $a['pfad'][1] !== '' ? $a['pfad'][1] : $a['pfad'][0];
    if (!$more) {
        $more = array_filter($v['artikel'], fn($x) => $x['nr'] !== $a['nr'] && $x['kat'] === $a['kat']);
        $label = $a['pfad'][0];
    }
    if ($more && $label !== '') {
        $h .= '<section class="sw-wdb-more"><h3>Mehr zu „' . esc_html($label) . '“</h3><ul>';
        foreach (array_slice($more, 0, 8) as $x) $h .= sw_wdb_item($x);
        $h .= '</ul></section>';
    }
    $h .= '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Alle Themen</a>' . sw_wdb_search_form('', false) . '</div>';
    return $h . sw_wdb_ingame();
}

add_shortcode('sw_wissen', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return '';
    $st = sw_wdb_load();
    $admin = current_user_can('manage_options');
    $h = '<div class="sw-wdb" data-wdb-zaehlen="' . esc_url(rest_url('sw/v1/wissen/nutzung')) . '"'
        . (is_user_logged_in() ? ' data-wdb-n="' . esc_attr(wp_create_nonce('wp_rest')) . '"' : '') . '>';
    if (!$st['ok'] && $admin) {
        $h .= '<p class="sw-wdb-admin-note"><strong>Nur für Admins:</strong> Artikel.lua lässt sich nicht lesen – ' . esc_html($st['error'])
            . ($st['data'] ? ' Angezeigt wird der letzte gültige Stand.' : '') . ' <a href="' . esc_url(sw_wdb_vw_url()) . '">Zum Editor</a></p>';
    }
    if (!$st['data']) {
        return $h . '<p class="sw-notice">Die Wissensdatenbank ist gerade nicht erreichbar. Im Spiel findest du die Hilfe weiterhin über das Fragezeichen im Mikromenü.</p>'
            . sw_wdb_ingame() . '</div>';
    }
    if (isset($_GET['atlas'])) return $h . sw_wdb_render_atlas() . '</div>';
    if (isset($_GET['almanach'])) return $h . sw_wdb_render_almanach() . '</div>';
    if (isset($_GET['kapitel'])) return $h . sw_wdb_render_kapitel() . '</div>';
    if (sw_wdb_hilfe_param()) {
        $hs = sw_wdb_hilfe_current();
        if ($hs) return $h . sw_wdb_render_hilfe($hs) . '</div>';
        $was = isset($_GET['quest']) ? 'Diese Quest' : (isset($_GET['npc']) ? 'Diesen Gegner' : (isset($_GET['gebiet']) || isset($_GET['instanz']) ? 'Dieses Gebiet' : 'Diesen Gegenstand'));
        $h .= '<p class="sw-notice">' . $was . ' gibt es im Almanach nicht. Vielleicht findest du es über die Suche.</p>';
    }
    if (isset($_GET['artikel'])) {
        $a = sw_wdb_current();
        if ($a) return $h . sw_wdb_render_article($st, $a) . '</div>';
        $h .= '<p class="sw-notice">Diesen Artikel gibt es nicht (mehr). Vielleicht findest du ihn über die Suche.</p>';
    }
    $q = sw_wdb_q(wp_unslash((string) ($_GET['s'] ?? '')));
    return $h . sw_wdb_render_index($st, $q) . '</div>';
});

// ?s= gehört auf /wissen/ der eigenen Suche – nicht der WordPress-Suche (die würde sonst eine Suchergebnis-Seite zeigen)
add_filter('request', function ($qv) {
    if (isset($qv['s']) && ($qv['pagename'] ?? '') === sw_wdb_page_slug()) unset($qv['s']);
    return $qv;
});

add_action('wp_enqueue_scripts', function () {
    if (!is_page(sw_wdb_page_slug()) || !sw_sw_on('wissen')) return;
    wp_enqueue_style('sw-wissen', sw_sw_asset('wissen.css'), [], null);
    wp_enqueue_script('sw-wissen', sw_sw_asset('wissen.js'), [], null, ['in_footer' => true, 'strategy' => 'defer']);
});

// Artikeltitel in den Browser-Titel; unbekannter Artikel → Status 404 (Seite bleibt mit Hinweis und Übersicht)
add_filter('document_title_parts', function ($parts) {
    if (isset($_GET['atlas']) && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen')) {
        $parts['title'] = 'Azeroth-Atlas – Almanach – ' . ($parts['title'] ?? 'Wissensdatenbank');
        return $parts;
    }
    if (isset($_GET['kapitel']) && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen')) {
        $ph = sanitize_text_field(wp_unslash($_GET['kapitel']));
        $k = ($ph !== '' && function_exists('sw_gs_kapitel_info')) ? sw_gs_kapitel_info($ph) : null;
        $parts['title'] = ($k ? $k['titel'] . ' – ' : '') . 'Kapitel der Geschichte – Almanach – ' . ($parts['title'] ?? 'Wissensdatenbank');
        return $parts;
    }
    if (isset($_GET['almanach']) && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen')) {
        $parts['title'] = 'Almanach – ' . ($parts['title'] ?? 'Wissensdatenbank');
        return $parts;
    }
    if (sw_wdb_hilfe_param() && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen') && ($hs = sw_wdb_hilfe_current())) {
        $art = ['q' => 'Quest', 'i' => 'Gegenstand', 'n' => 'Gegner/NPC', 'g' => 'Gebiet', 'm' => 'Instanz',
            'f' => 'Fraktion', 'r' => 'Questreihe', 'e' => 'Weltereignis'][$hs['typ']] ?? 'Gegenstand';
        $parts['title'] = $hs['titel'] . ' – ' . $art . ' – Almanach – ' . ($parts['title'] ?? 'Wissensdatenbank');
        return $parts;
    }
    if (isset($_GET['artikel']) && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen') && ($a = sw_wdb_current())) {
        $parts['title'] = $a['titel'] . ' – ' . ($parts['title'] ?? 'Wissensdatenbank');
    }
    return $parts;
});
add_action('template_redirect', function () {
    if (sw_wdb_hilfe_param() && is_page(sw_wdb_page_slug()) && sw_sw_on('wissen')) {
        if (!sw_wdb_hilfe_current()) status_header(404);
        return;
    }
    if (!isset($_GET['artikel']) || !is_page(sw_wdb_page_slug()) || !sw_sw_on('wissen')) return;
    $st = sw_wdb_load();
    if ($st['data'] && !sw_wdb_current()) status_header(404);
}, 5);

// ================================================================ Suche über alles (/suche/)
/** Gruppe „Wissensdatenbank“ vorne einfügen (Aufruf in features/suche.php, außerhalb von deren Zwischenspeicher). */
function sw_wdb_su_group(array $groups, string $q): array {
    if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return $groups;
    $st = sw_wdb_load();
    if (!$st['data']) return $groups;
    $items = [];
    foreach (sw_wdb_find(sw_wdb_view($st['data']), $q, 6) as [$a, , $snip]) {
        $items[] = ['title' => $a['titel'], 'url' => '/' . sw_wdb_page_slug() . '/?artikel=' . rawurlencode($a['slug']),
            'meta' => implode(' › ', array_filter($a['pfad'], 'strlen')), 'snippet' => $snip];
    }
    $quests = sw_wdb_hilfe_su_group($q);
    if ($quests) $groups = ['quests' => ['Quests', $quests]] + $groups;
    return $items ? ['wissen' => ['Wissensdatenbank', $items]] + $groups : $groups;
}

// ================================================================ Speichern
function sw_wdb_writable(): bool {
    $file = sw_wdb_file();
    $dir = dirname($file);
    return is_dir($dir) && is_writable($dir) && (!file_exists($file) || is_writable($file));
}

function sw_wdb_backup_dir(): string {
    $u = wp_upload_dir(null, false);
    $dir = (string) apply_filters('sw_wdb_backup_dir', $u['basedir'] . '/sw-wissen');
    if (!is_dir($dir) && !wp_mkdir_p($dir)) return '';
    if (!is_file($dir . '/index.php')) @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
    return is_writable($dir) ? $dir : '';
}

/** Sicherungen, neueste zuerst. */
function sw_wdb_backups(): array {
    $dir = sw_wdb_backup_dir();
    if ($dir === '') return [];
    $files = glob($dir . '/Artikel-*.lua') ?: [];
    usort($files, fn($a, $b) => strcmp(basename($b), basename($a)));
    return $files;
}

function sw_wdb_backup(string $src, string $dir): bool {
    $t = microtime(true);
    $ms = (int) (($t - floor($t)) * 1000);
    do {
        $name = 'Artikel-' . wp_date('Ymd-His', (int) $t) . '-' . sprintf('%03d', $ms++ % 1000) . '.lua';
    } while (file_exists($dir . '/' . $name) && $ms < 2000);
    if (@file_put_contents($dir . '/' . $name, $src) !== strlen($src)) return false;
    foreach (array_slice(sw_wdb_backups(), SW_WDB_KEEP) as $old) @unlink($old);
    return true;
}

/** Atomar schreiben: Datei daneben anlegen (Endung .tmp, damit Eluna sie nie als Skript lädt), dann umbenennen. */
function sw_wdb_write_atomic(string $file, string $data): bool {
    $tmp = dirname($file) . '/.' . basename($file) . '.' . wp_generate_password(8, false) . '.tmp';
    if (@file_put_contents($tmp, $data) !== strlen($data)) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Modell als Artikel.lua speichern. $expect = md5 der Datei, wie sie im Formular geladen war (Schutz vor gleichzeitigen Änderungen).
 * Ablauf: erzeugen → mit eigenem Leser prüfen → Sicherung → atomar schreiben → zurücklesen und vergleichen (sonst alte Datei zurück).
 * Liefert ['ok' => bool, 'msg' => Fehlertext, 'changed' => bool].
 */
function sw_wdb_save(array $m, string $expect, ?string $header = null): array {
    $file = sw_wdb_file();
    $fail = fn(string $msg) => ['ok' => false, 'msg' => $msg, 'changed' => false];
    if (!sw_wdb_writable()) return $fail('Das Verzeichnis ' . dirname($file) . ' ist für die Website nicht beschreibbar – nichts gespeichert.');
    $bdir = sw_wdb_backup_dir();
    if ($bdir === '') return $fail('Der Sicherungsordner uploads/sw-wissen lässt sich nicht anlegen – nichts gespeichert.');
    $lock = @fopen($bdir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return $fail('Die Datei ist gerade gesperrt – bitte gleich noch einmal versuchen.');
    try {
        $m = sw_wdb_norm($m);
        clearstatcache(true, $file);
        $old = is_file($file) ? @file_get_contents($file) : null;
        if ($old === false) return $fail('Die bisherige Datei lässt sich nicht lesen – nichts gespeichert.');
        if (md5((string) $old) !== $expect && !($old === null && $expect === '')) {
            return $fail('Die Datei wurde inzwischen verändert (z. B. direkt im Repo oder in einem zweiten Fenster). Bitte die Seite neu laden und die Änderung noch einmal machen.');
        }
        $lua = sw_wdb_to_lua($m, $header ?? sw_wdb_header((string) $old));
        try {
            $check = sw_wdb_parse($lua);
        } catch (Throwable $e) {
            $check = null;
        }
        if ($check !== $m) return $fail('Interner Fehler: Die erzeugte Datei ergäbe andere Daten – nichts gespeichert.');
        if ($old === $lua) return ['ok' => true, 'msg' => '', 'changed' => false];
        if ($old !== null && !sw_wdb_backup($old, $bdir)) return $fail('Die Sicherung ließ sich nicht anlegen – nichts gespeichert.');
        if (!sw_wdb_write_atomic($file, $lua)) return $fail('Schreiben fehlgeschlagen – die bisherige Datei ist unverändert.');

        clearstatcache(true, $file);
        $back = @file_get_contents($file);
        $ok = $back === $lua;
        if ($ok) {
            try {
                $ok = sw_wdb_parse((string) $back) === $m;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        if (!$ok) {
            $restored = $old === null ? @unlink($file) : sw_wdb_write_atomic($file, $old);
            error_log('[sw-wissen] Rückprüfung fehlgeschlagen, ' . ($restored ? 'alte Datei wiederhergestellt' : 'Wiederherstellen fehlgeschlagen'));
            return $fail('Die neue Datei ließ sich nicht fehlerfrei zurücklesen. ' . ($restored
                ? 'Die alte Datei wurde wiederhergestellt.'
                : 'Achtung: Die alte Datei konnte nicht wiederhergestellt werden – die Sicherung liegt in ' . $bdir . '.'));
        }
        sw_wdb_load(true);
        return ['ok' => true, 'msg' => '', 'changed' => true];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// ================================================================ Eingaben prüfen (Verwaltung → Wissensdatenbank, SW-807)

/** Einzeilige Eingabe säubern (Steuerzeichen raus, Leerraum zusammen). */
function sw_wdb_line(string $s, int $max = 500): string {
    $s = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', wp_check_invalid_utf8($s, true));
    return mb_substr(trim((string) preg_replace('/ {2,}/', ' ', $s)), 0, $max);
}

/** Mehrzeiligen Text säubern: \n als Zeilenende, Zeilen rechts gekürzt, keine Leerzeilen am Anfang/Ende, ein \n am Schluss. */
function sw_wdb_textarea(string $s): string {
    $s = wp_check_invalid_utf8(str_replace(["\r\n", "\r"], "\n", $s), true);
    $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    $s = trim(implode("\n", array_map('rtrim', explode("\n", $s))), "\n");
    return $s === '' ? '' : $s . "\n";
}

function sw_wdb_no_pipe(string $label, string $s): string {
    return str_contains($s, '|') ? $label . ': Bitte keinen senkrechten Strich „|“ verwenden – das Spiel deutet ihn als Steuerzeichen.' : '';
}

/** Artikelfelder aus dem Formular. */
function sw_wdb_article_input(array $p): array {
    [$k, $u] = array_map('intval', explode(':', (string) ($p['katunter'] ?? '0:0') . ':0'));
    return [
        'titel' => sw_wdb_line((string) ($p['titel'] ?? ''), 200),
        'kat' => $k, 'unter' => $u,
        'oft' => !empty($p['oft']),   // Startauswahl; „neu“ setzt die Website selbst (sw_wdb_rang)
        'stichworte' => sw_wdb_line((string) ($p['stichworte'] ?? ''), 500),
        'text' => sw_wdb_textarea((string) ($p['text'] ?? '')),
    ];
}

function sw_wdb_check_article(array $m, array $a): string {
    if ($a['titel'] === '') return 'Bitte einen Titel eingeben.';
    if (mb_strlen($a['titel']) > 120) return 'Der Titel ist zu lang (höchstens 120 Zeichen).';
    $k = $m['kategorien'][$a['kat'] - 1] ?? null;
    if (!$k) return 'Bitte eine Kategorie wählen.';
    if ($k['unter'] ? !isset($k['unter'][$a['unter'] - 1]) : $a['unter'] !== 0) return 'Bitte eine Unterkategorie wählen.';
    if (mb_strlen($a['stichworte']) > 300) return 'Zu viele Stichworte (höchstens 300 Zeichen).';
    if ($a['text'] === '') return 'Der Artikel braucht einen Text.';
    if (mb_strlen($a['text']) > 8000) return 'Der Text ist zu lang (höchstens 8000 Zeichen) – lieber auf zwei Artikel verteilen.';
    foreach (['titel' => 'Titel', 'stichworte' => 'Stichworte', 'text' => 'Text'] as $f => $l) {
        if ($e = sw_wdb_no_pipe($l, $a[$f])) return $e;
    }
    return '';
}

/**
 * Eine Aktion aus dem Editor ausführen. $p = Formulardaten (ohne Slashes). Prüft die Berechtigung selbst (Nonce prüft die Seite).
 * Rückgabe: ['ok', 'msg', 'ansicht' (optional), 'nr' (optional), 'form' (Eingaben bei Fehler)].
 */
function sw_wdb_admin_do(array $p, string $wer = ''): array {
    if ($wer === '' && !current_user_can('manage_options')) return ['ok' => false, 'msg' => 'Keine Berechtigung.'];   // $wer gesetzt = Aufruf aus der Verwaltung (REST, Schlüssel geprüft)
    $do = sanitize_key((string) ($p['sw_wdb_do'] ?? ''));
    $hash = (string) ($p['hash'] ?? '');
    $err = fn(string $msg, array $extra = []) => ['ok' => false, 'msg' => $msg] + $extra;
    $header = null;
    if (str_starts_with($do, 'tipp_')) return sw_wdb_tipp_do($do, $p, $wer);

    if ($do === 'rang_neu') {
        sw_wdb_rang(true);
        return ['ok' => true, 'msg' => '„Oft gefragt“ und „Kürzlich aktualisiert“ neu berechnet.', 'ansicht' => 'nutzung'];
    }
    $nachher = null;
    if ($do === 'wiederherstellen') {
        $name = basename((string) ($p['datei'] ?? ''));
        $path = sw_wdb_backup_dir() . '/' . $name;
        if (!preg_match('/^Artikel-[0-9-]+\.lua$/', $name) || !is_file($path)) return $err('Diese Sicherung gibt es nicht.', ['ansicht' => 'sicherungen']);
        $src = (string) file_get_contents($path);
        try {
            $m = sw_wdb_parse($src);
        } catch (Throwable $e) {
            return $err('Die Sicherung ist fehlerhaft: ' . $e->getMessage(), ['ansicht' => 'sicherungen']);
        }
        $header = sw_wdb_header($src);
        $msg = 'Sicherung ' . $name . ' wiederhergestellt (' . count($m['artikel']) . ' Artikel). Der vorherige Stand liegt jetzt selbst als Sicherung bereit.';
        $view = ['ansicht' => 'sicherungen'];
    } else {
        $st = sw_wdb_load(true);
        if (!$st['ok']) return $err('Artikel.lua hat einen Fehler und kann nicht bearbeitet werden: ' . $st['error'] . ' – Unter „Sicherungen“ lässt sich ein älterer Stand zurückholen.');
        $m = $st['data'];
        $n = count($m['artikel']);
        switch ($do) {
            case 'artikel':
                $nr = ($p['nr'] ?? '') === 'neu' ? -1 : (int) ($p['nr'] ?? -1);
                if ($nr >= $n || ($nr < 0 && ($p['nr'] ?? '') !== 'neu')) return $err('Diesen Artikel gibt es nicht mehr – bitte die Liste neu laden.');
                $a = sw_wdb_article_input($p);
                if ($e = sw_wdb_check_article($m, $a)) return $err($e, ['form' => $a, 'nr' => $nr < 0 ? 'neu' : $nr]);
                $nachher = [$nr >= 0 ? $m['artikel'][$nr]['titel'] : '', $a['titel'], !empty($p['klein']), $a['text']];
                if ($nr >= 0) {
                    $m['artikel'][$nr] = array_merge($m['artikel'][$nr], $a);
                    $msg = 'Artikel „' . $a['titel'] . '“ gespeichert.';
                } else {
                    $m['artikel'][] = $a + ['neu' => false, 'id' => null, 'extra' => []];
                    $nr = $n;
                    $msg = 'Artikel „' . $a['titel'] . '“ angelegt (steht am Ende der Liste).';
                }
                $view = ['ansicht' => 'artikel', 'nr' => $nr];
                break;

            case 'loeschen':
                $nr = (int) ($p['nr'] ?? -1);
                if (!isset($m['artikel'][$nr])) return $err('Diesen Artikel gibt es nicht mehr – bitte die Liste neu laden.');
                $msg = 'Artikel „' . $m['artikel'][$nr]['titel'] . '“ gelöscht.';
                array_splice($m['artikel'], $nr, 1);
                $view = ['ansicht' => 'artikel'];
                break;

            case 'reihenfolge':
                $pos = (array) ($p['pos'] ?? []);
                if (count($pos) !== $n) return $err('Die Liste ist nicht mehr aktuell – bitte neu laden.');
                $order = [];
                foreach (array_keys($m['artikel']) as $i) {
                    if (!isset($pos[$i]) || !is_numeric($pos[$i])) return $err('Die Liste ist nicht mehr aktuell – bitte neu laden.');
                    $order[] = [(float) $pos[$i], (float) $pos[$i] === (float) ($i + 1) ? 1 : 0, $i];   // bei Gleichstand gewinnt der verschobene
                }
                sort($order);
                $neu = [];
                foreach ($order as $o) $neu[] = $m['artikel'][$o[2]];
                $m['artikel'] = $neu;
                $msg = 'Reihenfolge gespeichert.';
                $view = ['ansicht' => 'artikel'];
                break;

            case 'begruessung':
                $motd = sw_wdb_line((string) ($p['motd'] ?? ''), 1000);
                $hinweis = sw_wdb_line((string) ($p['hinweis'] ?? ''), 1000);
                if (mb_strlen($motd) > 200) return $err('Die Begrüßung ist zu lang (höchstens 200 Zeichen).', ['ansicht' => 'kategorien']);
                if (mb_strlen($hinweis) > 300) return $err('Der Hinweis ist zu lang (höchstens 300 Zeichen).', ['ansicht' => 'kategorien']);
                if ($e = sw_wdb_no_pipe('Begrüßung', $motd) ?: sw_wdb_no_pipe('Hinweis', $hinweis)) return $err($e, ['ansicht' => 'kategorien']);
                $m['motd'] = $motd;
                $m['hinweis'] = $hinweis;
                $msg = 'Begrüßung und Hinweis gespeichert.';
                $view = ['ansicht' => 'kategorien'];
                break;

            case 'kategorien':
                $r = sw_wdb_admin_categories($m, (array) ($p['kat'] ?? []));
                if (is_string($r)) return $err($r, ['ansicht' => 'kategorien']);
                $m = $r;
                $msg = 'Kategorien gespeichert. Artikel wurden, wo nötig, mit umgehängt.';
                $view = ['ansicht' => 'kategorien'];
                break;

            default:
                return $err('Unbekannte Aktion.');
        }
    }

    $res = sw_wdb_save($m, $hash, $header);
    if (!$res['ok']) {
        // Eingaben im Formular behalten (neuer Artikel bleibt „neu“)
        if ($do === 'artikel') $view = ['ansicht' => 'artikel', 'nr' => ($p['nr'] ?? '') === 'neu' ? 'neu' : (int) $p['nr'], 'form' => $a];
        return $err($res['msg'], $view);
    }
    update_option('sw_wdb_last', ['t' => time(), 'u' => get_current_user_id(), 'wer' => $wer, 'was' => $msg], false);
    if ($res['changed']) {
        if ($nachher) sw_wdb_rang_nach_speichern(...$nachher);
        else sw_wdb_rang(true);
    }
    return ['ok' => true, 'msg' => $res['changed'] ? $msg . ' Im Spiel gilt die Änderung ab dem nächsten Öffnen des Hilfe-Fensters.' : 'Keine Änderung – die Datei ist schon auf diesem Stand.'] + $view;
}

/** Kategorien aus dem Formular übernehmen und die Artikel mit umhängen. Liefert das neue Modell oder einen Fehlertext. */
function sw_wdb_admin_categories(array $m, array $rows) {
    $old = $m['kategorien'];
    $list = [];
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $alt = isset($r['alt']) && $r['alt'] !== '' ? (int) $r['alt'] : -1;
        if ($alt >= count($old)) return 'Die Liste ist nicht mehr aktuell – bitte neu laden.';
        $name = sw_wdb_line((string) ($r['name'] ?? ''), 200);
        $unter = array_values(array_filter(array_map(fn($x) => sw_wdb_line($x, 200), explode("\n", (string) ($r['unter'] ?? ''))), 'strlen'));
        $sym = strtolower(trim((string) ($r['symbol'] ?? '')));
        if ($alt < 0 && $name === '' && !$unter) continue;   // leere neue Zeile
        if ($sym !== '' && !preg_match('/^[a-z0-9_]{2,80}$/', $sym)) {
            return 'Symbol „' . $sym . '“: nur Kleinbuchstaben, Ziffern und _ (Name wie bei Wowhead, z. B. inv_misc_book_09).';
        }
        $list[] = ['alt' => $alt, 'name' => $name, 'unter' => $unter, 'sym' => $sym, 'weg' => !empty($r['weg']),
            'pos' => is_numeric($r['pos'] ?? '') ? (float) $r['pos'] : 999.0, 'key' => count($list)];
    }
    $count = [];
    foreach ($m['artikel'] as $a) $count[$a['kat']] = ($count[$a['kat']] ?? 0) + 1;
    $keep = [];
    foreach ($list as $r) {
        $label = $r['name'] !== '' ? $r['name'] : ($r['alt'] >= 0 ? $old[$r['alt']]['name'] : 'neue Kategorie');
        if ($r['weg']) {
            if ($r['alt'] >= 0 && !empty($count[$r['alt'] + 1])) {
                return '„' . $label . '“ enthält noch ' . $count[$r['alt'] + 1] . ' Artikel – erst die Artikel in eine andere Kategorie verschieben.';
            }
            continue;
        }
        if ($r['name'] === '') return 'Jede Kategorie braucht einen Namen.';
        if (mb_strlen($r['name']) > 60) return 'Der Name „' . $r['name'] . '“ ist zu lang (höchstens 60 Zeichen).';
        if (count($r['unter']) > 15) return '„' . $r['name'] . '“ hat zu viele Unterkategorien (höchstens 15).';
        foreach ($r['unter'] as $u) {
            if (mb_strlen($u) > 60) return 'Die Unterkategorie „' . $u . '“ ist zu lang (höchstens 60 Zeichen).';
        }
        if ($e = sw_wdb_no_pipe('Kategorie', $r['name'] . implode(' ', $r['unter']))) return $e;
        $keep[] = $r;
    }
    if (!$keep) return 'Mindestens eine Kategorie muss bleiben.';
    if (count($keep) > 20) return 'Höchstens 20 Kategorien.';
    usort($keep, fn($a, $b) => [$a['pos'], $a['key']] <=> [$b['pos'], $b['key']]);

    $katMap = [];
    $subMap = [];
    $neu = [];
    foreach ($keep as $ni => $r) {
        $neu[] = ['name' => $r['name'], 'unter' => $r['unter'], 'symbol' => $r['sym'], 'extra' => $r['alt'] >= 0 ? $old[$r['alt']]['extra'] : []];
        if ($r['alt'] < 0) continue;
        $katMap[$r['alt'] + 1] = $ni + 1;
        $ou = $old[$r['alt']]['unter'];
        foreach ($ou as $uj => $uname) {
            $f = array_search($uname, $r['unter'], true);
            if ($f !== false) $subMap[$r['alt'] + 1][$uj + 1] = $f + 1;                                             // gleicher Name
            elseif (isset($r['unter'][$uj]) && !in_array($r['unter'][$uj], $ou, true)) $subMap[$r['alt'] + 1][$uj + 1] = $uj + 1; // umbenannt
        }
    }
    foreach ($m['artikel'] as $i => $a) {
        if (!isset($katMap[$a['kat']])) continue;   // war schon vorher ohne gültige Kategorie
        $ok = $a['kat'];
        $m['artikel'][$i]['kat'] = $katMap[$ok];
        $oldSubs = $old[$ok - 1]['unter'];
        if (!isset($oldSubs[$a['unter'] - 1])) continue;
        if (!isset($subMap[$ok][$a['unter']])) {
            return 'Die Unterkategorie „' . $oldSubs[$a['unter'] - 1] . '“ (' . $old[$ok - 1]['name'] . ') wird noch von „' . $a['titel']
                . '“ benutzt – nicht entfernen oder erst den Artikel umhängen.';
        }
        $m['artikel'][$i]['unter'] = $subMap[$ok][$a['unter']];
    }
    $m['kategorien'] = $neu;
    return $m;
}

// ---------------------------------------------------------------- Verwaltung (SW-807)
// Die Pflege-Oberfläche liegt in der Server-Verwaltung (/verwaltung/wissen, dienste/dashboard/serverplan/WissenPage.jsx).
// WordPress liefert nur die Daten: REST sw/v1/vw/wissen/… (unten). Links auf Adressen der Verwaltung:
function sw_wdb_vw_url(array $args = []): string {
    return add_query_arg($args, home_url('/verwaltung/wissen'));
}

/** Artikelliste samt Kennzeichen für die Verwaltung. */
function sw_wdb_liste(array $m): array {
    $v = sw_wdb_view($m);
    $out = [];
    foreach ($v['artikel'] as $i => $a) {
        $out[] = ['nr' => $i, 'titel' => $a['titel'], 'slug' => $a['slug'], 'kat' => $a['pfad'][0], 'unter' => $a['pfad'][1],
            'kat_ok' => $a['pfad'][0] !== '' && ($a['pfad'][1] !== '' || empty($m['kategorien'][$a['kat'] - 1]['unter'])),
            'oft' => !empty($a['oft']), 'platz' => (int) ($a['platz'] ?? 0), 'neu' => !empty($a['neu']), 'start' => !empty($a['start']),
            'laenge' => mb_strlen($a['text']), 'url' => sw_wdb_url($a['slug'])];
    }
    return $out;
}

/** Grundzustand: Datei, Lesbarkeit, Fehler, Zähler, letzte Änderung. */
function sw_wdb_status(): array {
    $st = sw_wdb_load(true);
    $file = sw_wdb_file();
    $writable = sw_wdb_writable();
    $last = get_option('sw_wdb_last');
    $lastTxt = null;
    if (is_array($last)) {
        $wer = $last['wer'] ?? (($u = get_userdata((int) ($last['u'] ?? 0))) ? $u->display_name : '');
        $lastTxt = ['t' => (int) $last['t'], 'wer' => (string) $wer, 'was' => (string) ($last['was'] ?? '')];
    }
    return ['datei' => $file, 'lesbar_ok' => (bool) $st['ok'], 'fehler' => (string) $st['error'], 'alter_stand' => (bool) $st['data'],
        'mtime' => (int) $st['mtime'], 'artikel_n' => $st['data'] ? count($st['data']['artikel']) : 0, 'kategorien_n' => $st['data'] ? count($st['data']['kategorien']) : 0,
        'beschreibbar' => $writable, 'gesperrt' => !$writable || !$st['ok'], 'hash' => is_file($file) ? (string) md5_file($file) : '',
        'zuletzt' => $lastTxt, 'website' => sw_wdb_url(), 'website_slug' => sw_wdb_page_slug(),
        'website_an' => !function_exists('sw_sw_state') || sw_sw_state('wissen') === 'an', 'sicherung_n' => SW_WDB_KEEP];
}

/** Sicherungen (neueste zuerst) mit Inhaltsangabe. */
function sw_wdb_sicherungen(): array {
    $out = [];
    foreach (sw_wdb_backups() as $f) {
        try {
            $bm = sw_wdb_parse((string) file_get_contents($f));
            $info = count($bm['artikel']) . ' Artikel, ' . count($bm['kategorien']) . ' Kategorien';
            $ok = true;
        } catch (Throwable $e) {
            $info = 'fehlerhaft: ' . $e->getMessage();
            $ok = false;
        }
        $out[] = ['name' => basename($f), 'zeit' => (int) filemtime($f), 'info' => $info, 'ok' => $ok];
    }
    return $out;
}

/** Aktion ausführen (sw_wdb_admin_do) und Ergebnis als REST-Antwort liefern; Fehler → 400. */
function sw_wdb_tun(string $do, array $p, ?WP_REST_Request $r): array {
    $p['sw_wdb_do'] = $do;
    $res = sw_wdb_admin_do($p, sw_vw_wer($r));
    if (!$res['ok']) throw new InvalidArgumentException((string) $res['msg']);
    $file = sw_wdb_file();
    return ['msg' => (string) $res['msg'], 'hash' => is_file($file) ? (string) md5_file($file) : '', 'nr' => $res['nr'] ?? null];
}

if (function_exists('sw_vw_route')) {
    $sw_wdb_modell = function (): array {
        $st = sw_wdb_load(true);
        if (!$st['data']) throw new InvalidArgumentException($st['error'] ?: 'Keine Daten vorhanden.');
        return $st['data'];
    };
    sw_vw_route('wissen', '', 'GET', fn() => ['status' => sw_wdb_status()]);
    // Artikelliste, mit ?nr=<n> ein einzelner Artikel (Text roh, mit Platzhaltern wie in Artikel.lua)
    sw_vw_route('wissen', 'artikel', 'GET', function (WP_REST_Request $r) use ($sw_wdb_modell) {
        $m = $sw_wdb_modell();
        $kat = array_map(fn($k, $i) => ['nr' => $i + 1, 'name' => $k['name'], 'unter' => $k['unter']], $m['kategorien'], array_keys($m['kategorien']));
        $aus = ['status' => sw_wdb_status(), 'kategorien' => $kat, 'liste' => sw_wdb_liste($m)];
        if ($r->get_param('nr') !== null && $r->get_param('nr') !== '') {
            $nr = (int) $r->get_param('nr');
            if (!isset($m['artikel'][$nr])) throw new InvalidArgumentException('Diesen Artikel gibt es nicht.');
            $a = $m['artikel'][$nr];
            $v = sw_wdb_view($m)['artikel'][$nr] ?? null;
            $aus['artikel'] = ['nr' => $nr, 'titel' => $a['titel'], 'kat' => (int) $a['kat'], 'unter' => (int) $a['unter'], 'oft' => !empty($a['oft']),
                'stichworte' => (string) $a['stichworte'], 'text' => (string) $a['text'],
                'jetzt' => $v ? ['oft' => !empty($v['oft']), 'platz' => (int) ($v['platz'] ?? 0), 'wert' => round((float) $v['wert'], 1), 'neu' => !empty($v['neu']), 'url' => sw_wdb_url($v['slug'])] : null];
        }
        return $aus;
    });
    // Artikel speichern (nr = Zahl oder "neu"), Felder: titel, katunter ("kat:unter"), oft, klein, stichworte, text, hash
    sw_vw_route('wissen', 'artikel', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('artikel', (array) $r->get_json_params(), $r));
    sw_vw_route('wissen', 'artikel/loeschen', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('loeschen', (array) $r->get_json_params(), $r));
    sw_vw_route('wissen', 'reihenfolge', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('reihenfolge', (array) $r->get_json_params(), $r));
    sw_vw_route('wissen', 'kategorien', 'GET', function () use ($sw_wdb_modell) {
        $m = $sw_wdb_modell();
        $count = [];
        foreach ($m['artikel'] as $a) $count[$a['kat']] = ($count[$a['kat']] ?? 0) + 1;
        $kat = [];
        foreach ($m['kategorien'] as $i => $k) {
            $kat[] = ['alt' => $i, 'name' => $k['name'], 'unter' => $k['unter'], 'symbol' => (string) $k['symbol'],
                'standard_symbol' => SW_WDB_ICON['kat'][$i % count(SW_WDB_ICON['kat'])], 'artikel' => (int) ($count[$i + 1] ?? 0)];
        }
        return ['status' => sw_wdb_status(), 'motd' => (string) $m['motd'], 'hinweis' => (string) $m['hinweis'], 'kategorien' => $kat,
            'symbol_basis' => home_url('/zam/images/wow/icons/medium/')];
    });
    sw_vw_route('wissen', 'kategorien', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('kategorien', (array) $r->get_json_params(), $r));
    sw_vw_route('wissen', 'begruessung', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('begruessung', (array) $r->get_json_params(), $r));
    sw_vw_route('wissen', 'nutzung', 'GET', function () use ($sw_wdb_modell) {
        return ['status' => sw_wdb_status(), 'nutzung' => sw_wdb_nutzung_daten($sw_wdb_modell())];
    });
    sw_vw_route('wissen', 'nutzung/neu', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('rang_neu', [], $r));
    sw_vw_route('wissen', 'sicherungen', 'GET', fn() => ['status' => sw_wdb_status(), 'sicherungen' => sw_wdb_sicherungen()]);
    sw_vw_route('wissen', 'sicherungen/wiederherstellen', 'POST', fn(WP_REST_Request $r) => sw_wdb_tun('wiederherstellen', (array) $r->get_json_params(), $r));
    // Tipps: Filter quelle, status (geloescht), s, seite
    sw_vw_route('wissen', 'tipps', 'GET', fn(WP_REST_Request $r) => ['tipps' => sw_wdb_tipps_daten((string) $r->get_param('quelle'), (string) $r->get_param('status'),
        (string) $r->get_param('s'), (int) $r->get_param('seite') ?: 1)]);
    // Tipp ändern: aktion = speichern | loeschen | zurueck, tipp = ID, text (nur speichern)
    sw_vw_route('wissen', 'tipps', 'POST', function (WP_REST_Request $r) {
        $p = (array) $r->get_json_params();
        $akt = (string) ($p['aktion'] ?? '');
        if (!in_array($akt, ['speichern', 'loeschen', 'zurueck'], true)) throw new InvalidArgumentException('Unbekannte Aktion.');
        $p['sw_wdb_do'] = 'tipp_' . $akt;
        $res = sw_wdb_tipp_do('tipp_' . $akt, $p, sw_vw_wer($r));
        if (!$res['ok']) throw new InvalidArgumentException((string) $res['msg']);
        return ['msg' => (string) $res['msg']];
    });
}

// Alte wp-admin-Adresse (page=sw-wissen[&nr=…][&ansicht=…][&s=…]) → Verwaltung, die Auswahl wandert mit
add_action('admin_init', function () {
    if (($_GET['page'] ?? '') !== 'sw-wissen' || !current_user_can('manage_options')) return;
    $args = [];
    if (isset($_GET['nr'])) $args['nr'] = ((string) $_GET['nr'] === 'neu') ? 'neu' : (string) (int) $_GET['nr'];
    if (isset($_GET['ansicht'])) $args['ansicht'] = sanitize_key((string) $_GET['ansicht']);
    if (isset($_GET['s'])) $args['s'] = substr(sanitize_text_field(wp_unslash((string) $_GET['s'])), 0, 80);
    wp_safe_redirect(sw_wdb_vw_url($args));
    exit;
});


// ================================================================ Tipps der Quest- & Item-Hilfe
/*
 * Reiter „Tipps“: KI-Tipps (werkzeuge/wdb_ki_tipps.py) und Spieler-Tipps aus dem Spiel (lua_scripts/Wissensdatenbank/QuestHilfe.lua).
 * Ablage acore_characters.sw_wdb_tipp (status 1 = sichtbar, 2 = gelöscht), Seitentitel aus acore_world.sw_wdb_seite.
 * Spieler-Tipps sind sofort sichtbar; hier kann man sie bearbeiten, ausblenden und zurückholen. Änderungen gelten im Spiel sofort
 * (der Server liest die Tipps bei jedem Öffnen einer Seite neu).
 */
const SW_WDB_TIPP_SEITE = 50;

function sw_wdb_tipp_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}

function sw_wdb_tipp_do(string $do, array $p, string $wer = ''): array {
    $db = sw_wdb_tipp_db();
    if (!$db) return ['ok' => false, 'msg' => 'Keine Verbindung zur Spiel-Datenbank.', 'ansicht' => 'tipps'];
    $n = sw_lm_db_names();
    $id = (int) ($p['tipp'] ?? 0);
    $wer = "'" . mysqli_real_escape_string($db, mb_substr($wer !== '' ? 'Verwaltung: ' . $wer : 'CMS: ' . wp_get_current_user()->user_login, 0, 60)) . "'";
    if ($do === 'tipp_speichern') {
        $text = sw_wdb_line(str_replace(['|', '{', '}'], ' ', (string) ($p['text'] ?? '')), 600);
        if (mb_strlen($text) < 10) return ['ok' => false, 'msg' => 'Der Tipp ist zu kurz (mindestens 10 Zeichen).', 'ansicht' => 'tipps'];
        $sql = "UPDATE {$n['char']}.sw_wdb_tipp SET text = '" . mysqli_real_escape_string($db, $text) . "', geaendert_von = $wer WHERE id = $id";
        $msg = 'Tipp gespeichert.';
    } elseif ($do === 'tipp_loeschen' || $do === 'tipp_zurueck') {
        $status = $do === 'tipp_loeschen' ? 2 : 1;
        $sql = "UPDATE {$n['char']}.sw_wdb_tipp SET status = $status, geaendert_von = $wer WHERE id = $id";
        $msg = $status === 2 ? 'Tipp ausgeblendet – im Spiel nicht mehr sichtbar.' : 'Tipp wieder sichtbar.';
    } else {
        return ['ok' => false, 'msg' => 'Unbekannte Aktion.', 'ansicht' => 'tipps'];
    }
    $ok = (bool) @mysqli_query($db, $sql) && mysqli_affected_rows($db) >= 0;
    $err = mysqli_error($db);
    mysqli_close($db);
    return ['ok' => $ok, 'msg' => $ok ? $msg : 'Fehler: ' . $err, 'ansicht' => 'tipps'];
}

/** Tipps für die Verwaltung (SW-807): Filter quelle ('' | ki | spieler), status ('' sichtbar | geloescht), s (Text/ID), seite. */
function sw_wdb_tipps_daten(string $quelle, string $statusName, string $sucheRoh, int $seite): array {
    $db = sw_wdb_tipp_db();
    if (!$db) return ['verfuegbar' => false, 'grund' => 'Keine Verbindung zur Spiel-Datenbank.'];
    $n = sw_lm_db_names();
    $quelle = in_array($quelle, ['ki', 'spieler'], true) ? $quelle : '';
    $status = $statusName === 'geloescht' ? 2 : 1;
    $q = sw_wdb_line($sucheRoh, 80);
    $seite = max(1, $seite);
    if (!sw_lm_rows($db, "SHOW TABLES FROM {$n['char']} LIKE 'sw_wdb_tipp'")) {
        mysqli_close($db);
        return ['verfuegbar' => false, 'grund' => 'Noch keine Tipps: Die Tabelle sw_wdb_tipp legt der Worldserver beim Start an (lua_scripts/Wissensdatenbank/QuestHilfe.lua).'];
    }
    $sum = sw_lm_rows($db, "SELECT quelle, status, COUNT(*) AS n, COALESCE(SUM(kosten), 0) AS k FROM {$n['char']}.sw_wdb_tipp GROUP BY quelle, status");
    $z = ['ki' => [1 => 0, 2 => 0], 'spieler' => [1 => 0, 2 => 0]];
    $kosten = 0.0;
    foreach ($sum as $r) {
        $z[$r['quelle']][(int) $r['status']] = (int) $r['n'];
        $kosten += (float) $r['k'];
    }
    $where = ["t.status = $status"];
    if ($quelle) $where[] = "t.quelle = '$quelle'";
    if ($q !== '') {
        if (preg_match('/^\d+$/', $q)) {
            $where[] = '(t.ziel = ' . (int) $q . ' OR t.id = ' . (int) $q . ')';
        } else {
            $like = "'%" . mysqli_real_escape_string($db, addcslashes($q, '%_\\')) . "%'";
            $where[] = "(t.text LIKE $like OR t.name LIKE $like OR s.titel LIKE $like)";
        }
    }
    $w = implode(' AND ', $where);
    $off = ($seite - 1) * SW_WDB_TIPP_SEITE;
    $from = "{$n['char']}.sw_wdb_tipp t LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = t.typ AND s.id = t.ziel";
    $gesamt = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM $from WHERE $w")[0]['n'] ?? 0);
    $rows = sw_lm_rows($db, "SELECT t.*, s.titel FROM $from WHERE $w ORDER BY t.ts DESC, t.id DESC LIMIT $off, " . SW_WDB_TIPP_SEITE);
    mysqli_close($db);
    return ['verfuegbar' => true, 'spieler' => $z['spieler'][1], 'ki' => $z['ki'][1], 'ausgeblendet' => $z['ki'][2] + $z['spieler'][2],
        'kosten' => round($kosten, 4), 'gesamt' => $gesamt, 'seite' => $seite, 'seiten' => max(1, (int) ceil($gesamt / SW_WDB_TIPP_SEITE)),
        'tipps' => array_map(fn($r) => ['id' => (int) $r['id'], 'typ' => $r['typ'], 'ziel' => (int) $r['ziel'], 'titel' => (string) ($r['titel'] ?: ''),
            'quelle' => $r['quelle'], 'name' => (string) $r['name'], 'modell' => (string) ($r['modell'] ?? ''), 'text' => (string) $r['text'],
            'ts' => (int) $r['ts'], 'geaendert_von' => (string) ($r['geaendert_von'] ?? ''), 'status' => (int) $r['status']], $rows)];
}

// ================================================================ Quest- & Item-Hilfe auf /wissen/ (?quest=<id>, ?item=<id>)
/*
 * Dieselben Seiten wie im Spiel (Fenster „Quest- & Item-Hilfe“): erzeugt von werkzeuge/wdb_seiten.py in acore_world.sw_wdb_seite,
 * darunter die Tipps aus acore_characters.sw_wdb_tipp (KI und Spieler). Namen von Spielern sieht nur, wer angemeldet ist.
 * Suche: /wissen/?s= zeigt unter den Artikeln die passenden Quests und Gegenstände (ohne Skript serverseitig, mit Skript
 * über sw/v1/wissen/suche). Seitenformat: „# Überschrift“, „- Punkt“, eingerückt „   - Unterpunkt“, Marken
 * {i:id:qualität:Name} {q:id:stufe:Name} {n:NPC} {o:Objekt} {c:Koordinaten}.
 */
const SW_WDB_QUALI = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];
const SW_WDB_QUALI_NAME = ['Schlecht', 'Verbreitet', 'Selten', 'Rar', 'Episch', 'Legendär', 'Artefakt', 'Erbstück'];
const SW_WDB_HILFE_TREFFER = 30;

/** Seitentypen: Spalte typ → URL-Parameter. q/i aus sw_wdb_seite (wie im Spiel), n/g/m/f/r/e aus sw_wdb_web (nur Website).
 *  f/r/e (Fraktionen, Questreihen, Feste) entstehen aus werkzeuge/wdb_wiki.py (Warcraft Wiki, Stand 3.3.5) + DB. */
const SW_WDB_HILFE_TYP = ['q' => 'quest', 'i' => 'item', 'n' => 'npc', 'g' => 'gebiet', 'm' => 'instanz',
    'f' => 'fraktion', 'r' => 'questreihe', 'e' => 'ereignis'];
const SW_WDB_HILFE_ART = ['q' => 'Quests', 'i' => 'Gegenstände', 'n' => 'Gegner & NPCs', 'g' => 'Gebiete', 'm' => 'Instanzen',
    'f' => 'Fraktionen', 'r' => 'Questreihen', 'e' => 'Feste & Ereignisse'];
const SW_WDB_KARTE_MAPS = [0, 1, 530, 571];   // Kontinente der Livemap (/karte/?ort=)

function sw_wdb_hilfe_url(string $typ, int $id): string {
    return home_url('/' . sw_wdb_page_slug() . '/') . '?' . (SW_WDB_HILFE_TYP[$typ] ?? 'item') . '=' . $id;
}

/** Ist eine Hilfeseite angefragt (?quest=, ?item=, ?npc=, ?gebiet=, ?instanz=)? */
function sw_wdb_hilfe_param(): bool {
    foreach (SW_WDB_HILFE_TYP as $p) if (isset($_GET[$p])) return true;
    return false;
}

function sw_wdb_hilfe_db() {
    static $db = false;
    if ($db === false) $db = sw_wdb_tipp_db();
    return $db;
}

function sw_wdb_hilfe_rows(string $sql): array {
    $db = sw_wdb_hilfe_db();
    return $db ? sw_lm_rows($db, $sql) : [];
}

function sw_wdb_hilfe_esc(string $s): string {
    $db = sw_wdb_hilfe_db();
    return $db ? mysqli_real_escape_string($db, $s) : addslashes($s);
}

/** Die Seite aus ?quest= / ?item= (oder null). */
function sw_wdb_hilfe_current(): ?array {
    static $done = false, $s = null;
    if ($done) return $s;
    $done = true;
    foreach (array_flip(SW_WDB_HILFE_TYP) as $p => $typ) {
        if (!isset($_GET[$p])) continue;
        $id = (int) $_GET[$p];
        if ($id <= 0) return null;
        $n = sw_lm_db_names();
        $tab = in_array($typ, ['q', 'i'], true) ? 'sw_wdb_seite' : 'sw_wdb_web';
        $r = sw_wdb_hilfe_rows("SELECT typ, id, titel, stufe, qual, icon, text, links, " . sw_wdb_ab_col() . " AS ab FROM {$n['world']}.$tab WHERE typ = '$typ' AND id = $id AND " . sw_wdb_erw_sql());
        if (!$r && $tab === 'sw_wdb_seite') {   // vor dem ersten Lauf mit der Spalte `links`
            $r = sw_wdb_hilfe_rows("SELECT typ, id, titel, stufe, qual, icon, text FROM {$n['world']}.$tab WHERE typ = '$typ' AND id = $id AND " . sw_wdb_erw_sql());
        }
        return $s = $r[0] ?? null;   // Seiten späterer Epochen: nicht gefunden
    }
    return null;
}

function sw_wdb_hilfe_icon(string $icon, string $class, string $size = 'medium'): string {
    if (!preg_match('/^[a-z0-9_\-]+$/', $icon)) $icon = 'inv_misc_questionmark';
    return sw_wdb_icon($icon, $class, '', $size);
}

/**
 * Seitentext → HTML. $icons: [item-id => Symbol] für die Gegenstände im Text. $links: Spalte `links` der Seite (von
 * werkzeuge/wdb_seiten.py) – {n:Name} wird zum Link auf die Gegner-/NPC-Seite, Gebietsnamen zum Link auf die Gebietsseite,
 * {c:x / y} zum Link auf die Karte (/karte/?ort=…). Im Spiel bleibt der Text, wie er ist.
 */
const SW_WDB_KLASSE_DE = [1 => ['Krieger', 'Kriegerin'], 2 => ['Paladin', 'Paladin'], 3 => ['Jäger', 'Jägerin'], 4 => ['Schurke', 'Schurkin'], 5 => ['Priester', 'Priesterin'],
    6 => ['Todesritter', 'Todesritterin'], 7 => ['Schamane', 'Schamanin'], 8 => ['Magier', 'Magierin'], 9 => ['Hexenmeister', 'Hexenmeisterin'], 11 => ['Druide', 'Druidin']];
const SW_WDB_VOLK_DE = [1 => ['Mensch', 'Mensch'], 2 => ['Orc', 'Orc'], 3 => ['Zwerg', 'Zwergin'], 4 => ['Nachtelf', 'Nachtelfe'], 5 => ['Untoter', 'Untote'],
    6 => ['Tauren', 'Tauren'], 7 => ['Gnom', 'Gnomin'], 8 => ['Troll', 'Troll'], 10 => ['Blutelf', 'Blutelfe'], 11 => ['Draenei', 'Draenei']];

/**
 * Charakter des angemeldeten Spielers für Questtexte ($N/$C/$R/$G): bei Quests einer Fraktion (quest_template.AllowableRaces) ein passender,
 * sonst der gerade eingeloggte bzw. zuletzt gespielte. null = Gast oder kein Charakter → Platzhalter <Name> usw.
 */
function sw_wdb_spieler(array $s): ?array {
    static $memo = [];
    if (!is_user_logged_in() || !function_exists('sw_lm_connect')) return null;
    $quest = ($s['typ'] ?? '') === 'q' ? (int) ($s['id'] ?? 0) : 0;
    if (array_key_exists($quest, $memo)) return $memo[$quest];
    $chars = sw_wdb_meine_chars();
    $maske = $quest ? sw_wdb_quest_maske($quest) : 0;
    $passt = fn($c) => !$maske || ($maske & (1 << ((int) $c['race'] - 1)));
    $wahl = null;
    $held = (string) get_user_meta(get_current_user_id(), '_sw_wdb_held', true);   // „Lesen als“ (sw_wdb_held_html)
    foreach ($chars as $c) if ($held !== '' && $c['name'] === $held && $passt($c)) { $wahl = $c; break; }
    if (!$wahl) foreach ($chars as $c) if ($passt($c)) { $wahl = $c; break; }
    $wahl ??= $chars[0] ?? null;
    if (!$wahl) return $memo[$quest] = null;
    $w = (int) $wahl['gender'] === 1 ? 1 : 0;
    return $memo[$quest] = ['name' => (string) $wahl['name'], 'weiblich' => $w === 1,
        'klasse' => SW_WDB_KLASSE_DE[(int) $wahl['class']][$w] ?? '<Klasse>', 'volk' => SW_WDB_VOLK_DE[(int) $wahl['race']][$w] ?? '<Volk>'];
}

/** Charaktere des Angemeldeten (eingeloggt zuerst, dann zuletzt gespielt). */
function sw_wdb_meine_chars(): array {
    static $c = null;
    if ($c !== null) return $c;
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $c = [];
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    return $c = sw_lm_rows($db, "SELECT c.name, c.race, c.class, c.gender, c.level FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) = UPPER('$u') AND c.deleteInfos_Account IS NULL ORDER BY c.online DESC, c.logout_time DESC LIMIT 20");
}

/** Erlaubte Völker einer Quest (Bitmaske, 0 = alle). */
function sw_wdb_quest_maske(int $quest): int {
    if (!$quest || !($db = sw_lm_connect())) return 0;
    $n = sw_lm_db_names();
    return (int) (sw_lm_rows($db, "SELECT AllowableRaces FROM {$n['world']}.quest_template WHERE ID = $quest")[0]['AllowableRaces'] ?? 0);
}

/** Auswahl „Lesen als“ über Texten mit Platzhaltern (ab zwei Charakteren). Speichern über REST sw/v1/wissen/held. */
function sw_wdb_held_html(array $s): string {
    $chars = sw_wdb_meine_chars();
    if (count($chars) < 2) return '';
    $quest = ($s['typ'] ?? '') === 'q' ? (int) ($s['id'] ?? 0) : 0;
    $maske = $quest ? sw_wdb_quest_maske($quest) : 0;
    $held = (string) get_user_meta(get_current_user_id(), '_sw_wdb_held', true);
    $jetzt = sw_wdb_spieler($s);
    $opt = '<option value="">Automatisch' . ($jetzt && $jetzt['name'] !== $held ? ' (' . esc_html($jetzt['name']) . ')' : '') . '</option>';
    foreach ($chars as $c) {
        $w = (int) $c['gender'] === 1 ? 1 : 0;
        $anders = $maske && !($maske & (1 << ((int) $c['race'] - 1)));
        $opt .= '<option value="' . esc_attr($c['name']) . '"' . selected($held, $c['name'], false) . disabled($anders, true, false) . '>'
            . esc_html($c['name'] . ' – ' . (SW_WDB_VOLK_DE[(int) $c['race']][$w] ?? '') . ' ' . (SW_WDB_KLASSE_DE[(int) $c['class']][$w] ?? '') . ', Stufe ' . (int) $c['level']
            . ($anders ? ' (andere Fraktion)' : '')) . '</option>';
    }
    return '<form class="sw-wdb-als" data-rest="' . esc_url(rest_url('sw/v1/wissen/held')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '">'
        . '<label>Lesen als <select name="held">' . $opt . '</select></label></form>'
        . '<script>document.currentScript.previousElementSibling.querySelector("select").addEventListener("change",function(e){var f=e.target.form;e.target.disabled=true;'
        . 'fetch(f.dataset.rest,{method:"POST",credentials:"same-origin",headers:{"X-WP-Nonce":f.dataset.nonce,"Content-Type":"application/json"},body:JSON.stringify({held:e.target.value})})'
        . '.then(function(){location.reload()},function(){e.target.disabled=false})});</script>';
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/wissen/held', ['methods' => 'POST', 'permission_callback' => fn() => is_user_logged_in(), 'callback' => function (WP_REST_Request $r) {
        $held = trim((string) $r->get_param('held'));
        if ($held === '') { delete_user_meta(get_current_user_id(), '_sw_wdb_held'); return ['ok' => true, 'held' => '']; }
        foreach (sw_wdb_meine_chars() as $c) if ($c['name'] === $held) { update_user_meta(get_current_user_id(), '_sw_wdb_held', $held); return ['ok' => true, 'held' => $held]; }
        return new WP_Error('sw_wdb_held', 'Diesen Charakter gibt es auf deinem Konto nicht.', ['status' => 400]);
    }]);
});

/** Platzhalter der Questtexte: $N Name, $C Klasse, $R Volk, $Gmännlich:weiblich; – mit Charakter eingesetzt, sonst <Name>/<Klasse>/<Volk> und „er/sie“. */
function sw_wdb_platzhalter(string $text, ?array $sp): string {
    $text = (string) preg_replace_callback('/\$[Gg]\s*([^:;]*):([^;]*);/u', fn($m) => $sp ? ($sp['weiblich'] ? $m[2] : $m[1]) : $m[1] . '/' . $m[2], $text);
    $name = $sp ? "\u{E000}" . $sp['name'] . "\u{E001}" : '';   // Marke: wird nach dem Escapen zum Link auf die Charakterseite (sw_wdb_held_link)
    return strtr($text, $sp ? ['$N' => $name, '$n' => $name, '$C' => $sp['klasse'], '$c' => $sp['klasse'], '$R' => $sp['volk'], '$r' => $sp['volk']]
        : ['$N' => '<Name>', '$n' => '<Name>', '$C' => '<Klasse>', '$c' => '<Klasse>', '$R' => '<Volk>', '$r' => '<Volk>']);
}

/** Charaktername aus sw_wdb_platzhalter (zwischen U+E000/U+E001) als hervorgehobener Link auf /charakter/<Name>/. */
function sw_wdb_held_link(string $s): string {
    if (!str_contains($s, "\u{E000}")) return $s;
    return (string) preg_replace_callback('/\x{E000}([^\x{E001}]*)\x{E001}/u', fn($m) => '<a class="sw-wdb-held" href="'
        . esc_url(home_url('/charakter/' . rawurlencode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) . '/')) . '" title="Dein Charakter – zur Charakterseite">' . $m[1] . '</a>', $s);
}

function sw_wdb_hilfe_html(string $text, array $icons, array $links = []): string {
    $esc = fn($k) => htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8');
    $ln = $lg = $lc = [];
    foreach ((array) ($links['n'] ?? []) as $k => $id) $ln[$esc($k)] = sw_wdb_hilfe_url('n', (int) $id);
    foreach ((array) ($links['g'] ?? []) as $k => $ziel) {
        if (preg_match('/^([gm]):(\d+)$/', (string) $ziel, $m)) $lg[$esc($k)] = sw_wdb_hilfe_url($m[1], (int) $m[2]);
    }
    foreach ((array) ($links['c'] ?? []) as $k => $c) {
        if (is_array($c) && count($c) >= 3 && in_array((int) $c[0], SW_WDB_KARTE_MAPS, true)) {
            $label = trim(($c[3] ?? '') . ' ' . $k);
            $lc[$esc($k)] = home_url('/karte/') . '?ort=' . rawurlencode((int) $c[0] . ',' . round((float) $c[1], 1) . ',' . round((float) $c[2], 1) . ',' . $label);
        }
    }
    // Gebietsnamen: nur außerhalb von Marken {…} und fertigen Tags, nur als ganzes Wort; lange Namen zuerst
    $zonen = array_keys($lg);
    usort($zonen, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $zonen_re = $zonen ? '~<a\b[^>]*>.*?</a>|<[^>]+>|\{[^}]*\}|(?<![\p{L}\p{N}])(' . implode('|', array_map(fn($z) => preg_quote($z, '~'), $zonen)) . ')(?![\p{L}\p{N}])~u' : '';
    $text = (string) preg_replace('/^- Werte: Maus über den Link halten\R?/mu', '', $text);   // nur im Spiel (Tooltip)
    $als = is_user_logged_in() && preg_match('/\$[NnCcRrGg]/', $text) ? sw_wdb_held_html((array) ($GLOBALS['sw_wdb_seite_jetzt'] ?? [])) : '';
    $text = sw_wdb_platzhalter($text, sw_wdb_spieler((array) ($GLOBALS['sw_wdb_seite_jetzt'] ?? [])));
    $inline = function (string $s) use ($icons, $ln, $lg, $lc, $zonen_re): string {
        $s = sw_wdb_weblinks(htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));   // „(/shop/)“ u. a. → Link (vor den Marken)
        $s = sw_wdb_held_link($s);   // eingesetzter Charaktername → Charakterseite
        if ($zonen_re) {
            $s = (string) preg_replace_callback($zonen_re, fn($m) => isset($m[1]) && $m[1] !== '' && isset($lg[$m[1]])
                ? '<a class="sw-wdb-link is-gebiet" href="' . esc_url($lg[$m[1]]) . '">' . $m[1] . '</a>' : $m[0], $s);
        }
        $s = preg_replace_callback('/\{i:(\d+):(\d+):([^}]*)\}/', function ($m) use ($icons) {
            $id = (int) $m[1];
            $ico = isset($icons[$id]) ? sw_wdb_hilfe_icon($icons[$id], 'sw-wdb-ico-xs') . ' ' : '';
            return '<a class="sw-wdb-link" href="' . esc_url(sw_wdb_hilfe_url('i', $id)) . '" style="color:' . (SW_WDB_QUALI[(int) $m[2]] ?? '#fff') . '">'
                . $ico . '[' . $m[3] . ']</a>';
        }, $s);
        $s = preg_replace_callback('/\{q:(\d+):(-?\d+):([^}]*)\}/', fn($m) =>
            '<a class="sw-wdb-link is-quest" href="' . esc_url(sw_wdb_hilfe_url('q', (int) $m[1])) . '">[' . $m[3] . ']</a>', $s);
        $s = preg_replace_callback('/\{n:([^}]*)\}/', fn($m) => isset($ln[$m[1]])
            ? '<a class="sw-wdb-link sw-wdb-npc" href="' . esc_url($ln[$m[1]]) . '">' . $m[1] . '</a>'
            : '<span class="sw-wdb-npc">' . $m[1] . '</span>', $s);
        $s = preg_replace('/\{o:([^}]*)\}/', '<span class="sw-wdb-obj">$1</span>', $s);
        $s = preg_replace_callback('/\{c:([^}]*)\}/', fn($m) => isset($lc[$m[1]])
            ? '<a class="sw-wdb-koord" href="' . esc_url($lc[$m[1]]) . '" title="Auf der Karte zeigen">' . $m[1] . '</a>'
            : '<span class="sw-wdb-koord">' . $m[1] . '</span>', $s);
        return (string) preg_replace('/`([^`]+)`/', '<code class="sw-wdb-cmd">$1</code>', $s);
    };
    $h = $als;   // „Lesen als“ (leer ohne Platzhalter bzw. mit nur einem Charakter)
    $jetzt = (array) ($GLOBALS['sw_wdb_seite_jetzt'] ?? []);
    $item_id = ($jetzt['typ'] ?? '') === 'i' ? (int) ($jetzt['id'] ?? 0) : 0;   // Gegenstandsseite: Werte-Kasten und Preiszeile
    $werte = $item_id > 0;
    $list = $para = false;
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $roh) {
        $sub = preg_match('/^\s+-\s/', $roh) === 1;
        $line = trim($roh);
        if ($line === '' || str_starts_with($line, '# ')) {
            if ($para) $h .= '</p>';
            if ($list) $h .= '</ul>';
            $para = $list = false;
            if ($werte && $line !== '' && $line !== '# Überblick') {   // nach dem Überblick, vor „Woher?“
                $h .= sw_wdb_werte_html($item_id, (array) ($links['werte'] ?? []), str_contains($text, "\n# Mögliche Zusätze"));
                $werte = false;
            }
            if ($line !== '') $h .= '<h3>' . $inline(substr($line, 2)) . '</h3>';
            continue;
        }
        if (str_starts_with($line, '> ')) {   // Quellenhinweis unter einem Text (Hintergrund der Gegnerseiten)
            if ($para) $h .= '</p>';
            if ($list) $h .= '</ul>';
            $para = $list = false;
            $q = $inline(substr($line, 2));
            if (!empty($links['wiki']) && preg_match('~^https://warcraft\.wiki\.gg/~', (string) $links['wiki'])) {
                $q = str_replace('Warcraft Wiki', '<a href="' . esc_url((string) $links['wiki']) . '" rel="noopener" target="_blank">Warcraft Wiki</a>', $q);
            }
            $q = str_replace('CC BY-SA 3.0', '<a href="https://creativecommons.org/licenses/by-sa/3.0/deed.de" rel="noopener license" target="_blank">CC BY-SA 3.0</a>', $q);
            $h .= '<p class="sw-wdb-quelle">' . $q . '</p>';
            continue;
        }
        if (str_starts_with($line, '- ')) {
            if ($para) $h .= '</p>';
            $para = false;
            if (!$list) $h .= '<ul>';
            $list = true;
            $li = $inline(substr($line, 2));
            // „…, Verkaufspreis 1 G 51 S 50 K“ (werkzeuge/wdb_seiten.py fmt_geld) → eigene Zeile mit Münzen und Auktionshaus
            if ($item_id && preg_match('/(?:, )?Verkaufspreis ((?:\d+ G)?(?: ?\d+ S)?(?: ?\d+ K)?)\s*$/u', $li, $pm, PREG_OFFSET_CAPTURE) && trim($pm[1][0]) !== '') {
                preg_match('/(\d+) G/', $pm[1][0], $g);
                preg_match('/(\d+) S/', $pm[1][0], $s);
                preg_match('/(\d+) K/', $pm[1][0], $k);
                $kupfer = (int) ($g[1] ?? 0) * 10000 + (int) ($s[1] ?? 0) * 100 + (int) ($k[1] ?? 0);
                $rest = substr($li, 0, $pm[0][1]);
                if ($rest !== '') $h .= '<li' . ($sub ? ' class="is-sub"' : '') . '>' . $rest . '</li>';
                $li = sw_wdb_preis_html($item_id, $kupfer);
            }
            $h .= '<li' . ($sub ? ' class="is-sub"' : '') . '>' . $li . '</li>';
            continue;
        }
        if ($list) $h .= '</ul>';
        $list = false;
        $h .= ($para ? '<br>' : '<p>') . $inline($line);
        $para = true;
    }
    if ($para) $h .= '</p>';
    if ($list) $h .= '</ul>';
    if ($werte) $h .= sw_wdb_werte_html($item_id, (array) ($links['werte'] ?? []), str_contains($text, "\n# Mögliche Zusätze"));   // Seite ohne weitere Abschnitte
    return $h;
}

function sw_wdb_hilfe_meta(array $r): string {
    if ($r['typ'] === 'q') return 'Quest' . ((int) $r['stufe'] > 0 ? ' · Stufe ' . (int) $r['stufe'] : '');
    if ($r['typ'] === 'n') return 'Gegner/NPC' . ((int) $r['stufe'] > 0 ? ' · Stufe ' . (int) $r['stufe'] : '')
        . ([1 => ' · Elite', 2 => ' · Rar-Elite', 3 => ' · Boss', 4 => ' · Rar'][(int) $r['qual']] ?? '');
    if ($r['typ'] === 'g') return 'Gebiet';
    if ($r['typ'] === 'm') return 'Instanz';
    if ($r['typ'] === 'f') return 'Fraktion';
    if ($r['typ'] === 'r') return 'Questreihe' . ((int) $r['stufe'] > 0 ? ' · ab Stufe ' . (int) $r['stufe'] : '');
    if ($r['typ'] === 'e') return 'Weltereignis';
    return 'Gegenstand · ' . (SW_WDB_QUALI_NAME[(int) $r['qual']] ?? '') . ((int) $r['stufe'] > 0 ? ' · ab Stufe ' . (int) $r['stufe'] : '');
}

/*
 * Gleichnamige NPCs (z. B. elfmal „Thrall“ in creature_template: Orgrimmar, Hyjal, Alt-Hügelland, Kolosseum, Questphasen …)
 * unterscheidbar machen: Ort aus `links.g` (werkzeuge/wdb_seiten.py) bzw. der Spawn-Karte, Questphase (phaseMask ohne Grundphase 1)
 * oder Weltereignis (alle Spawns nur in game_event_creature), ohne Spawn notfalls die Instanz aus dem ScriptName.
 * Genutzt von der Suche (features/suche.php) und der Gegnerseite (Kopfzeile + „Weitere Fassungen“).
 */
const SW_WDB_NPC_SKRIPT_INSTANZ = ['npc_hor_' => 668, 'npc_pos_' => 658, 'npc_fos_' => 632];   // Hallen der Reflexion, Grube von Saron, Seelenschmiede

/**
 * $rows: Zeilen aus sw_wdb_web (typ n) mit id und links. $sql: Abfrage-Funktion (Standard sw_wdb_hilfe_rows).
 * Ergebnis [id => ['ort' => …, 'art' => '' | 'Questphase' | 'Ereignis' | Festname, 'rang' => 0 Welt · 1 Instanz · 2 Phase/Ereignis · 3 ohne Fundort,
 * 'label' => 'Orgrimmar · Questphase']].
 */
function sw_wdb_npc_orte(array $rows, ?callable $sql = null): array {
    $sql ??= 'sw_wdb_hilfe_rows';
    $ids = array_values(array_unique(array_filter(array_map(fn($r) => (int) ($r['id'] ?? 0), $rows))));
    if (!$ids) return [];
    $w = sw_lm_db_names()['world'];
    $in = implode(',', $ids);
    $sp = $skript = $mapName = [];
    foreach ($sql("SELECT c.id, GROUP_CONCAT(DISTINCT c.map) AS maps, MAX(c.phaseMask & 1) AS normal,
        MIN(COALESCE(ge.eventEntry, 0) > 0) AS nur_ev, MAX(IF(ge.eventEntry > 0, e.holiday, 0)) AS fest
        FROM $w.creature c LEFT JOIN $w.game_event_creature ge ON ge.guid = c.guid LEFT JOIN $w.game_event e ON e.eventEntry = ge.eventEntry
        WHERE c.id IN ($in) GROUP BY c.id") as $r) $sp[(int) $r['id']] = $r;
    $ohne = array_diff($ids, array_keys($sp));
    if ($ohne) foreach ($sql("SELECT entry, ScriptName FROM $w.creature_template WHERE entry IN (" . implode(',', $ohne) . ")") as $r) {
        foreach (SW_WDB_NPC_SKRIPT_INSTANZ as $pre => $map) if (str_starts_with((string) $r['ScriptName'], $pre)) $skript[(int) $r['entry']] = $map;
    }
    $maps = array_values($skript);
    foreach ($sp as $r) foreach (explode(',', (string) $r['maps']) as $m) if (!isset(SW_WDB_KONTINENTE[(int) $m])) $maps[] = (int) $m;
    if ($maps) foreach ($sql("SELECT id, titel FROM $w.sw_wdb_web WHERE typ = 'm' AND " . sw_wdb_erw_sql() . " AND id IN (" . implode(',', array_unique($maps)) . ")") as $r) {
        $mapName[(int) $r['id']] = (string) $r['titel'];
    }
    $festName = [];
    if (defined('SW_FESTE')) foreach (SW_FESTE as $f) foreach ($f['holidays'] as $hid) $festName[$hid] = $f['name'];
    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $links = is_array($r['links'] ?? null) ? $r['links'] : json_decode((string) ($r['links'] ?? ''), true);
        $gebiete = $instanz = [];
        foreach ((array) ($links['g'] ?? []) as $name => $ziel) {
            if (str_starts_with((string) $ziel, 'm:')) $instanz[] = (string) $name; else $gebiete[] = (string) $name;
        }
        $ort = '';
        if ($instanz) $ort = 'Instanz: ' . $instanz[0];
        elseif ($gebiete) $ort = implode(', ', array_slice($gebiete, 0, 2)) . (count($gebiete) > 2 ? ' u. a.' : '');
        elseif (isset($sp[$id])) {
            $m = (int) explode(',', (string) $sp[$id]['maps'])[0];
            $ort = isset(SW_WDB_KONTINENTE[$m]) ? SW_WDB_KONTINENTE[$m] : (isset($mapName[$m]) ? 'Instanz: ' . $mapName[$m] : '');
            if ($ort !== '' && !isset(SW_WDB_KONTINENTE[$m])) $instanz[] = $ort;
        } elseif (isset($skript[$id]) && isset($mapName[$skript[$id]])) {
            $ort = 'Instanz: ' . $mapName[$skript[$id]];
            $instanz[] = $ort;
        }
        $art = '';
        if (isset($sp[$id])) {
            if (!(int) $sp[$id]['normal']) $art = 'Questphase';
            elseif ((int) $sp[$id]['nur_ev']) $art = $festName[(int) $sp[$id]['fest']] ?? 'Ereignis';
        }
        $rang = $art !== '' ? 2 : ($ort === '' ? 3 : ($instanz ? 1 : 0));
        $out[$id] = ['ort' => $ort, 'art' => $art, 'rang' => $rang,
            'label' => $ort === '' && $art === '' ? 'ohne festen Fundort' : implode(' · ', array_filter([$ort, $art], 'strlen'))];
    }
    return $out;
}

/** Gegnerseite: gleichnamige NPCs [id => Zeile + 'ort'], die eigene eingeschlossen (leer, wenn der Name nur einmal vorkommt). */
function sw_wdb_npc_fassungen(array $s): array {
    $n = sw_lm_db_names();
    $rows = sw_wdb_hilfe_rows("SELECT typ, id, titel, stufe, qual, icon, links FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND " . sw_wdb_erw_sql() . " AND titel = '"
        . sw_wdb_hilfe_esc((string) $s['titel']) . "' ORDER BY id LIMIT 40");
    if (count($rows) < 2) return [];
    $orte = sw_wdb_npc_orte($rows);
    $out = [];
    foreach ($rows as $r) $out[(int) $r['id']] = $r + ['ort' => $orte[(int) $r['id']] ?? ['label' => '', 'rang' => 3]];
    uasort($out, fn($a, $b) => [$a['ort']['rang'], (int) $a['id']] <=> [$b['ort']['rang'], (int) $b['id']]);
    return $out;
}

/** Kasten „Weitere Fassungen“ unter dem Text einer Gegnerseite. */
function sw_wdb_npc_fassungen_box(array $s, array $fassungen): string {
    $andere = array_filter($fassungen, fn($r) => (int) $r['id'] !== (int) $s['id']);
    if (!$andere) return '';
    $h = '<aside class="sw-wdb-markt sw-wdb-fassungen"><h3>Weitere Fassungen</h3><p class="sw-muted">Den Namen „' . esc_html((string) $s['titel'])
        . '“ tragen im Spiel mehrere NPCs – je nach Ort, Instanz, Questphase oder Ereignis.</p><ul>';
    $phase = false;
    foreach ($andere as $r) {
        $phase = $phase || ($r['ort']['art'] ?? '') === 'Questphase';
        $h .= '<li><a href="' . esc_url(sw_wdb_hilfe_url('n', (int) $r['id'])) . '">' . esc_html($r['ort']['label'] !== '' ? $r['ort']['label'] : (string) $r['titel']) . '</a>'
            . ' <span class="sw-muted">· ' . esc_html(preg_replace('/^Gegner\/NPC · /', '', sw_wdb_hilfe_meta($r))) . ' · #' . (int) $r['id'] . '</span></li>';
    }
    $h .= '</ul>';
    if ($phase) $h .= '<p class="sw-muted">Questphase: nur sichtbar, solange man in einer bestimmten Questreihe steckt.</p>';
    return $h . '</aside>';
}

function sw_wdb_hilfe_tipps(array $s): string {
    $n = sw_lm_db_names();
    $rows = sw_wdb_hilfe_rows("SELECT id, quelle, name, ts, text FROM {$n['char']}.sw_wdb_tipp WHERE typ = '" . ($s['typ'] === 'q' ? 'q' : 'i')
        . "' AND ziel = " . (int) $s['id'] . " AND status = 1 ORDER BY quelle = 'ki' DESC, ts LIMIT 50");
    $namen = is_user_logged_in();
    $h = '<section class="sw-wdb-tippliste" aria-labelledby="wdb-tipps"><h3 id="wdb-tipps">Tipps</h3>';
    if (!$rows) $h .= '<p class="sw-muted">Noch keine Tipps.</p>';
    else $h .= '<ul>';
    foreach ($rows as $t) {
        $ki = $t['quelle'] === 'ki';
        $wer = $ki ? '<span class="sw-wdb-badge is-ki" title="Aus den Daten der Quest bzw. des Gegenstands geschrieben">KI-Tipp</span>'
            : '<span class="sw-wdb-tipp-wer">' . esc_html($namen ? (string) $t['name'] : 'Ein Spieler') . '</span>'
              . '<span class="sw-wdb-tipp-zeit">' . esc_html(wp_date('j. M Y', (int) $t['ts'])) . '</span>';
        $h .= '<li class="' . ($ki ? 'is-ki' : 'is-spieler') . '"><p class="sw-wdb-tipp-kopf">' . $wer . '</p><p>' . esc_html((string) $t['text']) . '</p></li>';
    }
    if ($rows) $h .= '</ul>';
    $h .= '<p class="sw-wdb-tipp-neu">Eigenen Tipp schreiben: im Spiel auf dieser Seite unten „Tipp ergänzen“ – '
        . ($s['typ'] === 'q' ? 'Questlog → „Almanach“ oder <code class="sw-wdb-cmd">/almanach ' . (int) $s['id'] . '</code>'
                             : 'Alt-Klick auf den Gegenstand oder <code class="sw-wdb-cmd">/ih ' . (int) $s['id'] . '</code>') . '.</p>';
    if (current_user_can('manage_options')) {
        $h .= '<p class="sw-wdb-edit"><a href="' . esc_url(sw_wdb_vw_url(['ansicht' => 'tipps', 's' => (int) $s['id']])) . '">Tipps verwalten</a></p>';
    }
    return $h . '</section>';
}

// ================================================================ Karten und Azeroth-Atlas
/*
 * Karten auf Gegner-, Quest-, Gegenstands- und Gebietsseiten: gemalte Gebietskarten des Clients (daten/karten-kacheln/zonemaps,
 * werkzeuge/livemap_zonemaps.py, ausgeliefert unter /kacheln/zonemaps/<area>.webp) mit Punkten aus der Spalte `links.karten`
 * (werkzeuge/wdb_seiten.py, Prozentkoordinaten wie im Spiel). Ein Punkt führt zur NPC-Seite oder auf die Livemap (/karte/?ort=).
 * Atlas: /wissen/?atlas – alle Gebiete je Kontinent mit Vorschaubild. Gebiete ohne gemalte Karte (Dalaran, Instanzen) zeigen keine.
 */
const SW_WDB_KONTINENTE = [0 => 'Östliche Königreiche', 1 => 'Kalimdor', 530 => 'Scherbenwelt', 571 => 'Nordend'];

function sw_wdb_almanach_url(): string {
    return home_url('/' . sw_wdb_page_slug() . '/') . '?almanach';
}

/** Bild im Kopf der Almanach-Startseite: der Wanderer und Deckard Cain über dem Almanach (SW-376). */
function sw_wdb_almanach_bild(): string {
    $datei = get_theme_file_path('assets/almanach/gelehrte.webp');
    if (!is_file($datei)) return '';
    return '<img class="sw-wdb-almanach-bild" src="' . esc_url(get_theme_file_uri('assets/almanach/gelehrte.webp') . '?v=' . filemtime($datei))
        . '" width="640" height="658" alt="Ein Wanderer mit Kartenbuch und Deckard Cain mit Feder tragen zusammen, was im Almanach steht" loading="eager" decoding="async">';
}

/** /wissen/?almanach: Startseite des Almanachs (Nachschlagewerk zur Spielwelt; die Artikel bleiben „Wissensdatenbank“). */
function sw_wdb_render_almanach(): string {
    $base = sw_wdb_url();
    $n = sw_lm_db_names();
    $zahl = [];
    foreach (sw_wdb_hilfe_rows("SELECT typ, COUNT(*) AS n FROM {$n['world']}.sw_wdb_seite WHERE " . sw_wdb_erw_sql() . " GROUP BY typ") as $r) $zahl[$r['typ']] = (int) $r['n'];
    foreach (sw_wdb_hilfe_rows("SELECT typ, COUNT(*) AS n FROM {$n['world']}.sw_wdb_web WHERE " . sw_wdb_erw_sql() . " GROUP BY typ") as $r) $zahl[$r['typ']] = (int) $r['n'];
    $f = fn($k) => number_format_i18n($zahl[$k] ?? 0);
    $h = '<nav class="sw-wdb-crumbs" aria-label="Pfad"><a href="' . esc_url($base) . '">Wissensdatenbank</a><span aria-hidden="true">›</span><span>Almanach</span></nav>'
        . '<header class="sw-wdb-atlas-kopf sw-wdb-almanach-kopf"><div><h2>Almanach</h2><p>Das Nachschlagewerk zur Spielwelt – mit den Daten genau dieses Servers: '
        . $f('q') . ' Quests, ' . $f('i') . ' Gegenstände, ' . $f('n') . ' Gegner und NPCs, ' . number_format_i18n(($zahl['g'] ?? 0) + ($zahl['m'] ?? 0)) . ' Gebiete und Instanzen'
        . (!empty($zahl['f']) ? ', ' . $f('f') . ' Fraktionen, ' . $f('r') . ' Questreihen und ' . $f('e') . ' Feste' : '') . '. '
        . 'Questgeber und Abgabe mit Koordinaten, Fundorte auf der Karte, Dropchancen, Händler, Belohnungen und Tipps von Spielern.</p></div>' . sw_wdb_almanach_bild() . '</header>'
        . sw_wdb_search_form('', false)
        . '<a class="sw-wdb-atlas-teaser" href="' . esc_url(sw_wdb_kapitel_url()) . '">' . sw_wdb_icon('inv_misc_book_11', 'sw-wdb-ico')
        . '<span><strong>Kapitel der Geschichte</strong><span>Zeitalter, Akte und Kapitel: was gerade läuft, was schon war und was als Nächstes kommt</span></span><span aria-hidden="true">→</span></a>'
        . '<a class="sw-wdb-atlas-teaser" href="' . esc_url(sw_wdb_atlas_url()) . '">' . sw_wdb_icon('inv_misc_map_01', 'sw-wdb-ico')
        . '<span><strong>Azeroth-Atlas</strong><span>Alle Gebiete mit Karte, Quests, Questgebern, Händlern und seltenen Gegnern</span></span><span aria-hidden="true">→</span></a>'
        . '<section class="sw-wdb-sec"><h2>Im Spiel</h2><ul class="sw-wdb-almanach-hilfe">'
        . '<li>Questlog: Quest auswählen und unten auf „Almanach“ klicken</li>'
        . '<li>Gegenstände mit gedrückter Alt-Taste anklicken (Taschen, Beute, Händler, Links im Chat)</li>'
        . '<li><code class="sw-wdb-cmd">/almanach Hogger</code> sucht nach Namen, <code class="sw-wdb-cmd">/ih Leinenstoff</code> öffnet einen Gegenstand</li>'
        . '</ul></section>'
        . sw_wdb_almanach_listen();
    return $h . '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Wissensdatenbank</a></div>';
}

/** Aktuelle Epoche der Welt: 0 = Classic, 1 = Burning Crusade, 2 = Wrath of the Lich King (Höchststufe der Phase). */
function sw_wdb_epoche(): int {
    static $e = null;
    if ($e !== null) return $e;
    $cap = function_exists('sw_erw_aktuell') && function_exists('sw_wg_cap') ? (int) sw_wg_cap(sw_erw_aktuell()) : 60;
    return $e = $cap <= 60 ? 0 : ($cap <= 70 ? 1 : 2);
}

/** SQL-Bedingung „nur bis zur aktuellen Epoche“ (Spalte erw aus werkzeuge/wdb_seiten.py, 0 Classic/1 TBC/2 WotLK). */
function sw_wdb_erw_sql(string $alias = ''): string {
    return $alias . 'erw <= ' . sw_wdb_epoche();
}

// ---------------------------------------------------------------- Phase und Kapitel (Spalte ab, 21.11.2026)
// werkzeuge/wdb_seiten.py schreibt je Seite `ab` = Index in SW_ERW_BRACKETS: ab welchem Kapitel es sie im Spiel gibt. Spätere
// Zeitalter bleiben verborgen (erw), innerhalb des Zeitalters wird Späteres angekündigt („Kommt in Akt II – Kapitel 1 …“).

/** Phase der Welt als Index in SW_ERW_BRACKETS. Zum Prüfen auf Staging (Adresse 127.0.0.1/localhost) oder als Admin: ?wdb_phase=60_1_2 */
function sw_wdb_phase(): int {
    static $p = null;
    if ($p !== null) return $p;
    $liste = defined('SW_ERW_BRACKETS') ? SW_ERW_BRACKETS : [];
    $raw = function_exists('sw_erw_aktuell') ? sw_erw_aktuell() : '60_1_2';
    $test = isset($_GET['wdb_phase']) ? sanitize_text_field(wp_unslash($_GET['wdb_phase'])) : '';
    if ($test !== '' && in_array($test, $liste, true)
        && (in_array((string) parse_url(home_url(), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true) || current_user_can('manage_options'))) $raw = $test;
    $i = array_search($raw, $liste, true);
    return $p = $i === false ? 0 : (int) $i;
}

/** Spalte `ab` – oder 0, solange werkzeuge/wdb_seiten.py die Tabellen noch ohne sie geschrieben hat (Live bis zum nächsten Lauf). */
function sw_wdb_ab_col(string $alias = ''): string {
    static $da = null;
    if ($da === null) {
        $da = get_transient('sw_wdb_ab_da');
        if ($da === false) {
            $n = sw_lm_db_names();
            $da = (string) (int) (sw_wdb_hilfe_rows("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = '"
                . sw_wdb_hilfe_esc(str_replace('`', '', $n['world'])) . "' AND table_name = 'sw_wdb_web' AND column_name = 'ab'")[0]['n'] ?? 0);
            set_transient('sw_wdb_ab_da', $da, 10 * MINUTE_IN_SECONDS);
        }
    }
    return $da === '1' ? $alias . 'ab' : '0';
}

/** Link auf die Kapitel-Übersicht bzw. ein Kapitel im Almanach. */
function sw_wdb_kapitel_url(string $phase = ''): string {
    return home_url('/' . sw_wdb_page_slug() . '/') . '?kapitel' . ($phase !== '' ? '=' . rawurlencode($phase) : '');
}

/** Kommt die Seite erst später (ab > Phase)? → ['phase', 'label' („Akt II – … · Kapitel 1: Onyxias Hort“), 'kapitel', 'url'], sonst null. */
function sw_wdb_kommt(int $ab): ?array {
    if ($ab <= sw_wdb_phase() || !defined('SW_ERW_BRACKETS')) return null;
    $ph = (string) (SW_ERW_BRACKETS[$ab] ?? '');
    if ($ph === '') return null;
    $k = function_exists('sw_gs_kapitel_info') ? sw_gs_kapitel_info($ph) : null;
    $kap = $k ? (($k['nr'] ? 'Kapitel ' . $k['nr'] . ': ' : '') . $k['titel']) : 'Phase ' . str_replace('_', '.', $ph);
    return ['phase' => $ph, 'label' => ($k && $k['akt_label'] !== '' ? $k['akt_label'] . ' · ' : '') . $kap, 'kapitel' => $kap, 'url' => sw_wdb_kapitel_url($ph)];
}

/** Kurzes Schild für Listen („ab Kapitel 1: Onyxias Hort“). */
function sw_wdb_kommt_schild(int $ab): string {
    $k = sw_wdb_kommt($ab);
    return $k ? '<span class="sw-wdb-kommt-schild" title="' . esc_attr('Kommt in ' . $k['label']) . '">ab ' . esc_html($k['kapitel']) . '</span>' : '';
}

/** Almanach-Startseite: Feste, Fraktionen und Questreihen (Seiten aus werkzeuge/wdb_wiki.py, Typ e/f/r in sw_wdb_web). */
function sw_wdb_almanach_listen(): string {
    $n = sw_lm_db_names();
    $rows = sw_wdb_hilfe_rows("SELECT typ, id, titel, stufe, qual, icon FROM {$n['world']}.sw_wdb_web WHERE typ IN ('e', 'f', 'r') AND " . sw_wdb_erw_sql());
    if (!$rows) return '';
    $nach = ['e' => [], 'f' => [], 'r' => []];
    foreach ($rows as $r) $nach[$r['typ']][] = $r;
    $h = '';
    if ($nach['e']) {
        usort($nach['e'], fn($a, $b) => strcoll((string) $a['titel'], (string) $b['titel']));
        $h .= '<section class="sw-wdb-sec"><h2>Feste und Ereignisse</h2><ul class="sw-wdb-oft">';
        foreach ($nach['e'] as $r) {
            $h .= '<li><a href="' . esc_url(sw_wdb_hilfe_url('e', (int) $r['id'])) . '">'
                . sw_wdb_icon((string) $r['icon'], 'sw-wdb-ico-xs sw-wdb-oft-ico') . '<strong>' . esc_html((string) $r['titel']) . '</strong>'
                . '<span class="sw-wdb-teaser">Geschichte, Quests und wer dabei ist</span></a></li>';
        }
        $h .= '</ul></section>';
    }
    if ($nach['f']) {
        usort($nach['f'], fn($a, $b) => strcoll((string) $a['titel'], (string) $b['titel']));
        $h .= '<section class="sw-wdb-sec"><h2>Fraktionen</h2><p class="sw-wdb-teaser">Wer sie sind, womit man Ruf gewinnt, Belohnungen und Quartiermeister.</p>';
        // qual = Erweiterung (werkzeuge/wdb_seiten.py): Gruppen wie in der Ruf-Liste des Spiels; spätere eingeklappt
        $gruppen = [0 => 'Azeroth', 1 => 'Scherbenwelt', 2 => 'Nordend'];
        foreach ($gruppen as $erw => $name) {
            if ($erw > sw_wdb_epoche()) break;   // spätere Epochen erscheinen erst mit dem Erweiterungswechsel
            $teil = array_filter($nach['f'], fn($r) => (int) $r['qual'] === $erw);
            if (!$teil) continue;
            $liste = '<ul class="sw-wdb-atlas-inst">';
            foreach ($teil as $r) $liste .= '<li><a href="' . esc_url(sw_wdb_hilfe_url('f', (int) $r['id'])) . '">' . esc_html((string) $r['titel']) . '</a></li>';
            $liste .= '</ul>';
            $h .= (sw_wdb_epoche() > 0 ? '<h3>' . esc_html($name) . '</h3>' : '') . $liste;
        }
        $h .= '</section>';
    }
    if ($nach['r']) {
        usort($nach['r'], fn($a, $b) => [(int) $a['stufe'], (string) $a['titel']] <=> [(int) $b['stufe'], (string) $b['titel']]);
        $h .= '<section class="sw-wdb-sec"><h2>Questreihen</h2><p class="sw-wdb-teaser">Die Geschichte hinter großen Questketten, mit allen Quests in Reihenfolge.</p>'
            . '<ul class="sw-wdb-atlas-inst">';
        foreach ($nach['r'] as $r) {
            $titel = preg_replace('/\s*\(Questreihe\)$/u', '', (string) $r['titel']);
            $h .= '<li><a href="' . esc_url(sw_wdb_hilfe_url('r', (int) $r['id'])) . '">' . esc_html($titel) . '</a>'
                . ((int) $r['stufe'] > 0 ? ' <span>ab Stufe ' . (int) $r['stufe'] . '</span>' : '') . '</li>';
        }
        $h .= '</ul></section>';
    }
    return $h;
}

/**
 * /wissen/?kapitel – die Geschichte der Welt nach Zeitaltern, Akten und Kapiteln (lua_scripts/Wissensdatenbank/Kapitel.lua über
 * sw_gs_kapitel). /wissen/?kapitel=<phase> – ein Kapitel mit Lore, Freischaltungen und seinen Dungeons und Quests (Spalte ab).
 */
function sw_wdb_render_kapitel(): string {
    $base = sw_wdb_url();
    $alle = function_exists('sw_gs_kapitel') ? sw_gs_kapitel() : [];
    $liste = defined('SW_ERW_BRACKETS') ? SW_ERW_BRACKETS : [];
    $jetzt = sw_wdb_phase();
    $ZEIT = ['Classic', 'The Burning Crusade', 'Wrath of the Lich King'];
    $idx = fn(string $p) => ($i = array_search($p, $liste, true)) === false ? -1 : (int) $i;
    $status = function (string $p) use ($idx, $jetzt): array {
        $i = $idx($p);
        return $i < $jetzt ? ['vorbei', 'erzählt'] : ($i === $jetzt ? ['jetzt', 'jetzt'] : ['bald', 'kommt noch']);
    };
    $kopf = fn(array $k) => ($k['nr'] ? 'Kapitel ' . $k['nr'] . ' – ' : '') . $k['titel'];
    $h = '<nav class="sw-wdb-crumbs" aria-label="Pfad"><a href="' . esc_url($base) . '">Wissensdatenbank</a><span aria-hidden="true">›</span>'
        . '<a href="' . esc_url(sw_wdb_almanach_url()) . '">Almanach</a><span aria-hidden="true">›</span>';
    $ph = sanitize_text_field(wp_unslash($_GET['kapitel'] ?? ''));
    if ($ph !== '' && isset($alle[$ph])) {
        $k = $alle[$ph];
        $i = $idx($ph);
        [$st, $stText] = $status($ph);
        $n = sw_lm_db_names();
        $abc = sw_wdb_ab_col();
        $inst = $quests = [];
        $qn = 0;
        if ($abc !== '0' && $i >= 0) {
            $inst = sw_wdb_hilfe_rows("SELECT id, titel FROM {$n['world']}.sw_wdb_web WHERE typ = 'm' AND ab = $i AND " . sw_wdb_erw_sql() . " ORDER BY titel");
            $qn = (int) (sw_wdb_hilfe_rows("SELECT COUNT(*) AS n FROM {$n['world']}.sw_wdb_seite WHERE typ = 'q' AND ab = $i AND " . sw_wdb_erw_sql())[0]['n'] ?? 0);
            $quests = sw_wdb_hilfe_rows("SELECT id, titel, stufe FROM {$n['world']}.sw_wdb_seite WHERE typ = 'q' AND ab = $i AND " . sw_wdb_erw_sql()
                . " ORDER BY stufe DESC, titel LIMIT 40");
        }
        $keys = array_keys($alle);
        $pos = array_search($ph, $keys, true);
        $vor = $pos > 0 ? $keys[$pos - 1] : '';
        $nach = $pos !== false && $pos < count($keys) - 1 ? $keys[$pos + 1] : '';
        $h .= '<a href="' . esc_url(sw_wdb_kapitel_url()) . '">Kapitel der Geschichte</a><span aria-hidden="true">›</span><span>' . esc_html($k['titel']) . '</span></nav>'
            . '<article class="sw-wdb-art sw-wdb-kapitel is-' . $st . '"><header class="sw-wdb-kapitel-kopf"><p class="sw-wdb-kapitel-akt">'
            . esc_html(($k['akt_label'] !== '' ? $k['akt_label'] . ' · ' : '') . $ZEIT[$k['zeitalter']]) . '</p><h2>' . esc_html($kopf($k)) . '</h2>'
            . '<p class="sw-wdb-kapitel-st is-' . $st . '">' . esc_html($stText) . '</p></header><div class="sw-wdb-body">'
            . ($k['satz'] !== '' ? '<p><strong>' . esc_html($k['satz']) . '</strong></p>' : '')
            . ($k['lore'] !== '' ? '<p>' . esc_html($k['lore']) . '</p>' : '')
            . ($k['neu'] ? '<h3>' . ($st === 'bald' ? 'Wird freigeschaltet' : 'Freigeschaltet') . '</h3><ul>' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', $k['neu'])) . '</ul>' : '')
            . ($inst ? '<h3>Dungeons und Schlachtzüge</h3><ul class="sw-wdb-atlas-inst">' . implode('', array_map(fn($r) => '<li><a href="'
                . esc_url(sw_wdb_hilfe_url('m', (int) $r['id'])) . '">' . esc_html((string) $r['titel']) . '</a></li>', $inst)) . '</ul>' : '')
            . ($quests ? '<h3>Quests in diesem Kapitel</h3><p class="sw-muted">' . number_format_i18n($qn) . ' Quests werden mit diesem Kapitel spielbar'
                . ($qn > count($quests) ? ', hier die ersten ' . count($quests) : '') . '.</p><ul class="sw-wdb-kapitel-quests">'
                . implode('', array_map(fn($r) => '<li><a href="' . esc_url(sw_wdb_hilfe_url('q', (int) $r['id'])) . '">' . esc_html((string) $r['titel'])
                    . '</a> <span class="sw-muted">(' . (int) $r['stufe'] . ')</span></li>', $quests)) . '</ul>' : '')
            . '</div><p class="sw-wdb-kapitel-nav">'
            . ($vor !== '' ? '<a href="' . esc_url(sw_wdb_kapitel_url($vor)) . '">← ' . esc_html($alle[$vor]['titel']) . '</a>' : '<span></span>')
            . '<a href="' . esc_url(sw_wdb_kapitel_url()) . '">Alle Kapitel</a>'
            . ($nach !== '' ? '<a href="' . esc_url(sw_wdb_kapitel_url($nach)) . '">' . esc_html($alle[$nach]['titel']) . ' →</a>' : '<span></span>')
            . '</p></article>';
        return $h . '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Wissensdatenbank</a>' . sw_wdb_search_form('', false) . '</div>';
    }
    // Übersicht: Zeitalter → Akt → Kapitel
    $h .= '<span>Kapitel der Geschichte</span></nav><header class="sw-wdb-atlas-kopf"><h2>Kapitel der Geschichte</h2><p>Silberwacht erzählt '
        . 'die Geschichte von World of Warcraft noch einmal – Zeitalter für Zeitalter, Akt für Akt, Kapitel für Kapitel. Jedes Kapitel schaltet '
        . 'neue Dungeons, Schlachtzüge und Quests frei. Was hier „kommt noch“ heißt, zeigt der Almanach schon, aber im Spiel gibt es das erst später.</p></header>';
    $gruppen = [];
    foreach ($alle as $p => $k) $gruppen[$k['zeitalter']][$k['akt_label'] !== '' ? $k['akt_label'] : ''][$p] = $k;
    foreach ($gruppen as $z => $akte) {
        $offen = $z <= sw_wdb_epoche();
        $h .= '<details class="sw-wdb-atlas-kont"' . ($offen ? ' open' : '') . '><summary><h3>' . esc_html($ZEIT[$z]) . '</h3><span>'
            . array_sum(array_map('count', $akte)) . ' Kapitel</span></summary><div class="sw-wdb-kapitel-akte">';
        foreach ($akte as $akt => $kap) {
            $h .= '<section class="sw-wdb-kapitel-akt-box">' . ($akt !== '' ? '<h4>' . esc_html($akt) . '</h4>' : '') . '<ol>';
            foreach ($kap as $p => $k) {
                [$st, $stText] = $status($p);
                $h .= '<li class="is-' . $st . '"><a href="' . esc_url(sw_wdb_kapitel_url($p)) . '">' . esc_html($kopf($k)) . '</a>'
                    . ' <span class="sw-wdb-kapitel-st is-' . $st . '">' . esc_html($stText) . '</span>'
                    . ($k['satz'] !== '' ? '<span class="sw-muted">' . esc_html($k['satz']) . '</span>' : '') . '</li>';
            }
            $h .= '</ol></section>';
        }
        $h .= '</div></details>';
    }
    return $h . '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Wissensdatenbank</a>' . sw_wdb_search_form('', false) . '</div>';
}

function sw_wdb_atlas_url(): string {
    return home_url('/' . sw_wdb_page_slug() . '/') . '?atlas';
}

/**
 * [area => ['map', 'file', 'b' => [left, right, top, bottom]]] – Gebietskarten mit Koordinatengrenzen. Quelle atlas.json
 * (werkzeuge/atlas_karten.py: Wowhead-Karten, deutsch, aufgedeckt); Rückfall zonemaps.json (eigene, teils lückenhaft).
 */
function sw_wdb_zonemaps(): array {
    static $z = null;
    if ($z !== null) return $z;
    $z = [];
    $dir = getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles';
    foreach ((array) sw_wdb_atlas_index() as $area => $e) {
        if (is_array($e['b'] ?? null) && count($e['b']) === 4) {
            $z[(int) $area] = ['map' => (int) $e['map'], 'file' => (string) $e['file'], 'b' => array_map('floatval', $e['b'])];
        }
    }
    if (!$z) {
        $j = is_readable("$dir/zonemaps.json") ? json_decode((string) file_get_contents("$dir/zonemaps.json"), true) : null;
        foreach ((array) $j as $e) {
            if (isset($e['area'], $e['bounds'], $e['file']) && count($e['bounds']) === 4) {
                $z[(int) $e['area']] = ['map' => (int) $e['map'], 'file' => (string) $e['file'], 'b' => array_map('floatval', $e['bounds'])];
            }
        }
    }
    return $z;
}

function sw_wdb_atlas_index(): array {
    static $j = null;
    if ($j === null) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/atlas.json';
        $j = is_readable($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
    }
    return $j;
}

/** data-hd="…" für ein Gebiet, wenn es die HD-Fassung gibt (werkzeuge/atlas_hd.py → atlas/hd/<area>.webp, 2004 × 1336); wissen.js lädt sie beim Zoomen. */
function sw_wdb_atlas_hd_attr(int $area): string {
    $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/atlas/hd/' . $area . '.webp';
    return is_file($f) ? ' data-hd="' . esc_url(home_url('/kacheln/atlas/hd/' . $area . '.webp')) . '"' : '';
}

/** Übersichtskarte einer Instanz (Kartennummer) – nur Bild, ohne Koordinatengrenzen; '' wenn keine. */
function sw_wdb_instanz_bild(int $map): string {
    foreach (sw_wdb_atlas_index() as $e) {
        if ((int) ($e['map'] ?? -1) === $map && empty($e['b'])) return (string) $e['file'];
    }
    return '';
}

/** Livemap-Link (/karte/?ort=map,x,y,Beschriftung) für einen Punkt in Kartenprozent; '' wenn die Livemap das Gebiet nicht hat. */
function sw_wdb_ort_url(int $area, float $px, float $py, string $label, bool $gebietskarte = false): string {
    $z = sw_wdb_zonemaps()[$area] ?? null;
    if (!$z || !in_array($z['map'], SW_WDB_KARTE_MAPS, true)) return '';
    [$l, $r, $t, $b] = $z['b'];
    $gx = $t - $py / 100 * ($t - $b);
    $gy = $l - $px / 100 * ($l - $r);
    return home_url('/karte/') . '?ort=' . rawurlencode($z['map'] . ',' . round($gx, 1) . ',' . round($gy, 1) . ',' . mb_substr($label, 0, 60))
        . ($gebietskarte ? '&gebietskarte=1' : '');
}

function sw_wdb_koord(float $x, float $y): string {
    return str_replace('.', ',', sprintf('%.1f / %.1f', $x, $y));
}

/** Karte(n) mit Punkten; mehrere Gebiete als Reiter, Ebenen (Fundorte, Questgeber …) zum Ein- und Ausblenden. */
const SW_WDB_EBENEN_REIHE = ['spawn', 'start', 'ende', 'ziel', 'drop', 'objekt', 'eingang', 'questgeber', 'flug', 'gastwirt', 'haendler',
    'reparatur', 'lehrer', 'bank', 'auktion', 'stall', 'selten', 'kraeuter', 'erz'];

/** Auswahl Kontinent → Gebiet (wie im Atlas), springt per Formular/Skript auf ?gebiet=<id>. */
function sw_wdb_gebietswahl(int $aktiv = 0): string {
    $zm = sw_wdb_zonemaps();
    $n = sw_lm_db_names();
    $gruppen = [];
    foreach (sw_wdb_hilfe_rows("SELECT id, titel, links FROM {$n['world']}.sw_wdb_web WHERE typ = 'g' AND " . sw_wdb_erw_sql() . " ORDER BY titel") as $r) {
        $id = (int) $r['id'];
        $l = json_decode((string) $r['links'], true);
        if (!isset($zm[$id]) || empty($l['meta']['zone'])) continue;
        $gruppen[$zm[$id]['map']][$id] = (string) $r['titel'];
    }
    if (!$gruppen) return '';
    $h = '<form class="sw-wdb-gebietswahl" method="get" action="' . esc_url(home_url('/' . sw_wdb_page_slug() . '/')) . '">'
        . '<label for="sw-wdb-gebiet">Gebiet</label><select id="sw-wdb-gebiet" name="gebiet" data-wdb-gebietswahl>';
    foreach ([0, 1, 530, 571] as $map) {
        if (empty($gruppen[$map])) continue;
        $h .= '<optgroup label="' . esc_attr(SW_WDB_KONTINENTE[$map]) . '">';
        foreach ($gruppen[$map] as $id => $t) $h .= '<option value="' . $id . '"' . ($id === $aktiv ? ' selected' : '') . '>' . esc_html($t) . '</option>';
        $h .= '</optgroup>';
    }
    return $h . '</select><button type="submit">Zeigen</button></form>';
}

function sw_wdb_karte_html(array $karten, string $titel): string {
    $zm = sw_wdb_zonemaps();
    $karten = array_values(array_filter($karten, fn($k) => is_array($k) && isset($zm[(int) ($k['g'] ?? 0)])));
    if (!$karten) return '';
    $arten = $anzahl = [];
    foreach ($karten as $k) foreach ((array) ($k['ebenen'] ?? []) as $eb) {
        $arten[(string) $eb['art']] = (string) $eb['titel'];
        $anzahl[(string) $eb['art']] = ($anzahl[(string) $eb['art']] ?? 0) + count((array) $eb['punkte']);
    }
    $reihe = array_flip(SW_WDB_EBENEN_REIHE);
    uksort($arten, fn($a, $b) => ($reihe[$a] ?? 99) <=> ($reihe[$b] ?? 99));
    // Erz und Kräuter sind dicht gesät: anfangs aus, damit die Karte lesbar bleibt (nur auf Gebietsseiten mit Diensten)
    $aus = count($arten) > 4 ? ['kraeuter', 'erz', 'reparatur'] : [];
    $h = '<section class="sw-wdb-atlas" data-wdb-atlas aria-label="Karte">';
    if (count($karten) > 1) {
        $h .= '<div class="sw-wdb-atlas-tabs" role="tablist" aria-label="Gebiete">';
        foreach ($karten as $i => $k) {
            $n = array_sum(array_map(fn($eb) => count((array) $eb['punkte']), (array) $k['ebenen']));
            $h .= '<button type="button" role="tab" aria-selected="' . ($i ? 'false' : 'true') . '" data-zone="' . (int) $k['g'] . '">'
                . esc_html((string) $k['name']) . ' <span>' . $n . '</span></button>';
        }
        $h .= '</div>';
    }
    if ($arten) {
        $h .= '<div class="sw-wdb-atlas-leg' . (count($arten) > 4 ? ' is-panel' : '') . '">' . (count($arten) > 4 ? '<p class="sw-wdb-atlas-leg-kopf">Das findest du hier</p>' : '');
        foreach ($arten as $art => $t) {
            $n = '<b>' . number_format_i18n($anzahl[$art] ?? 0) . '</b>';
            $h .= count($arten) > 1
                ? '<label class="is-' . esc_attr($art) . '"><input type="checkbox"' . (in_array($art, $aus, true) ? '' : ' checked') . ' data-ebene="' . esc_attr($art) . '"><i aria-hidden="true"></i>' . esc_html($t) . ' ' . $n . '</label>'
                : '<span class="is-' . esc_attr($art) . '"><i aria-hidden="true"></i>' . esc_html($t) . '</span>';
        }
        $h .= '</div>';
    }
    foreach ($karten as $i => $k) {
        $g = (int) $k['g'];
        $name = (string) $k['name'];
        $h .= '<div class="sw-wdb-atlas-zone-karte" data-zone="' . $g . '"' . ($i ? ' hidden' : '') . '><div class="sw-wdb-atlas-karte">'
            . '<img src="' . esc_url(home_url('/kacheln/' . $zm[$g]['file'])) . '"' . sw_wdb_atlas_hd_attr($g) . ' alt="Karte: ' . esc_attr($name) . '" width="1024" height="683" loading="lazy" decoding="async">';
        foreach ((array) ($k['ebenen'] ?? []) as $eb) {
            $art = esc_attr((string) $eb['art']);
            foreach ((array) $eb['punkte'] as $p) {
                if (!is_array($p) || count($p) < 2) continue;
                $x = (float) $p[0];
                $y = (float) $p[1];
                $label = (string) ($p[2] ?? $titel);
                $ziel = $p[3] ?? 0;
                $href = is_string($ziel) && preg_match('/^([gm]):(\d+)$/', $ziel, $zm2) ? sw_wdb_hilfe_url($zm2[1], (int) $zm2[2])
                    : ((int) $ziel ? sw_wdb_hilfe_url('n', (int) $ziel) : sw_wdb_ort_url($g, $x, $y, $label));
                $tip = esc_attr($label . ' – ' . sw_wdb_koord($x, $y));
                $pos = 'left:' . round($x, 1) . '%;top:' . round($y, 1) . '%';
                $hid = in_array((string) $eb['art'], $aus, true) ? ' hidden' : '';
                $h .= $href
                    ? '<a class="sw-wdb-pin is-' . $art . '" data-ebene="' . $art . '" style="' . $pos . '" href="' . esc_url($href) . '" title="' . $tip . '" aria-label="' . $tip . '"' . $hid . '></a>'
                    : '<span class="sw-wdb-pin is-' . $art . '" data-ebene="' . $art . '" style="' . $pos . '" title="' . $tip . '"' . $hid . '></span>';
            }
        }
        $welt = sw_wdb_ort_url($g, 50, 50, $name, true);
        $h .= '</div><p class="sw-wdb-atlas-fuss"><strong>' . esc_html($name) . '</strong>'
            . ($welt ? ' · <a href="' . esc_url($welt) . '">Auf der Weltkarte öffnen</a>' : '')
            . ' · <a href="' . esc_url(sw_wdb_hilfe_url('g', $g)) . '">Gebiet im Atlas</a>'
            . (sw_wdb_atlas_index() ? '<span class="sw-wdb-atlas-quelle"> · Karte: Wowhead</span>' : '') . '</p></div>';
    }
    return $h . '</section>';
}

/** /wissen/?atlas: alle Gebiete je Kontinent (Vorschaubild, Stufen, Quests), dazu die Instanzen. */
function sw_wdb_render_atlas(): string {
    $base = sw_wdb_url();
    $n = sw_lm_db_names();
    $zm = sw_wdb_zonemaps();
    $rows = sw_wdb_hilfe_rows("SELECT typ, id, titel, links, " . sw_wdb_ab_col() . " AS ab FROM {$n['world']}.sw_wdb_web WHERE typ IN ('g', 'm') AND " . sw_wdb_erw_sql());
    $gruppen = $instanzen = [];
    foreach ($rows as $r) {
        $l = json_decode((string) $r['links'], true);
        $meta = is_array($l) ? (array) ($l['meta'] ?? []) : [];
        $id = (int) $r['id'];
        $st = $meta['gegner'] ?? $meta['stufen'] ?? null;
        $zeile = ['id' => $id, 'titel' => (string) $r['titel'], 'quests' => (int) ($meta['quests'] ?? 0), 'ab' => (int) ($r['ab'] ?? 0),
                  'stufen' => is_array($st) ? array_map('intval', $st) : null, 'bild' => $zm[$id]['file'] ?? ''];
        if ($r['typ'] === 'm') {
            $zeile['bild'] = sw_wdb_instanz_bild($id);
            if ($zeile['quests'] || $zeile['stufen'] || $zeile['bild']) $instanzen[] = $zeile;
            continue;
        }
        if (empty($meta['zone']) && !isset($zm[$id])) continue;   // Teilgebiete stehen auf der Seite ihres Gebiets
        $map = isset($zm[$id]) ? $zm[$id]['map'] : (int) ($meta['map'] ?? -1);
        $gruppen[isset(SW_WDB_KONTINENTE[$map]) ? $map : -1][] = $zeile;   // Schlachtfelder, Instanz-Teilgebiete …
    }
    $sort = fn($a, $b) => [($a['stufen'][0] ?? 99), $a['titel']] <=> [($b['stufen'][0] ?? 99), $b['titel']];
    $karte = function (array $z, string $typ) use ($zm): string {
        $info = [];
        if ($z['stufen']) $info[] = 'Stufe ' . $z['stufen'][0] . ($z['stufen'][1] !== $z['stufen'][0] ? '–' . $z['stufen'][1] : '');
        if ($z['quests']) $info[] = $z['quests'] . ' Quests';
        $schild = sw_wdb_kommt_schild((int) $z['ab']);   // Instanzen späterer Kapitel: ausgegraut mit „ab Kapitel …“
        return '<a class="sw-wdb-atlas-gebiet' . ($schild !== '' ? ' is-kommt' : '') . '" href="' . esc_url(sw_wdb_hilfe_url($typ, $z['id'])) . '">' . $schild
            . ($z['bild'] ? '<img src="' . esc_url(home_url('/kacheln/' . $z['bild'])) . '" alt="" width="1024" height="683" loading="lazy" decoding="async">'
                          : '<span class="sw-wdb-atlas-ohne" aria-hidden="true">' . sw_wdb_icon('inv_misc_map_01', 'sw-wdb-ico') . '</span>')
            . '<strong>' . esc_html($z['titel']) . '</strong><span>' . esc_html(implode(' · ', $info)) . '</span></a>';
    };
    $h = '<nav class="sw-wdb-crumbs" aria-label="Pfad"><a href="' . esc_url($base) . '">Wissensdatenbank</a><span aria-hidden="true">›</span><a href="' . esc_url(sw_wdb_almanach_url()) . '">Almanach</a><span aria-hidden="true">›</span><span>Atlas</span></nav>'
        . '<header class="sw-wdb-atlas-kopf"><h2>Azeroth-Atlas</h2><p>Jedes Gebiet mit Karte, Quests, Questgebern, Händlern, Lehrern, Flugmeistern und seltenen Gegnern. '
        . 'Wo die Spieler und Bots gerade sind, zeigt die <a href="' . esc_url(home_url('/karte/')) . '">Weltkarte (live)</a>.</p></header>' . sw_wdb_gebietswahl();
    foreach ([0, 1, 530, 571, -1] as $map) {
        if (empty($gruppen[$map])) continue;
        usort($gruppen[$map], $sort);
        $titel = SW_WDB_KONTINENTE[$map] ?? 'Weitere Gebiete';
        $offen = in_array($map, [0, 1], true);
        $h .= '<details class="sw-wdb-atlas-kont"' . ($offen ? ' open' : '') . '><summary><h3>' . esc_html($titel) . '</h3><span>' . count($gruppen[$map]) . ' Gebiete</span></summary>'
            . '<div class="sw-wdb-atlas-grid">' . implode('', array_map(fn($z) => $karte($z, 'g'), $gruppen[$map])) . '</div></details>';
    }
    if ($instanzen) {
        usort($instanzen, $sort);
        $h .= '<details class="sw-wdb-atlas-kont"><summary><h3>Dungeons und Schlachtzüge</h3><span>' . count($instanzen) . '</span></summary>'
            . '<div class="sw-wdb-atlas-grid">' . implode('', array_map(fn($z) => $karte($z, 'm'), $instanzen)) . '</div></details>';
    }
    return $h . '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Wissensdatenbank</a>' . sw_wdb_search_form('', false) . '</div>';
}

function sw_wdb_render_hilfe(array $s): string {
    $GLOBALS['sw_wdb_seite_jetzt'] = $s;   // für die Platzhalter im Text (sw_wdb_spieler: passende Fraktion bei Quests)
    $base = sw_wdb_url();
    $quest = $s['typ'] === 'q';
    $n = sw_lm_db_names();
    $icons = [];
    if (preg_match_all('/\{i:(\d+):/', (string) $s['text'], $m)) {
        $ids = implode(',', array_slice(array_unique(array_map('intval', $m[1])), 0, 200));
        foreach (sw_wdb_hilfe_rows("SELECT id, icon FROM {$n['world']}.sw_wdb_seite WHERE typ = 'i' AND id IN ($ids)") as $r) {
            $icons[(int) $r['id']] = (string) $r['icon'];
        }
    }
    $item = $s['typ'] === 'i';
    $web = !$quest && !$item;   // Gegner- und Gebietsseiten: nur Website, ohne Tipps
    $links = json_decode((string) ($s['links'] ?? ''), true);
    $links = is_array($links) ? $links : [];
    $h = '<nav class="sw-wdb-crumbs" aria-label="Pfad"><a href="' . esc_url($base) . '">Wissensdatenbank</a><span aria-hidden="true">›</span>'
        . '<a href="' . esc_url(sw_wdb_almanach_url()) . '">Almanach</a><span aria-hidden="true">›</span>'
        . (in_array($s['typ'], ['g', 'm'], true) ? '<a href="' . esc_url(sw_wdb_atlas_url()) . '">Atlas</a><span aria-hidden="true">›</span>' : '')
        . '<span>' . esc_html(SW_WDB_HILFE_ART[$s['typ']] ?? 'Gegenstände') . '</span></nav>';
    $farbe = $item ? ' style="color:' . (SW_WDB_QUALI[(int) $s['qual']] ?? '#fff') . '"' : '';
    $icon = (string) $s['icon'] !== '' ? (string) $s['icon']
        : ($s['typ'] === 'n' ? ((int) $s['qual'] ? 'inv_misc_head_dragon_01' : 'inv_misc_head_human_01') : ($web ? 'inv_misc_map_01' : ''));
    $karte = '';
    if (isset($links['karte']) && is_array($links['karte']) && in_array((int) $links['karte'][0], SW_WDB_KARTE_MAPS, true)) {
        $k = $links['karte'];
        $karte = '<p class="sw-wdb-karte"><a class="sw-wdb-karte-btn" href="' . esc_url(home_url('/karte/') . '?ort=' . rawurlencode((int) $k[0] . ','
            . round((float) $k[1], 1) . ',' . round((float) $k[2], 1) . ',' . ($k[3] ?? $s['titel']))) . '">🗺️ Auf der Karte zeigen</a></p>';
    }
    $atlas = ($s['typ'] === 'g' ? sw_wdb_gebietswahl((int) $s['id']) : '') . sw_wdb_karte_html((array) ($links['karten'] ?? []), (string) $s['titel']);
    if ($s['typ'] === 'm' && ($bild = sw_wdb_instanz_bild((int) $s['id']))) {
        $atlas = '<figure class="sw-wdb-atlas sw-wdb-atlas-instanz"><div class="sw-wdb-atlas-karte"><img src="' . esc_url(home_url('/kacheln/' . $bild))
            . '" alt="Übersichtskarte: ' . esc_attr((string) $s['titel']) . '" width="1024" height="683" loading="lazy" decoding="async"></div>'
            . '<figcaption class="sw-wdb-atlas-fuss">Übersichtskarte · Karten: Wowhead</figcaption></figure>'
            . sw_wdb_karte_html((array) ($links['karten'] ?? []), (string) $s['titel']);   // darunter: wo der Eingang liegt
    }
    // gleichnamige NPCs: Ort/Phase in die Kopfzeile, die anderen Fassungen unter den Text
    $fassungen = $s['typ'] === 'n' ? sw_wdb_npc_fassungen($s) : [];
    $ortLabel = $fassungen[(int) $s['id']]['ort']['label'] ?? '';
    $kommt = sw_wdb_kommt((int) ($s['ab'] ?? 0));
    $h .= '<article class="sw-wdb-art sw-wdb-hilfe' . ($kommt ? ' is-kommt' : '') . '">'
        . ($kommt ? '<p class="sw-wdb-kommt"><strong>Noch nicht im Spiel.</strong> Kommt in <a href="' . esc_url($kommt['url']) . '">'
            . esc_html($kommt['label']) . '</a>. Bis dahin zeigt der Almanach schon, was dich erwartet.</p>' : '')
        . '<header class="sw-wdb-art-head">' . sw_wdb_hilfe_icon($icon, 'sw-wdb-ico-lg', 'large')
        . '<div><h2' . $farbe . '>' . esc_html($s['titel']) . '</h2><p class="sw-wdb-flags">' . esc_html(sw_wdb_hilfe_meta($s) . ($ortLabel !== '' ? ' · ' . $ortLabel : '')) . '</p></div></header>'
        . '<div class="sw-wdb-body">' . ($web && $atlas ? $atlas : ($atlas ? '' : $karte)) . sw_wdb_begriffe_verlinken(sw_wdb_hilfe_html((string) $s['text'], $icons, $links), sw_wdb_hilfe_url((string) $s['typ'], (int) $s['id']))
        . ($fassungen ? sw_wdb_npc_fassungen_box($s, $fassungen) : '')
        . (function_exists('sw_ba_wdb_leiste') ? sw_ba_wdb_leiste($s) : '')   // Bilder aus dem Archiv (features/bildarchiv.php)
        . (!$web && $atlas ? '<h3>Karte</h3>' . $atlas : '')
        . (!empty($links['wiki']) && preg_match('~^https://warcraft\.wiki\.gg/~', (string) $links['wiki'])
            ? '<p class="sw-wdb-wiki">Mehr zur Geschichte: <a href="' . esc_url((string) $links['wiki']) . '" rel="noopener" target="_blank">Warcraft Wiki (englisch)</a></p>' : '')
        . '</div>'
        . ($item ? sw_wdb_markt_box((int) $s['id'], (string) $s['titel']) . sw_wdb_shop_box((int) $s['id']) : '') . ($web ? '' : sw_wdb_hilfe_tipps($s)) . '</article>';
    $h .= '<div class="sw-wdb-foot"><a class="sw-wdb-back" href="' . esc_url($base) . '">← Wissensdatenbank</a>' . sw_wdb_search_form('', false) . '</div>';
    return $h . sw_wdb_ingame();
}

/** Laufende Sofortkauf-Angebote im Auktionshaus für einen Gegenstand: Anzahl und günstigster Stückpreis (je Seitenaufruf einmal). */
function sw_wdb_ah_angebote(int $id): array {
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    $n = sw_lm_db_names();
    return $cache[$id] = sw_wdb_hilfe_rows("SELECT COUNT(*) AS n, MIN(ah.buyoutprice / GREATEST(ii.count, 1)) AS ab FROM {$n['char']}.auctionhouse ah
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ii.itemEntry = $id AND ah.buyoutprice > 0")[0] ?? ['n' => 0, 'ab' => null];
}

/**
 * Zeile „Verkaufspreis“ im Überblick einer Gegenstandsseite: Händlerpreis als Münzen statt „51 S 50 K“, dazu – wenn die Ware
 * gerade im Auktionshaus liegt – Anzahl, günstigster Stückpreis und Link dorthin.
 */
function sw_wdb_preis_html(int $id, int $kupfer): string {
    $geld = fn(int $c) => function_exists('sw_p_money') ? sw_p_money($c) : esc_html(number_format_i18n($c / 10000, 2) . ' g');
    $h = '<span class="sw-wdb-preis">Händler zahlt ' . $geld($kupfer) . '</span>';
    if (!function_exists('sw_bo_ah_url') || !function_exists('sw_sw_on') || !sw_sw_on('boerse')) return $h;
    $ah = sw_wdb_ah_angebote($id);
    if (!(int) $ah['n']) return $h;
    $titel = (string) ($GLOBALS['sw_wdb_seite_jetzt']['titel'] ?? '');
    return $h . ' <span aria-hidden="true">·</span> <a class="sw-wdb-preis-ah" href="' . esc_url(sw_bo_ah_url($id, $titel)) . '">'
        . esc_html(sprintf(_n('%s Angebot', '%s Angebote', (int) $ah['n']), number_format_i18n((int) $ah['n']))) . ' im Auktionshaus, ab '
        . $geld((int) round((float) $ah['ab'])) . ' →</a>';
}

const SW_WDB_WERT = [
    0 => 'Mana', 1 => 'Gesundheit', 3 => 'Beweglichkeit', 4 => 'Stärke', 5 => 'Intelligenz', 6 => 'Willenskraft', 7 => 'Ausdauer',
    12 => 'Verteidigungswertung', 13 => 'Ausweichwertung', 14 => 'Parierwertung', 15 => 'Blockwertung', 16 => 'Nahkampftrefferwertung',
    17 => 'Distanztrefferwertung', 18 => 'Zaubertrefferwertung', 19 => 'kritische Nahkampftrefferwertung',
    20 => 'kritische Distanztrefferwertung', 21 => 'kritische Zaubertrefferwertung', 28 => 'Nahkampftempowertung',
    29 => 'Distanztempowertung', 30 => 'Zaubertempowertung', 31 => 'Trefferwertung', 32 => 'kritische Trefferwertung',
    35 => 'Abhärtungswertung', 36 => 'Tempowertung', 37 => 'Waffenkundewertung', 38 => 'Angriffskraft', 39 => 'Distanzangriffskraft',
    43 => 'Mana alle 5 Sek.', 44 => 'Rüstungsdurchschlagwertung', 45 => 'Zaubermacht', 46 => 'Gesundheit alle 5 Sek.',
    47 => 'Zauberdurchschlagskraft', 48 => 'Blockwert',
];

/**
 * Kasten „Werte“ auf einer Gegenstandsseite der Website – so aufgebaut wie der Tooltip im Spiel (dort reicht die Maus über dem Link).
 * Feste Werte aus item_template, Effekttexte aus links.werte (werkzeuge/wdb_seiten.py); die möglichen zufälligen Zusätze
 * („… des Affen“) stehen im Seitentext unter „Mögliche Zusätze“ ($mit_zusaetzen).
 */
function sw_wdb_werte_html(int $id, array $werte = [], bool $mit_zusaetzen = false): string {
    $n = sw_lm_db_names();
    $r = sw_wdb_hilfe_rows("SELECT * FROM {$n['world']}.item_template WHERE entry = $id")[0] ?? null;
    if (!$r || !in_array((int) $r['class'], [2, 4], true)) return '';
    $inv = [1 => 'Kopf', 2 => 'Hals', 3 => 'Schulter', 4 => 'Hemd', 5 => 'Brust', 6 => 'Taille', 7 => 'Beine', 8 => 'Füße', 9 => 'Handgelenke',
        10 => 'Hände', 11 => 'Finger', 12 => 'Schmuck', 13 => 'Einhändig', 14 => 'Schildhand', 15 => 'Distanz', 16 => 'Rücken', 17 => 'Zweihändig',
        18 => 'Tasche', 19 => 'Wappenrock', 20 => 'Brust', 21 => 'Waffenhand', 22 => 'Schildhand', 23 => 'In der Schildhand geführt',
        25 => 'Wurfwaffe', 26 => 'Distanz', 28 => 'Relikt'][(int) $r['InventoryType']] ?? '';
    $art = (int) $r['class'] === 2
        ? ([0 => 'Axt', 1 => 'Axt', 2 => 'Bogen', 3 => 'Schusswaffe', 4 => 'Streitkolben', 5 => 'Streitkolben', 6 => 'Stangenwaffe', 7 => 'Schwert',
            8 => 'Schwert', 10 => 'Stab', 13 => 'Faustwaffe', 15 => 'Dolch', 16 => 'Wurfwaffe', 17 => 'Speer', 18 => 'Armbrust',
            19 => 'Zauberstab', 20 => 'Angelrute'][(int) $r['subclass']] ?? '')
        : ([1 => 'Stoff', 2 => 'Leder', 3 => 'Schwere Rüstung', 4 => 'Platte', 6 => 'Schild', 7 => 'Buchband', 8 => 'Götze', 9 => 'Totem',
            10 => 'Siegel'][(int) $r['subclass']] ?? '');
    $z = [];
    if ($b = [1 => 'Wird beim Aufheben gebunden', 2 => 'Wird beim Anlegen gebunden', 3 => 'Wird bei Benutzung gebunden'][(int) $r['bonding']] ?? '') $z[] = '<div>' . $b . '</div>';
    if ($inv !== '' || $art !== '') $z[] = '<div class="row"><span>' . esc_html($inv) . '</span><span>' . esc_html($art) . '</span></div>';
    $min = (float) $r['dmg_min1'];
    $max = (float) $r['dmg_max1'];
    if ($max > 0) {
        $tempo = max(1, (int) $r['delay']) / 1000;
        $dps = 0.0;
        $schulen = [1 => 'Heilig', 2 => 'Feuer', 3 => 'Natur', 4 => 'Frost', 5 => 'Schatten', 6 => 'Arkan'];
        $z[] = '<div class="row"><span>' . round($min) . ' – ' . round($max) . (($s = $schulen[(int) $r['dmg_type1']] ?? '') ? ' ' . $s . 'schaden' : ' Schaden')
            . '</span><span>Tempo ' . number_format($tempo, 2, ',', '') . '</span></div>';
        $dps += ($min + $max) / 2 / $tempo;
        if ((float) $r['dmg_max2'] > 0) {
            $z[] = '<div>+ ' . round((float) $r['dmg_min2']) . ' – ' . round((float) $r['dmg_max2']) . ' ' . ($schulen[(int) $r['dmg_type2']] ?? '') . 'schaden</div>';
            $dps += ((float) $r['dmg_min2'] + (float) $r['dmg_max2']) / 2 / $tempo;
        }
        $z[] = '<div>(' . number_format($dps, 1, ',', '') . ' Schaden pro Sekunde)</div>';
    }
    if ((int) $r['armor']) $z[] = '<div>' . number_format_i18n((int) $r['armor']) . ' Rüstung</div>';
    if ((int) $r['block']) $z[] = '<div>' . (int) $r['block'] . ' Blocken</div>';
    $anlegen = [];
    for ($i = 1; $i <= 10; $i++) {
        $typ = (int) $r["stat_type$i"];
        $wert = (int) $r["stat_value$i"];
        if (!$wert) continue;
        $name = SW_WDB_WERT[$typ] ?? 'Wert ' . $typ;
        if ($typ >= 3 && $typ <= 7) $z[] = '<div>' . ($wert > 0 ? '+' : '') . $wert . ' ' . esc_html($name) . '</div>';
        else $anlegen[] = '<div class="g">Anlegen: Erhöht ' . esc_html($name) . ' um ' . $wert . '.</div>';
    }
    foreach (['holy_res' => 'Heiligwiderstand', 'fire_res' => 'Feuerwiderstand', 'nature_res' => 'Naturwiderstand', 'frost_res' => 'Frostwiderstand',
                 'shadow_res' => 'Schattenwiderstand', 'arcane_res' => 'Arkanwiderstand'] as $k => $name) {
        if ((int) ($r[$k] ?? 0)) $z[] = '<div>+' . (int) $r[$k] . ' ' . $name . '</div>';
    }
    $zufall = (int) $r['RandomProperty'] || (int) $r['RandomSuffix'];
    if ($zufall) $z[] = '<div class="g">&lt;Zufällige Verzauberung&gt;</div>';
    if ((int) $r['MaxDurability']) $z[] = '<div>Haltbarkeit ' . (int) $r['MaxDurability'] . ' / ' . (int) $r['MaxDurability'] . '</div>';
    if ((int) $r['RequiredLevel'] > 1) $z[] = '<div>Benötigt Stufe ' . (int) $r['RequiredLevel'] . '</div>';
    // Effekte („Anlegen: …“, „Benutzen: …“, „Chance bei Treffer: …“) schreibt werkzeuge/wdb_seiten.py nach links.werte
    if (isset($werte['effekte']) && is_array($werte['effekte'])) {
        foreach ($werte['effekte'] as $e) $anlegen[] = '<div class="g">' . esc_html((string) $e) . '</div>';
        $offen = (int) ($werte['offen'] ?? 0);
    } else {   // Seite noch ohne links.werte (vor dem nächsten Lauf des Generators)
        $offen = 0;
        for ($i = 1; $i <= 5; $i++) {
            if ((int) $r["spellid_$i"] > 0 && in_array((int) $r["spelltrigger_$i"], [0, 1, 2], true)) $offen++;
        }
    }
    $z = array_merge($z, $anlegen);
    $hinweis = [];
    if ($zufall && !$mit_zusaetzen) $hinweis[] = 'Die Zusatzwerte werden beim Fund ausgewürfelt – jedes Exemplar trägt einen Beinamen wie „… des Affen“ oder „… der Eule“ mit eigenen Werten.';
    if ($offen) $hinweis[] = ($anlegen ? 'Dazu noch ' : 'Dazu ') . ($offen === 1 ? 'ein Effekt' : $offen . ' Effekte') . ' beim Anlegen, Benutzen oder Treffen – den genauen Text zeigt der Tooltip im Spiel.';
    return '<h3>Werte</h3><div class="sw-wdb-werte"><div class="n" style="color:' . (SW_WDB_QUALI[(int) $r['Quality']] ?? '#fff') . '">'
        . esc_html((string) ($GLOBALS['sw_wdb_seite_jetzt']['titel'] ?? $r['name'])) . '</div>' . implode('', $z)
        . '<div class="y">Gegenstandsstufe ' . (int) $r['ItemLevel'] . '</div></div>'
        . ($hinweis ? '<p class="sw-wdb-werte-hinweis">' . implode(' ', $hinweis) . '</p>' : '');
}

/**
 * Kasten „Börse & Auktionshaus“ auf einer Gegenstandsseite (wie bei Wowhead die Preisbox): aktueller Kurs aus der Börse,
 * laufende Angebote im Auktionshaus, Links zu beiden. Nur wenn die Börse eingeschaltet ist und die Ware gehandelt wird.
 */
function sw_wdb_markt_box(int $id, string $titel): string {
    if (!function_exists('sw_bo_url') || !function_exists('sw_sw_on') || !sw_sw_on('boerse')) return '';
    global $wpdb;
    $kurs = $wpdb->get_row($wpdb->prepare('SELECT hour, median FROM ' . $wpdb->prefix . 'sw_bo_prices WHERE item = %d ORDER BY hour DESC LIMIT 1', $id), ARRAY_A);
    $ah = sw_wdb_ah_angebote($id);
    if (!$kurs && !(int) $ah['n']) return '';
    $geld = fn($c) => function_exists('sw_bo_money') ? sw_bo_money((int) round($c)) : esc_html(number_format_i18n($c / 10000, 2) . ' g');
    $zeilen = [];
    if ($kurs) $zeilen[] = 'Kurs ' . $geld((float) $kurs['median']) . ' je Stück <span class="sw-muted">(Stand ' . esc_html(wp_date('j. M, H:i', (int) $kurs['hour'])) . ' Uhr)</span>';
    $zeilen[] = (int) $ah['n'] ? number_format_i18n((int) $ah['n']) . ' Angebote im Auktionshaus, ab ' . $geld((float) $ah['ab']) . ' je Stück' : 'gerade kein Angebot im Auktionshaus';
    return '<aside class="sw-wdb-markt"><h3>Börse &amp; Auktionshaus</h3><p>' . implode('<br>', $zeilen) . '</p><p><a href="' . esc_url(sw_bo_url($id, $titel))
        . '">Kurs und Preisverlauf an der Börse →</a>' . ((int) $ah['n'] && function_exists('sw_bo_ah_url') ? ' · <a href="' . esc_url(sw_bo_ah_url($id, $titel))
        . '">Im Auktionshaus kaufen →</a>' : '') . '</p></aside>';
}

/** Quests und Gegenstände zu einem Suchbegriff (Titel enthält ihn; Anfang zuerst, dann kurz vor lang). */
function sw_wdb_hilfe_suche(string $q, int $limit = SW_WDB_HILFE_TREFFER): array {
    $q = sw_wdb_q($q);
    if (mb_strlen($q) < 3 || !function_exists('sw_lm_connect')) return [];
    $n = sw_lm_db_names();
    if (preg_match('/^#?(\d+)$/', $q, $m)) {
        $bed = 'id = ' . (int) $m[1];
        $ord = 'typ';
    } else {
        $like = sw_wdb_hilfe_esc(addcslashes($q, '%_\\'));
        $bed = "titel LIKE '%$like%'";
        $ord = "(titel LIKE '$like%') DESC, CHAR_LENGTH(titel), typ";
    }
    $ab = sw_wdb_ab_col();   // spätere Kapitel ans Ende (sie bleiben sichtbar, mit Schild „ab Kapitel …“)
    $ord = "($ab > " . sw_wdb_phase() . "), " . $ord;
    $rows = sw_wdb_hilfe_rows("(SELECT typ, id, titel, stufe, qual, icon, $ab AS ab FROM {$n['world']}.sw_wdb_seite WHERE ($bed) AND " . sw_wdb_erw_sql() . ")"
        . " UNION ALL (SELECT typ, id, titel, stufe, qual, icon, $ab AS ab FROM {$n['world']}.sw_wdb_web WHERE ($bed) AND " . sw_wdb_erw_sql() . ") ORDER BY $ord LIMIT " . (int) $limit);
    // vor dem ersten Lauf von werkzeuge/wdb_seiten.py mit Gegner-/Gebietsseiten gibt es sw_wdb_web noch nicht
    return $rows ?: sw_wdb_hilfe_rows("SELECT typ, id, titel, stufe, qual, icon FROM {$n['world']}.sw_wdb_seite WHERE ($bed) AND " . sw_wdb_erw_sql() . " ORDER BY $ord LIMIT " . (int) $limit);
}

function sw_wdb_hilfe_results_html(string $q): string {
    $rows = sw_wdb_hilfe_suche($q);
    if (!$rows) return '';
    $raw = sw_wdb_words(sw_wdb_q($q), false);
    $voll = count($rows) >= SW_WDB_HILFE_TREFFER;
    $rows = sw_wdb_npc_gruppieren($rows);
    $h = '<p class="sw-wdb-count sw-wdb-count-db">' . ($voll ? 'Die ersten ' . count($rows) : count($rows))
        . ' Treffer im Almanach zu „' . esc_html(sw_wdb_q($q)) . '“ (Quests, Gegenstände, Gegner, Gebiete)</p><ol class="sw-wdb-hits sw-wdb-dbhits">';
    foreach ($rows as $r) {
        $farbe = $r['typ'] === 'i' ? ' style="color:' . (SW_WDB_QUALI[(int) $r['qual']] ?? '#fff') . '"' : '';
        $meta = sw_wdb_hilfe_meta($r) . (($r['_ort'] ?? '') !== '' ? ' · ' . $r['_ort'] : '') . (($r['_n'] ?? 1) > 1 ? ' · ' . (int) $r['_n'] . ' Fassungen' : '');
        $schild = sw_wdb_kommt_schild((int) ($r['ab'] ?? 0));
        $h .= '<li' . ($schild !== '' ? ' class="is-kommt"' : '') . '><a href="' . esc_url(sw_wdb_hilfe_url($r['typ'], (int) $r['id'])) . '">' . sw_wdb_hilfe_icon((string) $r['icon'], 'sw-wdb-ico sw-wdb-hit-ico')
            . '<span class="sw-wdb-hit-t"' . $farbe . '>' . sw_wdb_mark(esc_html($r['titel']), $raw) . '</span>'
            . '<span class="sw-wdb-hit-p">' . esc_html($meta) . $schild . '</span></a></li>';
    }
    return $h . '</ol>';
}

/**
 * Almanach-Treffer: Gegner/NPCs bekommen Ort/Instanz/Questphase (_ort, sw_wdb_npc_orte), gleicher Name + Ort + Stufe + Rang wird
 * ein Treffer (_n Fassungen), gleichnamige stehen beisammen (offene Welt, Instanz, Phase/Ereignis, ohne Fundort). Andere Typen bleiben, wie sie sind.
 */
function sw_wdb_npc_gruppieren(array $rows): array {
    $ids = array_map(fn($r) => (int) $r['id'], array_filter($rows, fn($r) => $r['typ'] === 'n'));
    if (!$ids) return $rows;
    $n = sw_lm_db_names();
    $links = [];
    foreach (sw_wdb_hilfe_rows("SELECT id, links FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND id IN (" . implode(',', $ids) . ')') as $r) {
        $links[(int) $r['id']] = ['id' => (int) $r['id'], 'links' => $r['links']];
    }
    $orte = sw_wdb_npc_orte(array_values($links));
    $platz = $gruppen = [];
    foreach ($rows as $i => $r) {
        if ($r['typ'] !== 'n') { $platz[] = ['x', $r]; continue; }
        $ort = $orte[(int) $r['id']] ?? ['label' => '', 'rang' => 3];
        $t = mb_strtolower((string) $r['titel']);
        $k = $ort['label'] . '|' . (int) $r['stufe'] . '|' . (int) $r['qual'];
        if (!isset($gruppen[$t])) $platz[] = ['n', $t];
        if (isset($gruppen[$t][$k])) { $gruppen[$t][$k]['_n']++; continue; }
        $gruppen[$t][$k] = $r + ['_ort' => $ort['label'], '_rang' => $ort['rang'], '_n' => 1, '_i' => $i];
    }
    $out = [];
    foreach ($platz as [$art, $v]) {
        if ($art === 'x') { $out[] = $v; continue; }
        $g = array_values($gruppen[$v]);
        usort($g, fn($a, $b) => [$a['_rang'], $a['_i']] <=> [$b['_rang'], $b['_i']]);
        array_push($out, ...$g);
    }
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/wissen/suche', [
        'methods' => 'GET', 'permission_callback' => '__return_true',
        'callback' => function (WP_REST_Request $req) {
            if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return new WP_REST_Response(['html' => ''], 404);
            $res = new WP_REST_Response(['html' => sw_wdb_hilfe_results_html((string) $req->get_param('q'))]);
            $res->header('Cache-Control', 'public, max-age=300');
            return $res;
        },
    ]);
});

/** Für /suche/: Gruppe „Quests“ (Gegenstände kommen dort schon aus item_template und verlinken auf ?item=). */
function sw_wdb_hilfe_su_group(string $q): array {
    $items = [];
    foreach (array_filter(sw_wdb_hilfe_suche($q, 20), fn($r) => $r['typ'] === 'q') as $r) {
        if (count($items) >= 6) break;
        $items[] = ['title' => $r['titel'], 'url' => '/' . sw_wdb_page_slug() . '/?quest=' . (int) $r['id'], 'meta' => sw_wdb_hilfe_meta($r)];
    }
    return $items;
}

// ================================================================ Verlinkung Website ↔ Wissensdatenbank
/*
 * Website → Wissensdatenbank (andere Dateien rufen die Helfer mit function_exists() auf):
 *  - sw_wdb_item_url($entry) / sw_wdb_quest_url($id): URL der Gegenstands- bzw. Questseite – nur, wenn es die Seite in
 *    acore_world.sw_wdb_seite gibt (sonst null). Für Listen: sw_wdb_item_urls([$entry, …]) = [entry => url] mit einer Abfrage.
 *  - sw_wdb_link_for($thema): dezenter Hinweis „📖 Mehr dazu in der Wissensdatenbank: <Artikel>“ (leer, wenn es keinen Artikel
 *    gibt). $thema = Seiten-Slug oder Schlüssel aus SW_WDB_THEMEN, Artikeltitel oder Artikel-Slug. sw_wdb_link_url() nur die URL.
 *  - Seiten aus SW_WDB_THEMEN bekommen den Hinweis automatisch unter den Inhalt (Filter the_content), außer SW_WDB_OHNE_HINWEIS.
 * Wissensdatenbank → Website:
 *  - Pfade wie „/boerse/“ oder „/boerse/haeuser/“ im Artikeltext werden auf der Website zu Links, wenn es die Seite gibt und ihre
 *    Funktion eingeschaltet ist (sw_wdb_weblinks). Im Spiel-Hilfefenster bleibt es Text – Artikel.lua bleibt unverändert lesbar.
 *  - Unter jedem Artikel: Kasten „Auf der Website“ mit den Seiten, die SW_WDB_THEMEN diesem Artikel zuordnet.
 *  - Gegenstandsseiten: Kasten „Im Silberwacht-Shop“, wenn es ein Produkt mit SKU itemsend_<entry> gibt (sw_wdb_shop_box).
 */
const SW_WDB_THEMEN = [
    // Seiten-Slug => Artikeltitel
    'auktionshaus'       => 'Auktionshaus',
    'boerse'             => 'Börse von Azeroth und die Wölfe der Beutebucht',
    'arena'              => 'Arena und Wochenturnier',
    'kopfgeld'           => 'Kopfgeld-Aufträge auf Erzfeinde',
    'kodex'              => 'Lore-Kodex: die Geschichte Azeroths sammeln',
    'bestiarium'         => 'Bestiensammlung für Jäger',
    'fraktionskrieg'     => 'Fraktionskrieg',
    'stadtwache'         => 'Stadtbelagerungen',
    'bestenliste'        => 'Bestenliste, Steckbriefe und Gedenkstätte',
    'steckbriefe'        => 'Bestenliste, Steckbriefe und Gedenkstätte',
    'gedenkstaette'      => 'Bestenliste, Steckbriefe und Gedenkstätte',
    'beziehungen'        => 'Bestenliste, Steckbriefe und Gedenkstätte',
    'zeitstrahl'         => 'Bestenliste, Steckbriefe und Gedenkstätte',
    'abzeichen'          => 'Abzeichen auf der Website',
    'wochenaufgaben'     => 'Wochenaufgaben, Rätsel und Tippspiel',
    'raetsel'            => 'Wochenaufgaben, Rätsel und Tippspiel',
    'tippspiel'          => 'Wochenaufgaben, Rätsel und Tippspiel',
    'ruhm'               => 'Ruhmespunkte verdienen',
    'shop'               => 'Der Ruhm-Shop',
    'festaktion'         => 'Festaktionen auf der Website',
    'zeitung'            => 'Der Azeroth-Kurier',
    'build'              => 'Der Azeroth-Kurier',
    'brief-an-einen-bot' => 'Brief an einen Bot und die Taverne',
    'taverne'            => 'Brief an einen Bot und die Taverne',
    'radio'              => 'Ingame-Radio',
    'client'             => 'Spieldaten, Ladestand und Updates',
    'spielen'            => 'Website-Konto und Spiel-Account',
    'meine-charaktere'   => 'Website-Konto und Spiel-Account',
    'karte'              => 'Silberwacht im Browser: Karte, Chronik und mehr',
    'chronik'            => 'Silberwacht im Browser: Karte, Chronik und mehr',
    'kalender'           => 'Silberwacht im Browser: Karte, Chronik und mehr',
    'gilden'             => 'Silberwacht im Browser: Karte, Chronik und mehr',
    'entdecken'          => 'Silberwacht im Browser: Karte, Chronik und mehr',
    'regeln'             => 'Einen GM kontaktieren / Probleme melden',
    'neuigkeiten'        => 'Neu auf Silberwacht – was hat sich getan?',
    'werkstatt'          => 'Neu auf Silberwacht – was hat sich getan?',
    // Themen ohne eigene Seite (für sw_wdb_link_for aus anderen Dateien)
    'nemesis'            => 'Erzfeinde (Nemesis): ein Gegner merkt sich dich',
    'belagerung'         => 'Stadtbelagerungen',
    'haustierkampf'      => 'Haustierkämpfe',
    'buddy'              => 'Ein Bot als fester Begleiter',
    'stadtleben'         => 'Die lebendige Welt: was die Bots tun',
    'bot-auktionen'      => 'Auktionshaus',
    'woelfe'             => 'Börse von Azeroth und die Wölfe der Beutebucht',
    'quest-hilfe'        => 'Almanach: wo finde ich was?',
    'phasen'             => 'Welche Inhalte sind freigeschaltet? (Fortschritts-Phasen)',
    'ki-begleiter'       => 'KI-Begleiter: mit Bots sprechen',
    'sprachchat'         => 'Sprachchat benutzen',
    'konto'              => 'Website-Konto und Spiel-Account',
];
// Hier kein automatischer Hinweis unter dem Inhalt (Vollbild-Karte, WooCommerce-Seiten)
const SW_WDB_OHNE_HINWEIS = ['karte', 'shop', 'cart', 'checkout', 'my-account', 'wissen'];

/** Artikel zu einem Thema (Seiten-Slug, Schlüssel aus SW_WDB_THEMEN, Titel oder Artikel-Slug) oder null. */
function sw_wdb_artikel_for(string $thema): ?array {
    $thema = trim($thema);
    if ($thema === '' || !function_exists('sw_sw_on') || !sw_sw_on('wissen')) return null;
    $st = sw_wdb_load();
    if (!$st['data']) return null;
    $v = sw_wdb_view($st['data']);
    $key = sanitize_title($thema);
    $titel = SW_WDB_THEMEN[$thema] ?? SW_WDB_THEMEN[$key] ?? $thema;
    return sw_wdb_find_article($v, sw_wdb_slug($titel)) ?? (ctype_digit($key) ? null : sw_wdb_find_article($v, $key));
}

function sw_wdb_link_url(string $thema): ?string {
    $a = sw_wdb_artikel_for($thema);
    return $a ? sw_wdb_url($a['slug']) : null;
}

/** Dezenter Hinweis auf den passenden Artikel – '' wenn es keinen gibt. */
function sw_wdb_link_for(string $thema, string $text = 'Mehr dazu in der Wissensdatenbank'): string {
    $a = sw_wdb_artikel_for($thema);
    if (!$a) return '';
    return '<p class="sw-wdb-hint"><span aria-hidden="true">📖</span> ' . esc_html($text) . ': <a href="' . esc_url(sw_wdb_url($a['slug'])) . '">'
        . esc_html($a['titel']) . '</a></p>';
}

/** URLs der vorhandenen Gegenstands- ($typ 'i') bzw. Questseiten ('q'): [id => url]; fehlende Seiten fehlen im Ergebnis. */
function sw_wdb_item_urls(array $ids, string $typ = 'i'): array {
    static $memo = ['i' => [], 'q' => []];
    $typ = $typ === 'q' ? 'q' : 'i';
    if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($x) => $x > 0)));
    $neu = array_values(array_filter($ids, fn($x) => !isset($memo[$typ][$x])));
    if ($neu) {
        global $wpdb;
        $world = function_exists('sw_lm_db_names') ? sw_lm_db_names()['world'] : '`acore_world`';
        $alt = $wpdb->suppress_errors(true);
        foreach (array_chunk($neu, 500) as $teil) {
            foreach ($teil as $x) $memo[$typ][$x] = false;
            foreach ((array) $wpdb->get_col("SELECT id FROM $world.sw_wdb_seite WHERE typ = '$typ' AND " . sw_wdb_erw_sql() . " AND id IN (" . implode(',', $teil) . ')') as $x) {
                $memo[$typ][(int) $x] = true;
            }
        }
        $wpdb->suppress_errors($alt);
    }
    $out = [];
    foreach ($ids as $x) if ($memo[$typ][$x]) $out[$x] = sw_wdb_hilfe_url($typ, $x);
    return $out;
}

/** URL der Gegenstandsseite /wissen/?item=<entry> – nur wenn es sie gibt, sonst null. */
function sw_wdb_item_url(int $entry): ?string {
    return sw_wdb_item_urls([$entry])[$entry] ?? null;
}

/** URL der Questseite /wissen/?quest=<id> – nur wenn es sie gibt, sonst null. */
function sw_wdb_quest_url(int $id): ?string {
    return sw_wdb_item_urls([$id], 'q')[$id] ?? null;
}

/** Website-Seite zu einem Slug: ['url', 'titel'] – nur veröffentlicht und mit eingeschalteter Funktion, sonst null. */
function sw_wdb_web_page(string $slug): ?array {
    static $memo = [];
    if (array_key_exists($slug, $memo)) return $memo[$slug];
    $p = preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) ? get_page_by_path($slug) : null;
    if (!$p || $p->post_status !== 'publish' || $p->post_parent) return $memo[$slug] = null;
    if (defined('SW_SW_FEATURES') && function_exists('sw_sw_on')) {
        foreach (SW_SW_FEATURES as $k => $f) {
            if ((string) ($f[3] ?? '') === $slug && !sw_sw_on((string) $k)) return $memo[$slug] = null;
        }
    }
    return $memo[$slug] = ['url' => (string) get_permalink($p), 'titel' => html_entity_decode(get_the_title($p), ENT_QUOTES, 'UTF-8')];
}

/** Website-Pfade im (schon escapten) Text verlinken: „/boerse/“, „/boerse/haeuser/“ – nur bekannte, eingeschaltete Seiten. */
function sw_wdb_weblinks(string $html): string {
    if (!str_contains($html, '/')) return $html;
    return (string) (preg_replace_callback('~(?<![\w/.:;&%-])/([a-z0-9][a-z0-9-]*)/((?:[a-z0-9][a-z0-9-]*/)*)~', function ($m) {
        if (!sw_wdb_web_page($m[1])) return $m[0];
        return '<a class="sw-wdb-web" href="' . esc_url(home_url($m[0])) . '">' . $m[0] . '</a>';
    }, $html) ?? $html);
}

/** Kasten „Auf der Website“ unter einem Artikel: die Seiten, die SW_WDB_THEMEN diesem Artikel zuordnet. */
/** Bilder zu einem Artikel – nur Website, das Spiel kennt das Feld nicht. In Artikel.lua:
 *    bilder = { { datei = "unbot-leiste.png", text = "Bildunterschrift", quelle = "https://…" } },
 *  Dateien liegen im Theme unter features/wissen-bilder/ (dienste/cms/theme-sw/features/wissen-bilder). */
function sw_wdb_bilder(array $a): string {
    $liste = sw_wdb_seq($a['extra']['bilder'] ?? null);
    if (!$liste) return '';
    $h = '';
    foreach ($liste as $b) {
        if (!is_array($b)) continue;
        $datei = (string) ($b['datei'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*\.(png|jpe?g|webp|gif)$/i', $datei)) continue;
        $pfad = get_theme_file_path('features/wissen-bilder/' . $datei);
        if (!is_file($pfad)) continue;
        $url = get_theme_file_uri('features/wissen-bilder/' . $datei) . '?v=' . filemtime($pfad);
        $gr = @getimagesize($pfad);
        $text = trim((string) ($b['text'] ?? ''));
        $quelle = trim((string) ($b['quelle'] ?? ''));
        $cap = $text !== '' ? sw_wdb_inline($text) : '';
        if ($quelle !== '' && preg_match('~^https://~', $quelle)) {
            $name = preg_replace('~^https://(www\.)?github\.com/~', '', $quelle);
            $cap .= ($cap !== '' ? ' ' : '') . '<span class="sw-wdb-bild-quelle">Bild: <a href="' . esc_url($quelle) . '" rel="noopener" target="_blank">' . esc_html($name) . '</a></span>';
        }
        $h .= '<figure class="sw-wdb-bild"><a href="' . esc_url($url) . '" target="_blank" rel="noopener"><img src="' . esc_url($url) . '" alt="' . esc_attr($text) . '"'
            . ($gr ? ' width="' . (int) $gr[0] . '" height="' . (int) $gr[1] . '"' : '') . ' loading="lazy" decoding="async"></a>'
            . ($cap !== '' ? '<figcaption>' . $cap . '</figcaption>' : '') . '</figure>';
    }
    return $h !== '' ? '<div class="sw-wdb-bilder">' . $h . '</div>' : '';
}

function sw_wdb_web_box(array $a): string {
    $li = [];
    foreach (SW_WDB_THEMEN as $slug => $titel) {
        if (sw_wdb_slug($titel) !== $a['slug'] || !($p = sw_wdb_web_page($slug))) continue;
        $li[$p['url']] = '<li><a href="' . esc_url($p['url']) . '">' . esc_html($p['titel']) . '</a></li>';
    }
    return $li ? '<aside class="sw-wdb-webbox"><h3>Auf der Website</h3><ul>' . implode('', $li) . '</ul></aside>' : '';
}

/** Kasten „Im Silberwacht-Shop“ auf einer Gegenstandsseite (Produkt mit SKU itemsend_<entry>). */
function sw_wdb_shop_box(int $id): string {
    if ($id <= 0 || !function_exists('wc_get_product_id_by_sku') || !function_exists('wc_get_product')) return '';
    $pid = (int) wc_get_product_id_by_sku('itemsend_' . $id);
    $p = $pid ? wc_get_product($pid) : null;
    if (!$p || $p->get_status() !== 'publish' || !$p->is_visible()) return '';
    $ruhm = sw_wdb_web_page('ruhm');
    return '<aside class="sw-wdb-markt sw-wdb-shop"><h3>Im Silberwacht-Shop</h3><p><a href="' . esc_url(get_permalink($pid)) . '">' . esc_html($p->get_name())
        . '</a> gibt es im Shop für <strong>' . wp_kses_post($p->get_price_html()) . '</strong>' . ($p->is_in_stock() ? '' : ' <span class="sw-muted">(gerade nicht vorrätig)</span>')
        . '. Bezahlt wird nur mit Ruhmespunkten; der Gegenstand kommt per Spielpost zu einem Charakter deiner Wahl.</p><p><a href="'
        . esc_url(get_permalink($pid)) . '">Zum Shop-Artikel →</a>' . ($ruhm ? ' · <a href="' . esc_url($ruhm['url']) . '">Ruhmespunkte verdienen →</a>' : '') . '</p></aside>';
}

// Hinweis unter dem Inhalt der Funktionsseiten
add_filter('the_content', function ($c) {
    static $done = false;
    if ($done || !is_page() || !in_the_loop() || !is_main_query()) return $c;
    $post = get_post();
    if (!$post || $post->post_parent || !isset(SW_WDB_THEMEN[$post->post_name]) || in_array($post->post_name, SW_WDB_OHNE_HINWEIS, true)) return $c;
    if ((int) get_queried_object_id() !== (int) $post->ID) return $c;
    $done = true;
    return $c . sw_wdb_link_for($post->post_name);
}, 20);

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return;
    wp_add_inline_style('sw-style', '.sw-wdb-hint{margin:2.2rem 0 0;padding-top:.7rem;border-top:1px solid color-mix(in srgb,currentColor 15%,transparent);'
        . 'font-size:.88rem;opacity:.85}.sw-wdb-hint a{font-weight:600}');
}, 20);

// ================================================================ „Oft gefragt“ und „Kürzlich aktualisiert“ – automatisch
/*
 * Beide Kennzeichen entstehen aus dem Betrieb, nicht mehr aus Häkchen:
 * - Oft gefragt: Wert je Artikel = Aufrufe (Website + Spiel) + ½ × Suchen, deren bester Treffer der Artikel war; jeder Tag zählt
 *   mit Halbwertszeit SW_WDB_HALB Tage. Dazu kommt SW_WDB_START für die Startauswahl (oft = true in Artikel.lua, im Editor
 *   „Startauswahl“) – sie trägt, solange es kaum Nutzung gibt, und wird mit der Zeit von echten Aufrufen überholt.
 *   Die SW_WDB_OFT_N Artikel mit dem höchsten Wert (mindestens SW_WDB_OFT_MIN) sind „Oft gefragt“, nach Wert sortiert.
 * - Kürzlich aktualisiert: Text in den letzten SW_WDB_NEU_TAGE Tagen geändert (md5 des Texts je Artikel – egal ob im Editor oder
 *   direkt in der Datei; „Kleine Korrektur“ im Editor zählt nicht). Neue Artikel zählen als aktualisiert. Beim allerersten Lauf
 *   gilt neu = true aus Artikel.lua als Startauswahl (Datum = Änderungszeit der Datei).
 * Ablage acore_characters (Tabellen legt der Spielserver an, lua_scripts/Wissensdatenbank/Wissensdatenbank.lua – der CMS-Nutzer
 * darf keine Tabellen anlegen): sw_wdb_stand (je Artikel Hash, geändert, errechnete Kennzeichen + Wert; liest auch das Spiel),
 * sw_wdb_nutzung (titel, quelle w/s, art a = Aufruf / t = Suchtreffer, tag, anzahl), sw_wdb_suche (gefalteter Begriff je Tag).
 * Neu berechnet: beim Aufruf von /wissen/ oder beim Zählen, wenn älter als SW_WDB_RANG_SEK; stündlich per WP-Cron; sofort nach
 * Speichern im Editor und wenn sich Artikel.lua geändert hat. Fehlt die Tabelle, gelten die Felder aus der Datei (wie bisher).
 * Zählen: Website über POST sw/v1/wissen/nutzung aus wissen.js (je Browser-Sitzung ein Aufruf je Artikel; keine Cookies, keine
 * IP – darum Deckel SW_WDB_DECKEL je Artikel und Tag), Spiel über das Addon (ab 1.3). Admins, GMs und Bots zählen nicht.
 */
const SW_WDB_HALB = 14;        // Halbwertszeit der Nutzung in Tagen
const SW_WDB_START = 5.0;      // Vorsprung der Startauswahl (≈ 5 Aufrufe von heute)
const SW_WDB_OFT_N = 16;       // so viele Artikel stehen unter „Oft gefragt“
const SW_WDB_OFT_MIN = 1.0;    // Mindestwert dafür
const SW_WDB_NEU_TAGE = 14;    // so lange gilt ein Artikel als „Kürzlich aktualisiert“
const SW_WDB_RANG_SEK = 1200;  // spätestens nach so vielen Sekunden neu rechnen
const SW_WDB_DECKEL = 200;     // höchstens so viele Website-Zählungen je Artikel, Art und Tag
const SW_WDB_SUCH_DECKEL = 400; // höchstens so viele verschiedene Website-Suchbegriffe je Tag

function sw_wdb_tab(string $name): string {
    return sw_lm_db_names()['char'] . '.' . $name;
}

/** Signatur der Artikel, die für die Kennzeichen zählen (Titel, Text, Startauswahl). */
function sw_wdb_rang_sig(array $m): string {
    $x = [];
    foreach ($m['artikel'] as $a) $x[] = [$a['titel'], md5($a['text']), $a['oft'] ? 1 : 0];
    return md5(serialize($x));
}

/**
 * Errechnete Kennzeichen: ['ok' => Tabelle vorhanden, 'artikel' => [titel => ['oft', 'neu', 'wert', 'geaendert', 'platz']], 'berechnet' => ts].
 * $jetzt = true rechnet sofort neu (Editor, Cron); sonst nur, wenn veraltet.
 */
function sw_wdb_rang(bool $jetzt = false): array {
    static $memo = null;
    if ($memo !== null && !$jetzt) return $memo;
    $leer = ['ok' => false, 'artikel' => [], 'berechnet' => 0];
    $st = sw_wdb_load();
    $m = $st['data'];
    if (!$m) return $memo = $leer;
    $sig = sw_wdb_rang_sig($m);
    // Zwischenspeicher (5 min): Seiten mit Wissensdatenbank-Hinweis brauchen so keine eigene Verbindung zur Spiel-Datenbank
    $merke = function (array $r) use ($sig, &$memo) {
        set_transient('sw_wdb_rang', ['sig' => $sig, 'r' => $r], 300);
        return $memo = $r;
    };
    if (!$jetzt) {
        $c = get_transient('sw_wdb_rang');
        if (is_array($c) && ($c['sig'] ?? '') === $sig && is_array($c['r'] ?? null)) return $memo = $c['r'];
    }
    $db = sw_wdb_hilfe_db();
    if (!$db) return $memo = $leer;
    $rows = sw_lm_rows($db, 'SELECT titel, hash, geaendert, oft, neu, wert, berechnet FROM ' . sw_wdb_tab('sw_wdb_stand'));
    if (mysqli_errno($db)) return $merke($leer);   // Tabelle fehlt (Spielserver hat sie noch nicht angelegt)
    $alt = [];
    $zuletzt = 0;
    foreach ($rows as $r) {
        $alt[$r['titel']] = $r;
        $zuletzt = max($zuletzt, (int) $r['berechnet']);
    }
    $veraltet = $jetzt || !$alt || $zuletzt < time() - SW_WDB_RANG_SEK || get_option('sw_wdb_rang_sig') !== $sig;
    if ($veraltet && sw_wdb_rang_sperre(true)) {
        try {
            $neu = sw_wdb_rang_rechnen($db, $m, $alt, (int) $st['mtime']);
            if ($neu) {
                update_option('sw_wdb_rang_sig', $sig, false);
                return $merke(['ok' => true, 'artikel' => $neu, 'berechnet' => time()]);
            }
        } finally {
            sw_wdb_rang_sperre(false);
        }
    }
    // vorhandenen Stand nehmen (Artikel ohne Zeile: noch nicht berechnet = neu)
    $out = [];
    foreach ($m['artikel'] as $a) {
        $r = $alt[$a['titel']] ?? null;
        $out[$a['titel']] = $r ? ['oft' => (int) $r['oft'] === 1, 'neu' => (int) $r['neu'] === 1, 'wert' => (float) $r['wert'], 'geaendert' => (int) $r['geaendert']]
                               : ['oft' => $a['oft'], 'neu' => true, 'wert' => 0.0, 'geaendert' => 0];
    }
    $r = ['ok' => (bool) $alt, 'artikel' => sw_wdb_rang_plaetze($out), 'berechnet' => $zuletzt];
    return $veraltet ? ($memo = $r) : $merke($r);   // veraltet und gesperrt: nicht merken, gleich noch einmal versuchen
}

/** Platz unter „Oft gefragt“ (1 = höchster Wert) eintragen. */
function sw_wdb_rang_plaetze(array $out): array {
    $oft = array_filter($out, fn($x) => $x['oft']);
    uasort($oft, fn($x, $y) => $y['wert'] <=> $x['wert']);
    $p = 0;
    foreach (array_keys($oft) as $t) $out[$t]['platz'] = ++$p;
    foreach ($out as $t => $x) $out[$t] += ['platz' => 0];
    return $out;
}

/** Einfache Sperre (eine Berechnung gleichzeitig). */
function sw_wdb_rang_sperre(bool $nehmen): bool {
    if (!$nehmen) return delete_option('sw_wdb_rang_sperre');
    if (add_option('sw_wdb_rang_sperre', time(), '', false)) return true;
    if ((int) get_option('sw_wdb_rang_sperre') < time() - 120) {   // liegengeblieben
        delete_option('sw_wdb_rang_sperre');
        return add_option('sw_wdb_rang_sperre', time(), '', false);
    }
    return false;
}

/** Nutzungswert je Titel (mit Halbwertszeit), optional nur eine Quelle/Art. */
function sw_wdb_nutzwerte($db): array {
    $w = [];
    $sql = 'SELECT titel, SUM(anzahl * IF(art = \'a\', 1, 0.5) * POW(0.5, DATEDIFF(CURDATE(), tag) / ' . SW_WDB_HALB . ')) AS w FROM '
        . sw_wdb_tab('sw_wdb_nutzung') . ' WHERE tag >= CURDATE() - INTERVAL 180 DAY GROUP BY titel';
    foreach (sw_lm_rows($db, $sql) as $r) $w[$r['titel']] = (float) $r['w'];
    return $w;
}

function sw_wdb_rang_rechnen($db, array $m, array $alt, int $mtime): ?array {
    $jetzt = time();
    $mtime = $mtime > 0 ? min($mtime, $jetzt) : $jetzt;
    $erst = !$alt && !get_option('sw_wdb_rang_init');
    // Stand leer, obwohl es schon einen gab: Die Tabelle liegt in acore_characters und wird bei einem Weltneustart (Stunde Null)
    // mit geleert. Dann gilt nichts als geändert, bis sich ein Text wirklich ändert – sonst trüge jeder Artikel „Kürzlich aktualisiert“.
    $neustart = !$alt && !$erst;
    $nutz = sw_wdb_nutzwerte($db);
    $out = [];
    foreach ($m['artikel'] as $i => $a) {
        $t = $a['titel'];
        if (isset($out[$t])) continue;   // doppelter Titel: der erste zählt
        $h = md5($a['text']);
        $o = $alt[$t] ?? null;
        if ($o) $g = $o['hash'] === $h ? (int) $o['geaendert'] : $mtime;
        else $g = $neustart ? 0 : ($erst ? ($a['neu'] ? $mtime : 0) : $mtime);
        $out[$t] = ['hash' => $h, 'geaendert' => $g, 'neu' => $g > $jetzt - SW_WDB_NEU_TAGE * 86400, 'nr' => $i,
            'wert' => round(($nutz[$t] ?? 0) + ($a['oft'] ? SW_WDB_START : 0), 3), 'oft' => false];
    }
    $sortiert = $out;
    uasort($sortiert, fn($x, $y) => [$y['wert'], $x['nr']] <=> [$x['wert'], $y['nr']]);
    $n = 0;
    foreach ($sortiert as $t => $x) {
        if ($n >= SW_WDB_OFT_N || $x['wert'] < SW_WDB_OFT_MIN) break;
        $out[$t]['oft'] = true;
        $n++;
    }
    $werte = [];
    foreach ($out as $t => $x) {
        $werte[] = "('" . mysqli_real_escape_string($db, $t) . "','" . $x['hash'] . "'," . $x['geaendert'] . ',' . ($x['oft'] ? 1 : 0) . ','
            . ($x['neu'] ? 1 : 0) . ',' . $x['wert'] . ',' . $jetzt . ')';
    }
    if (!$werte) return null;
    $ok = @mysqli_query($db, 'INSERT INTO ' . sw_wdb_tab('sw_wdb_stand') . ' (titel, hash, geaendert, oft, neu, wert, berechnet) VALUES '
        . implode(',', $werte) . ' ON DUPLICATE KEY UPDATE hash = VALUES(hash), geaendert = VALUES(geaendert), oft = VALUES(oft), neu = VALUES(neu),'
        . ' wert = VALUES(wert), berechnet = VALUES(berechnet)');
    if (!$ok) {
        error_log('[sw-wissen] Kennzeichen speichern: ' . mysqli_error($db));
        return null;
    }
    $weg = array_diff(array_keys($alt), array_keys($out));
    if ($weg) {
        @mysqli_query($db, 'DELETE FROM ' . sw_wdb_tab('sw_wdb_stand') . " WHERE titel IN ('"
            . implode("','", array_map(fn($t) => mysqli_real_escape_string($db, (string) $t), $weg)) . "')");
    }
    if ($erst) update_option('sw_wdb_rang_init', $jetzt, false);
    $res = [];
    foreach ($out as $t => $x) $res[$t] = ['oft' => $x['oft'], 'neu' => $x['neu'], 'wert' => $x['wert'], 'geaendert' => $x['geaendert']];
    return sw_wdb_rang_plaetze($res);
}

/** Errechnete Kennzeichen in die Artikel der Ansicht übernehmen (start = Startauswahl aus der Datei). */
function sw_wdb_rang_anwenden(array $arts): array {
    $r = sw_wdb_rang();
    foreach ($arts as $i => $a) {
        $x = $r['ok'] ? ($r['artikel'][$a['titel']] ?? null) : null;
        $arts[$i]['start'] = $a['oft'];
        $arts[$i]['oft'] = $x ? $x['oft'] : $a['oft'];
        $arts[$i]['neu'] = $x ? $x['neu'] : ($r['ok'] ? true : $a['neu']);
        $arts[$i]['wert'] = $x['wert'] ?? 0.0;
        $arts[$i]['platz'] = $x['platz'] ?? 0;
        $arts[$i]['geaendert'] = $x['geaendert'] ?? 0;
    }
    return $arts;
}

/** Nach dem Speichern im Editor: Umbenennung mitnehmen, „kleine Korrektur“ nicht als Aktualisierung werten, neu rechnen. */
function sw_wdb_rang_nach_speichern(string $altTitel, string $neuTitel, bool $klein, string $text): void {
    $db = sw_wdb_hilfe_db();
    if ($db) {
        $e = fn($s) => mysqli_real_escape_string($db, $s);
        if ($altTitel !== '' && $neuTitel !== '' && $altTitel !== $neuTitel) {
            @mysqli_query($db, 'DELETE FROM ' . sw_wdb_tab('sw_wdb_stand') . " WHERE titel = '" . $e($neuTitel) . "'");
            @mysqli_query($db, 'UPDATE ' . sw_wdb_tab('sw_wdb_stand') . " SET titel = '" . $e($neuTitel) . "' WHERE titel = '" . $e($altTitel) . "'");
            @mysqli_query($db, 'UPDATE IGNORE ' . sw_wdb_tab('sw_wdb_nutzung') . " SET titel = '" . $e($neuTitel) . "' WHERE titel = '" . $e($altTitel) . "'");
        }
        if ($klein && $neuTitel !== '') {
            @mysqli_query($db, 'UPDATE ' . sw_wdb_tab('sw_wdb_stand') . " SET hash = '" . md5($text) . "' WHERE titel = '" . $e($neuTitel) . "'");
        }
    }
    sw_wdb_rang(true);
}

// ---------------------------------------------------------------- Zählen
function sw_wdb_ist_bot(): bool {
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|curl|wget|python|httpclient|java\/|go-http|scrapy|monitor/i', $ua);
}

function sw_wdb_zaehlen($db, string $titel, string $quelle, string $art): void {
    @mysqli_query($db, 'INSERT INTO ' . sw_wdb_tab('sw_wdb_nutzung') . " (titel, quelle, art, tag, anzahl) VALUES ('"
        . mysqli_real_escape_string($db, $titel) . "', '$quelle', '$art', CURDATE(), 1) ON DUPLICATE KEY UPDATE anzahl = LEAST(anzahl + 1, " . SW_WDB_DECKEL . ')');
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/wissen/nutzung', [
        'methods' => 'POST', 'permission_callback' => '__return_true',
        'callback' => function (WP_REST_Request $req) {
            if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return new WP_REST_Response(['ok' => false], 404);
            $nein = new WP_REST_Response(['ok' => true, 'gezaehlt' => false]);
            if (current_user_can('manage_options') || sw_wdb_ist_bot()) return $nein;
            $st = sw_wdb_load();
            $db = sw_wdb_hilfe_db();
            if (!$st['data'] || !$db || !sw_wdb_rang()['ok']) return $nein;
            $v = sw_wdb_view($st['data']);
            $slug = sanitize_title((string) $req->get_param('a'));
            $q = sw_wdb_q((string) $req->get_param('q'));
            if ($slug !== '') {
                $a = sw_wdb_find_article($v, $slug);
                if (!$a) return $nein;
                sw_wdb_zaehlen($db, $a['titel'], 'w', 'a');
            } elseif (mb_strlen($q) >= SW_WDB_MIN) {
                $begriff = mb_substr(sw_wdb_fold($q), 0, 60);
                $t = sw_wdb_tab('sw_wdb_suche');
                $schon = sw_lm_rows($db, "SELECT COUNT(*) AS n, SUM(begriff = '" . mysqli_real_escape_string($db, $begriff) . "') AS da FROM $t WHERE quelle = 'w' AND tag = CURDATE()")[0] ?? [];
                if ((int) ($schon['n'] ?? 0) >= SW_WDB_SUCH_DECKEL && !(int) ($schon['da'] ?? 0)) return $nein;
                $hits = sw_wdb_find($v, $q);
                @mysqli_query($db, "INSERT INTO $t (begriff, quelle, tag, anzahl, treffer) VALUES ('" . mysqli_real_escape_string($db, $begriff) . "', 'w', CURDATE(), 1, "
                    . min(count($hits), 65535) . ') ON DUPLICATE KEY UPDATE anzahl = LEAST(anzahl + 1, ' . SW_WDB_DECKEL . '), treffer = VALUES(treffer)');
                if ($hits) sw_wdb_zaehlen($db, $hits[0][0]['titel'], 'w', 't');
            } else {
                return $nein;
            }
            return new WP_REST_Response(['ok' => true, 'gezaehlt' => true]);
        },
    ]);
});

// Stündlich neu rechnen (auch ohne Besucher auf /wissen/) und alte Zählungen aufräumen
add_action('sw_wdb_rang_cron', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('wissen')) return;
    sw_wdb_rang(true);
    $db = sw_wdb_hilfe_db();
    if ($db && sw_wdb_rang()['ok']) {
        @mysqli_query($db, 'DELETE FROM ' . sw_wdb_tab('sw_wdb_nutzung') . ' WHERE tag < CURDATE() - INTERVAL 400 DAY');
        @mysqli_query($db, 'DELETE FROM ' . sw_wdb_tab('sw_wdb_suche') . ' WHERE tag < CURDATE() - INTERVAL 400 DAY');
    }
});
add_action('init', function () {
    if (!wp_next_scheduled('sw_wdb_rang_cron')) wp_schedule_event(time() + 300, 'hourly', 'sw_wdb_rang_cron');
});

// ---------------------------------------------------------------- Verwaltung: Nutzung (SW-807, früher wp-admin-Reiter)
/** Nutzungszahlen für die Verwaltung: Artikel mit Wert/Aufrufen, häufigste Suchen, Suchen ohne Treffer. */
function sw_wdb_nutzung_daten(array $m): array {
    $db = sw_wdb_hilfe_db();
    $r = sw_wdb_rang();
    if (!$db || !$r['ok']) return ['verfuegbar' => false];
    $t = sw_wdb_tab('sw_wdb_nutzung');
    $z = [];
    foreach (sw_lm_rows($db, "SELECT titel, quelle, art, SUM(anzahl) AS n FROM $t WHERE tag >= CURDATE() - INTERVAL 29 DAY GROUP BY titel, quelle, art") as $x) {
        $z[$x['titel']][$x['quelle'] . $x['art']] = (int) $x['n'];
    }
    $v = sw_wdb_view($m);
    $arts = $v['artikel'];
    usort($arts, fn($x, $y) => [$y['wert'], $x['nr']] <=> [$x['wert'], $y['nr']]);
    $out = [];
    foreach ($arts as $a) {
        $x = $z[$a['titel']] ?? [];
        $out[] = ['nr' => $a['nr'] - 1, 'titel' => $a['titel'], 'wert' => round((float) $a['wert'], 1), 'web' => (int) ($x['wa'] ?? 0), 'spiel' => (int) ($x['sa'] ?? 0),
            'suchtreffer' => (int) (($x['wt'] ?? 0) + ($x['st'] ?? 0)), 'oft' => !empty($a['oft']), 'platz' => (int) ($a['platz'] ?? 0), 'neu' => !empty($a['neu']),
            'start' => !empty($a['start']), 'geaendert' => (int) ($a['geaendert'] ?? 0)];
    }
    $s = sw_wdb_tab('sw_wdb_suche');
    $top = sw_lm_rows($db, "SELECT begriff, SUM(anzahl) AS n, MAX(treffer) AS tr FROM $s WHERE tag >= CURDATE() - INTERVAL 29 DAY GROUP BY begriff ORDER BY n DESC, begriff LIMIT 30");
    $ohne = sw_lm_rows($db, "SELECT begriff, SUM(anzahl) AS n FROM $s WHERE tag >= CURDATE() - INTERVAL 29 DAY GROUP BY begriff HAVING MAX(treffer) = 0 ORDER BY n DESC, begriff LIMIT 30");
    return ['verfuegbar' => true, 'berechnet' => (int) ($r['berechnet'] ?? 0), 'artikel' => $out,
        'oft_n' => SW_WDB_OFT_N, 'halb' => SW_WDB_HALB, 'start_wert' => SW_WDB_START, 'neu_tage' => SW_WDB_NEU_TAGE,
        'suchen' => array_map(fn($x) => ['begriff' => $x['begriff'], 'n' => (int) $x['n'], 'treffer' => (int) $x['tr']], $top),
        'ohne_treffer' => array_map(fn($x) => ['begriff' => $x['begriff'], 'n' => (int) $x['n']], $ohne)];
}


// ======================================================================== Begriffe in allen Website-Texten verlinken
// 18.11.2026 (Wunsch: „Verknüpfungen zur Wissensdatenbank für Dungeons, Instanzen, Schlachtfelder … grundsätzlich in allen
// Texten“). Gebiete und Instanzen → Almanach-Seiten (sw_wdb_web, Typ g/m), dazu feste Begriffe → Wissensdatenbank-Artikel.
// Jeder Begriff nur beim ersten Vorkommen je Text, nie in Überschriften, Links, Knöpfen, Code oder Attributen; nicht auf der
// Wissensdatenbank-Seite selbst. Läuft über the_content (Beiträge, Seiten, Kurier, alle Funktions-Shortcodes) und steht
// anderen Ausgaben als sw_wdb_begriffe_verlinken() zur Verfügung.

/** Begriffe, die auf Wissensdatenbank-Artikel zeigen: Schreibweise im Text => Thema (SW_WDB_THEMEN-Schlüssel oder Titel). */
const SW_WDB_BEGRIFF_ARTIKEL = [
    'Schlachtfelder' => 'PvP: Titel und Schlachtfelder', 'Schlachtfeld' => 'PvP: Titel und Schlachtfelder',
    'Arena' => 'arena', 'Arenen' => 'arena', 'Wochenturnier' => 'arena',
    'Mythisch+' => 'Mythisch+-Dungeons',
    'Ruhmespunkte' => 'ruhm', 'Kopfgeld' => 'kopfgeld', 'Stadtbelagerung' => 'stadtwache', 'Stadtbelagerungen' => 'stadtwache',
    'Azeroth-Kurier' => 'zeitung',
    // Völker (Artikel unter Fortschritt › Völker). „Menschen“ bewusst nicht – meist im allgemeinen Sinn gemeint.
    'Draenei' => 'Draenei', 'Blutelfen' => 'Blutelfen', 'Blutelf' => 'Blutelfen', 'Nachtelfen' => 'Nachtelfen', 'Nachtelf' => 'Nachtelfen',
    'Zwerge' => 'Zwerge', 'Gnome' => 'Gnome', 'Orcs' => 'Orcs', 'Untote' => 'Untote', 'Verlassenen' => 'Untote', 'Tauren' => 'Tauren',
    'Trolle' => 'Trolle', 'Völker Azeroths' => 'Die Völker Azeroths',
    // Einzahl (z. B. „Stufe 60 Zwerg Jäger“ beim Bot des Tages)
    'Zwerg' => 'Zwerge', 'Zwergin' => 'Zwerge', 'Gnom' => 'Gnome', 'Gnomin' => 'Gnome', 'Orc' => 'Orcs', 'Orcin' => 'Orcs',
    'Untoter' => 'Untote', 'Taure' => 'Tauren', 'Taurin' => 'Tauren', 'Troll' => 'Trolle', 'Trollin' => 'Trolle',
    'Blutelfe' => 'Blutelfen', 'Nachtelfe' => 'Nachtelfen',
    // Klassen (Artikel unter Fortschritt › Klassen), Einzahl/Mehrzahl/weiblich
    'Krieger' => 'Krieger', 'Kriegerin' => 'Krieger', 'Paladin' => 'Paladin', 'Paladine' => 'Paladin', 'Paladinin' => 'Paladin',
    'Jäger' => 'Jäger', 'Jägerin' => 'Jäger', 'Schurke' => 'Schurke', 'Schurken' => 'Schurke', 'Schurkin' => 'Schurke',
    'Priester' => 'Priester', 'Priesterin' => 'Priester', 'Schamane' => 'Schamane', 'Schamanen' => 'Schamane', 'Schamanin' => 'Schamane',
    'Magier' => 'Magier', 'Magierin' => 'Magier', 'Hexenmeister' => 'Hexenmeister', 'Hexenmeisterin' => 'Hexenmeister',
    'Druide' => 'Druide', 'Druiden' => 'Druide', 'Druidin' => 'Druide', 'Todesritter' => 'Todesritter',
    'Klassen Azeroths' => 'Die Klassen Azeroths',
];

/** Kurzformen bekannter Gestalten => Almanach-Titel der NPC-Seite (so stehen sie meist im Text). */
const SW_WDB_BEGRIFF_NPC = [
    'Illidan' => 'Illidan Sturmgrimm', 'Sylvanas' => 'Fürstin Sylvanas Windläufer', 'Jaina' => 'Lady Jaina Prachtmeer',
    'Varian Wrynn' => 'König Varian Wrynn', 'Garrosh' => 'Garrosh Höllschrei', 'Tirion Fordring' => 'Hochlord Tirion Fordring',
    'Bolvar Fordragon' => 'Hochlord Bolvar Fordragon', 'Saurfang' => 'Hochfürst Saurfang', 'Tyrande' => 'Tyrande Wisperwind',
    'Arthas' => 'Der Lichkönig', 'Hogger' => 'Hogger',
];

/** Namensformen eines Ortes: ohne Artikel („Der Schwarzfels“ → „Schwarzfels“) und gebeugtes Adjektiv
 *  („Geschmolzener Kern“ → „Geschmolzene/Geschmolzenen Kern“, „Der Schwarze Tempel“ → „Schwarzen Tempel“). */
function sw_wdb_begriff_formen(string $titel): array {
    $formen = [$titel];
    if (preg_match('/^(Der|Die|Das) (.+)$/u', $titel, $m)) $formen[] = $m[2];
    foreach ($formen as $f) {
        if (!preg_match('/^(\p{Lu}\p{Ll}{2,}?)(en|er|es|e) (\p{Lu}[\p{L}\'\-]+)$/u', $f, $m)) continue;
        foreach (['e', 'en', 'er', 'es'] as $endung) $formen[] = $m[1] . $endung . ' ' . $m[3];
    }
    return array_values(array_unique($formen));
}

/** Begriff => URL, 12 Std. gemerkt (Almanach-Orte, Bosse/seltene Gegner + Artikel). */
function sw_wdb_begriffe(): array {
    $c = get_transient('sw_wdb_begriffe');
    // Fraktionen späterer Epochen kommen erst mit dem Erweiterungswechsel dazu → Zwischenspeicher je Epoche
    if (is_array($c) && (string) get_transient('sw_wdb_begriffe_epoche') === (string) sw_wdb_epoche()) return $c;
    $map = [];
    $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['world' => '`acore_world`'];
    $rows = function_exists('sw_wdb_hilfe_rows') ? sw_wdb_hilfe_rows("SELECT typ, id, titel FROM {$n['world']}.sw_wdb_web WHERE typ IN ('g', 'm') AND " . sw_wdb_erw_sql() . " ORDER BY typ = 'm' DESC") : [];
    foreach ($rows as $r) {
        $titel = trim((string) $r['titel']);
        $url = sw_wdb_hilfe_url((string) $r['typ'], (int) $r['id']);
        $namen = sw_wdb_begriff_formen($titel);
        // „Höllenfeuerzitadelle: Blutkessel“ → auch „Blutkessel“ (so steht es in den meisten Texten)
        if ($r['typ'] === 'm' && strpos($titel, ': ') !== false) {
            $teil = trim(substr($titel, strpos($titel, ': ') + 2));
            if ($teil !== 'Bollwerk') $namen[] = $teil;   // „Bollwerk“ allein wäre zu allgemein
            if ($teil === 'Bollwerk') $namen[] = 'Höllenfeuerbollwerk';   // so heißt der Dungeon in fast allen Texten
        }
        foreach ($namen as $name) {
            if (mb_strlen($name) < 5 || !preg_match('/^\p{Lu}/u', $name)) continue;   // keine kurzen/kleingeschriebenen Allerweltswörter
            if (!isset($map[$name])) $map[$name] = $url;                              // Instanz (m) vor gleichnamigem Gebiet (g)
        }
    }
    // Bosse und seltene Gegner (Rang 2–4) → NPC-Seite; bei gleichem Namen der früheste Eintrag (Classic vor Nordend-Fassung)
    // Einwortnamen nur bei Bossen (Rang 3) und ohne Allerweltswörter; seltene Gegner (Rang 2/4) nur mit mehrteiligem Namen
    $allerwelt = ['Bestie', 'Kurator', 'Pfeil', 'Sänger', 'Verheerer', 'Ungetüm', 'Chatter', 'Kratzer', 'Knurrer', 'Kicherer',
        'Hülse', 'Rumpler', 'Belagerungsgolem', 'Kriegsgolem', 'Mittnacht', 'Schlicker', 'Gluckser', 'Krusti', 'Klippenspringer',
        'Eisenpanzer', 'Todesauge', 'Bluthauer', 'Verkrüppler', 'Stahlbrecher', 'Himmelsbrecher', 'Terrorspinner', 'Sumpflauerer',
        'Leerhäscher', 'Teufelsruch', 'Höllenfeuerwärter', 'Verdammniswandler', 'Eisheuler', 'Eishorn', 'Knochenhexe', 'Faulende'];
    $npcs = function_exists('sw_wdb_hilfe_rows') ? sw_wdb_hilfe_rows("SELECT w.titel, MIN(w.id) id, MIN(ct.`rank`) = 3 OR MAX(ct.`rank`) = 3 boss FROM {$n['world']}.sw_wdb_web w JOIN {$n['world']}.creature_template ct ON ct.entry = w.id WHERE w.typ = 'n' AND " . sw_wdb_erw_sql('w.') . " AND (ct.`rank` IN (2, 3, 4) OR w.titel IN ('" . implode("','", array_map('esc_sql', array_unique(SW_WDB_BEGRIFF_NPC))) . "')) GROUP BY w.titel") : [];
    $npc_url = [];
    foreach ($npcs as $r) {
        $titel = trim((string) $r['titel']);
        if (strpos($titel, '(') !== false || preg_match('/ the /', $titel) || strpos($titel, "''") !== false) continue;   // englische Platzhalter („… (1)“), Tippfehler
        $einwort = strpos($titel, ' ') === false;
        if ($einwort && (in_array($titel, $allerwelt, true) || (!$r['boss'] && !in_array($titel, SW_WDB_BEGRIFF_NPC, true)))) continue;
        $url = sw_wdb_hilfe_url('n', (int) $r['id']);
        $npc_url[$titel] = $url;
        $formen = preg_match('/^(Der|Die|Das) (.+)$/u', $titel, $m) ? [$titel, $m[2]] : [$titel];
        foreach ($formen as $name) {
            if (mb_strlen($name) < 5 || !preg_match('/^\p{Lu}/u', $name) || in_array($name, $allerwelt, true)) continue;
            if (!isset($map[$name])) $map[$name] = $url;
        }
    }
    foreach (SW_WDB_BEGRIFF_NPC as $kurz => $titel) {
        if (!isset($map[$kurz]) && isset($npc_url[$titel])) $map[$kurz] = $npc_url[$titel];
    }
    foreach (SW_WDB_BEGRIFF_ARTIKEL as $begriff => $thema) {
        if (isset($map[$begriff])) continue;
        $u = function_exists('sw_wdb_link_url') ? sw_wdb_link_url($thema) : null;
        if ($u) $map[$begriff] = $u;
    }
    // Fraktionen und Feste aus dem Wiki-Nachschub (werkzeuge/wdb_wiki.py): „Argentumdämmerung“, „Mondfest“ …
    $neu = function_exists('sw_wdb_hilfe_rows') ? sw_wdb_hilfe_rows("SELECT typ, id, titel FROM {$n['world']}.sw_wdb_web WHERE typ IN ('e', 'f') AND " . sw_wdb_erw_sql()) : [];
    foreach ($neu as $r) {
        $titel = trim((string) $r['titel']);
        if (mb_strlen($titel) >= 5 && !isset($map[$titel])) $map[$titel] = sw_wdb_hilfe_url((string) $r['typ'], (int) $r['id']);
    }
    set_transient('sw_wdb_begriffe', $map, 12 * HOUR_IN_SECONDS);
    set_transient('sw_wdb_begriffe_epoche', (string) sw_wdb_epoche(), 12 * HOUR_IN_SECONDS);
    return $map;
}

/** Begriffe im fertigen HTML verlinken (erstes Vorkommen je Begriff). */
function sw_wdb_begriffe_verlinken(string $html, string $ohne = ''): string {   // $ohne: eigene Seite nicht verlinken
    if ($html === '' || !function_exists('sw_sw_on') || !sw_sw_on('wissen')) return $html;
    $map = sw_wdb_begriffe();
    if (!$map) return $html;
    $namen = array_keys($map);
    usort($namen, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));   // „Höllenfeuerhalbinsel“ vor „Höllenfeuer…“
    // Apostroph steht im HTML oft als &#039; oder als typografisches ’ (wptexturize) – „Un'Goro“, „Zul'Gurub“ (Nachttest 19.11.)
    $apo = "(?:'|&\\#0?39;|&apos;|’|&\\#8217;|&rsquo;)";
    $rx = '/(?<![\p{L}\p{N}\-])(' . implode('|', array_map(fn($x) => str_replace("'", $apo, preg_quote($x, '/')), $namen)) . ')(?![\p{L}\p{N}])/u';
    $norm = fn(string $x): string => str_replace(['&#039;', '&#39;', '&apos;', '’', '&#8217;', '&rsquo;'], "'", $x);
    $teile = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sperre = 0;
    $gesehen = [];
    foreach ($teile as $i => $t) {
        if ($t === '') continue;
        if ($t[0] === '<') {
            if ($ohne !== '' && preg_match('#^<h[23]\b#i', $t)) $gesehen = [];   // Almanach: jeder Abschnitt verlinkt neu
            if (preg_match('#^<(a|h[1-6]|script|style|svg|code|pre|button|textarea|select|option|label|title|nav)\b#i', $t)) $sperre++;
            elseif (preg_match('#^</(a|h[1-6]|script|style|svg|code|pre|button|textarea|select|option|label|title|nav)>#i', $t)) $sperre = max(0, $sperre - 1);
            continue;
        }
        if ($sperre) {   // schon verlinkter Begriff (Almanach-Marke) zählt als gesehen
            if ($ohne !== '') $gesehen[$norm(trim(html_entity_decode($t, ENT_QUOTES)))] = true;
            continue;
        }
        $teile[$i] = preg_replace_callback($rx, function ($m) use ($map, &$gesehen, $norm, $ohne) {
            $k = $norm($m[1]);
            if (isset($gesehen[$k]) || !isset($map[$k]) || ($ohne !== '' && $map[$k] === $ohne)) return $m[1];
            $gesehen[$k] = true;
            return '<a class="sw-begriff" href="' . esc_url($map[$k]) . '">' . $m[1] . '</a>';
        }, $t);
    }
    return implode('', $teile);
}

add_filter('the_content', function ($c) {
    if (is_admin() || is_feed() || (function_exists('sw_wdb_page_slug') && is_page(sw_wdb_page_slug()))) return $c;
    return sw_wdb_begriffe_verlinken((string) $c);
}, 30);
