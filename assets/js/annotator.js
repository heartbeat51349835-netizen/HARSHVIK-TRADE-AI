/**
 * HARSHVIK GROUP - Interactive Chart Annotation SVG Renderer & Image Status Handler
 * Uses approximate image percentage coordinates (never claims exact price coordinates).
 */

const HVAnnotator = {
  render(containerEl, imageUrl, annotations = [], activeConceptKeys = null, opts = {}) {
    if (!containerEl) return;
    const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const visible = Array.isArray(annotations)
      ? annotations.filter((a) => !activeConceptKeys || activeConceptKeys.has(a.concept_key))
      : [];

    const shapesSvg = visible.map((ann, idx) => {
      const x = Math.max(0, Math.min(98, Number(ann.x_pct ?? 10)));
      const y = Math.max(0, Math.min(98, Number(ann.y_pct ?? 10)));
      const w = Math.max(3, Math.min(95, Number(ann.w_pct ?? 18)));
      const h = Math.max(3, Math.min(95, Number(ann.h_pct ?? 10)));
      const color = ann.color || '#22c55e';
      const dash = ann.status === 'possible' ? 'stroke-dasharray="4 3"' : '';
      const labelText = `${ann.label || ann.concept_key}${ann.status === 'possible' ? ' (?)' : ''}`;

      if (ann.shape === 'line') {
        return `
          <g class="hv-ann-item" data-idx="${idx}">
            <line x1="${x}%" y1="${y}%" x2="${Math.min(99, x + w)}%" y2="${y}%" stroke="${color}" stroke-width="2" ${dash} />
            <rect x="${x}%" y="${Math.max(1, y - 3.5)}%" width="${Math.min(28, labelText.length * 1.4 + 3)}%" height="3.2%" rx="0.6" fill="#090a0c" fill-opacity="0.88" stroke="${color}" stroke-width="0.4" />
            <text x="${x + 1}%" y="${Math.max(3, y - 1.2)}%" fill="${color}" font-size="2.2" font-family="JetBrains Mono, monospace" font-weight="600">${esc(labelText)}</text>
          </g>`;
      }

      return `
        <g class="hv-ann-item" data-idx="${idx}">
          <rect x="${x}%" y="${y}%" width="${w}%" height="${h}%" fill="${color}" fill-opacity="0.14" stroke="${color}" stroke-width="1.5" ${dash} rx="0.5" />
          <rect x="${x}%" y="${Math.max(0, y - 3.4)}%" width="${Math.min(32, labelText.length * 1.4 + 3)}%" height="3.2%" rx="0.5" fill="#090a0c" fill-opacity="0.9" stroke="${color}" stroke-width="0.4" />
          <text x="${x + 0.8}%" y="${Math.max(2.3, y - 1.0)}%" fill="${color}" font-size="2.2" font-family="JetBrains Mono, monospace" font-weight="600">${esc(labelText)}</text>
        </g>`;
    }).join('');

    containerEl.innerHTML = `
      <div class="hv-annotation-stage" style="cursor:${opts.onOpenOriginal ? 'zoom-in' : 'default'};">
        <div class="hv-img-status" data-img-loading="1">Loading chart screenshot...</div>
        <img src="${esc(imageUrl)}" alt="Uploaded Chart Screenshot" style="width:100%; max-height:540px; object-fit:contain; display:none; margin:0 auto;" />
        <svg class="hv-annotation-overlay" viewBox="0 0 100 100" preserveAspectRatio="none" style="display:none;">
          ${shapesSvg}
        </svg>
      </div>
      <div class="hv-micro-label" style="margin-top:8px;">
        Note: Overlays reflect approximate image frame coordinates from the Analysis Engine, not exact broker ticks. Dashed = possible; solid = confirmed.
      </div>`;

    const stage = containerEl.querySelector('.hv-annotation-stage');
    const img = stage.querySelector('img');
    const svg = stage.querySelector('svg');
    const loadingEl = stage.querySelector('[data-img-loading]');

    img.addEventListener('load', () => {
      loadingEl.style.display = 'none';
      img.style.display = 'block';
      if (visible.length) svg.style.display = 'block';
    });
    img.addEventListener('error', () => {
      svg.style.display = 'none';
      loadingEl.innerHTML = '<div style="color:var(--bearish);">Unable to load saved chart screenshot. You may still view the saved report or delete this record.</div>';
    });

    if (typeof opts.onOpenOriginal === 'function') {
      stage.addEventListener('click', () => opts.onOpenOriginal(imageUrl));
    }
  },
};

window.HVAnnotator = HVAnnotator;
