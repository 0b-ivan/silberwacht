/*
 * mod-sw-schankraum – Handel aus dem Schankraum (SW-824).
 *
 * Die Website (features/schankraum-handel.php) legt Handelsrufe aus dem Handelskanal als Angebote an
 * (sw_handel_angebot) und schreibt Gebote darauf (sw_handel_gebot, status 'offen') – von Spielern über den Knopf
 * „Bieten“, von Bots über ihren eigenen Takt. Diese Datei arbeitet die offenen Gebote im Weltthread ab:
 *
 *   - Verkäufer muss im Spiel sein und die Ware (ungebunden, in den Taschen) noch haben, sonst abgelehnt.
 *   - Preis: Stückpreis aus dem Ruf, sonst Marktwert (günstigster Sofortkauf im Auktionshaus der Fraktion, sonst
 *     Händlerpreis × 3). Der Verkäufer nimmt an, wenn das Gebot seine Untergrenze (85–100 % des Verlangten) erreicht,
 *     sonst lehnt er mit Gegenangebot (= verlangt) ab.
 *   - Käufer Spieler: Gold wird geprüft (online im Spiel, sonst characters.money); die Ware kommt per Post mit
 *     Nachnahme vom Verkäufer – gezahlt wird beim Öffnen. Käufer Bot: Gold gegen Ware sofort (Bots lesen keine Post).
 *   - Nachnahme: Das Gold, das der Käufer beim Öffnen zahlt, kommt als Brief zum Bot; NachnahmeEinziehen bucht es alle
 *     30 s auf den Bot um (Bots lesen keine Post).
 *   - SW-829 Spenden (sw_handel_spende): Gold von einem eigenen Charakter an Spieler oder Bot, per Brief.
 *   - Verkaufen tun nur Zufallsbots (Konto RNDBOT…); Rufe echter Spieler werden kein Handel über die Website.
 *   - Antwort steht im Gebot (antwort, gegen) – die Website zeigt sie im Verlauf; ist der Käufer im Spiel, flüstert
 *     ihm der Verkäufer.
 *
 * Schalter: SwSchankraum.Handel (Vorgabe 0), SwSchankraum.Handel.TaktMs.
 */
#include "SwSchankraum.h"
#include "AuctionHouseMgr.h"
#include "Bag.h"
#include "Config.h"
#include "DatabaseEnv.h"
#include "GameTime.h"
#include "Item.h"
#include "Log.h"
#include "Mail.h"
#include "ObjectAccessor.h"
#include "ObjectMgr.h"
#include "Player.h"
#include "Random.h"
#include "ScriptMgr.h"
#include <algorithm>
#include <string>

namespace
{
    bool gAn = false;
    bool gSpende = false;   // SW-829: Tabelle sw_handel_spende vorhanden
    uint32 gTaktMs = 3000;

    std::string Geld(uint64 k)
    {
        std::string s;
        if (k >= 10000)
            s += std::to_string(k / 10000) + "g ";
        if (k % 10000 >= 100)
            s += std::to_string(k % 10000 / 100) + "s ";
        if (k % 100 || s.empty())
            s += std::to_string(k % 100) + "k ";
        s.pop_back();
        return s;
    }

    uint64 Marktwert(Player* v, ItemTemplate const* p)
    {
        uint64 best = 0;
        if (AuctionHouseObject* ah = sAuctionMgr->GetAuctionsMap(v->GetFaction()))
            for (auto const& [id, e] : ah->GetAuctions())
            {
                if (!e || e->item_template != p->ItemId || !e->buyout || !e->itemCount)
                    continue;
                uint64 const unit = e->buyout / e->itemCount;
                if (!best || unit < best)
                    best = unit;
            }
        if (!best)
            best = std::max<uint64>({ uint64(p->SellPrice) * 3, uint64(p->BuyPrice) / 2, 1 });
        return best;
    }

    // Ungebundene Ware in den Taschen (ohne Bank, ohne Handelsfenster)
    uint32 Vorrat(Player* p, uint32 entry)
    {
        uint32 n = 0;
        auto zaehle = [&](Item* it)
        {
            if (it && it->GetEntry() == entry && !it->IsSoulBound() && !it->IsInTrade())
                n += it->GetCount();
        };
        for (uint8 s = INVENTORY_SLOT_ITEM_START; s < INVENTORY_SLOT_ITEM_END; ++s)
            zaehle(p->GetItemByPos(INVENTORY_SLOT_BAG_0, s));
        for (uint8 b = INVENTORY_SLOT_BAG_START; b < INVENTORY_SLOT_BAG_END; ++b)
            if (Bag* bag = p->GetBagByPos(b))
                for (uint32 s = 0; s < bag->GetBagSize(); ++s)
                    zaehle(bag->GetItemByPos(uint8(s)));
        return n;
    }

    std::string WarenName(ItemTemplate const* p)
    {
        std::string n = p->Name1;
        if (ItemLocale const* il = sObjectMgr->GetItemLocale(p->ItemId))
            ObjectMgr::GetLocaleString(il->Name, LOCALE_deDE, n);
        return n;
    }

    char const* const BETREFF = "Dein Kauf aus dem Schankraum";
    char const* const GESCHENK = "Ein Geschenk aus dem Schankraum";   // SW-829

    // Nur Zufallsbots (Konto RNDBOT…) verkaufen von selbst – nie Spieler oder die Bots ihrer Konten.
    bool IstZufallsbot(Player* p)
    {
        if (!p || !p->GetSession())
            return false;
        QueryResult r = LoginDatabase.Query("SELECT 1 FROM account WHERE id = {} AND username LIKE 'RNDBOT%'", p->GetSession()->GetAccountId());
        return r != nullptr;
    }

    // Zahlt der Käufer die Nachnahme, schickt das Spiel das Gold per Post an den Verkäufer (Betreff wie der Kauf,
    // Prüfmaske COD_PAYMENT). Bots lesen keine Post: das Gold hier aus dem Brief nehmen, wie „Geld nehmen“ im Briefkasten.
    void NachnahmeEinziehen()
    {
        std::string b = BETREFF, g = GESCHENK;
        CharacterDatabase.EscapeString(b);
        CharacterDatabase.EscapeString(g);
        QueryResult r = CharacterDatabase.Query("SELECT id, receiver FROM mail WHERE money > 0 AND deliver_time <= UNIX_TIMESTAMP() "
                                                "AND ((checked & {}) AND subject = '{}' OR subject = '{}') LIMIT 50",
                                                uint32(MAIL_CHECK_MASK_COD_PAYMENT), b, g);
        if (!r)
            return;
        do
        {
            uint32 const id = (*r)[0].Get<uint32>(), an = (*r)[1].Get<uint32>();
            Player* bot = ObjectAccessor::FindPlayerByLowGUID(an);
            if (!bot || !bot->IsInWorld() || !IstZufallsbot(bot))
                continue;   // offline: beim nächsten Mal; Spieler holen ihr Gold selbst
            Mail* m = bot->GetMail(id);
            if (!m || m->state == MAIL_STATE_DELETED || !m->money)
                continue;
            uint32 const geld = m->money;
            if (!bot->ModifyMoney(int32(geld), false))
                continue;
            m->money = 0;
            m->state = m->items.empty() ? MAIL_STATE_DELETED : MAIL_STATE_CHANGED;
            bot->m_mailsUpdated = true;
            CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
            bot->SaveGoldToDB(trans);
            trans->Append("UPDATE mail SET money = 0 WHERE id = {}", id);
            CharacterDatabase.CommitTransaction(trans);
            LOG_INFO("module", "SwSchankraum Handel: Gold {} an {} verbucht (Brief {})", geld, bot->GetName(), id);
        } while (r->NextRow());
    }

    void Gesendet(uint32 id, char const* status, std::string const& antwort)
    {
        std::string a = antwort.substr(0, 250);
        CharacterDatabase.EscapeString(a);
        CharacterDatabase.Execute("UPDATE sw_handel_spende SET status = '{}', antwort = '{}', erledigt = UNIX_TIMESTAMP() "
                                  "WHERE id = {} AND status = 'offen'", status, a, id);
    }

    // SW-829: Gold verschenken. Abbuchen beim Schenkenden (im Spiel direkt, sonst in der DB), dann ein Brief mit dem Gold
    // an den Empfänger – Spieler holen es aus dem Briefkasten, Zufallsbots bekommen es über NachnahmeEinziehen.
    void Spenden()
    {
        QueryResult r = CharacterDatabase.Query("SELECT id, von, an, betrag, gruss FROM sw_handel_spende WHERE status = 'offen' ORDER BY id LIMIT 10");
        if (!r)
            return;
        do
        {
            Field* f = r->Fetch();
            uint32 const id = f[0].Get<uint32>(), von = f[1].Get<uint32>(), an = f[2].Get<uint32>();
            uint64 const betrag = f[3].Get<uint64>();
            std::string const gruss = f[4].Get<std::string>();
            if (!betrag || betrag > MAX_MONEY_AMOUNT || von == an)
            {
                Gesendet(id, "fehler", "Ungültiger Betrag.");
                continue;
            }
            QueryResult e = CharacterDatabase.Query("SELECT name FROM characters WHERE guid = {} AND deleteDate IS NULL", an);
            if (!e)
            {
                Gesendet(id, "fehler", "Den Empfänger gibt es nicht mehr.");
                continue;
            }
            std::string const anName = (*e)[0].Get<std::string>();
            std::string vonName;
            Player* s = ObjectAccessor::FindPlayerByLowGUID(von);
            if (s && s->IsInWorld())
            {
                if (s->GetMoney() < betrag)
                {
                    Gesendet(id, "fehler", "Dafür reicht das Gold nicht (" + Geld(s->GetMoney()) + ").");
                    continue;
                }
                s->ModifyMoney(-int32(betrag));
                CharacterDatabaseTransaction t = CharacterDatabase.BeginTransaction();
                s->SaveGoldToDB(t);
                CharacterDatabase.CommitTransaction(t);
                vonName = s->GetName();
            }
            else
            {
                QueryResult m = CharacterDatabase.Query("SELECT money, name, online FROM characters WHERE guid = {}", von);
                if (!m || (*m)[2].Get<uint8>())
                {
                    Gesendet(id, "fehler", "Der Charakter ist gerade nicht erreichbar – gleich noch einmal.");
                    continue;
                }
                uint32 const vorher = (*m)[0].Get<uint32>();
                vonName = (*m)[1].Get<std::string>();
                if (vorher < betrag)
                {
                    Gesendet(id, "fehler", "Dafür reicht das Gold nicht (" + Geld(vorher) + ").");
                    continue;
                }
                CharacterDatabase.DirectExecute("UPDATE characters SET money = money - {} WHERE guid = {} AND online = 0 AND money = {}", betrag, von, vorher);
                QueryResult n = CharacterDatabase.Query("SELECT money FROM characters WHERE guid = {}", von);
                if (!n || uint64((*n)[0].Get<uint32>()) + betrag != vorher)
                {
                    Gesendet(id, "fehler", "Der Charakter hat sich gerade angemeldet – bitte noch einmal.");
                    continue;
                }
            }
            Player* k = ObjectAccessor::FindPlayerByLowGUID(an);
            CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
            MailDraft(GESCHENK, (gruss.empty() ? std::string() : "„" + gruss + "“\n\n") + vonName + " schenkt dir " + Geld(betrag) + ".")
                .AddMoney(uint32(betrag))
                .SendMailTo(trans, MailReceiver(k, an), MailSender(MAIL_NORMAL, von), MAIL_CHECK_MASK_NONE);
            CharacterDatabase.CommitTransaction(trans);
            Gesendet(id, "gesendet", Geld(betrag) + " sind per Post zu " + anName + " unterwegs.");
            LOG_INFO("module", "SwSchankraum Spende: {} schenkt {} {} Kupfer (Spende {})", vonName, anName, betrag, id);
        } while (r->NextRow());
    }

    void Ergebnis(uint32 id, char const* status, std::string const& antwort, uint64 gegen = 0)
    {
        std::string a = antwort.substr(0, 250);
        CharacterDatabase.EscapeString(a);
        CharacterDatabase.Execute("UPDATE sw_handel_gebot SET status = '{}', antwort = '{}', gegen = {}, erledigt = UNIX_TIMESTAMP() "
                                  "WHERE id = {} AND status = 'offen'", status, a, gegen, id);
    }

    void Fluestern(Player* von, Player* an, std::string const& text)
    {
        if (von && an && an->IsInWorld() && an->GetSession() && !an->GetSession()->IsHeadless())
            von->Whisper(text, LANG_UNIVERSAL, an);
    }

    void Abarbeiten()
    {
        QueryResult r = CharacterDatabase.Query(
            "SELECT g.id, g.angebot, g.kaeufer, g.ist_bot, g.anzahl, g.preis, a.verkaeufer, a.entry, a.rest, a.preis_stueck, "
            "a.status, a.bis, a.art FROM sw_handel_gebot g JOIN sw_handel_angebot a ON a.id = g.angebot "
            "WHERE g.status = 'offen' ORDER BY g.id LIMIT 10");
        if (!r)
            return;
        uint32 const jetzt = uint32(GameTime::GetGameTime().count());
        do
        {
            Field* f = r->Fetch();
            uint32 const id = f[0].Get<uint32>(), angebot = f[1].Get<uint32>(), kGuid = f[2].Get<uint32>();
            bool const kBot = f[3].Get<uint8>() != 0;
            uint32 const anzahl = f[4].Get<uint32>();
            uint64 const preis = f[5].Get<uint64>();
            uint32 const vGuid = f[6].Get<uint32>(), entry = f[7].Get<uint32>(), rest = f[8].Get<uint32>();
            uint64 const stueck = f[9].Get<uint64>();
            std::string const aStatus = f[10].Get<std::string>();
            uint32 const bis = f[11].Get<uint32>();
            if (f[12].Get<std::string>() != "wts")
            {
                Ergebnis(id, "fehler", "Auf Kaufgesuche bieten geht noch nicht.");
                continue;
            }
            if (aStatus != "offen" || bis < jetzt)
            {
                Ergebnis(id, "abgelehnt", aStatus == "verkauft" ? "Schon verkauft." : "Das Angebot gilt nicht mehr.");
                continue;
            }
            ItemTemplate const* p = sObjectMgr->GetItemTemplate(entry);
            if (!p || !anzahl || anzahl > rest || kGuid == vGuid)
            {
                Ergebnis(id, "fehler", !p ? "Unbekannte Ware." : anzahl > rest ? "So viel ist nicht mehr da." : "Ungültiges Gebot.");
                continue;
            }
            Player* v = ObjectAccessor::FindPlayerByLowGUID(vGuid);
            if (!v || !v->IsInWorld())
            {
                Ergebnis(id, "abgelehnt", "Der Verkäufer ist gerade nicht im Spiel.");
                continue;
            }
            if (!IstZufallsbot(v))
            {
                CharacterDatabase.Execute("UPDATE sw_handel_angebot SET status = 'weg' WHERE id = {}", angebot);
                Ergebnis(id, "abgelehnt", "Mit Spielern handelt man selbst – flüster " + v->GetName() + " an.");
                continue;
            }
            uint32 const da = Vorrat(v, entry);
            if (da < anzahl)
            {
                if (!da)
                    CharacterDatabase.Execute("UPDATE sw_handel_angebot SET status = 'weg', rest = 0 WHERE id = {}", angebot);
                Ergebnis(id, "abgelehnt", da ? "Hab nur noch " + std::to_string(da) + " davon." : "Hab ich leider nicht mehr.");
                continue;
            }
            uint64 const verlangt = (stueck ? stueck : Marktwert(v, p)) * anzahl;
            uint64 const minimum = uint64(double(verlangt) * frand(0.85f, 1.0f));
            Player* k = ObjectAccessor::FindPlayerByLowGUID(kGuid);
            if (preis < minimum)
            {
                std::string const t = "Für " + Geld(preis) + " geb ich's nicht her – " + Geld(verlangt) + " und wir sind im Geschäft.";
                Ergebnis(id, "abgelehnt", t, verlangt);
                Fluestern(v, k, t);
                continue;
            }
            // Gold des Käufers
            uint64 gold = 0;
            if (k && k->IsInWorld())
                gold = k->GetMoney();
            else if (kBot)
            {
                Ergebnis(id, "abgelehnt", "Der Käufer ist gerade nicht im Spiel.");
                continue;
            }
            else if (QueryResult m = CharacterDatabase.Query("SELECT money FROM characters WHERE guid = {}", kGuid))
                gold = m->Fetch()[0].Get<uint32>();
            if (gold < preis)
            {
                Ergebnis(id, "abgelehnt", "Dafür reicht dein Gold nicht (" + Geld(gold) + ").");
                continue;
            }
            if (kBot)
            {
                ItemPosCountVec ziel;
                if (!k || k->CanStoreNewItem(NULL_BAG, NULL_SLOT, ziel, entry, anzahl) != EQUIP_ERR_OK)
                {
                    Ergebnis(id, "abgelehnt", "Kein Platz in den Taschen.");
                    continue;
                }
                v->DestroyItemCount(entry, anzahl, true);
                if (Item* it = k->StoreNewItem(ziel, entry, true))
                    k->SendNewItem(it, anzahl, true, false);
                k->ModifyMoney(-int32(preis));
                v->ModifyMoney(int32(preis));
                Ergebnis(id, "angenommen", "Abgemacht – " + std::to_string(anzahl) + "× " + WarenName(p) + " für " + Geld(preis) + ".");
            }
            else
            {
                // Post mit Nachnahme: Stapel nach Stapelgröße, höchstens 12 Anhänge
                uint32 const stapel = std::max<uint32>(1, p->GetMaxStackSize());
                if ((anzahl + stapel - 1) / stapel > MAX_MAIL_ITEMS)
                {
                    Ergebnis(id, "fehler", "So viel passt nicht in einen Brief.");
                    continue;
                }
                v->DestroyItemCount(entry, anzahl, true);
                CharacterDatabaseTransaction trans = CharacterDatabase.BeginTransaction();
                MailDraft brief(BETREFF,
                                std::to_string(anzahl) + "× " + WarenName(p) + " von " + v->GetName() + ".\nNachnahme: " + Geld(preis) +
                                    " – beim Öffnen der Post zu zahlen.");
                for (uint32 noch = anzahl; noch;)
                {
                    uint32 const n = std::min(noch, stapel);
                    if (Item* it = Item::CreateItem(entry, n, v))
                    {
                        it->SaveToDB(trans);
                        brief.AddItem(it);
                    }
                    noch -= n;
                }
                brief.AddCOD(uint32(std::min<uint64>(preis, MAX_MONEY_AMOUNT)));
                brief.SendMailTo(trans, MailReceiver(k, kGuid), MailSender(v), MAIL_CHECK_MASK_COD_PAYMENT);
                CharacterDatabase.CommitTransaction(trans);
                std::string const t = "Abgemacht! " + std::to_string(anzahl) + "× " + WarenName(p) + " ist per Post unterwegs – Nachnahme " +
                                      Geld(preis) + ".";
                Ergebnis(id, "angenommen", t);
                Fluestern(v, k, t);
            }
            CharacterDatabase.Execute("UPDATE sw_handel_angebot SET rest = rest - LEAST(rest, {0}), "
                                      "status = IF(rest = 0, 'verkauft', status) WHERE id = {1}", anzahl, angebot);
            LOG_INFO("module", "SwSchankraum Handel: {} kauft von {} {}× {} für {} ({})", kGuid, v->GetName(), anzahl, entry, preis,
                     kBot ? "Bot" : "Post");
        } while (r->NextRow());
    }

    class SwSchankraumHandelWelt : public WorldScript
    {
    public:
        SwSchankraumHandelWelt() : WorldScript("SwSchankraumHandelWelt", { WORLDHOOK_ON_STARTUP, WORLDHOOK_ON_UPDATE }) { }

        void OnStartup() override
        {
            gAn = sConfigMgr->GetOption<bool>("SwSchankraum.Handel", false);
            gTaktMs = std::clamp<uint32>(sConfigMgr->GetOption<uint32>("SwSchankraum.Handel.TaktMs", 3000), 500, 60000);
            if (gAn && !CharacterDatabase.Query("SHOW TABLES LIKE 'sw_handel_gebot'"))
            {
                LOG_ERROR("module", "SwSchankraum Handel: Tabelle sw_handel_gebot fehlt – Handel aus");
                gAn = false;
            }
            gSpende = gAn && CharacterDatabase.Query("SHOW TABLES LIKE 'sw_handel_spende'");
            if (gAn)
                LOG_INFO("module", "SwSchankraum Handel an (Takt {} ms, Spenden {})", gTaktMs, gSpende ? "an" : "aus");
        }

        void OnUpdate(uint32 diff) override
        {
            if (!gAn || (ms += diff) < gTaktMs)
                return;
            ms = 0;
            Abarbeiten();
            if (gSpende)
                Spenden();
            if (++takte * gTaktMs >= 30000)
            {
                takte = 0;
                NachnahmeEinziehen();
            }
        }

    private:
        uint32 ms = 0;
        uint32 takte = 0;
    };
}

void SwSchankraum::AddHandel()
{
    new SwSchankraumHandelWelt();
}
