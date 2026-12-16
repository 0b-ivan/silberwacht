<?php
/**
 * SW-672: atomare Sperren und Zähler für die Website (Redis aus SW-668).
 *
 * Bisher: get_transient() prüfen, dann set_transient() – zwei Schritte. Zwei gleichzeitige Aufrufe (Doppelklick,
 * zwei Fenster, Cron und Seitenaufruf) sahen beide „frei“ bzw. denselben Zählerstand und liefen beide los.
 * Jetzt mit Redis in einem Schritt: Sperre = SET NX EX, Zähler = INCRBY bzw. ein Lua-Skript „prüfen und erhöhen“.
 *
 * Ohne Redis (SW_REDIS_HOST leer, Ausfall – dienste/cms/object-cache.php) gilt das bisherige Verhalten mit Transients
 * in MariaDB: funktioniert, ist aber nicht atomar.
 *
 * Schlüssel liegen unter „sw:“ und nicht unter „cms:“: Der Start des CMS leert nur cms:* (init.sh), Tageszähler wie das
 * KI-Gedankenlimit sollen einen CMS-Neustart überleben. Ein Neustart von Redis selbst setzt sie zurück (keine Speicherung).
 *
 *   sw_sperre($name, $ttl)          → true, wenn diese Anfrage die Sperre bekommen hat (läuft nach $ttl s von selbst ab)
 *   sw_sperre_frei($name)           → gibt die Sperre frei (nur die eigene, außer $fremd = true)
 *   sw_zaehler($name)               → aktueller Stand
 *   sw_zaehler_plus($name, $n, $ttl) → erhöht und gibt den neuen Stand zurück; Ablauf beim ersten Erhöhen
 *   sw_zaehler_reservieren($name, $grenze, $ttl, $n) → erhöht nur, wenn der Stand danach höchstens $grenze ist
 */

const SW_ATOM_PREFIX = 'sw:';

/** Redis-Verbindung des Objekt-Caches, oder null (kein Redis, Ausfall). */
function sw_atom_redis() {
    $c = $GLOBALS['wp_object_cache'] ?? null;
    if (!$c || !method_exists($c, 'redis_status') || !method_exists($c, 'redis_instance') || !$c->redis_status()) return null;
    $r = $c->redis_instance();
    return $r instanceof Redis ? $r : null;
}

/** Führt $f mit Redis aus; ohne Redis oder bei einem Fehler unterwegs $ersatz. */
function sw_atom_mit(callable $f, callable $ersatz) {
    $r = sw_atom_redis();
    if ($r) {
        try {
            return $f($r);
        } catch (Throwable $e) {
            error_log('[sw-atom] Redis: ' . $e->getMessage() . ' – Rückfall auf Transients');
        }
    }
    return $ersatz();
}

function sw_sperre(string $name, int $ttl): bool {
    $ttl = max(1, $ttl);
    return (bool) sw_atom_mit(function (Redis $r) use ($name, $ttl) {
        $tok = bin2hex(random_bytes(8));
        if (!$r->set(SW_ATOM_PREFIX . 's:' . $name, $tok, ['nx', 'ex' => $ttl])) return false;
        $GLOBALS['sw_atom_tok'][$name] = $tok;
        return true;
    }, function () use ($name, $ttl) {
        if (get_transient('sw_atom_s_' . $name)) return false;
        set_transient('sw_atom_s_' . $name, 1, $ttl);
        return true;
    });
}

/** Gibt die Sperre frei. Ohne $fremd nur, wenn diese Anfrage sie hält – eine abgelaufene und neu vergebene Sperre bleibt. */
function sw_sperre_frei(string $name, bool $fremd = false): void {
    sw_atom_mit(function (Redis $r) use ($name, $fremd) {
        $k = SW_ATOM_PREFIX . 's:' . $name;
        $tok = $GLOBALS['sw_atom_tok'][$name] ?? null;
        unset($GLOBALS['sw_atom_tok'][$name]);
        if ($fremd) { $r->del($k); return; }
        if ($tok === null) return;
        $r->eval("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0", [$k, $tok], 1);
    }, function () use ($name) {
        delete_transient('sw_atom_s_' . $name);
    });
}

function sw_sperre_aktiv(string $name): bool {
    return (bool) sw_atom_mit(
        fn(Redis $r) => (bool) $r->exists(SW_ATOM_PREFIX . 's:' . $name),
        fn() => (bool) get_transient('sw_atom_s_' . $name)
    );
}

function sw_zaehler(string $name): int {
    return (int) sw_atom_mit(
        fn(Redis $r) => (int) $r->get(SW_ATOM_PREFIX . 'z:' . $name),
        fn() => (int) get_transient('sw_atom_z_' . $name)
    );
}

function sw_zaehler_plus(string $name, int $n = 1, int $ttl = 2 * DAY_IN_SECONDS): int {
    return (int) sw_atom_mit(function (Redis $r) use ($name, $n, $ttl) {
        return (int) $r->eval("local v = redis.call('INCRBY', KEYS[1], ARGV[1]) "
            . "if redis.call('TTL', KEYS[1]) < 0 then redis.call('EXPIRE', KEYS[1], ARGV[2]) end return v",
            [SW_ATOM_PREFIX . 'z:' . $name, $n, max(1, $ttl)], 1);
    }, function () use ($name, $n, $ttl) {
        $v = (int) get_transient('sw_atom_z_' . $name) + $n;
        set_transient('sw_atom_z_' . $name, $v, $ttl);
        return $v;
    });
}

/** Erhöht um $n, aber nur, wenn der Stand danach höchstens $grenze ist. True = Platz reserviert. */
function sw_zaehler_reservieren(string $name, int $grenze, int $ttl = 2 * DAY_IN_SECONDS, int $n = 1): bool {
    return (bool) sw_atom_mit(function (Redis $r) use ($name, $grenze, $ttl, $n) {
        return (int) $r->eval("local v = tonumber(redis.call('GET', KEYS[1]) or '0') "
            . "if v + tonumber(ARGV[1]) > tonumber(ARGV[2]) then return 0 end "
            . "redis.call('INCRBY', KEYS[1], ARGV[1]) "
            . "if redis.call('TTL', KEYS[1]) < 0 then redis.call('EXPIRE', KEYS[1], ARGV[3]) end return 1",
            [SW_ATOM_PREFIX . 'z:' . $name, $n, $grenze, max(1, $ttl)], 1) === 1;
    }, function () use ($name, $grenze, $ttl, $n) {
        $v = (int) get_transient('sw_atom_z_' . $name);
        if ($v + $n > $grenze) return false;
        set_transient('sw_atom_z_' . $name, $v + $n, $ttl);
        return true;
    });
}

/** Zählerstand setzen bzw. löschen (wp-cli, Stunde null, Tests). */
function sw_zaehler_loeschen(string $name): void {
    sw_atom_mit(fn(Redis $r) => $r->del(SW_ATOM_PREFIX . 'z:' . $name), fn() => delete_transient('sw_atom_z_' . $name));
}

// ---------------------------------------------------------------- SW-670: Abfragen im Takt
/*
 * Seiten fragen alle paar Sekunden dieselben Daten ab (Belagerungsleiste /status alle 15 s auf jeder Seite, Ticker,
 * Radio). Bisher startete jeder Abruf WordPress (~65 ms PHP) und rechnete bei abgelaufenem Transient – bei vielen Tabs
 * gleichzeitig – neu.
 *
 * sw_takt($name, $frisch, $rechnen): Ergebnis liegt als JSON unter sw:takt:<name> ({"t": Zeit, "f": frisch, "v": …}).
 * Ist es älter als $frisch, rechnet genau eine Anfrage neu (Sperre takt_<name>), die anderen bekommen den letzten Stand.
 * Ohne Redis: $rechnen() direkt (die Endpunkte haben ihre eigenen Transients).
 *
 * sw-takt.php (Webroot, init.sh kopiert es) liefert sw:takt:<name> ohne WordPress aus und schickt nur den ersten
 * Abruf nach Ablauf per 307 an die REST-Route – der rechnet neu. sw_takt_url() gibt den Schnellweg nur, wenn Redis da ist.
 */
const SW_TAKT_NAMEN = ['status' => 'sw/v1/status', 'ticker' => 'sw/v1/ticker', 'radio' => 'sw/v1/radio',
    'karte' => 'sw/v1/livemap'];   // SW-688: Weltkarte für Gäste (karte_all/karte_gm nur über REST)

function sw_takt(string $name, int $frisch, callable $rechnen) {
    $r = sw_atom_redis();
    if (!$r) return $rechnen();
    $k = SW_ATOM_PREFIX . 'takt:' . $name;
    $alt = null;
    try {
        $alt = json_decode((string) $r->get($k), true);
        if (is_array($alt) && time() - (int) ($alt['t'] ?? 0) < $frisch) return $alt['v'];
    } catch (Throwable $e) {
        error_log('[sw-atom] takt ' . $name . ': ' . $e->getMessage());
        return $rechnen();
    }
    $sperre = sw_sperre('takt_' . $name, 30);
    if (!$sperre && is_array($alt)) return $alt['v'];   // rechnet gerade ein anderer – bis dahin der letzte Stand
    try {
        $v = $rechnen();
        if ($v instanceof WP_Error) return $v;   // z. B. Datenbank weg: nicht als Stand ablegen
        try {
            $r->set($k, wp_json_encode(['t' => time(), 'f' => $frisch, 'v' => sw_takt_relativ($v)], JSON_UNESCAPED_UNICODE), ['ex' => max(120, 20 * $frisch)]);
        } catch (Throwable $e) {
            error_log('[sw-atom] takt ' . $name . ' speichern: ' . $e->getMessage());
        }
        return $v;
    } finally {
        if ($sperre) sw_sperre_frei('takt_' . $name);
    }
}

/**
 * Links auf die eigene Website relativ machen (http://127.0.0.1/karte/ → /karte/): Der gespeicherte Stand geht an
 * Besucher über alle Hostnamen (Domain über Hetzner, Heimnetz-IP, http/https). WordPress schreibt Adressen sonst je
 * Anfrage in sw_site_fix_urls() um – der Schnellweg sw-takt.php läuft ohne WordPress.
 */
function sw_takt_relativ($v) {
    static $map = null;
    if ($map === null) {
        $hosts = function_exists('sw_site_hosts') ? sw_site_hosts() : [];
        $hosts[] = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $hosts[] = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $map = [];
        foreach (array_unique(array_filter($hosts)) as $h) {
            foreach (['http', 'https'] as $sch) $map["$sch://$h/"] = '/';
        }
    }
    if (is_string($v)) return $map ? strtr($v, $map) : $v;
    if (is_array($v)) return array_map('sw_takt_relativ', $v);
    return $v;
}

/** Adresse für eine Takt-Abfrage im Skript: Schnellweg sw-takt.php mit Redis, sonst die REST-Route. */
function sw_takt_url(string $name): string {
    if (!isset(SW_TAKT_NAMEN[$name])) return '';
    if (getenv('SW_REDIS_HOST') && is_file(ABSPATH . 'sw-takt.php') && sw_atom_redis()) {
        return home_url('/sw-takt.php?n=' . rawurlencode($name));
    }
    return rest_url(SW_TAKT_NAMEN[$name]);
}
