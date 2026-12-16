// Minidump-Auswertung im Browser (SW-216): liest Windows-Minidumps (MDMP), wie sie WoW unter Wine schreibt (Errors/*.dmp).
// Ausnahme, Absturzmodul + Offset, System, Absturz-Thread, Kandidaten der Aufrufkette (Rücksprungadressen auf dem Stack,
// die in einem Modul liegen – Heuristik, keine Symbole) und Modulliste. Format: Microsoft „MINIDUMP_*“-Strukturen.

const AUSNAHMEN = {
  0xC0000005: ['ACCESS_VIOLATION', 'Zugriff auf ungültigen Speicher'],
  0xC0000006: ['IN_PAGE_ERROR', 'Seite konnte nicht geladen werden (Datei/Datenträger)'],
  0xC000001D: ['ILLEGAL_INSTRUCTION', 'Ungültiger Prozessorbefehl'],
  0xC0000094: ['INT_DIVIDE_BY_ZERO', 'Ganzzahl durch null geteilt'],
  0xC00000FD: ['STACK_OVERFLOW', 'Stapelüberlauf (Endlosrekursion?)'],
  0xC0000409: ['STACK_BUFFER_OVERRUN', 'Pufferüberlauf auf dem Stack erkannt'],
  0xC0000374: ['HEAP_CORRUPTION', 'Heap beschädigt'],
  0xC0000017: ['NO_MEMORY', 'Kein Speicher mehr'],
  0x80000003: ['BREAKPOINT', 'Haltepunkt / absichtlicher Abbruch'],
  0xE06D7363: ['CPP_EXCEPTION', 'Nicht abgefangene C++-Ausnahme'],
  0x40000015: ['FATAL_APP_EXIT', 'Programm hat sich selbst beendet'],
};
const ARCH = { 0: 'x86 (32 Bit)', 9: 'x64', 5: 'ARM', 12: 'ARM64' };
const hex = (n, w = 8) => '0x' + Number(n).toString(16).toUpperCase().padStart(w, '0');

export function istMinidump(u8) {
  return u8.length > 32 && u8[0] === 0x4d && u8[1] === 0x44 && u8[2] === 0x4d && u8[3] === 0x50;
}

export function leseMinidump(u8) {
  const dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
  const u32 = (o) => (o + 4 <= u8.length ? dv.getUint32(o, true) : 0);
  const u16 = (o) => (o + 2 <= u8.length ? dv.getUint16(o, true) : 0);
  const u64 = (o) => u32(o) + u32(o + 4) * 2 ** 32;
  const str = (rva) => {
    const n = u32(rva);
    let s = '';
    for (let i = 0; i < n && rva + 4 + i + 1 < u8.length; i += 2) s += String.fromCharCode(u16(rva + 4 + i));
    return s;
  };
  const erg = { streams: {}, module: [], threads: [], zeit: null };
  const anzahl = u32(8);
  const dir = u32(12);
  erg.zeit = u32(20) ? new Date(u32(20) * 1000) : null;
  for (let i = 0; i < anzahl; i++) {
    const e = dir + i * 12;
    erg.streams[u32(e)] = { groesse: u32(e + 4), rva: u32(e + 8) };
  }
  // System (7)
  const si = erg.streams[7];
  if (si) {
    const r = si.rva;
    erg.system = {
      arch: u16(r), archName: ARCH[u16(r)] || `Architektur ${u16(r)}`, cpus: u8[r + 6],
      windows: `${u32(r + 8)}.${u32(r + 12)}.${u32(r + 16)}`, servicepack: u32(r + 24) ? str(u32(r + 24)) : '',
    };
    if (u16(r) === 0) erg.system.cpuHersteller = String.fromCharCode(...u8.subarray(r + 32, r + 44)).replace(/\0/g, '');
  }
  // Module (4)
  const ml = erg.streams[4];
  if (ml) {
    const n = u32(ml.rva);
    for (let i = 0; i < n; i++) {
      const m = ml.rva + 4 + i * 108;
      const vMS = u32(m + 32); const vLS = u32(m + 36);
      const pfad = str(u32(m + 20));
      erg.module.push({
        basis: u64(m), groesse: u32(m + 8), zeit: u32(m + 16), pfad, name: pfad.split(/[\\/]/).pop(),
        version: u32(m + 24) === 0xFEEF04BD ? `${vMS >>> 16}.${vMS & 0xffff}.${vLS >>> 16}.${vLS & 0xffff}` : '',
      });
    }
    erg.module.sort((a, b) => a.basis - b.basis);
  }
  const modulVon = (adr) => erg.module.find((m) => adr >= m.basis && adr < m.basis + m.groesse) || null;
  const ort = (adr) => { const m = modulVon(adr); return m ? `${m.name}+${hex(adr - m.basis, 1)}` : `${hex(adr)} (in keinem Modul)`; };
  erg.ort = ort;
  // Threads (3)
  const tl = erg.streams[3];
  if (tl) {
    const n = u32(tl.rva);
    for (let i = 0; i < n; i++) {
      const t = tl.rva + 4 + i * 48;
      erg.threads.push({ id: u32(t), stackStart: u64(t + 24), stackGroesse: u32(t + 32), stackRva: u32(t + 36), ctxGroesse: u32(t + 40), ctxRva: u32(t + 44) });
    }
  }
  // Ausnahme (6)
  const ex = erg.streams[6];
  if (ex) {
    const r = ex.rva;
    const code = u32(r + 8);
    const params = [];
    for (let i = 0; i < Math.min(u32(r + 32), 15); i++) params.push(u64(r + 40 + i * 8));
    const [kurz, text] = AUSNAHMEN[code] || [`Code ${hex(code)}`, (code >>> 28) === 0xE ? 'Software-Ausnahme (vom Programm ausgelöst)' : 'unbekannter Ausnahmecode'];
    erg.ausnahme = { thread: u32(r), code, kurz, text, adresse: u64(r + 24), params, ctxGroesse: u32(r + 160), ctxRva: u32(r + 164) };
    erg.ausnahme.ort = ort(erg.ausnahme.adresse);
    erg.ausnahme.modul = modulVon(erg.ausnahme.adresse);
    if (code === 0xC0000005 && params.length >= 2) {
      erg.ausnahme.detail = `${['Lesen', 'Schreiben', '', '', '', '', '', '', 'Ausführen'][params[0]] || 'Zugriff'} an Adresse ${hex(params[1])}`
        + (params[1] < 0x10000 ? ' – fast null: Nullzeiger' : '');
    }
  }
  // Register und Stack des Absturz-Threads
  const x86 = !erg.system || erg.system.arch === 0;
  // Ohne Ausnahme (WoW schreibt bei „Fatal Condition“ selbst einen Dump): Hauptthread = erster Thread der Liste
  erg.thread = erg.ausnahme ? erg.threads.find((t) => t.id === erg.ausnahme.thread) : erg.threads[0];
  const ctxRva = erg.ausnahme?.ctxRva || erg.thread?.ctxRva;
  if (ctxRva) {
    erg.register = x86
      ? { EIP: u32(ctxRva + 0xB8), ESP: u32(ctxRva + 0xC4), EBP: u32(ctxRva + 0xB4), EAX: u32(ctxRva + 0xB0), EBX: u32(ctxRva + 0xA4), ECX: u32(ctxRva + 0xAC), EDX: u32(ctxRva + 0xA8), ESI: u32(ctxRva + 0xA0), EDI: u32(ctxRva + 0x9C) }
      : { RIP: u64(ctxRva + 0xF8), RSP: u64(ctxRva + 0x98), RBP: u64(ctxRva + 0xA0) };
  }
  const th = erg.thread;
  if (th && th.stackRva && erg.register) {
    const sp = x86 ? erg.register.ESP : erg.register.RSP;
    const breite = x86 ? 4 : 8;
    const kette = [];
    const ip = x86 ? erg.register.EIP : erg.register.RIP;
    if (ip) kette.push({ adresse: ip, ort: ort(ip), quelle: 'Befehlszeiger' });
    let o = Math.max(0, sp - th.stackStart);
    for (; o + breite <= th.stackGroesse && kette.length < 32; o += breite) {
      const v = x86 ? u32(th.stackRva + o) : u64(th.stackRva + o);
      const m = modulVon(v);
      if (m && v - m.basis > 0x1000) kette.push({ adresse: v, ort: ort(v), quelle: `Stack ${hex(th.stackStart + o)}` });
    }
    erg.kette = kette;
  }
  return erg;
}

// Lesbarer Text für Anzeige und KI
export function minidumpText(d) {
  const z = [];
  if (d.ausnahme) {
    const a = d.ausnahme;
    z.push(`AUSNAHME: ${a.kurz} (${hex(a.code)}) – ${a.text}`);
    z.push(`Ort: ${a.ort}${a.modul ? `  [${a.modul.pfad}${a.modul.version ? `, Version ${a.modul.version}` : ''}]` : ''}`);
    if (a.detail) z.push(`Zugriff: ${a.detail}`);
    z.push(`Thread: ${a.thread}`);
  } else {
    z.push('KEINE AUSNAHME: WoW hat den Dump selbst geschrieben (typisch für „Fatal Condition“ – der Fehlertext steht in Error.txt).');
    if (d.thread) z.push(`Ausgewertet: Hauptthread ${d.thread.id}${d.register ? ` bei ${d.ort(d.register.EIP ?? d.register.RIP)}` : ''}`);
  }
  if (d.system) z.push(`System: ${d.system.archName}, ${d.system.cpus} CPUs${d.system.cpuHersteller ? `, ${d.system.cpuHersteller}` : ''}, Windows ${d.system.windows} (unter Wine)`);
  if (d.zeit) z.push(`Zeitpunkt: ${d.zeit.toLocaleString('de-DE')}`);
  if (d.register) z.push('Register: ' + Object.entries(d.register).map(([k, v]) => `${k}=${hex(v)}`).join(' '));
  if (d.kette?.length) {
    z.push('', 'MÖGLICHE AUFRUFKETTE (Rücksprungadressen auf dem Stack, Heuristik ohne Symbole):');
    d.kette.forEach((k, i) => z.push(`  ${String(i).padStart(2)}  ${k.ort.padEnd(36)}  ${k.quelle}`));
  }
  if (d.module.length) {
    z.push('', `MODULE (${d.module.length}):`);
    d.module.forEach((m) => z.push(`  ${hex(m.basis)}  ${hex(m.groesse, 6)}  ${m.name.padEnd(22)} ${m.version.padEnd(16)} ${m.pfad}`));
  }
  return z.join('\n');
}

// Zeichenketten aus Binärdaten, von Datenmüll befreit und gruppiert
export function texteGruppiert(u8) {
  const roh = [];
  const ok = (c) => c >= 32 && c < 127;
  let cur = '';
  for (let i = 0; i <= u8.length; i++) {
    if (i < u8.length && ok(u8[i])) cur += String.fromCharCode(u8[i]);
    else { if (cur.length >= 8) roh.push(cur); cur = ''; }
  }
  for (let s = 0; s < 2; s++) {
    cur = '';
    for (let i = s; i + 1 <= u8.length; i += 2) {
      if (i + 1 < u8.length && u8[i + 1] === 0 && ok(u8[i])) cur += String.fromCharCode(u8[i]);
      else { if (cur.length >= 8) roh.push(cur); cur = ''; }
    }
  }
  const sinnvoll = (t) => {
    const gut = (t.match(/[A-Za-z0-9 \\/:._\-=,()[\]#~+]/g) || []).length;
    return gut / t.length >= 0.92 && (t.match(/[A-Za-z]/g) || []).length >= 4 && !/^[0-9A-Fa-f]+$/.test(t);
  };
  const gruppen = { Fehler: [], 'Pfade & Module': [], Netz: [], Sonstiges: [] };
  const gesehen = new Set();
  for (const t0 of roh) {
    const t = t0.trim();
    if (!sinnvoll(t) || gesehen.has(t)) continue;
    gesehen.add(t);
    if (/fail|error|err=|exception|fatal|crash|assert|abort|denied|invalid|cannot|unable/i.test(t)) gruppen.Fehler.push(t);
    else if (/https?:|Host:|Range:|User-Agent|HTTP\/|Content-|Connection:|Accept/i.test(t)) gruppen.Netz.push(t);
    else if (/[\\/]|\.(dll|exe|mpq|drv|txt|log|wtf|lua|blp|m2)\b/i.test(t)) gruppen['Pfade & Module'].push(t);
    else gruppen.Sonstiges.push(t);
  }
  return Object.entries(gruppen).filter(([, l]) => l.length)
    .map(([g, l]) => `── ${g} (${l.length}) ──\n${l.join('\n')}`).join('\n\n');
}
