<?php
/*
 * Funktion „teilen“: Open-Graph- und Twitter-Card-Metadaten für alle Seiten und automatisch erzeugte
 * Vorschaubilder (1200×630, PHP-GD) im Silberwacht-Stil.
 *   Bild-Route:  /?sw_og=site | page&id=<ID> | post&id=<ID> | char&n=<Name> | gilde&n=<Name>
 *   Dateicache:  wp-content/uploads/sw-og/  (7 Tage bzw. bis sich die Daten ändern)
 * Datenschutz: Charakterbilder und -titel nur für Bots (RNDBOT-Accounts); alle anderen bekommen die allgemeine Karte.
 * Gildenkarten zeigen den Anführer nur, wenn er ein Bot ist.
 */
defined('ABSPATH') || exit;

const SW_OG_W = 1200;
const SW_OG_H = 630;
const SW_OG_TTL = 7 * DAY_IN_SECONDS;
const SW_OG_VERSION = 3; // erhöhen, wenn sich das Aussehen ändert (alter Cache wird dann nicht mehr benutzt)

function sw_og_font(bool $bold = true): string {
    $f = get_stylesheet_directory() . '/features/' . ($bold ? 'teilen-vollkorn-bold.ttf' : 'teilen-vollkorn-medium.ttf');
    if (is_readable($f)) return $f;
    $fb = '/usr/share/fonts/opentype/urw-base35/' . ($bold ? 'C059-Bold.otf' : 'C059-Roman.otf');
    return is_readable($fb) ? $fb : '';
}

function sw_og_cache_dir(): string {
    $u = wp_upload_dir(null, false);
    return rtrim($u['basedir'], '/') . '/sw-og';
}

// ---------------------------------------------------------------- Daten
/** Bot-Charakter für die Vorschau (oder null, wenn es ihn nicht gibt bzw. er einem Spieler gehört). */
function sw_og_char(string $name): ?array {
    static $cache = [];
    $name = ucfirst(strtolower(trim($name)));
    if ($name === '' || mb_strlen($name) > 24) return null;
    if (array_key_exists($name, $cache)) return $cache[$name];
    if (!function_exists('sw_lm_connect') || !function_exists('sw_lm_db_names')) return $cache[$name] = null;
    $db = sw_lm_connect();
    if (!$db) return $cache[$name] = null;
    $n = sw_lm_db_names();
    $e = mysqli_real_escape_string($db, $name);
    $r = sw_lm_rows($db, "SELECT c.guid, c.name, c.level, c.race, c.class, g.name AS guild
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE c.name = '$e' AND c.deleteInfos_Account IS NULL AND UPPER(a.username) LIKE 'RNDBOT%' LIMIT 1");
    mysqli_close($db);
    return $cache[$name] = $r ? $r[0] : null;
}

/** Gilde (Name, Mitglieder, Anführer nur wenn Bot). */
function sw_og_guild(string $name): ?array {
    static $cache = [];
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 32) return null;
    if (array_key_exists($name, $cache)) return $cache[$name];
    if (!function_exists('sw_lm_connect') || !function_exists('sw_lm_db_names')) return $cache[$name] = null;
    $db = sw_lm_connect();
    if (!$db) return $cache[$name] = null;
    $n = sw_lm_db_names();
    $e = mysqli_real_escape_string($db, $name);
    $r = sw_lm_rows($db, "SELECT g.guildid, g.name, g.createdate, l.name AS leader, UPPER(a.username) LIKE 'RNDBOT%' AS leader_bot,
            (SELECT COUNT(*) FROM {$n['char']}.guild_member m WHERE m.guildid = g.guildid) AS members
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid
        LEFT JOIN {$n['auth']}.account a ON a.id = l.account WHERE g.name = '$e' LIMIT 1");
    mysqli_close($db);
    if (!$r) return $cache[$name] = null;
    $g = $r[0];
    if (!(int) $g['leader_bot']) $g['leader'] = '';
    return $cache[$name] = $g;
}

function sw_og_char_line(array $c): string {
    $race = defined('SW_P_RACE') ? (SW_P_RACE[(int) $c['race']] ?? '') : '';
    $cls = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][0] ?? '') : '';
    return trim('Stufe ' . (int) $c['level'] . ' ' . $race . ' ' . $cls);
}

function sw_og_faction(array $c): string {
    $all = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    return in_array((int) $c['race'], $all, true) ? 'Allianz' : 'Horde';
}

function sw_og_is_zeitung($post): bool {
    $cat = defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung';
    return $post instanceof WP_Post && $post->post_type === 'post' && has_category($cat, $post);
}

function sw_og_excerpt($post, int $len = 30): string {
    if (!$post instanceof WP_Post) return '';
    $t = has_excerpt($post) ? $post->post_excerpt : strip_shortcodes(wp_strip_all_tags($post->post_content));
    // Seiten, die nur aus einem Shortcode bestehen, haben keinen eigenen Text
    $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES, 'UTF-8')));
    return $t === '' ? '' : wp_trim_words($t, $len, ' …');
}

// ---------------------------------------------------------------- Kontext der aktuellen Seite
/** [title, description, image, url, type, alt] für die aktuelle Seite. */
function sw_og_context(): array {
    $site = get_bloginfo('name');
    $tagline = get_bloginfo('description');
    $path = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
    $url = home_url($path ?: '/');
    $img = fn(array $args) => add_query_arg(array_merge(['sw_og' => 'site'], $args), home_url('/'));
    $ctx = ['title' => $site, 'desc' => $tagline, 'image' => $img(['v' => SW_OG_VERSION]), 'url' => $url, 'type' => 'website',
        'alt' => $site . ' – ' . $tagline];

    $char = (string) get_query_var('sw_char');
    $guild = (string) get_query_var('sw_gilde');
    if (is_page('charakter') && $char !== '') {
        $c = sw_og_char(rawurldecode($char));
        if ($c) {
            $line = sw_og_char_line($c);
            $ctx['title'] = $c['name'] . ' – ' . $line;
            $ctx['desc'] = sw_og_faction($c) . ($c['guild'] ? ' · <' . $c['guild'] . '>' : '') . ' · Charakter auf ' . $site . '. ' . $tagline;
            $ctx['image'] = $img(['sw_og' => 'char', 'n' => rawurlencode($c['name']), 'v' => SW_OG_VERSION]);
            $ctx['type'] = 'profile';
            $ctx['alt'] = $c['name'] . ', ' . $line;
        } else {
            $ctx['title'] = 'Charakter auf ' . $site; // Spielercharaktere: kein Name, allgemeines Bild
        }
        return $ctx;
    }
    if (is_page('gilde') && $guild !== '') {
        $g = sw_og_guild(rawurldecode($guild));
        if ($g) {
            $ctx['title'] = 'Gilde <' . $g['name'] . '>';
            $ctx['desc'] = (int) $g['members'] . ' Mitglieder' . ($g['leader'] ? ' · Anführer: ' . $g['leader'] : '')
                . ' · gegründet ' . wp_date('j. F Y', (int) $g['createdate']) . ' · ' . $site;
            $ctx['image'] = $img(['sw_og' => 'gilde', 'n' => rawurlencode($g['name']), 'v' => SW_OG_VERSION]);
            $ctx['alt'] = 'Gilde ' . $g['name'];
        } else {
            $ctx['title'] = 'Gilde auf ' . $site;
        }
        return $ctx;
    }
    if (is_front_page() || is_home()) {
        $ctx['title'] = $site . ' – ' . $tagline;
        return $ctx;
    }
    if (is_singular()) {
        $p = get_queried_object();
        if (!$p instanceof WP_Post) return $ctx;
        $ctx['title'] = wp_strip_all_tags(get_the_title($p));
        $ctx['desc'] = sw_og_excerpt($p) ?: $tagline;
        $ctx['url'] = get_permalink($p);
        $ctx['alt'] = $ctx['title'];
        if (sw_og_is_zeitung($p)) {
            $ctx['type'] = 'article';
            $ctx['image'] = $img(['sw_og' => 'post', 'id' => $p->ID, 'v' => SW_OG_VERSION . '-' . get_post_modified_time('U', true, $p)]);
            $ctx['published'] = get_the_date('c', $p);
        } elseif ($p->post_type === 'post') {
            $ctx['type'] = 'article';
            $ctx['published'] = get_the_date('c', $p);
            $th = get_the_post_thumbnail_url($p, 'large');
            $ctx['image'] = $th ?: $img(['sw_og' => 'page', 'id' => $p->ID, 'v' => SW_OG_VERSION]);
        } elseif ($p->post_type === 'product' && get_the_post_thumbnail_url($p, 'large')) {
            $ctx['image'] = get_the_post_thumbnail_url($p, 'large');
        } else {
            $ctx['image'] = $img(['sw_og' => 'page', 'id' => $p->ID, 'v' => SW_OG_VERSION]);
        }
        return $ctx;
    }
    if (is_category() || is_archive()) {
        $ctx['title'] = wp_strip_all_tags(get_the_archive_title()) . ' – ' . $site;
    }
    return $ctx;
}

add_action('wp_head', function () {
    if (!sw_sw_on('teilen') || is_404() || is_admin()) return;
    $c = sw_og_context();
    $own = strpos((string) $c['image'], 'sw_og=') !== false;
    $m = [
        ['property', 'og:site_name', get_bloginfo('name')],
        ['property', 'og:locale', 'de_DE'],
        ['property', 'og:type', $c['type']],
        ['property', 'og:title', $c['title']],
        ['property', 'og:description', $c['desc']],
        ['property', 'og:url', $c['url']],
        ['property', 'og:image', $c['image']],
    ];
    if ($own) {
        $m[] = ['property', 'og:image:type', 'image/jpeg'];
        $m[] = ['property', 'og:image:width', (string) SW_OG_W];
        $m[] = ['property', 'og:image:height', (string) SW_OG_H];
    }
    $m[] = ['property', 'og:image:alt', $c['alt']];
    if (!empty($c['published'])) $m[] = ['property', 'article:published_time', $c['published']];
    $m[] = ['name', 'twitter:card', 'summary_large_image'];
    $m[] = ['name', 'twitter:title', $c['title']];
    $m[] = ['name', 'twitter:description', $c['desc']];
    $m[] = ['name', 'twitter:image', $c['image']];
    $m[] = ['name', 'twitter:image:alt', $c['alt']];
    echo "\n<!-- Silberwacht: Vorschau beim Teilen -->\n";
    foreach ($m as [$attr, $k, $v]) {
        if ($v === '' || $v === null) continue;
        echo '<meta ' . $attr . '="' . esc_attr($k) . '" content="' . esc_attr((string) $v) . '">' . "\n";
    }
}, 5);

// ---------------------------------------------------------------- Bild-Route
add_action('init', function () {
    if (!isset($_GET['sw_og']) || is_admin()) return;
    if (!sw_sw_on('teilen')) {
        status_header(404);
        nocache_headers();
        exit;
    }
    $type = sanitize_key((string) $_GET['sw_og']);
    $file = sw_og_image_file($type, wp_unslash((string) ($_GET['n'] ?? '')), (int) ($_GET['id'] ?? 0));
    if (!$file || !is_readable($file)) {
        status_header(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}, 5);

/** Pfad zur (ggf. frisch erzeugten) Bilddatei. Unbekannte Namen → allgemeine Karte (kein eigener Cache-Eintrag). */
function sw_og_image_file(string $type, string $name, int $id): ?string {
    $spec = null;
    if ($type === 'char' && ($c = sw_og_char($name))) {
        $cls = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][1] ?? '#E2B04A') : '#E2B04A';
        $spec = ['key' => 'char-' . $c['guid'] . '-' . $c['level'] . '-' . md5((string) $c['guild']), 'kicker' => 'Charakter · ' . sw_og_faction($c),
            'title' => $c['name'], 'sub' => sw_og_char_line($c), 'extra' => $c['guild'] ? '<' . $c['guild'] . '>' : '', 'accent' => $cls];
    } elseif ($type === 'gilde' && ($g = sw_og_guild($name))) {
        $spec = ['key' => 'gilde-' . $g['guildid'] . '-' . $g['members'] . '-' . md5($g['name'] . $g['leader']), 'kicker' => 'Gilde',
            'title' => '<' . $g['name'] . '>', 'sub' => (int) $g['members'] . ' Mitglieder · gegründet ' . wp_date('F Y', (int) $g['createdate']),
            'extra' => $g['leader'] ? 'Anführer: ' . $g['leader'] : '', 'accent' => '#E2B04A'];
    } elseif ($type === 'post' && ($p = get_post($id)) && $p->post_status === 'publish' && sw_og_is_zeitung($p)) {
        $spec = ['key' => 'post-' . $p->ID . '-' . get_post_modified_time('U', true, $p) . '-' . get_post_thumbnail_id($p), 'zeitung' => $p];
    } elseif ($type === 'page' && ($p = get_post($id)) && $p->post_status === 'publish' && empty($p->post_password)) {
        $spec = ['key' => 'page-' . $p->ID . '-' . md5($p->post_title), 'kicker' => get_bloginfo('name'), 'title' => wp_strip_all_tags(get_the_title($p)),
            'sub' => get_bloginfo('description'), 'extra' => '', 'accent' => '#E2B04A'];
    }
    if (!$spec) {
        $spec = ['key' => 'site-' . md5(get_bloginfo('name') . get_bloginfo('description')), 'kicker' => 'Willkommen auf', 'title' => get_bloginfo('name'),
            'sub' => get_bloginfo('description'), 'extra' => 'Azeroth lebt – auch wenn du offline bist.', 'accent' => '#E2B04A'];
    }
    $dir = sw_og_cache_dir();
    $file = $dir . '/' . sanitize_file_name($spec['key'] . '-v' . SW_OG_VERSION) . '.jpg';
    if (is_readable($file) && filemtime($file) > time() - SW_OG_TTL) return $file;
    if (!wp_mkdir_p($dir)) return null;
    if (mt_rand(1, 40) === 1) { // gelegentlich aufräumen: veraltete Bilder (z. B. alte Stufen) entfernen
        foreach ((array) glob($dir . '/*.jpg') as $old) if (@filemtime($old) < time() - 2 * SW_OG_TTL) @unlink($old);
    }
    $img = isset($spec['zeitung']) ? sw_og_render_zeitung($spec['zeitung']) : sw_og_render_card($spec);
    if (!$img) return null;
    $tmp = $file . '.' . wp_generate_password(6, false) . '.tmp';
    $ok = imagejpeg($img, $tmp, 88);
    imagedestroy($img);
    if (!$ok || !@rename($tmp, $file)) { @unlink($tmp); return null; }
    return $file;
}

// ---------------------------------------------------------------- Zeichnen
function sw_og_hex($img, string $hex, int $alpha = 0) {
    $hex = ltrim($hex, '#');
    return imagecolorallocatealpha($img, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $alpha);
}

function sw_og_text_w(float $size, string $font, string $text): int {
    $b = imagettfbbox($size, 0, $font, $text);
    return $b ? (int) abs($b[2] - $b[0]) : 0;
}

/** Text waagrecht zentriert; Schriftgröße schrumpft, bis er in $maxW passt. Gibt die benutzte Größe zurück. */
function sw_og_center($img, string $text, string $font, float $size, int $baseline, $color, int $maxW, float $min = 22): float {
    while ($size > $min && sw_og_text_w($size, $font, $text) > $maxW) $size -= 2;
    while (sw_og_text_w($size, $font, $text) > $maxW && mb_strlen($text) > 4) $text = mb_substr($text, 0, -2) . '…';
    $w = sw_og_text_w($size, $font, $text);
    imagettftext($img, $size, 0, (int) ((SW_OG_W - $w) / 2), $baseline, $color, $font, $text);
    return $size;
}

/** Zeilenumbruch für $maxW; höchstens $lines Zeilen (letzte mit …). */
function sw_og_wrap(string $text, string $font, float $size, int $maxW, int $lines): array {
    $out = [];
    $cur = '';
    foreach (preg_split('/\s+/u', trim($text)) as $word) {
        $try = $cur === '' ? $word : $cur . ' ' . $word;
        if (sw_og_text_w($size, $font, $try) <= $maxW || $cur === '') { $cur = $try; continue; }
        $out[] = $cur;
        $cur = $word;
        if (count($out) === $lines) break;
    }
    if (count($out) < $lines && $cur !== '') { $out[] = $cur; $cur = ''; }
    if ($cur !== '' && $out) {
        $last = array_pop($out) . ' …';
        while (sw_og_text_w($size, $font, $last) > $maxW && mb_strlen($last) > 4) $last = mb_substr($last, 0, -3) . ' …';
        $out[] = $last;
    }
    return $out;
}

/** Hintergrund (dunkel mit warmem Schein) + doppelter Goldrahmen mit Eckrauten. */
function sw_og_base() {
    $img = imagecreatetruecolor(SW_OG_W, SW_OG_H);
    imagealphablending($img, true);
    for ($y = 0; $y < SW_OG_H; $y++) { // senkrechter Verlauf #1C1813 → #100D0A
        $t = $y / SW_OG_H;
        imageline($img, 0, $y, SW_OG_W, $y, imagecolorallocate($img, (int) (28 - 12 * $t), (int) (24 - 11 * $t), (int) (19 - 9 * $t)));
    }
    for ($i = 0; $i < 18; $i++) { // weicher goldener Schein hinter dem Namen
        $r = 1100 - $i * 50;
        imagefilledellipse($img, SW_OG_W / 2, 280, $r, (int) ($r * 0.5), imagecolorallocatealpha($img, 226, 176, 74, 125));
    }
    sw_og_frame($img);
    return $img;
}

function sw_og_frame($img): void {
    $gold = sw_og_hex($img, '#E2B04A');
    $gold2 = sw_og_hex($img, '#E2B04A', 70);
    imagesetthickness($img, 4);
    imagerectangle($img, 22, 22, SW_OG_W - 23, SW_OG_H - 23, $gold);
    imagesetthickness($img, 1);
    imagerectangle($img, 34, 34, SW_OG_W - 35, SW_OG_H - 35, $gold2);
    foreach ([[22, 22], [SW_OG_W - 23, 22], [22, SW_OG_H - 23], [SW_OG_W - 23, SW_OG_H - 23]] as [$x, $y]) {
        imagefilledpolygon($img, [$x, $y - 13, $x + 13, $y, $x, $y + 13, $x - 13, $y], $gold);
        imagefilledpolygon($img, [$x, $y - 5, $x + 5, $y, $x, $y + 5, $x - 5, $y], sw_og_hex($img, '#14110E'));
    }
}

/** Trennlinie mit Raute in der Mitte. */
function sw_og_divider($img, int $y, int $half, string $hex = '#E2B04A'): void {
    $c = sw_og_hex($img, $hex);
    $cx = (int) (SW_OG_W / 2);
    imagesetthickness($img, 2);
    imageline($img, $cx - $half, $y, $cx - 16, $y, $c);
    imageline($img, $cx + 16, $y, $cx + $half, $y, $c);
    imagesetthickness($img, 1);
    imagefilledpolygon($img, [$cx, $y - 8, $cx + 8, $y, $cx, $y + 8, $cx - 8, $y], $c);
}

function sw_og_render_card(array $s) {
    $bold = sw_og_font(true);
    $med = sw_og_font(false) ?: $bold;
    if ($bold === '' || !function_exists('imagettftext')) return null;
    $img = sw_og_base();
    $gold = sw_og_hex($img, '#E2B04A');
    $text = sw_og_hex($img, '#F1E6CF');
    $muted = sw_og_hex($img, '#CDBFA4');
    $maxW = SW_OG_W - 180;

    $kicker = mb_strtoupper((string) $s['kicker']);
    $kicker = implode(' ', preg_split('//u', $kicker, -1, PREG_SPLIT_NO_EMPTY)); // Sperrsatz
    $kicker = str_replace('   ', '  ', $kicker);
    sw_og_center($img, $kicker, $med, 22, 118, $gold, $maxW, 14);
    sw_og_divider($img, 146, 150);

    $size = sw_og_center($img, (string) $s['title'], $bold, 112, 300, $text, $maxW, 44);
    // Farbstrich (z. B. Klassenfarbe) unter dem Namen
    $acc = sw_og_hex($img, (string) $s['accent']);
    $w = min($maxW, max(160, sw_og_text_w($size, $bold, (string) $s['title'])));
    imagefilledrectangle($img, (int) ((SW_OG_W - $w * 0.5) / 2), 330, (int) ((SW_OG_W + $w * 0.5) / 2), 335, $acc);

    if ($s['sub'] !== '') sw_og_center($img, (string) $s['sub'], $med, 40, 410, $muted, $maxW, 20);
    if ($s['extra'] !== '') sw_og_center($img, (string) $s['extra'], $med, 32, 468, $gold, $maxW, 18);

    sw_og_divider($img, 530, 260, '#8F1D14');
    sw_og_center($img, 'Silberwacht · WoW 3.3.5a mit Bots', $med, 20, 572, sw_og_hex($img, '#CDBFA4', 40), $maxW, 14);
    return $img;
}

/** Zeitungsausgabe: Titelbild (falls vorhanden) als Hintergrund, Kopfzeile „Azeroth-Kurier“, Schlagzeile unten. */
function sw_og_render_zeitung(WP_Post $p) {
    $bold = sw_og_font(true);
    $med = sw_og_font(false) ?: $bold;
    if ($bold === '' || !function_exists('imagettftext')) return null;
    $thumb = get_post_thumbnail_id($p);
    $src = $thumb ? get_attached_file($thumb) : '';
    $photo = ($src && is_readable($src) && filesize($src) < 15 * MB_IN_BYTES) ? @imagecreatefromstring((string) file_get_contents($src)) : false;
    $hasPhoto = $photo !== false;
    $img = $hasPhoto ? imagecreatetruecolor(SW_OG_W, SW_OG_H) : sw_og_base();
    if ($hasPhoto) {
        // „cover“-Zuschnitt auf 1200×630
        $sw = imagesx($photo); $sh = imagesy($photo);
        $scale = max(SW_OG_W / $sw, SW_OG_H / $sh);
        $cw = (int) (SW_OG_W / $scale); $ch = (int) (SW_OG_H / $scale);
        imagecopyresampled($img, $photo, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), SW_OG_W, SW_OG_H, $cw, $ch);
        imagedestroy($photo);
        imagealphablending($img, true);
        // oben und unten abdunkeln, damit die Schrift lesbar bleibt
        for ($y = 0; $y < SW_OG_H; $y++) {
            $t = $y / SW_OG_H;
            $a = $t < 0.36 ? (int) (8 + 119 * (($t / 0.36) ** 2.5)) : ($t > 0.42 ? 127 - (int) (112 * min(1, ($t - 0.42) / 0.4)) : 127);
            if ($a < 127) imageline($img, 0, $y, SW_OG_W, $y, imagecolorallocatealpha($img, 16, 13, 10, max(0, $a)));
        }
        sw_og_frame($img);
    }
    $gold = sw_og_hex($img, '#E2B04A');
    $text = sw_og_hex($img, '#F1E6CF');
    $muted = sw_og_hex($img, '#CDBFA4');
    $maxW = SW_OG_W - 180;

    $shadow = imagecolorallocatealpha($img, 0, 0, 0, 30);
    foreach ([[$shadow, 2], [$gold, 0]] as [$col, $o]) {
        sw_og_center($img, 'Azeroth-Kurier', $bold, 54, 112 + $o, $col, $maxW - $o, 30);
    }
    foreach ([[$shadow, 2], [$muted, 0]] as [$col, $o]) {
        sw_og_center($img, wp_date('l, j. F Y', get_post_time('U', true, $p)), $med, 24, 152 + $o, $col, $maxW, 14);
    }

    $head = (string) preg_replace('/^Azeroth-Kurier:\s*/u', '', wp_strip_all_tags(get_the_title($p)));
    $size = 58;
    $lines = sw_og_wrap($head, $bold, $size, $maxW, 3);
    if (count($lines) === 3) { $size = 48; $lines = sw_og_wrap($head, $bold, $size, $maxW, 3); }
    $lh = (int) ($size * 1.28);
    $y = SW_OG_H - 78 - $lh * (count($lines) - 1);
    if (!$hasPhoto) $y = max($y, 300);
    sw_og_divider($img, $y - $lh + 2, 200);
    foreach ($lines as $i => $ln) {
        $w = sw_og_text_w($size, $bold, $ln);
        imagettftext($img, $size, 0, (int) ((SW_OG_W - $w) / 2) + 2, $y + $i * $lh + 2, imagecolorallocatealpha($img, 0, 0, 0, 40), $bold, $ln);
        imagettftext($img, $size, 0, (int) ((SW_OG_W - $w) / 2), $y + $i * $lh, $text, $bold, $ln);
    }
    return $img;
}
