// Seite "Ruhm & Shop" (SW-807): Ruhmespunkte, Shop, Bestellungen, Konten und Preis-Check.
// Früher wp-admin → Website-Pflege → Statistik. Daten aus WordPress (dienste/cms/features/statistik.php),
// REST sw/v1/vw/ruhm-statistik über /api/wpseite/ruhm-statistik. Zahlen werden 10 Minuten zwischengespeichert.
import React, { useState, useEffect, useCallback } from 'react';
import { api } from '../api.js';
import { toast } from '../toast.js';

const box = { background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--radius)', padding: 18, marginBottom: 16 };
const h3 = { margin: '0 0 12px', fontSize: 15, color: 'var(--gold)' };
const zahl = (n) => Number(n || 0).toLocaleString('de-DE', { maximumFractionDigits: 0 });
const dez = (n) => Number(n || 0).toLocaleString('de-DE', { maximumFractionDigits: 1 });
const stand = (ts) => new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });

function Kasten({ titel, children }) {
  return <div style={box}><h3 style={h3}>{titel}</h3>{children}</div>;
}

function Tabelle({ kopf, leer, children }) {
  const zeilen = React.Children.toArray(children);
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead><tr>{kopf.map((k, i) => <th key={i}>{k}</th>)}</tr></thead>
        <tbody>{zeilen.length ? zeilen : <tr><td colSpan={kopf.length} className="td-muted">{leer}</td></tr>}</tbody>
      </table>
    </div>
  );
}

export default function RuhmStatistikPage() {
  const [d, setD] = useState(null);
  const [fehler, setFehler] = useState('');
  const [busy, setBusy] = useState(false);

  const laden = useCallback(async () => {
    try { setD(await api.wpSeite('ruhm-statistik')); setFehler(''); } catch (e) { setFehler(e.message); }
  }, []);
  useEffect(() => { laden(); }, [laden]);

  const neu = async () => {
    setBusy(true);
    try { setD(await api.wpSeite('ruhm-statistik', 'neu', 'POST', {})); setFehler(''); toast('Neu berechnet'); } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };

  const kpis = d ? [
    ...(d.mycred ? [
      [zahl(d.umlauf), `Ruhmespunkte im Umlauf · Konten mit Guthaben: ${zahl(d.halter)}`],
      [zahl(d.heute), 'heute verdient'],
      [zahl(d.tage7), 'in 7 Tagen verdient'],
      [zahl(d.shop.tage7), 'in 7 Tagen im Shop ausgegeben'],
    ] : []),
    ...(d.woo ? [[`${zahl(d.bestellungen.tage7)} / ${zahl(d.bestellungen.tage30)}`, 'Bestellungen 7 / 30 Tage']] : []),
    [zahl(d.konten.gesamt), `registrierte Konten${d.konten.neu7 ? ` (+${d.konten.neu7} in 7 Tagen)` : ''}`],
    ...(d.konten.aktiv7 !== null ? [[zahl(d.konten.aktiv7), 'aktive Spieler (Login in 7 Tagen)']] : []),
  ] : [];

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <h2 className="page-title">Ruhm &amp; Shop</h2>
          <p className="page-sub">Ruhmespunkte, Shop, Bestellungen, Konten und Preis-Check der Website</p>
        </div>
        <button className="btn btn-primary" disabled={busy || !d} onClick={neu}>{busy ? 'Rechne …' : 'Jetzt neu berechnen'}</button>
      </div>

      {fehler && <div className="alert alert-error">{fehler} <button className="btn btn-ghost btn-xs" onClick={laden}>Nochmal</button></div>}
      {!d && !fehler && <div className="loading-text">Lade …</div>}

      {d && (
        <>
          <p className="td-muted">Stand {stand(d.stand)} Uhr (wird 10 Minuten zwischengespeichert)</p>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(170px, 1fr))', gap: 16, marginBottom: 16 }}>
            {kpis.map(([v, t]) => <div key={t} className="stat-card"><div className="stat-value">{v}</div><div className="stat-label">{t}</div></div>)}
          </div>

          {d.mycred ? (
            <>
              <Kasten titel="Ruhmespunkte verdient – nach Herkunft">
                <Tabelle kopf={['Herkunft', 'heute', '7 Tage', 'Buchungen (7 T)', 'Nutzer (7 T)', 'Anteil (7 T)']} leer="In den letzten 7 Tagen wurde nichts verdient.">
                  {d.herkunft.map((r) => (
                    <tr key={r.ref}>
                      <td>{r.name} <span className="mono td-muted">{r.ref}</span></td>
                      <td>{zahl(r.heute)}</td><td><b>{zahl(r.tage7)}</b></td><td>{zahl(r.buchungen)}</td><td>{zahl(r.nutzer)}</td>
                      <td style={{ minWidth: 140 }} title={`${dez(r.anteil)} %`}>
                        <div style={{ background: 'var(--border)', borderRadius: 3, height: 8 }}>
                          <div style={{ width: `${Math.min(100, r.anteil)}%`, height: 8, borderRadius: 3, background: 'var(--gold)' }} />
                        </div>
                      </td>
                    </tr>
                  ))}
                </Tabelle>
              </Kasten>
              <Kasten titel="Ausgegeben">
                <p style={{ margin: 0 }}>
                  Im Shop: <b>{zahl(d.shop.tage7)}</b> (7 Tage) · <b>{zahl(d.shop.tage30)}</b> (30 Tage) · <b>{zahl(d.shop.alle)}</b> (insgesamt).
                  {d.shop.sonst30 ? <> Sonstige Abzüge (30 Tage): {zahl(d.shop.sonst30)}.</> : null}
                </p>
              </Kasten>
            </>
          ) : <div style={box}>myCred ist nicht aktiv – keine Ruhmespunkte-Zahlen.</div>}

          {d.woo && (
            <>
              <Kasten titel="Bestellungen">
                <p style={{ marginTop: 0 }}>
                  7 Tage: <b>{zahl(d.bestellungen.tage7)}</b> · 30 Tage: <b>{zahl(d.bestellungen.tage30)}</b> ({zahl(d.bestellungen.umsatz30)} Ruhm) · insgesamt: <b>{zahl(d.bestellungen.alle)}</b>
                </p>
                <Tabelle kopf={['Top-Artikel (30 Tage)', 'Stück']} leer="In den letzten 30 Tagen wurde nichts bestellt.">
                  {d.top.map((t) => <tr key={t.name}><td>{t.name}</td><td>{zahl(t.stueck)}</td></tr>)}
                </Tabelle>
              </Kasten>
              <Kasten titel="Passen die Preise zum Verdienst?">
                {d.preis.haustier ? (
                  <p style={{ marginTop: 0 }}>{d.preis.haustier} Einschätzung: <b>{d.preis.haustier_urteil}</b>.</p>
                ) : null}
                <p className="td-muted" style={{ fontSize: 12 }}>
                  Grundlage: {d.preis.rate} Ruhm pro Spielstunde (an Festtagen doppelt) plus {d.preis.spieltag} pro Spieltag; dazu Stufen, Erfolge, Bosse und Belagerungen.
                  „Tage“ = Ø tatsächlicher Tagesverdienst der letzten 7 Tage je Nutzer mit Gutschrift ({d.preis.verdiener7} Nutzer), ohne Willkommensbonus, Werbe-Prämien und Gutschriften von Hand.
                </p>
                <Tabelle kopf={['Kategorie', 'Artikel', 'Preis Ø (min–max)', 'Spielstunden Ø', 'Tage Ø', 'Einschätzung']} leer="Keine Artikel mit Preis.">
                  {d.preis.zeilen.map((r) => (
                    <tr key={r.slug}>
                      <td>{r.name}</td><td>{r.artikel}</td><td>{zahl(r.avg)} ({zahl(r.min)}–{zahl(r.max)})</td>
                      <td>{dez(r.stunden)}</td><td>{r.tage > 0 ? dez(r.tage) : '–'}</td><td>{r.urteil}</td>
                    </tr>
                  ))}
                </Tabelle>
              </Kasten>
            </>
          )}

          <Kasten titel="Konten &amp; Spieler">
            <p style={{ marginTop: 0 }}>Registrierte Website-Konten: <b>{zahl(d.konten.gesamt)}</b> (neu in 7 Tagen: {zahl(d.konten.neu7)}).
              {d.konten.aktiv7 !== null
                ? <> Aktive Spieler mit Website-Konto: <b>{zahl(d.konten.aktiv1)}</b> in den letzten 24 Stunden, <b>{zahl(d.konten.aktiv7)}</b> in 7 Tagen (Login im Spiel, ohne Bots).</>
                : ' Die Spieldatenbank ist gerade nicht erreichbar.'}
            </p>
            {d.konten.sonst7 ? <p className="td-muted" style={{ fontSize: 12 }}>Dazu {zahl(d.konten.sonst7)} weitere Spielkonten ohne Website-Konto mit Login in 7 Tagen – meist Test- und Automatik-Konten (z. B. GU…, SM…, QA…), nicht mitgezählt.</p> : null}
            <p className="td-muted" style={{ fontSize: 12, marginBottom: 0 }}>Seitenaufrufe werden nicht gemessen (kein Zähler und keine auswertbaren Zugriffsprotokolle vorhanden).</p>
          </Kasten>
        </>
      )}
    </div>
  );
}
