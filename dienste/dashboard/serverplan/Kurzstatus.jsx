import React, { useEffect, useState } from 'react';
import { api } from '../api.js';

// Fußzeile der Seitenleiste (SW-291/SW-293): Zeitalter, Kapitel, Höchststufe, Spieler und Bots online.
// Rot, wenn die laufende Welt ein anderes Kapitel/eine andere Höchststufe meldet als .env (über phase.json) vorgibt.
export default function Kurzstatus() {
  const [d, setD] = useState(null);
  useEffect(() => {
    let an = true;
    const laden = () => api.getKurzstatus().then((x) => an && setD(x)).catch(() => {});
    laden();
    const t = setInterval(laden, 60000);
    return () => { an = false; clearInterval(t); };
  }, []);
  if (!d || !d.phase) return null;
  const w = d.welt || {};
  const titel = d.abweichung
    ? `Abweichung: .env sagt Kapitel ${d.phase}${d.titel ? ` „${d.titel}“` : ''} (Stufe ${d.stufe}), die laufende Welt meldet ${w.titel ? `„${w.titel}“` : '?'} (Stufe ${w.stufe ?? '?'}). Neustart der Welt nötig?`
    : w.offline ? `Kapitel ${d.phase} laut .env – die Welt antwortet gerade nicht`
    : `Kapitel ${d.phase}${d.titel ? `: ${d.titel}` : ''} – von der laufenden Welt bestätigt`;
  return (
    <div style={{ fontSize: 11.5, lineHeight: 1.45, color: d.abweichung ? 'var(--red, #f85149)' : 'var(--text-dim)', margin: '2px 0 8px' }} title={titel}>
      <div style={{ whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
        <strong style={{ color: d.abweichung ? 'var(--red, #f85149)' : 'var(--gold)' }}>{d.zeitalter}</strong> · Kapitel {d.phase}{d.titel ? ` „${d.titel}“` : ''}
        {d.abweichung && ' ⚠'}
      </div>
      <div>
        bis Stufe {d.stufe}
        {d.spieler != null && <> · <strong style={{ color: 'var(--text)' }}>{d.spieler}</strong> Spieler · {d.bots} Bots</>}
        {w.offline && ' · Welt antwortet nicht'}
      </div>
      {d.abweichung && <div>Welt läuft mit „{w.titel || '?'}“ (Stufe {w.stufe ?? '?'})</div>}
    </div>
  );
}
