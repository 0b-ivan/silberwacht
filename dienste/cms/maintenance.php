<?php
/*
 * Silberwacht: WordPress-Wartungsseite (SW-732). WordPress zeigt sie statt „Briefly unavailable for scheduled maintenance“,
 * solange die Datei .maintenance liegt (automatisches Update, Plugin-/Sprachupdate). Init.sh kopiert sie nach
 * wp-content/maintenance.php. Die große Wartungsseite der Torwache (dienste/web/wartung) zeigt Caddy nur, wenn WordPress
 * gar nicht antwortet – hier antwortet WordPress selbst mit 503, darum eine eigene kleine Seite im selben Stil.
 * Ohne WordPress-Funktionen: wird vor dem Laden von WordPress ausgeführt.
 */
http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
header('Retry-After: 60');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta http-equiv="refresh" content="30">
<title>Silberwacht – gleich wieder da</title>
<style>
	html, body { margin: 0; min-height: 100%; }
	body { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box;
		background: #0f0c09; color: #F1E6CF; font: 17px/1.55 "Fira Sans", system-ui, -apple-system, "Segoe UI", sans-serif; }
	main { max-width: 34rem; text-align: center; }
	h1 { margin: 0 0 .4em; color: #E2B04A; font: 600 1.9rem/1.2 Georgia, "Times New Roman", serif; letter-spacing: .02em; }
	p { margin: .4em 0; color: #CDBFA4; }
	.zier { width: 6rem; height: 1px; margin: 1.1em auto; background: linear-gradient(90deg, transparent, #E2B04A, transparent); }
	a { color: #E2B04A; }
</style>
</head>
<body>
<main>
	<h1>Silberwacht – gleich wieder da</h1>
	<p>Die Website wird gerade auf den neuesten Stand gebracht.</p>
	<p>Das dauert meist nur einen Augenblick. Die Seite lädt sich von selbst neu.</p>
	<div class="zier"></div>
	<p><a href="/">Jetzt neu laden</a></p>
</main>
</body>
</html>
