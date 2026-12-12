/**
 * Formats large counts for marketing hero stats (e.g. 2300 → "2.3K+", 2e6 → "2M+").
 */
export function formatHeroCount(n: number): string {
  if (!Number.isFinite(n) || n < 0) return '—';
  if (n >= 1_000_000) {
    const m = n / 1_000_000;
    if (m >= 10) return `${Math.floor(m)}M+`;
    const rounded = Math.round(m * 10) / 10;
    const s = String(rounded).replace(/\.0$/, '');
    return `${s}M+`;
  }
  if (n >= 1000) return `${Math.floor(n / 1000)}K+`;
  return `${n}+`;
}

export function formatHeroRating(avg: number | null, feedbackCount: number): string {
  if (avg === null || feedbackCount < 1) return '—';
  return `${avg.toFixed(1)}★`;
}
