SET NAMES utf8mb4;
-- Spieltest TBC mit echtem Client (20.11.2026): „Ein Ablenkungsmanöver für Akama“ (10985, Xi'ri) zeigte im
-- Fortschrittsfenster den englischen Text, weil die deutsche Fassung fehlt (auch beim toten Doppel 13429).
INSERT INTO quest_request_items_locale (ID, locale, CompletionText, VerifiedBuild) VALUES
  (10985, 'deDE', '<Xi''ri nimmt Eure Anwesenheit wahr.>', 0),
  (13429, 'deDE', '<Xi''ri nimmt Eure Anwesenheit wahr.>', 0)
ON DUPLICATE KEY UPDATE CompletionText = VALUES(CompletionText);
