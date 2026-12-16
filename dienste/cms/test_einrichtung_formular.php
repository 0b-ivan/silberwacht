<?php
// Probelauf ohne WordPress: sw_ei_formular_fuellen() – Eingaben nach einem Fehler behalten.
//   docker run --rm -v "$PWD:/d:ro" --entrypoint php silberwacht-cms:latest /d/test_einrichtung_formular.php
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_textarea($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
$q = file_get_contents(__DIR__ . '/sw-einrichtung.php');
preg_match('/(function sw_ei_formular_fuellen.*?)\nfunction sw_ei_seite/s', $q, $m) or exit("Funktion nicht gefunden\n");
eval($m[1]);
$fehler = 0;
function pruefe(string $name, bool $ok) { global $fehler; echo ($ok ? "ok    " : "FEHLER ") . $name . "\n"; if (!$ok) $fehler++; }

// 1. Das Admin-Formular aus dem Screenshot
$admin = '<input type="hidden" name="sw_ei_schritt" value="admin"><input type="hidden" name="sw_ei_csrf" value="abc">'
  . '<label>Kontoname<input name="name" value="" maxlength="16" required></label>'
  . '<label>Passwort<input type="password" name="pw" maxlength="16" required></label>'
  . '<label>E-Mail<input type="email" name="mail" value="alt@x.de"></label>';
$h = sw_ei_formular_fuellen($admin, ['sw_ei_schritt' => 'admin', 'sw_ei_csrf' => 'neu', 'name' => 'Ivan', 'pw' => 'geheim12', 'mail' => 'ivan@example.org']);
pruefe('Name bleibt', str_contains($h, 'name="name" maxlength="16" required value="Ivan"') || str_contains($h, 'value="Ivan"'));
pruefe('E-Mail ersetzt den alten Entwurf', str_contains($h, 'ivan@example.org') && !str_contains($h, 'alt@x.de'));
pruefe('Passwort wird NICHT zurückgeschrieben', !str_contains($h, 'geheim12'));
pruefe('CSRF und Schritt unverändert', str_contains($h, 'value="abc"') && str_contains($h, 'value="admin"'));

// 2. Sonderzeichen werden maskiert
$h = sw_ei_formular_fuellen('<input name="x" value="a">', ['x' => '"><script>alert(1)</script>']);
pruefe('Anführungszeichen und Tags maskiert', !str_contains($h, '<script>') && str_contains($h, '&quot;&gt;&lt;script&gt;'));

// 3. Radio, Haken, Auswahl, Textfeld mit Zeilen, Feld mit Klammern
$f = '<input type="radio" name="wechsel" value="auto" checked><input type="radio" name="wechsel" value="hand">'
   . '<input type="checkbox" name="sprachchat" value="1" checked><input type="checkbox" name="schankraum" value="1">'
   . '<select name="realm_typ"><option value="0" selected>PvE</option><option value="1">PvP</option></select>'
   . '<textarea name="willkommen" rows="3">alt</textarea><input type="checkbox" name="sys[handel]" value="1"><input type="checkbox" name="sys[bank]" value="1" checked>';
$h = sw_ei_formular_fuellen($f, ['wechsel' => 'hand', 'schankraum' => '1', 'realm_typ' => '1', 'willkommen' => "Hallo\nWelt", 'sys' => ['handel' => '1']]);
pruefe('Radio: Auswahl wechselt', preg_match('/value="auto"\s*>/', $h) && preg_match('/value="hand" checked>/', $h));
pruefe('Haken: abgewählt und angehakt', !preg_match('/name="sprachchat" value="1" checked/', $h) && preg_match('/name="schankraum" value="1" checked/', $h));
pruefe('Auswahlfeld', preg_match('/value="1" selected>PvP/', $h) && !preg_match('/value="0" selected/', $h));
pruefe('Textfeld mit Zeilen', str_contains($h, ">Hallo\nWelt</textarea>"));
pruefe('Feld mit Klammern (sys[...])', preg_match('/name="sys\[handel\]" value="1" checked/', $h) && !preg_match('/name="sys\[bank\]" value="1" checked/', $h));

// 4. Felder, die nicht abgeschickt wurden, bleiben unberührt (z. B. anderer Schritt)
$h = sw_ei_formular_fuellen('<input name="a" value="bleibt"><textarea name="b">bleibt</textarea>', ['c' => 'x']);
pruefe('nicht gesendete Felder unverändert', str_contains($h, 'value="bleibt"') && str_contains($h, '>bleibt</textarea>'));

// 5. Code-Dialog
$h = sw_ei_formular_fuellen('<input name="sw_ei_code" autocomplete="off" placeholder="XXXX" required autofocus>', ['sw_ei_code' => 'ABCD-1234']);
pruefe('Code-Feld behält die Eingabe', str_contains($h, 'value="ABCD-1234"'));
echo $fehler ? "\n$fehler Fehler\n" : "\nalle Proben bestanden\n";
exit($fehler ? 1 : 0);
