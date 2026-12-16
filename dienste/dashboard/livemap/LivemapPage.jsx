import React from 'react';

// Weltkarte (Playermap 2.0) als eingebettete App; Daten über /verwaltung/api/livemap mit dem Dashboard-Login.
export default function LivemapPage() {
  const src = '/verwaltung/livemap-app/?auth=dashboard&data=' + encodeURIComponent('/verwaltung/api/livemap');
  return (
    <div style={{ display: 'flex', flexDirection: 'column', height: 'calc(100vh - 48px)' }}>
      <h1 style={{ margin: '0 0 12px' }}>Live Map</h1>
      <iframe
        title="Live Map"
        src={src}
        style={{ flex: 1, width: '100%', border: '1px solid var(--border, #333)', borderRadius: 8, minHeight: 480 }}
      />
    </div>
  );
}
