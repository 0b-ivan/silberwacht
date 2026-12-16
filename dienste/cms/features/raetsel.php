<?php
/*
 * Silberwacht – Rätsel der Woche: Seite /raetsel/ ([sw_raetsel]).
 * Pro Kalenderwoche (Europe/Berlin, ISO-Woche) 5 Multiple-Choice-Fragen zu WoW-Lore und Spielwissen (3.3.5).
 * Fragenpool: raetsel.json im selben Ordner (einmalig per KI erzeugt und von Hand geprüft) – die Datei muss mit nach mu-plugins/sw-features/.
 * Auswahl deterministisch: Woche n seit dem 5. 1. 2026 bekommt die Fragen n*5 … n*5+4 (zyklisch).
 * Abgabe 1× pro Woche (Nutzer-Meta sw_rt_<JahrWoche>), je richtige Antwort 5 Ruhm (myCred sw_raetsel, ref_id = JahrWoche).
 * Die Auflösung der Vorwoche steht auf der Seite.
 */
defined('ABSPATH') || exit;

const SW_RT_PRO_FRAGE = 5;
const SW_RT_ANZAHL = 5;

add_filter('mycred_all_references', function ($refs) {
    return $refs + ['sw_raetsel' => 'Rätsel der Woche'];
});

function sw_rt_pool(): array {
    static $pool = null;
    if ($pool !== null) return $pool;
    $f = __DIR__ . '/raetsel.json';
    $j = is_readable($f) ? json_decode((string) file_get_contents($f), true) : null;
    $pool = [];
    foreach ((array) $j as $q) {
        if (!empty($q['q']) && is_array($q['a'] ?? null) && count($q['a']) >= 2 && isset($q['a'][(int) ($q['c'] ?? -1)])) $pool[] = $q;
    }
    return $pool;
}

/** Woche: ['key' => 202645, 'kw' => 45, 'jahr' => 2026, 'n' => Wochennummer seit Start, 'von' => Montag, 'bis' => Sonntag] */
function sw_rt_week(int $offset = 0): array {
    $tz = new DateTimeZone('Europe/Berlin');
    $d = (new DateTimeImmutable('now', $tz))->modify(($offset >= 0 ? '+' : '') . ($offset * 7) . ' days');
    $mon = $d->modify('monday this week')->setTime(0, 0);
    $base = new DateTimeImmutable('2026-01-05 00:00', $tz);
    return ['key' => (int) ($d->format('o') . $d->format('W')), 'kw' => (int) $d->format('W'), 'jahr' => (int) $d->format('o'),
        'n' => (int) floor(($mon->getTimestamp() - $base->getTimestamp() + 3600 * 3) / (7 * 86400)), 'von' => $mon, 'bis' => $mon->modify('+6 days')];
}

/** Die 5 Fragen einer Woche (mit Index im Pool). */
function sw_rt_fragen(array $w): array {
    $pool = sw_rt_pool();
    $n = count($pool);
    if (!$n) return [];
    $out = [];
    for ($i = 0; $i < min(SW_RT_ANZAHL, $n); $i++) {
        $idx = ((($w['n'] * SW_RT_ANZAHL + $i) % $n) + $n) % $n;
        $out[] = $pool[$idx] + ['idx' => $idx];
    }
    return $out;
}

function sw_rt_meta_key(array $w): string {
    return 'sw_rt_' . $w['key'];
}

function sw_rt_entry(int $uid, array $w): ?array {
    $v = get_user_meta($uid, sw_rt_meta_key($w), true);
    $j = $v !== '' ? json_decode((string) $v, true) : null;
    return is_array($j) ? $j : null;
}

/**
 * Antworten abgeben. $answers: [Frage-Nr => Antwort-Index]. $dry = nur auswerten, nichts speichern/buchen.
 */
function sw_rt_submit(int $uid, array $answers, bool $dry = false): array {
    if ($uid <= 0) return ['ok' => false, 'text' => 'Bitte melde dich zuerst an.'];
    $w = sw_rt_week();
    $fragen = sw_rt_fragen($w);
    if (!$fragen) return ['ok' => false, 'text' => 'Diese Woche gibt es kein Rätsel.'];
    if (!$dry && sw_rt_entry($uid, $w)) return ['ok' => false, 'text' => 'Du hast das Rätsel dieser Woche schon gelöst.'];
    $given = [];
    $right = 0;
    foreach ($fragen as $i => $q) {
        $a = isset($answers[$i]) && $answers[$i] !== '' ? (int) $answers[$i] : -1;
        if ($a < 0 || $a >= count($q['a'])) return ['ok' => false, 'text' => 'Bitte beantworte alle ' . count($fragen) . ' Fragen.'];
        $given[] = $a;
        if ($a === (int) $q['c']) $right++;
    }
    $pts = $right * SW_RT_PRO_FRAGE;
    $text = sprintf('Abgegeben! %d von %d richtig%s. Die Auflösung gibt es ab Montag.', $right, count($fragen), $pts ? " – +$pts Ruhm" : '');
    if ($dry) return ['ok' => true, 'dry' => true, 'richtig' => $right, 'ruhm' => $pts, 'text' => 'Trockenlauf: ' . $text];
    if (!add_user_meta($uid, sw_rt_meta_key($w), wp_json_encode(['a' => $given, 'r' => $right, 't' => time()]), true)) {
        return ['ok' => false, 'text' => 'Du hast das Rätsel dieser Woche schon gelöst.'];
    }
    if ($pts > 0 && function_exists('sw_ruhm_give')) {
        sw_ruhm_give('sw_raetsel', $uid, $pts, sprintf('Rätsel der Woche (KW %d): %d von %d richtig', $w['kw'], $right, count($fragen)), $w['key']);
    }
    return ['ok' => true, 'richtig' => $right, 'ruhm' => $pts, 'text' => $text];
}

/** Teilnehmer und Schnitt einer Woche (1 h zwischengespeichert). */
function sw_rt_stats(array $w): array {
    $k = 'sw_rt_stats_' . $w['key'];
    $c = get_transient($k);
    if (is_array($c)) return $c;
    global $wpdb;
    $rows = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", sw_rt_meta_key($w)));
    $n = 0; $sum = 0; $per = [];
    foreach ($rows as $v) {
        $j = json_decode((string) $v, true);
        if (!is_array($j)) continue;
        $n++;
        $sum += (int) ($j['r'] ?? 0);
        foreach ((array) ($j['a'] ?? []) as $i => $a) $per[$i][] = (int) $a;
    }
    $out = ['n' => $n, 'schnitt' => $n ? $sum / $n : 0, 'per' => $per];
    set_transient($k, $out, HOUR_IN_SECONDS);
    return $out;
}

// ---------------------------------------------------------------- Formular (POST → Weiterleitung)
add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['sw_rt_week']) || !is_page('raetsel')) return;
    if (!sw_sw_on('raetsel') || !is_user_logged_in()) return;
    $uid = get_current_user_id();
    if (!wp_verify_nonce((string) ($_POST['_sw_rt'] ?? ''), 'sw_rt_submit')) {
        $res = ['ok' => false, 'text' => 'Die Seite war zu lange offen. Bitte versuch es noch einmal.'];
    } elseif ((int) $_POST['sw_rt_week'] !== sw_rt_week()['key']) {
        $res = ['ok' => false, 'text' => 'Inzwischen hat eine neue Woche begonnen – hier ist das neue Rätsel.'];
    } else {
        $res = sw_rt_submit($uid, array_map('strval', (array) wp_unslash($_POST['sw_rt'] ?? [])));
        if ($res['ok']) delete_transient('sw_rt_stats_' . sw_rt_week()['key']);
    }
    set_transient('sw_rt_msg_' . $uid, $res, 120);
    wp_safe_redirect(get_permalink(), 303);
    exit;
}, 5);

add_action('wp_enqueue_scripts', function () {
    if (is_page('raetsel') && sw_sw_on('raetsel')) wp_enqueue_style('sw-mitmachen', sw_sw_asset('mitmachen.css'), [], null);
});

// ---------------------------------------------------------------- Seite
add_shortcode('sw_raetsel', function () {
    if (!sw_sw_on('raetsel')) return '';
    $uid = get_current_user_id();
    $w = sw_rt_week();
    $fragen = sw_rt_fragen($w);
    if (!$fragen) return sw_rt_notice('Der Fragenpool fehlt noch (raetsel.json).');
    $h = '<div class="sw-mm-wrap sw-rt"><p class="sw-lead">Jede Woche fünf Fragen über Azeroth – von der Geschichte bis zum Spielwissen. '
        . 'Für jede richtige Antwort gibt es <strong>' . SW_RT_PRO_FRAGE . ' Ruhm</strong>. Du hast einen Versuch pro Woche.</p>';
    $msg = $uid ? get_transient('sw_rt_msg_' . $uid) : null;
    if (is_array($msg)) {
        delete_transient('sw_rt_msg_' . $uid);
        $h .= '<p class="sw-notice ' . ($msg['ok'] ? 'sw-mm-ok' : 'sw-mm-err') . '">' . esc_html($msg['text']) . '</p>';
    }
    $h .= '<h2>Kalenderwoche ' . $w['kw'] . ' <span class="sw-muted">' . esc_html(wp_date('j. M', $w['von']->getTimestamp()) . ' – ' . wp_date('j. M', $w['bis']->getTimestamp())) . '</span></h2>';
    $mine = $uid ? sw_rt_entry($uid, $w) : null;
    if ($mine) {
        $h .= '<p class="sw-notice sw-mm-ok">Du hast diese Woche schon mitgemacht: <strong>' . (int) $mine['r'] . ' von ' . count($fragen) . '</strong> richtig'
            . ((int) $mine['r'] ? ' (+' . ((int) $mine['r'] * SW_RT_PRO_FRAGE) . ' Ruhm)' : '') . '. Die Auflösung steht ab Montag hier.</p><ol class="sw-rt-list">';
        foreach ($fragen as $i => $q) {
            $a = (int) ($mine['a'][$i] ?? -1);
            $h .= '<li><p class="sw-rt-q">' . esc_html($q['q']) . '</p><p class="sw-muted">Deine Antwort: ' . esc_html($q['a'][$a] ?? '–') . '</p></li>';
        }
        $h .= '</ol>';
    } else {
        $h .= '<form method="post" class="sw-rt-form">' . ($uid ? '<input type="hidden" name="_sw_rt" value="' . esc_attr(wp_create_nonce('sw_rt_submit')) . '">' : '')
            . '<input type="hidden" name="sw_rt_week" value="' . $w['key'] . '"><ol class="sw-rt-list">';
        foreach ($fragen as $i => $q) {
            $h .= '<li><p class="sw-rt-q" id="sw-rt-q' . $i . '">' . esc_html($q['q']) . '</p><div role="radiogroup" aria-labelledby="sw-rt-q' . $i . '">';
            foreach ($q['a'] as $j => $ans) {
                $h .= '<label class="sw-rt-a"><input type="radio" name="sw_rt[' . $i . ']" value="' . $j . '" required' . ($uid ? '' : ' disabled') . '> <span>' . esc_html($ans) . '</span></label>';
            }
            $h .= '</div></li>';
        }
        $h .= '</ol>' . ($uid ? '<p><button type="submit" class="sw-fa-btn">Antworten abgeben</button></p>'
            : '<p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink())) . '">Melde dich an</a>, um mitzuraten.</p>') . '</form>';
    }

    // Auflösung der Vorwoche
    $pw = sw_rt_week(-1);
    $pf = sw_rt_fragen($pw);
    if ($pf && $pw['n'] >= 0) {
        $st = sw_rt_stats($pw);
        $pm = $uid ? sw_rt_entry($uid, $pw) : null;
        $h .= '<h2>Auflösung der Vorwoche <span class="sw-muted">KW ' . $pw['kw'] . '</span></h2>';
        $h .= '<p class="sw-muted">' . ($st['n'] ? $st['n'] . ' ' . ($st['n'] === 1 ? 'Teilnehmer' : 'Teilnehmer') . ', im Schnitt '
            . number_format($st['schnitt'], 1, ',', '') . ' von ' . count($pf) . ' richtig.' : 'Letzte Woche hat noch niemand mitgemacht.')
            . ($pm ? ' Du hattest <strong>' . (int) $pm['r'] . '</strong> richtig.' : '') . '</p><ol class="sw-rt-list sw-rt-solved">';
        foreach ($pf as $i => $q) {
            $c = (int) $q['c'];
            $per = $st['per'][$i] ?? [];
            $pct = $per ? (int) round(100 * count(array_filter($per, fn($a) => $a === $c)) / count($per)) : null;
            $h .= '<li><p class="sw-rt-q">' . esc_html($q['q']) . '</p><ul class="sw-rt-answers">';
            foreach ($q['a'] as $j => $ans) {
                $cls = $j === $c ? 'is-right' : ($pm && (int) ($pm['a'][$i] ?? -1) === $j ? 'is-wrong' : '');
                $mark = $j === $c ? '✔ ' : ($cls === 'is-wrong' ? '✘ ' : '');
                $h .= '<li class="' . $cls . '">' . $mark . esc_html($ans) . ($pm && (int) ($pm['a'][$i] ?? -1) === $j ? ' <span class="sw-muted">(deine Antwort)</span>' : '') . '</li>';
            }
            $h .= '</ul>' . (!empty($q['e']) ? '<p class="sw-muted">' . esc_html($q['e']) . ($pct !== null ? ' · ' . $pct . ' % lagen richtig.' : '') . '</p>' : '') . '</li>';
        }
        $h .= '</ol>';
    }
    return $h . '</div>';
});

function sw_rt_notice(string $t): string {
    return function_exists('sw_p_notice') ? sw_p_notice(esc_html($t)) : '<p class="sw-notice">' . esc_html($t) . '</p>';
}
