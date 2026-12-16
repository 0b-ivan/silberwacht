<?php
/**
 * Schankraum-Gestaltung (SW-742): der Chat sieht aus wie die Website – Farben, Texturen, Rahmen je Zeitalter.
 *
 *   GET sw/v1/schankraum-stil[?sw_za=classic|tbc|wotlk]   text/css, öffentlich, 5 min im Browser
 *
 * Der Chat (Web-Patch 0011) lädt das Stylesheet am Ende von <body>, also nach dem App-CSS. Das Thema des Chats setzt seine
 * Farben als Variablen inline auf <body> (LoadTheme.tsx); `body { --var: … !important }` gewinnt dagegen. Grafiken kommen
 * aus dem Website-Thema (gleiche Herkunft, /wp-content/themes/sw/assets/…), Grundfarben wie theme-sw/style.css
 * (--sw-akzent-rgb usw.). Stabile Haken im Chat: .app_root, .main_bar, .channel_bar, .app_body, main und aus Patch 0011
 * .sw-knopfkarte (Einstellungs-Zeilen) und .sw-profilkopf (Profilkarte). Gestaltung ändern = nur diese Datei + CMS-Neustart.
 */
defined('ABSPATH') || exit;

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-stil', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            $za = function_exists('sw_zeitalter_slug') ? sw_zeitalter_slug() : 'classic';
            header('Content-Type: text/css; charset=utf-8');
            header('Cache-Control: public, max-age=300');
            echo sw_srs_css($za);
            exit;
        },
    ]);
});

/**
 * Grafiken des Schankraums liegen in theme-sw/assets/schankraum/: erst <name>-<zeitalter>.webp, dann <name>.webp.
 * So genügt für neue Grafiken (GPT-Auftrag, design-assets/gpt-auftrag) das Ablegen der Datei. Ohne Datei: null.
 */
function sw_srs_bild(string $name, string $za): ?string {
    $ordner = get_theme_root() . '/sw/assets/schankraum/';
    foreach (["$name-$za.webp", "$name.webp", "$name-$za.png", "$name.png"] as $datei) {
        if (is_file($ordner . $datei)) return '/wp-content/themes/sw/assets/schankraum/' . $datei;
    }
    return null;
}

/** Kategorie im Chat (Titel wie im Grundgerüst) → Symbol */
const SW_SRS_KATEGORIEN = ['Schankraum' => 'symbol-schankraum', 'Aushang' => 'symbol-aushang', 'Allianz' => 'symbol-allianz',
    'Horde' => 'symbol-horde', 'Spielleitung' => 'symbol-spielleitung', 'Gilden' => 'symbol-gilden'];

add_action('rest_api_init', function () {
    // GET sw/v1/schankraum-bild/<name>: 302 auf die Grafik fürs aktuelle Zeitalter. Der Chat bindet so feste Adressen ein
    // (Ring im Profilbild, Standard-Profilbild über Caddy). Fehlt die Grafik: durchsichtiges 1×1-GIF.
    register_rest_route('sw/v1', '/schankraum-bild/(?P<name>[a-z0-9-]{1,40})', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function (WP_REST_Request $r) {
            $za = function_exists('sw_zeitalter_slug') ? sw_zeitalter_slug() : 'classic';
            $url = sw_srs_bild((string) $r['name'], $za);
            header('Cache-Control: public, max-age=300');
            if ($url) { header('Location: ' . $url, true, 302); exit; }
            header('Content-Type: image/gif');
            echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
            exit;
        },
    ]);
});

/** Grundfarben je Zeitalter (wie theme-sw/style.css) und Grafiken. */
function sw_srs_zeitalter(string $za): array {
    $a = '/wp-content/themes/sw/assets/';
    $z = [
        'classic' => ['akzent' => [226, 176, 74], 'grund' => [20, 17, 14], 'flaeche' => [28, 24, 19], 'blut' => [143, 29, 20], 'pergament' => [241, 230, 207], 'vor' => ''],
        'tbc'     => ['akzent' => [155, 226, 90], 'grund' => [18, 13, 23], 'flaeche' => [26, 20, 34], 'blut' => [106, 47, 160], 'pergament' => [239, 232, 243], 'vor' => 'tbc-'],
        'wotlk'   => ['akzent' => [143, 208, 255], 'grund' => [11, 17, 29], 'flaeche' => [17, 26, 41], 'blut' => [47, 93, 138], 'pergament' => [232, 238, 246], 'vor' => 'wotlk-'],
    ];
    $f = $z[$za] ?? $z['classic'];
    $v = $f['vor'];
    $s = $a . 'sw/' . (isset($z[$za]) ? $za : 'classic') . '/';
    $f['bild'] = [
        'kachel' => $s . 'section-texture.webp', 'leiste' => $s . 'navigation-texture.webp', 'rahmen' => $s . 'card-border-9slice.png',
        'kopf' => $s . 'hall-masthead.webp', 'medaillon' => $a . 'web/' . $v . 'medaillon.webp', 'trenner' => $a . 'web/' . ($v ? $v . 'trenner.webp' : 'trenner-klein.webp'),        // SW-756: Bauteile der Website (style.css: Plakette, Feld, Kopfleiste); TBC/WotLK haben dafür nur das schmalere Feld
        'plakette' => $a . 'web/' . ($v ? $v . 'feld.webp' : 'plakette.webp'), 'plakette_s' => $v ? '18 28' : '22 34',
        'feld' => $a . 'web/' . ($v ? $v . 'feld.webp' : 'feldrahmen.webp'), 'feld_s' => $v ? '18 28' : '30',
    ];
    return $f;
}

/** Farbe zwischen a und b (t = 0 … 1) als „r, g, b“ bzw. #hex. */
function sw_srs_mix(array $a, array $b, float $t): array {
    return [(int) round($a[0] + ($b[0] - $a[0]) * $t), (int) round($a[1] + ($b[1] - $a[1]) * $t), (int) round($a[2] + ($b[2] - $a[2]) * $t)];
}
function sw_srs_hex(array $c): string { return sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]); }

/** Material-3-Rollen fest aus den Website-Farben statt aus dem Akzent errechnet (der Chat wurde sonst gelb und kontrastarm). */
function sw_srs_palette(array $f): array {
    [$ak, $gr, $fl, $bl, $pe] = [$f['akzent'], $f['grund'], $f['flaeche'], $f['blut'], $f['pergament']];
    $schwarz = [0, 0, 0];
    $hell = fn(array $c, float $t) => sw_srs_mix($c, $pe, $t);
    return [
        'primary' => $ak, 'on-primary' => sw_srs_mix($gr, $schwarz, .3),
        'primary-container' => sw_srs_mix($gr, $ak, .24), 'on-primary-container' => $hell($ak, .35),
        'secondary' => sw_srs_mix($ak, $pe, .35), 'on-secondary' => $gr,
        'secondary-container' => sw_srs_mix($fl, $ak, .1), 'on-secondary-container' => $pe,
        'tertiary' => [205, 210, 219], 'on-tertiary' => $gr,
        'tertiary-container' => sw_srs_mix($fl, [205, 210, 219], .14), 'on-tertiary-container' => [226, 230, 238],
        'error' => sw_srs_mix([226, 92, 74], $pe, .1), 'on-error' => [42, 9, 4],
        'error-container' => sw_srs_mix($gr, $bl, .55), 'on-error-container' => [255, 218, 210],
        'primary-fixed' => $hell($ak, .5), 'primary-fixed-dim' => $ak, 'on-primary-fixed' => $gr, 'on-primary-fixed-variant' => sw_srs_mix($gr, $ak, .35),
        'secondary-fixed' => $hell($ak, .6), 'secondary-fixed-dim' => sw_srs_mix($ak, $pe, .35), 'on-secondary-fixed' => $gr, 'on-secondary-fixed-variant' => sw_srs_mix($gr, $ak, .3),
        'tertiary-fixed' => [226, 230, 238], 'tertiary-fixed-dim' => [205, 210, 219], 'on-tertiary-fixed' => $gr, 'on-tertiary-fixed-variant' => [60, 66, 78],
        'surface-dim' => sw_srs_mix($gr, $schwarz, .2), 'surface' => $gr, 'surface-bright' => sw_srs_mix($fl, $ak, .12),
        'surface-container-lowest' => sw_srs_mix($gr, $schwarz, .35), 'surface-container-low' => sw_srs_mix($gr, $fl, .5),
        'surface-container' => $fl, 'surface-container-high' => sw_srs_mix($fl, $ak, .06), 'surface-container-highest' => sw_srs_mix($fl, $ak, .11),
        'on-surface' => sw_srs_mix($pe, $gr, .05), 'on-surface-variant' => sw_srs_mix($pe, $gr, .3),
        'outline' => sw_srs_mix($ak, $gr, .45), 'outline-variant' => sw_srs_mix($ak, $gr, .75),
        'inverse-surface' => $pe, 'inverse-on-surface' => $fl, 'inverse-primary' => sw_srs_mix($ak, $gr, .5),
        'scrim' => $schwarz, 'shadow' => $schwarz,
    ];
}

function sw_srs_css(string $za): string {
    $f = sw_srs_zeitalter($za);
    $p = sw_srs_palette($f);
    $vars = [];
    foreach ($p as $k => $c) {
        $vars[] = "--md-sys-color-$k: " . sw_srs_hex($c) . ' !important;';
        $vars[] = "--mdui-color-$k: {$c[0]}, {$c[1]}, {$c[2]} !important;";
    }
    $rgb = fn(array $c) => "{$c[0]}, {$c[1]}, {$c[2]}";
    $b = $f['bild'];
    $vars[] = '--sw-akzent: ' . $rgb($f['akzent']) . '; --sw-grund: ' . $rgb($f['grund']) . '; --sw-flaeche: ' . $rgb($f['flaeche'])
        . '; --sw-pergament: ' . $rgb($f['pergament']) . ';';
    $vars[] = "--sw-kachel: url(\"{$b['kachel']}\"); --sw-leiste: url(\"{$b['leiste']}\"); --sw-rahmen: url(\"{$b['rahmen']}\");"
        . " --sw-kopf: url(\"{$b['kopf']}\"); --sw-trenner: url(\"{$b['trenner']}\");";
    $vars[] = "--sw-plakette: url(\"{$b['plakette']}\") {$b['plakette_s']}; --sw-feld: url(\"{$b['feld']}\") {$b['feld_s']};";
    // SW-770: Profilkarte ohne eigenes Banner (Web-Patch 0024 liest die Variable) – Taverne je Zeitalter
    if ($pb = sw_srs_bild('kopf-taverne', $za)) $vars[] = "--sw-profil-banner: url(\"$pb\");";
    // Ecken wie auf der Website: kantiger als Material (dort bis 28–48 px)
    $vars[] = '--borderRadius-md: 6px !important; --borderRadius-lg: 8px !important; --borderRadius-li: 8px !important;'
        . ' --borderRadius-xl: 10px !important; --borderRadius-xli: 10px !important; --borderRadius-xxl: 12px !important;';
    $vars = implode("\n  ", $vars);

    // Verfall je Zeitalter wie die Website (Handoff: Classic intakt, TBC korrumpiert, WotLK verfallen und eingefroren)
    $eigen = [
        'classic' => '',
        'tbc' => ".app_body main { box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .6), inset 0 0 46px rgba(var(--sw-akzent), .07), 0 0 22px rgba(var(--sw-akzent), .16), 0 6px 22px rgba(0, 0, 0, .5) !important; }\n"
            . ".channel_bar { box-shadow: inset -12px 0 24px -18px rgba(var(--sw-akzent), .35); }\n"
            . "@keyframes sw-glimmen { 0%, 100% { border-color: rgba(var(--sw-akzent), .32); } 50% { border-color: rgba(var(--sw-akzent), .55); } }\n"
            . "@media (prefers-reduced-motion: no-preference) { .app_body main { animation: sw-glimmen 6s ease-in-out infinite; } }",
        'wotlk' => ".app_body main { background: linear-gradient(180deg, rgba(var(--sw-akzent), .09), transparent 140px), linear-gradient(rgba(var(--sw-grund), .9), rgba(var(--sw-grund), .94)), var(--sw-kachel) !important;"
            . " background-size: auto, auto, 512px !important; box-shadow: inset 0 1px 0 rgba(var(--sw-akzent), .45), inset 0 0 40px rgba(0, 0, 0, .55), 0 6px 22px rgba(0, 0, 0, .5) !important; }\n"
            . ".channel_bar { border-right-color: rgba(var(--sw-akzent), .3); box-shadow: inset 0 18px 30px -24px rgba(var(--sw-akzent), .5); }",
    ][$za] ?? '';

    $symbole = '';
    foreach (SW_SRS_KATEGORIEN as $titel => $name) {
        $url = sw_srs_bild($name, $za);
        if ($url) $symbole .= '.sw-kategorie[data-sw-kategorie="' . $titel . '"]::before { background-image: url("' . $url . '"); }' . "\n";
    }
    $symbole .= '.sw-kategorie:not(' . implode(', ', array_map(fn($t) => '[data-sw-kategorie="' . $t . '"]', array_keys(SW_SRS_KATEGORIEN))) . ')::before { display: none; }';
    // Ringgrafik da: als <image> im Profilbild (Patch 0012). Sonst schmaler Goldrand per CSS als Ersatz.
    $ring = sw_srs_bild('avatar-ring', $za)
        ? '.sw-avatar-ring { display: inline; }'
        : ".sw-avatar-ring { display: none; }\n.sw-avatar:has(.sw-avatar-ring) { border-radius: 50%; box-shadow: 0 0 0 1.5px rgba(var(--sw-akzent), .85), 0 0 0 3px rgba(0, 0, 0, .55), 0 2px 6px rgba(0, 0, 0, .5); }";

    // Kanalanfang (Patch 0013, .sw-anfang): Tavernen-Band je Zeitalter (kopf-taverne) über die ganze Breite, Kanalname mittig
    // in der dunklen Mitte; das Band läuft zu allen Seiten weich in den Hintergrund aus. leer-taverne bleibt als Ersatz.
    $anfang = '';
    $band = sw_srs_bild('kopf-taverne', $za);
    if ($band) {
        $maske = 'linear-gradient(90deg, transparent 0, #000 7%, #000 93%, transparent 100%), linear-gradient(180deg, transparent 0, #000 14%, #000 70%, transparent 100%)';
        $anfang = '.sw-anfang { position: relative; isolation: isolate; align-items: center; text-align: center;'
            . ' justify-content: center; min-height: clamp(150px, calc((100vw - 400px) * 384 / 2048), 240px); padding: 18px 22% 26px; }'
            . "\n" . '.sw-anfang::before { content: ""; position: absolute; z-index: -1; inset: -18px -16px -10px -16px; pointer-events: none;'
            . ' background: url("' . $band . '") center 40% / cover no-repeat;'
            . " -webkit-mask-image: $maske; -webkit-mask-composite: source-in; mask-image: $maske; mask-composite: intersect; }"
            . "\n" . '.sw-anfang > * { text-shadow: 0 2px 10px rgba(0, 0, 0, .9), 0 0 2px rgba(0, 0, 0, .8); }'
            . "\n" . '.sw-anfang .headline { font-size: clamp(1.5rem, 2.4vw, 2.2rem); color: rgb(var(--sw-akzent)); letter-spacing: .02em; }'
            . "\n" . '.sw-anfang .title { opacity: .85; }';
    } elseif ($url = sw_srs_bild('leer-taverne', $za)) {
        $anfang = '.sw-anfang::before { content: ""; display: block; width: min(100%, 420px); aspect-ratio: 16 / 9; margin: 8px 0 14px;'
            . ' background: url("' . $url . '") center / cover no-repeat;'
            . ' -webkit-mask-image: radial-gradient(ellipse at center, #000 45%, transparent 72%); mask-image: radial-gradient(ellipse at center, #000 45%, transparent 72%); }';
    }

    // Startseite (Patch 0014, .sw-start): Tavernen-Kopfbild je Zeitalter als Band, Logo sitzt in der dunklen Mitte
    // Startseite: Halle mit Ausblick je Zeitalter (kopf-halle), sonst die Taverne
    if ($url = (sw_srs_bild('kopf-halle', $za) ?: $band)) {
        $anfang .= "\n" . '.sw-start::before { content: ""; display: block; --sw-kb: min(1000px, calc(100vw - 420px)); width: var(--sw-kb); align-self: center; flex: none; aspect-ratio: 2048 / 384; margin: 0 0 calc(var(--sw-kb) * -0.094 - 30px);'
            . ' background: url("' . $url . '") center / cover no-repeat; border-radius: 12px;'
            . ' -webkit-mask-image: linear-gradient(180deg, #000 60%, transparent); mask-image: linear-gradient(180deg, #000 60%, transparent); }'
            . "\n.sw-start > :first-child { position: relative; align-self: center; filter: drop-shadow(0 2px 6px rgba(0, 0, 0, .8)); }";
    }
    // Startseite ohne Stoat-Fußzeile (User 12.12.); „Quellcode“ in den Einstellungen ist seit SW-706 auch raus (User 12.12.)
    $anfang .= "\n" . ':has(> a[href="https://github.com/stoatchat"]):not(:has(div)) { display: none; }';
    // Fußleiste der Spieler (Patch 0017, .sw-leiste): Zahl der ungelesenen Nachrichten als Plakette am Brief-Symbol
    $anfang .= "\n" . '.sw-leiste a { gap: 5px; }'
        . "\n" . '.sw-leiste a[data-aktiv="ja"] { background: rgba(var(--sw-akzent), .16); color: rgb(var(--sw-akzent)); }'
        . "\n" . '.sw-leiste .sw-zahl { position: absolute; top: 2px; left: 18px; min-width: 16px; height: 16px; padding: 0 4px;'
        . ' line-height: 16px; font-size: 10px; border-radius: 8px; }';

    return <<<CSS
/* Silberwacht – Schankraum-Gestaltung (SW-742), Zeitalter: $za */
body {
  $vars
}
html, body, #root {
  background: rgb(var(--sw-grund)) var(--sw-kachel) repeat !important;
  background-size: 512px !important;
}
* { scrollbar-color: rgba(var(--sw-akzent), .35) transparent; scrollbar-width: thin; }
::selection { background: rgba(var(--sw-akzent), .35); }

/* Rahmen der ganzen App: Stein durchscheinen lassen */
.app_root > div { background: rgba(var(--sw-grund), .55) !important; }

/* Hallen-Leiste ganz links und Kanal-Leiste */
.main_bar { background: linear-gradient(90deg, rgba(var(--sw-grund), .9), rgba(var(--sw-grund), .75)) !important; }
.channel_bar {
  background: linear-gradient(rgba(var(--sw-grund), .86), rgba(var(--sw-grund), .86)), var(--sw-kachel) !important;
  background-size: auto, 512px !important;
  border-right: 1px solid rgba(var(--sw-akzent), .22);
}
.channel_bar [role="listitem"] { background: transparent !important; }
/* User 12.12.: „unten links Knöpfe verschwunden“ – lange Kanalliste schob die Fußleiste (Halle/Nachrichten/Sprache) aus dem Bild.
   Die Kanalleiste darf schrumpfen, ihr Inhalt scrollt. */
.channel_bar { flex: 1 1 0 !important; min-height: 0 !important; }

/* Nachrichtenbereich: dunkler Stein mit Goldrahmen wie die Kästen der Website */
.app_body main {
  background: linear-gradient(rgba(var(--sw-grund), .9), rgba(var(--sw-grund), .94)), var(--sw-kachel) !important;
  background-size: auto, 512px !important;
  border: 1px solid rgba(var(--sw-akzent), .38);
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .6), inset 0 0 40px rgba(0, 0, 0, .55), 0 6px 22px rgba(0, 0, 0, .5);
}

/* Einstellungen: Zeilen als dunkle Steinplatten, Gruppe mit Goldrand */
:has(> .sw-knopfkarte) {
  border: 1px solid rgba(var(--sw-akzent), .35);
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .55), 0 4px 14px rgba(0, 0, 0, .45);
  background: rgba(var(--sw-grund), .6);
}
.sw-knopfkarte {
  background: linear-gradient(180deg, rgba(var(--sw-flaeche), .96), rgba(var(--sw-grund), .96)) !important;
  border-bottom: 1px solid rgba(var(--sw-akzent), .14);
}
.sw-knopfkarte:last-child { border-bottom: 0; }
.sw-knopfkarte:hover { background: linear-gradient(180deg, rgba(var(--sw-akzent), .1), rgba(var(--sw-grund), .96)) !important; }

/* Profilkarte: Hallenbild der Website hinter dem Namen */
.sw-profilkopf {
  background: linear-gradient(90deg, rgba(var(--sw-grund), .88) 0%, rgba(var(--sw-grund), .55) 60%, rgba(var(--sw-grund), .35)), var(--sw-kopf) center / cover !important;
  color: rgb(var(--sw-pergament)) !important;
  border-bottom: 1px solid rgba(var(--sw-akzent), .4);
  text-shadow: 0 1px 2px rgba(0, 0, 0, .9);
}

/* Fenster (Einstellungen, Rückfragen): Kartenrahmen der Website */
.dialog { background: none !important; border: 0 !important; box-shadow: none !important; }
.dialog > * {
  border-radius: 12px !important;
  background: linear-gradient(rgba(var(--sw-flaeche), .97), rgba(var(--sw-grund), .97)), var(--sw-kachel) !important;
  background-size: auto, 512px !important;
  border: 1px solid rgba(var(--sw-akzent), .45);
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .6), 0 0 0 1px rgba(0, 0, 0, .7), 0 18px 48px rgba(0, 0, 0, .7) !important;
}
.dialog_scrim { backdrop-filter: blur(2px); }

/* Kontextmenüs */
.sw-menue {
  background: linear-gradient(rgba(var(--sw-flaeche), .98), rgba(var(--sw-grund), .98)) !important;
  border: 1px solid rgba(var(--sw-akzent), .4);
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .55), 0 10px 26px rgba(0, 0, 0, .65) !important;
}

/* Eingabefeld: eingelassene Steinplatte */
.sw-eingabe {
  background: rgba(var(--sw-grund), .92) !important;
  border: 1px solid rgba(var(--sw-akzent), .3);
  box-shadow: inset 0 2px 8px rgba(0, 0, 0, .7), inset 0 0 0 1px rgba(0, 0, 0, .5);
}
.sw-eingabe:focus-within { border-color: rgba(var(--sw-akzent), .6); }

/* Trenner: Datum als kleine Plakette */
.sw-trenner time {
  background: rgba(var(--sw-grund), .95) !important;
  border: 1px solid rgba(var(--sw-akzent), .3);
  color: rgba(var(--sw-pergament), .75) !important;
  padding: 2px 8px !important;
}

/* ===== SW-756: WoW-Gestalt mit den Grafiken der Website (User 12.12.: „immer noch sehr Stoat und wenig WoW“) ===== */
/* Kanal-Spalte: Holz/Stein mit goldener Kante zum Nachrichtenbereich */
.channel_bar {
  border-right: 0 !important;
  box-shadow: inset -1px 0 0 rgba(0, 0, 0, .85), inset -3px 0 0 rgba(var(--sw-akzent), .42), inset -4px 0 0 rgba(0, 0, 0, .7), 8px 0 22px rgba(0, 0, 0, .55);
}
/* Kopf der Halle: Hallenbild der Website als Banner */
.channel_bar [data-sw-kopf] {
  height: 68px !important; margin: 0 0 6px !important; padding: 0 14px !important; border-radius: 0 !important;
  background: linear-gradient(180deg, rgba(0, 0, 0, .1), rgba(0, 0, 0, .6)), var(--sw-kopf) center / cover !important;
  border-bottom: 2px solid rgba(var(--sw-akzent), .6);
  box-shadow: 0 1px 0 rgba(0, 0, 0, .9), 0 6px 14px rgba(0, 0, 0, .6);
}
.channel_bar [data-sw-kopf] a, .channel_bar [data-sw-kopf] span {
  font-family: Vollkorn, Georgia, serif !important; font-size: 1.25rem !important; letter-spacing: .04em;
  color: rgb(var(--sw-akzent)) !important; text-shadow: 0 1px 2px #000, 0 0 10px rgba(0, 0, 0, .9);
}
/* Kategorien: goldene Kapitälchen */
.sw-kategorie { color: rgb(var(--sw-akzent)) !important; font-variant: small-caps; letter-spacing: .06em; text-shadow: 0 1px 2px #000; }
/* Kanäle: Pergamentschrift; der offene Kanal liegt auf der Plakette der Website */
a[data-sw-kanal] { color: rgba(var(--sw-pergament), .72) !important; border-radius: 0 !important; text-shadow: 0 1px 2px rgba(0, 0, 0, .9); }
a[data-sw-kanal]:hover { background: linear-gradient(90deg, rgba(var(--sw-akzent), .14), transparent) !important; color: rgb(var(--sw-pergament)) !important; }
a[data-sw-kanal][data-unread] { color: rgb(var(--sw-pergament)) !important; font-weight: 700; }
a[data-sw-kanal][data-sw-aktiv] {
  background: none !important; color: rgb(var(--sw-akzent)) !important;
  border: 0 solid transparent !important; border-image: var(--sw-plakette) fill / 7px 14px stretch !important;
  filter: drop-shadow(0 2px 3px rgba(0, 0, 0, .7));
}
a[data-sw-kanal] svg { fill: currentColor !important; color: inherit !important; opacity: .85; }
/* Kopf der Seite (Kanal, Freunde, Einstellungen): Band wie die Kartenköpfe der Website – Metallrahmen, dunkler Stein,
   Lichtkante oben. Die Plakette verzerrte über die ganze Breite (User 12.12.: „sieht nicht so gut aus“). */
[data-sw-kopf="primary"] {
  border-radius: 0 !important; height: 54px !important; padding: 0 18px !important;
  border: 0 solid transparent !important; border-image: var(--sw-rahmen) 24 fill / 10px / 0 stretch !important;
  background: linear-gradient(180deg, rgba(255, 255, 255, .06), transparent 40%), linear-gradient(rgba(var(--sw-grund), .55), rgba(0, 0, 0, .55)), var(--sw-kachel) !important;
  background-size: auto, auto, 512px !important; background-clip: padding-box !important;
  box-shadow: inset 0 -1px 0 rgba(0, 0, 0, .8), 0 4px 10px rgba(0, 0, 0, .55) !important;
  color: rgb(var(--sw-pergament)) !important; text-shadow: 0 1px 2px #000;
}
[data-sw-kopf="primary"] > :first-child, [data-sw-kopf="primary"] a { font-family: Vollkorn, Georgia, serif !important; }
[data-sw-kopf="primary"] svg { color: rgb(var(--sw-akzent)) !important; fill: rgb(var(--sw-akzent)) !important; }
/* Freunde: Knopf „Freund hinzufügen“ als Goldrand-Knopf statt gelber Fläche */
button[aria-label^="Einen neuen Freund"] {
  background: linear-gradient(180deg, rgba(var(--sw-akzent), .22), rgba(var(--sw-grund), .9)) !important;
  color: rgb(var(--sw-akzent)) !important; border: 1px solid rgba(var(--sw-akzent), .7) !important; border-radius: 6px !important;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, .12), 0 2px 6px rgba(0, 0, 0, .6) !important;
}
/* Nachrichtenbereich: Metallrahmen der Website-Karten statt dünner Linie */
.app_body main {
  border-style: solid !important; border-width: 12px !important; border-radius: 0 !important;
  border-image: var(--sw-rahmen) 24 / 12px / 0 stretch !important;
  background-clip: padding-box !important;
  box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .75), inset 0 0 40px rgba(0, 0, 0, .55) !important;
}
/* Eingabe: Feldrahmen der Website */
.sw-eingabe {
  background: none !important; box-shadow: none !important; border-radius: 0 !important;
  border: 0 solid transparent !important; border-image: var(--sw-feld) fill / 10px 14px stretch !important;
}
/* Senden: Goldknopf neben dem Feld */
:has(> .sw-eingabe) > button:last-child {
  color: rgb(var(--sw-grund)) !important; fill: rgb(var(--sw-grund)) !important;
  background: linear-gradient(180deg, rgb(246, 213, 140), rgb(var(--sw-akzent)) 45%, rgb(150, 104, 30)) !important;
  border: 1px solid rgb(120, 80, 24) !important; border-radius: 4px !important;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, .45), inset 0 -2px 0 rgba(0, 0, 0, .25), 0 0 0 1px rgba(0, 0, 0, .7) !important; filter: drop-shadow(0 2px 3px rgba(0, 0, 0, .7));
}
:has(> .sw-eingabe) > button:last-child:disabled { filter: grayscale(.6) brightness(.6) drop-shadow(0 2px 3px rgba(0, 0, 0, .7)); }
/* Fußleiste der Spalte wie die Kopfleiste der Website */
.sw-leiste {
  background: linear-gradient(rgba(0, 0, 0, .35), rgba(0, 0, 0, .55)), var(--sw-leiste) center / cover !important;
  border-top: 2px solid rgba(var(--sw-akzent), .5); box-shadow: 0 -4px 12px rgba(0, 0, 0, .55);
}

/* Kategorien mit Symbol */
.sw-kategorie::before {
  content: ""; display: inline-block; flex: none; width: 18px; height: 18px; margin-right: 6px;
  background: center / contain no-repeat; vertical-align: -4px;
}
$symbole

/* Profilbilder */
$ring
$anfang

/* Zeitalter: $za */
$eigen
CSS;
}
