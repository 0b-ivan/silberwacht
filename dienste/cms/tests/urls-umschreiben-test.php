<?php
// Probelauf ohne WordPress: sw_site_urls_umschreiben() (sw-site.php) – eigene Adressen auf die der Anfrage umschreiben, ohne doppelten Port.
//   php tests/urls-umschreiben-test.php
$q = file_get_contents(__DIR__ . '/../sw-site.php');
preg_match('/(function sw_site_urls_umschreiben.*?\n\}\n)/s', $q, $m) or exit("Funktion nicht gefunden\n");
eval($m[1]);
$fehler = 0;
function pruefe(string $name, $ist, $soll) { global $fehler; $ok = $ist === $soll; echo ($ok ? "ok    " : "FEHLER ") . $name . ($ok ? '' : "\n   ist:  $ist\n   soll: $soll") . "\n"; if (!$ok) $fehler++; }
$h = ['127.0.0.1', 'web', 'localhost', 'meine-domain.de'];

pruefe('eigener Port der Anfrage: kein doppelter Port (der gemeldete Fehler)',
    sw_site_urls_umschreiben('<img src="http://127.0.0.1:18080/a.webp">', 'http', '172.22.3.47:18080', $h), '<img src="http://172.22.3.47:18080/a.webp">');
pruefe('ohne Port in der alten Adresse', sw_site_urls_umschreiben('http://127.0.0.1/a', 'http', '172.22.3.47:18080', $h), 'http://172.22.3.47:18080/a');
pruefe('Anfrage ohne Port (Port 80): alter Port der Website verschwindet nicht fremd', sw_site_urls_umschreiben('http://127.0.0.1/a', 'http', 'meine-domain.de', $h), 'http://meine-domain.de/a');
pruefe('anderer Dienst-Port bleibt, nur der Host wechselt (Playermap :8090)',
    sw_site_urls_umschreiben('http://127.0.0.1:8090/karte', 'http', '172.22.3.47:18080', $h), 'http://172.22.3.47:8090/karte');
pruefe('anderer Dienst-Port bei Anfrage ohne Port', sw_site_urls_umschreiben('http://127.0.0.1:8090/karte', 'https', 'meine-domain.de', $h), 'https://meine-domain.de:8090/karte');
pruefe('JSON-maskiert', sw_site_urls_umschreiben('{"u":"http:\/\/127.0.0.1:18080\/a"}', 'http', '172.22.3.47:18080', $h), '{"u":"http:\/\/172.22.3.47:18080\/a"}');
pruefe('URL-kodiert', sw_site_urls_umschreiben('x=http%3A%2F%2F127.0.0.1%3A18080%2Fa', 'http', '172.22.3.47:18080', $h), 'x=http%3A%2F%2F172.22.3.47%3A18080%2Fa');
pruefe('fremde Hosts bleiben', sw_site_urls_umschreiben('http://example.com/a http://127.0.0.10/b', 'http', '172.22.3.47:18080', $h), 'http://example.com/a http://127.0.0.10/b');
pruefe('interner Host web', sw_site_urls_umschreiben('http://web/zeitung', 'http', 'meine-domain.de', $h), 'http://meine-domain.de/zeitung');
pruefe('gleiche Adresse bleibt', sw_site_urls_umschreiben('http://127.0.0.1:18080/a', 'http', '127.0.0.1:18080', $h), 'http://127.0.0.1:18080/a');
pruefe('keine Hosts', sw_site_urls_umschreiben('http://127.0.0.1/a', 'http', 'x:1', []), 'http://127.0.0.1/a');
exit($fehler ? 1 : 0);
