import React, { useState } from 'react';

// SW-291: mehrere Upstream-Seiten als Reiter einer Seite (Ankündigung + Rundrufe, Sperren + Stummschaltungen, Meldungen aus
// dem Spiel, Protokoll + Sitzungen, Warnungen + Systemzustand). Die Seiten bringen ihren eigenen Kopf mit.
// Reiter per Adresse: ?reiter=<Nummer ab 0>
export default function Reiterseite({ reiter }) {
  const [i, setI] = useState(() => {
    const n = Number(new URLSearchParams(window.location.search).get('reiter'));
    return Number.isInteger(n) && n >= 0 && n < reiter.length ? n : 0;
  });
  return (
    <div>
      <div className="tab-row" style={{ margin: '0 0 4px', padding: '0 24px' }}>
        {reiter.map(([name], k) => (
          <button key={name} className={`tab-btn ${k === i ? 'active' : ''}`} onClick={() => setI(k)}>{name}</button>
        ))}
      </div>
      <div key={i}>{reiter[i][1]}</div>
    </div>
  );
}
