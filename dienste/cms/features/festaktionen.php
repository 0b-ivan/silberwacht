<?php
/*
 * Silberwacht – Fest-Mitmachaktionen: Seite /festaktion/ ([sw_festaktion]).
 *   dunkelmond        Glücksrad, 1× pro Tag (0/5/10/15/25/50 Ruhm, gewichtet, Erwartungswert ≈ 10)
 *   1.–24. Dezember   Adventskalender, nur das heutige Türchen (Europe/Berlin), 5–25 Ruhm, am 24. 100
 *   nobelgarten       Eiersuche: 10 Eier auf festen Seiten (wp_footer, nur angemeldet), je 5 Ruhm, alle 10 = 100 dazu
 *   schlotternaechte  Süßes oder Saures, 1× pro Tag: 5–20 Ruhm oder 1 h grünstichige Website (Cookie)
 *   übrige Feste      Festtags-Gruß, 1× pro Fest = 10 Ruhm
 * Gewürfelt wird nur auf dem Server (REST POST /wp-json/sw-fa/v1/aktion, Nonce wp_rest), Punkte über sw_ruhm_give().
 * Läuft das Fest nur als Vorschau (?fest=… für Admins), ist alles ein Probelauf ohne Buchung.
 * Test ohne Buchung: wp eval 'print_r(sw_fa_do(1, "rad", "dunkelmond", 0, 0, true));'
 */
defined('ABSPATH') || exit;

const SW_FA_RAD = [0 => 20, 5 => 30, 10 => 25, 15 => 12, 25 => 9, 50 => 4]; // Gewinn => Gewicht
const SW_FA_RAD_FELDER = [0, 5, 10, 15, 25, 50];                            // Reihenfolge auf dem Rad (im Uhrzeigersinn)
const SW_FA_EIER = [1 => '', 2 => 'zeitung', 3 => 'chronik', 4 => 'karte', 5 => 'boerse',
    6 => 'kalender', 7 => 'stadtwache', 8 => 'ruhm', 9 => 'gilden', 10 => 'spielen'];  // Ei => Seite ('' = Startseite)
const SW_FA_SEITEN = ['' => 'Startseite', 'zeitung' => 'Azeroth-Kurier', 'chronik' => 'Chronik', 'karte' => 'Weltkarte',
    'boerse' => 'Börse', 'kalender' => 'Kalender', 'stadtwache' => 'Stadtwache', 'ruhm' => 'Ruhmespunkte',
    'gilden' => 'Gilden', 'spielen' => 'Spielen'];
const SW_FA_PUNKTE = ['ei' => 5, 'eier' => 100, 'gruss' => 10, 'advent' => [5, 25], 'advent24' => 100, 'suess' => [5, 20], 'saures' => 30];
const SW_FA_GRUSS = [
    'feuerwerk'     => 'Ein gutes neues Jahr! Möge dein Weg durch Azeroth so hell leuchten wie das Feuerwerk über Sturmwind.',
    'winterhauch'   => 'Frohes Winterhauchfest! Altvater Winter hat auch für dich etwas unter den Baum gelegt.',
    'totentag'      => 'Am Tag der Toten denken wir an alle, die gefallen sind – und an alle, die wieder aufgestanden sind.',
    'liebe'         => 'Liebe liegt in der Luft – und ein Hauch von billigem Parfüm. Lass dich nicht erwischen!',
    'mondfest'      => 'Ehre den Ahnen! Die Ältesten von Azeroth schicken dir ihren Segen.',
    'kinderwoche'   => 'In der Kinderwoche zählt jedes Lächeln. Danke, dass du ein Waisenkind glücklich machst!',
    'sonnenwende'   => 'Spring über das Feuer und bring die Flamme heim – frohe Sonnenwende!',
    'piratentag'    => 'Arrr! Heute ist jeder ein Pirat. Kapitän DeMeza lässt grüßen.',
    'braufest'      => 'Prost! Zum Braufest geht eine Runde auf Silberwacht.',
    'pilgerfreuden' => 'Zum Pilgerfreudenfest ist der Tisch reich gedeckt. Lass es dir schmecken!',
    'erntedank'     => 'Zum Erntedankfest danken wir den Helden, die Azeroth beschützen – also auch dir.',
];

add_filter('mycred_all_references', function ($refs) {
    return $refs + ['sw_fa_rad' => 'Glücksrad (Dunkelmond-Jahrmarkt)', 'sw_fa_advent' => 'Adventskalender',
        'sw_fa_ei' => 'Nobelgarten-Ei gefunden', 'sw_fa_eier' => 'Alle Nobelgarten-Eier gefunden',
        'sw_fa_suess' => 'Süßes oder Saures', 'sw_fa_gruss' => 'Festtags-Gruß'];
});

function sw_fa_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
}

/** Fest, das auf dem Spielserver wirklich läuft (nicht die Vorschau). */
function sw_fa_real_fest(): ?array {
    return function_exists('sw_ev_state') ? (sw_ev_state()['fest'] ?? null) : null;
}

/** Fest, das dieser Besucher sieht: Admins/Vorschau auch ?fest=…, alle anderen nur das echte. */
function sw_fa_shown_fest(): ?array {
    if (!function_exists('sw_ev_fest')) return null;
    return sw_sw_previewer() ? sw_ev_fest() : sw_fa_real_fest();
}

/** Heutiges Adventstürchen (1–24) oder 0. */
function sw_fa_advent_tag(): int {
    $d = sw_fa_now();
    return ((int) $d->format('n') === 12 && (int) $d->format('j') <= 24) ? (int) $d->format('j') : 0;
}

/** Welche Aktion gehört zu einem Fest? */
function sw_fa_aktion_of(string $slug): string {
    return ['dunkelmond' => 'rad', 'nobelgarten' => 'eier', 'schlotternaechte' => 'sos', 'winterhauch' => 'advent'][$slug] ?? 'gruss';
}

function sw_fa_aktion_name(string $a): string {
    return ['rad' => 'Glücksrad', 'eier' => 'Eiersuche', 'sos' => 'Süßes oder Saures', 'advent' => 'Adventskalender', 'gruss' => 'Festtags-Gruß'][$a] ?? $a;
}

/** Ein Fest pro Jahr: 'to' des laufenden Festes gibt das Jahr vor (Winterhauch geht über Neujahr). */
function sw_fa_fest_jahr(?array $f): int {
    $to = (int) ($f['to'] ?? 0);
    return $to > 0 ? (int) wp_date('Y', $to - DAY_IN_SECONDS) : (int) sw_fa_now()->modify('-20 days')->format('Y');
}

function sw_fa_rad_wurf(): int {
    $r = random_int(1, array_sum(SW_FA_RAD));
    foreach (SW_FA_RAD as $v => $w) {
        if (($r -= $w) <= 0) return $v;
    }
    return 0;
}

/**
 * Führt eine Aktion aus. Gibt ['ok'=>bool, 'text'=>…, 'probe'=>bool, …] zurück.
 * $dry = Trockenlauf: würfeln und antworten, aber nichts speichern und nichts buchen (für Tests).
 */
function sw_fa_do(int $uid, string $aktion, string $fest, int $tag = 0, int $ei = 0, bool $dry = false): array {
    if ($uid <= 0) return ['ok' => false, 'text' => 'Bitte melde dich zuerst an.'];
    $real = sw_fa_real_fest();
    $realSlug = $real['slug'] ?? '';
    $now = sw_fa_now();
    $ymd = (int) $now->format('Ymd');
    $prev = sw_sw_previewer();

    // Darf diese Aktion gerade echt laufen – oder nur als Probe (Vorschau eines Admins)?
    if ($aktion === 'advent') {
        $heute = sw_fa_advent_tag();
        if ($tag < 1 || $tag > 24) return ['ok' => false, 'text' => 'Dieses Türchen gibt es nicht.'];
        $probe = !($heute > 0 && $tag === $heute);
        if ($probe && !$prev) {
            return ['ok' => false, 'text' => $heute && $tag < $heute ? 'Dieses Türchen ist schon vorbei.' : 'Dieses Türchen ist noch zu – nur das heutige lässt sich öffnen.'];
        }
    } else {
        $need = ['rad' => 'dunkelmond', 'ei' => 'nobelgarten', 'sos' => 'schlotternaechte'][$aktion] ?? '';
        if ($aktion === 'gruss') {
            if (!isset(SW_FESTE[$fest]) || in_array(sw_fa_aktion_of($fest), ['rad', 'eier', 'sos'], true)) return ['ok' => false, 'text' => 'Für dieses Fest gibt es keinen Gruß.'];
            $need = $fest;
        }
        if ($need === '') return ['ok' => false, 'text' => 'Unbekannte Aktion.'];
        $probe = $need !== $realSlug;
        if ($probe && !($prev && $fest === $need)) {
            return ['ok' => false, 'text' => 'Diese Aktion gibt es nur während des Festes ' . (SW_FESTE[$need]['name'] ?? '') . '.'];
        }
    }
    $probe = $probe || $dry;
    $hint = $probe ? ' (Probelauf – nichts gebucht)' : '';
    $store = function (string $key, $val) use ($uid, $probe) {
        return $probe ? true : add_user_meta($uid, $key, $val, true);
    };
    $give = function (string $ref, int $amount, string $entry, int $refId) use ($uid, $probe) {
        if ($probe || $amount <= 0) return true;
        return function_exists('sw_ruhm_give') ? sw_ruhm_give($ref, $uid, $amount, $entry, $refId) : false;
    };

    switch ($aktion) {
        case 'rad':
            $key = 'sw_fa_rad_' . $ymd;
            $had = get_user_meta($uid, $key, true);
            if ($had !== '' && !$probe) return ['ok' => false, 'done' => true, 'wert' => (int) $had, 'feld' => array_search((int) $had, SW_FA_RAD_FELDER, true),
                'text' => 'Du hast heute schon gedreht (' . ((int) $had ? '+' . (int) $had . ' Ruhm' : 'Niete') . '). Morgen wieder!'];
            $wert = sw_fa_rad_wurf();
            if (!$store($key, $wert)) return ['ok' => false, 'done' => true, 'text' => 'Du hast heute schon gedreht. Morgen wieder!'];
            $give('sw_fa_rad', $wert, 'Glücksrad auf dem Dunkelmond-Jahrmarkt', $ymd);
            return ['ok' => true, 'probe' => $probe, 'wert' => $wert, 'feld' => array_search($wert, SW_FA_RAD_FELDER, true),
                'text' => ($wert ? "Glückwunsch! +$wert Ruhm." : 'Niete! Silas Dunkelmond grinst. Morgen hast du mehr Glück.') . $hint];

        case 'advent':
            $year = (int) $now->format('Y');
            $key = 'sw_fa_adv_' . $year . sprintf('%02d', $tag);
            $had = get_user_meta($uid, $key, true);
            if ($had !== '' && !$probe) return ['ok' => false, 'done' => true, 'wert' => (int) $had, 'text' => 'Dieses Türchen hast du schon geöffnet.'];
            $wert = $tag === 24 ? SW_FA_PUNKTE['advent24'] : random_int(SW_FA_PUNKTE['advent'][0], SW_FA_PUNKTE['advent'][1]);
            if (!$store($key, $wert)) return ['ok' => false, 'done' => true, 'text' => 'Dieses Türchen hast du schon geöffnet.'];
            $give('sw_fa_advent', $wert, sprintf('Adventskalender: Türchen %d', $tag), $year * 10000 + 1200 + $tag);
            return ['ok' => true, 'probe' => $probe, 'wert' => $wert, 'text' => sprintf('Türchen %d: +%d Ruhm!', $tag, $wert) . ($tag === 24 ? ' Frohe Weihnachten!' : '') . $hint];

        case 'ei':
            if (!isset(SW_FA_EIER[$ei])) return ['ok' => false, 'text' => 'Dieses Ei gibt es nicht.'];
            $year = sw_fa_fest_jahr($probe ? null : $real);
            $key = 'sw_fa_ei_' . $year . '_' . $ei;
            if (get_user_meta($uid, $key, true) !== '' && !$probe) return ['ok' => false, 'done' => true, 'text' => 'Dieses Ei hast du schon gefunden.'];
            if (!$store($key, time())) return ['ok' => false, 'done' => true, 'text' => 'Dieses Ei hast du schon gefunden.'];
            $give('sw_fa_ei', SW_FA_PUNKTE['ei'], sprintf('Nobelgarten-Ei Nr. %d gefunden', $ei), $year * 100 + $ei);
            $count = $probe ? 1 : count(sw_fa_eier_found($uid, $year));
            $text = sprintf('Ei gefunden! +%d Ruhm. Du hast %d von %d.', SW_FA_PUNKTE['ei'], $count, count(SW_FA_EIER));
            if ($count >= count(SW_FA_EIER)) {
                $give('sw_fa_eier', SW_FA_PUNKTE['eier'], 'Alle Nobelgarten-Eier gefunden', $year);
                $text = sprintf('Das letzte Ei! Du hast alle %d gefunden: +%d Ruhm extra.', count(SW_FA_EIER), SW_FA_PUNKTE['eier']);
            }
            return ['ok' => true, 'probe' => $probe, 'wert' => SW_FA_PUNKTE['ei'], 'count' => $count, 'text' => $text . $hint];

        case 'sos':
            $key = 'sw_fa_sos_' . $ymd;
            $had = get_user_meta($uid, $key, true);
            if ($had !== '' && !$probe) return ['ok' => false, 'done' => true, 'text' => 'Du hast heute schon geklopft. Morgen öffnet sich die Tür wieder.'];
            $suess = random_int(1, 100) <= 100 - SW_FA_PUNKTE['saures'];
            $wert = $suess ? random_int(SW_FA_PUNKTE['suess'][0], SW_FA_PUNKTE['suess'][1]) : 0;
            if (!$store($key, $suess ? 'suess:' . $wert : 'saures')) return ['ok' => false, 'done' => true, 'text' => 'Du hast heute schon geklopft.'];
            if ($suess) {
                $give('sw_fa_suess', $wert, 'Süßes oder Saures: Süßes!', $ymd);
                return ['ok' => true, 'probe' => $probe, 'art' => 'suess', 'wert' => $wert, 'text' => "Süßes! Du bekommst eine Handvoll Bonbons: +$wert Ruhm." . $hint];
            }
            $until = time() + HOUR_IN_SECONDS;
            if (!$dry && !headers_sent()) setcookie('sw_fa_saures', (string) $until, $until, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), false);
            return ['ok' => true, 'probe' => $probe, 'art' => 'saures', 'wert' => 0, 'until' => $until,
                'text' => 'Saures! Ein Geist aus dem Kürbis kichert – eine Stunde lang sieht die Website für dich grünlich aus.' . $hint];

        case 'gruss':
            $idx = (int) array_search($fest, array_keys(SW_FESTE), true);
            $refId = sw_fa_fest_jahr($probe ? null : $real) * 100 + $idx;
            $key = 'sw_fa_gruss_' . $refId;
            if (get_user_meta($uid, $key, true) !== '' && !$probe) return ['ok' => false, 'done' => true, 'text' => 'Deinen Festtags-Gruß hast du schon abgeholt.'];
            if (!$store($key, time())) return ['ok' => false, 'done' => true, 'text' => 'Deinen Festtags-Gruß hast du schon abgeholt.'];
            $give('sw_fa_gruss', SW_FA_PUNKTE['gruss'], 'Festtags-Gruß: ' . SW_FESTE[$fest]['name'], $refId);
            return ['ok' => true, 'probe' => $probe, 'wert' => SW_FA_PUNKTE['gruss'],
                'text' => (SW_FA_GRUSS[$fest] ?? 'Frohes Fest!') . ' +' . SW_FA_PUNKTE['gruss'] . ' Ruhm.' . $hint];
    }
    return ['ok' => false, 'text' => 'Unbekannte Aktion.'];
}

function sw_fa_eier_found(int $uid, int $year): array {
    $out = [];
    foreach (array_keys(SW_FA_EIER) as $n) {
        if (get_user_meta($uid, 'sw_fa_ei_' . $year . '_' . $n, true) !== '') $out[] = $n;
    }
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('sw-fa/v1', '/aktion', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function (WP_REST_Request $r) {
        if (!sw_sw_on('festaktionen')) return new WP_Error('sw_fa_off', 'Diese Aktion gibt es noch nicht.', ['status' => 404]);
        if (!is_user_logged_in()) return new WP_REST_Response(['ok' => false, 'text' => 'Bitte melde dich zuerst an.'], 401);
        $res = sw_fa_do(get_current_user_id(), sanitize_key((string) $r->get_param('aktion')), sanitize_key((string) $r->get_param('fest')),
            (int) $r->get_param('tag'), (int) $r->get_param('ei'));
        $resp = new WP_REST_Response($res, 200);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }]);
});

// ---------------------------------------------------------------- Assets
function sw_fa_enqueue(): void {
    wp_enqueue_style('sw-mitmachen', sw_sw_asset('mitmachen.css'), [], null);
    wp_enqueue_script('sw-mitmachen', sw_sw_asset('mitmachen.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
    wp_localize_script('sw-mitmachen', 'SW_FA', ['rest' => rest_url('sw-fa/v1/aktion'), 'nonce' => wp_create_nonce('wp_rest')]);
}
add_action('wp_enqueue_scripts', function () {
    if (!sw_sw_on('festaktionen')) return;
    if (is_page('festaktion') || (is_user_logged_in() && sw_fa_ei_here() > 0)) sw_fa_enqueue();
});

// ---------------------------------------------------------------- Saures: 1 h grünstichig
function sw_fa_saures_left(): int {
    $u = (int) ($_COOKIE['sw_fa_saures'] ?? 0);
    return $u > time() && $u < time() + 2 * HOUR_IN_SECONDS ? $u - time() : 0;
}
add_filter('body_class', function ($c) {
    if (sw_fa_saures_left() && sw_sw_on('festaktionen')) $c[] = 'sw-fa-saures';
    return $c;
});
add_action('wp_head', function () {
    if (!sw_fa_saures_left() || !sw_sw_on('festaktionen')) return;
    echo '<style id="sw-fa-saures">body.sw-fa-saures::after{content:"";position:fixed;inset:0;background:#3fbf3f;mix-blend-mode:color;opacity:.32;pointer-events:none;z-index:2147483000}</style>';
});

// ---------------------------------------------------------------- Eiersuche: ein Ei pro Seite
/** Ei-Nummer, die auf der aktuellen Seite versteckt ist (0 = keins, oder Fest läuft nicht). */
function sw_fa_ei_here(): int {
    static $n = null;
    if ($n !== null) return $n;
    $f = sw_fa_shown_fest();
    if (!$f || $f['slug'] !== 'nobelgarten' || is_admin()) return $n = 0;
    foreach (SW_FA_EIER as $nr => $slug) {
        if ($slug === '' ? is_front_page() : is_page($slug)) return $n = $nr;
    }
    return $n = 0;
}
add_action('wp_footer', function () {
    if (!is_user_logged_in() || !sw_sw_on('festaktionen')) return;
    $nr = sw_fa_ei_here();
    if (!$nr) return;
    $uid = get_current_user_id();
    $real = sw_fa_real_fest();
    $probe = ($real['slug'] ?? '') !== 'nobelgarten';
    if (!$probe && get_user_meta($uid, 'sw_fa_ei_' . sw_fa_fest_jahr($real) . '_' . $nr, true) !== '') return;
    // Position: je Nutzer, Tag und Ei anders, aber beim Neuladen gleich
    $h = crc32($uid . '|' . sw_fa_now()->format('Ymd') . '|' . $nr);
    $x = 4 + ($h % 88);
    $y = 12 + (intdiv($h, 97) % 80);
    echo '<button type="button" class="sw-fa-ei" data-ei="' . $nr . '" data-fest="nobelgarten" data-x="' . $x . '" data-y="' . $y . '" '
        . 'aria-label="Ein verstecktes Nobelgarten-Ei" title="Ein Ei!">🥚</button>';
});

// ---------------------------------------------------------------- Seite
function sw_fa_wheel_svg(): string {
    $colors = ['#2A231B', '#8F1D14', '#E2B04A', '#5a3e1b', '#8F1D14', '#E2B04A'];
    $text = ['#CDBFA4', '#F1E6CF', '#14110E', '#F1E6CF', '#F1E6CF', '#14110E'];
    $s = '<svg class="sw-fa-wheel" viewBox="-100 -100 200 200" aria-hidden="true">';
    $n = count(SW_FA_RAD_FELDER);
    foreach (SW_FA_RAD_FELDER as $i => $v) {
        $a0 = deg2rad($i * 360 / $n);
        $a1 = deg2rad(($i + 1) * 360 / $n);
        $s .= sprintf('<path d="M0 0 L%.2f %.2f A96 96 0 0 1 %.2f %.2f Z" fill="%s" stroke="#14110E" stroke-width="1.5"/>',
            sin($a0) * 96, -cos($a0) * 96, sin($a1) * 96, -cos($a1) * 96, $colors[$i]);
        $s .= sprintf('<text transform="rotate(%d) translate(0 -60)" text-anchor="middle" dominant-baseline="middle" fill="%s">%s</text>',
            ($i + .5) * 360 / $n, $text[$i], $v ? $v : 'Niete');
    }
    return $s . '<circle r="96" fill="none" stroke="#E2B04A" stroke-width="3"/><circle r="14" fill="#14110E" stroke="#E2B04A" stroke-width="3"/></svg>';
}

function sw_fa_block(string $aktion, ?array $fest, bool $probe, int $uid): string {
    $slug = $fest['slug'] ?? 'winterhauch';
    $now = sw_fa_now();
    $ymd = $now->format('Ymd');
    $head = function (string $title, string $text) use ($fest, $probe) {
        return '<p class="sw-kicker">' . esc_html(($fest['icon'] ?? '🎄') . ' ' . ($fest['name'] ?? 'Advent')) . '</p><h2>' . esc_html($title) . '</h2><p>' . $text . '</p>'
            . ($probe ? '<p class="sw-fa-probe">Fest-Vorschau: Alles ist ein Probelauf, es wird nichts gebucht.</p>' : '');
    };
    $login = $uid ? '' : '<p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink())) . '">Melde dich an</a>, um mitzumachen.</p>';
    $h = '<section class="sw-mm sw-fa sw-fa-' . $aktion . '" data-fest="' . esc_attr($slug) . '">';
    switch ($aktion) {
        case 'rad':
            $had = $uid && !$probe ? get_user_meta($uid, 'sw_fa_rad_' . $ymd, true) : '';
            $rot = '';
            if ($had !== '') {
                $i = (int) array_search((int) $had, SW_FA_RAD_FELDER, true);
                $rot = ' style="transform:rotate(' . (360 - ($i * 60 + 30)) . 'deg)"';
            }
            $h .= $head('Glücksrad', 'Einmal am Tag darfst du am Rad von Silas Dunkelmond drehen. Zu gewinnen: bis zu <strong>50 Ruhm</strong>.');
            $h .= '<div class="sw-fa-wheelbox"><span class="sw-fa-pointer" aria-hidden="true">▼</span><div class="sw-fa-spin"' . $rot . '>' . sw_fa_wheel_svg() . '</div></div>';
            $h .= $login ?: ($had !== '' ? '<p class="sw-fa-msg">Heute schon gedreht: ' . ((int) $had ? '+' . (int) $had . ' Ruhm' : 'Niete') . '. Morgen wieder!</p>'
                : '<p><button type="button" class="sw-fa-btn" data-fa="rad">Rad drehen</button></p><p class="sw-fa-msg" role="status" aria-live="polite"></p>');
            $h .= '<p class="sw-muted">Gewinne: Niete, 5, 10, 15, 25 oder 50 Ruhm. Die kleinen Beträge kommen öfter.</p>';
            break;

        case 'advent':
            $heute = sw_fa_advent_tag();
            $open = $heute ?: ($probe ? max(1, min(24, (int) $now->format('j'))) : 0);
            $h .= $head('Adventskalender', 'Vom 1. bis 24. Dezember öffnet sich jeden Tag ein Türchen – aber nur am richtigen Tag. Darin: 5 bis 25 Ruhm, am 24. sogar <strong>100</strong>.');
            $h .= $login . '<div class="sw-fa-advent">';
            $order = range(1, 24);
            mt_srand(1224);
            shuffle($order);
            mt_srand();
            foreach ($order as $d) {
                $had = $uid && !$probe ? get_user_meta($uid, 'sw_fa_adv_' . $now->format('Y') . sprintf('%02d', $d), true) : '';
                if ($had !== '') {
                    $h .= '<span class="sw-fa-door is-open"><b>' . $d . '</b><em>+' . (int) $had . '</em></span>';
                } elseif ($uid && $d === $open) {
                    $h .= '<button type="button" class="sw-fa-door is-today" data-fa="advent" data-tag="' . $d . '"><b>' . $d . '</b><em>heute</em></button>';
                } else {
                    $h .= '<span class="sw-fa-door' . ($heute && $d < $heute ? ' is-past' : '') . '"><b>' . $d . '</b></span>';
                }
            }
            $h .= '</div><p class="sw-fa-msg" role="status" aria-live="polite"></p>';
            break;

        case 'eier':
            $year = sw_fa_fest_jahr($probe ? null : $fest);
            $found = $uid && !$probe ? sw_fa_eier_found($uid, $year) : [];
            $h .= $head('Eiersuche', 'Der Nobelgarten-Hase hat <strong>10 Eier</strong> auf dieser Website versteckt – auf jeder der unten genannten Seiten eins. '
                . 'Halte die Augen offen und klick drauf: je Ei <strong>5 Ruhm</strong>, für alle zehn <strong>100 Ruhm</strong> obendrauf.');
            $h .= $login . '<ol class="sw-fa-eier">';
            foreach (SW_FA_EIER as $nr => $pslug) {
                $got = in_array($nr, $found, true);
                $url = home_url($pslug === '' ? '/' : '/' . $pslug . '/');
                if ($probe) $url = add_query_arg('fest', 'nobelgarten', $url);
                $h .= '<li class="' . ($got ? 'is-found' : '') . '"><span aria-hidden="true">' . ($got ? '🥚' : '❔') . '</span> '
                    . ($got ? 'Gefunden: ' . esc_html(SW_FA_SEITEN[$pslug]) : 'Versteckt auf: <a href="' . esc_url($url) . '">' . esc_html(SW_FA_SEITEN[$pslug]) . '</a>') . '</li>';
            }
            $h .= '</ol><p class="sw-muted">' . count($found) . ' von ' . count(SW_FA_EIER) . ' gefunden. Die Eier verstecken sich jeden Tag woanders – manchmal musst du ein Stück scrollen.</p>';
            break;

        case 'sos':
            $had = $uid && !$probe ? (string) get_user_meta($uid, 'sw_fa_sos_' . $ymd, true) : '';
            $h .= $head('Süßes oder Saures', 'Einmal am Tag darfst du an die Tür des Gasthauses klopfen. Meistens gibt es <strong>5 bis 20 Ruhm</strong> – '
                . 'aber manchmal spielt dir ein Geist einen harmlosen Streich.');
            $h .= '<div class="sw-fa-door-big" aria-hidden="true">🚪🎃</div>';
            if ($login) {
                $h .= $login;
            } elseif ($had !== '') {
                $h .= '<p class="sw-fa-msg">' . (strpos($had, 'suess:') === 0 ? 'Heute gab es Süßes: +' . (int) substr($had, 6) . ' Ruhm.' : 'Heute gab es Saures!') . ' Morgen wieder.</p>';
            } else {
                $h .= '<p><button type="button" class="sw-fa-btn" data-fa="sos">Klopf, klopf!</button></p><p class="sw-fa-msg" role="status" aria-live="polite"></p>';
            }
            break;

        default: // gruss
            $refId = sw_fa_fest_jahr($probe ? null : $fest) * 100 + (int) array_search($slug, array_keys(SW_FESTE), true);
            $had = $uid && !$probe ? get_user_meta($uid, 'sw_fa_gruss_' . $refId, true) : '';
            $h .= $head('Festtags-Gruß', 'Zum ' . esc_html($fest['name'] ?? 'Fest') . ' gibt es einmal einen Gruß von Silberwacht – mit <strong>10 Ruhm</strong> darin.');
            $h .= $login ?: ($had !== '' ? '<p class="sw-fa-msg">Deinen Gruß hast du schon abgeholt. ' . esc_html(SW_FA_GRUSS[$slug] ?? '') . '</p>'
                : '<p><button type="button" class="sw-fa-btn" data-fa="gruss">Gruß abholen</button></p><p class="sw-fa-msg" role="status" aria-live="polite"></p>');
    }
    return $h . '</section>';
}

/** Kommende Feste mit Startzeit (aus den Spielereignissen, 1 h zwischengespeichert). */
function sw_fa_next_feste(): array {
    $c = get_transient('sw_fa_next');
    if (is_array($c)) return $c;
    $out = [];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        $rows = sw_lm_rows($db, "SELECT holiday, description, start, occurence, length FROM {$n['char']}.sw_livemap_gameevents WHERE holiday <> 0");
        mysqli_close($db);
        $now = time();
        foreach (SW_FESTE as $slug => $f) {
            foreach ($rows as $r) {
                if (!in_array((int) $r['holiday'], $f['holidays'], true) || stripos($r['description'], 'Building') !== false) continue;
                $occ = (int) $r['occurence'] * 60;
                $start = (int) $r['start'];
                if ($occ <= 0) continue;
                $next = $start > $now ? $start : $start + (intdiv($now - $start, $occ) + 1) * $occ;
                if (!isset($out[$slug]) || $next < $out[$slug]) $out[$slug] = $next;
            }
        }
        asort($out);
    }
    set_transient('sw_fa_next', $out, HOUR_IN_SECONDS);
    return $out;
}

add_shortcode('sw_festaktion', function () {
    if (!sw_sw_on('festaktionen')) return '';
    $uid = get_current_user_id();
    $fest = sw_fa_shown_fest();
    $real = sw_fa_real_fest();
    $blocks = [];
    if ($fest) {
        $a = sw_fa_aktion_of($fest['slug']);
        $probe = ($real['slug'] ?? '') !== $fest['slug'];
        if ($a === 'advent' && !sw_fa_advent_tag() && !$probe) $a = 'gruss'; // Winterhauch nach dem 24.: Gruß
        $blocks[] = sw_fa_block($a, $fest, $a === 'advent' ? (!sw_fa_advent_tag()) : $probe, $uid);
        if ($a !== 'advent' && sw_fa_advent_tag()) $blocks[] = sw_fa_block('advent', null, false, $uid);
    } elseif (sw_fa_advent_tag()) {
        $blocks[] = sw_fa_block('advent', null, false, $uid);
    }
    $h = implode('', $blocks);
    if (!$blocks) {
        $h .= '<p class="sw-lead">Gerade läuft kein Fest. Sobald eines beginnt, gibt es hier etwas zu gewinnen.</p>';
    }
    // Übersicht: was als Nächstes kommt
    $next = sw_fa_next_feste();
    $y = (int) sw_fa_now()->format('Y');
    $adv = (new DateTimeImmutable(($y + (sw_fa_now()->format('md') > '1224' ? 1 : 0)) . '-12-01 00:00', new DateTimeZone('Europe/Berlin')))->getTimestamp();
    if (!sw_fa_advent_tag()) $next['_advent'] = $adv;
    asort($next);
    $h .= '<h2>Nächste Aktionen</h2><ul class="sw-fa-next">';
    $i = 0;
    foreach ($next as $slug => $ts) {
        if (($fest['slug'] ?? '') === $slug && $ts - time() > 300 * DAY_IN_SECONDS) continue;
        if (++$i > 6) break;
        if ($slug === '_advent') {
            $h .= '<li><span aria-hidden="true">🎄</span> <strong>Adventskalender</strong> ab ' . esc_html(wp_date('j. F', $ts)) . ' · jeden Tag ein Türchen</li>';
            continue;
        }
        $a = sw_fa_aktion_of($slug);
        $what = ['rad' => 'Glücksrad (täglich bis 50 Ruhm)', 'eier' => 'Eiersuche (bis 150 Ruhm)', 'sos' => 'Süßes oder Saures (täglich)', 'gruss' => 'Festtags-Gruß (10 Ruhm)',
            'advent' => 'bis zum 24. der Adventskalender, danach ein Festtags-Gruß (10 Ruhm)'][$a];
        $h .= '<li><span aria-hidden="true">' . SW_FESTE[$slug]['icon'] . '</span> <strong>' . esc_html(SW_FESTE[$slug]['name']) . '</strong> ab '
            . esc_html(wp_date('D, j. F', $ts)) . ' · ' . esc_html($what) . '</li>';
    }
    $h .= '</ul>';
    if (sw_sw_previewer()) {
        $h .= '<p class="sw-muted">Vorschau für Admins: ';
        foreach (['dunkelmond', 'winterhauch', 'nobelgarten', 'schlotternaechte', 'braufest'] as $s) {
            $h .= '<a href="' . esc_url(add_query_arg('fest', $s, get_permalink())) . '">' . esc_html(SW_FESTE[$s]['name']) . '</a> · ';
        }
        $h .= '<a href="' . esc_url(add_query_arg('fest', 'aus', get_permalink())) . '">kein Fest</a></p>';
    }
    return '<div class="sw-mm-wrap">' . $h . '</div>';
});
