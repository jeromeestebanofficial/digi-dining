/**
 * ISO 3166-1 alpha-2 country list from REST Countries API.
 * @see https://restcountries.com/
 */

export type CountryOption = { code: string; name: string };

const PRIMARY_URL =
  'https://restcountries.com/v3.1/all?fields=name,cca2';

/** If the API is unreachable (offline / CORS in odd environments). */
const FALLBACK_COUNTRIES: readonly CountryOption[] = [
  { code: 'SG', name: 'Singapore' },
  { code: 'MY', name: 'Malaysia' },
  { code: 'US', name: 'United States' },
  { code: 'GB', name: 'United Kingdom' },
  { code: 'AU', name: 'Australia' },
  { code: 'PH', name: 'Philippines' },
  { code: 'TH', name: 'Thailand' },
  { code: 'ID', name: 'Indonesia' },
  { code: 'IN', name: 'India' },
  { code: 'JP', name: 'Japan' },
  { code: 'HK', name: 'Hong Kong' },
  { code: 'NZ', name: 'New Zealand' },
  { code: 'CA', name: 'Canada' },
  { code: 'VN', name: 'Vietnam' },
];

type RestCountryRow = {
  name?: { common?: string };
  cca2?: string;
};

function normalizeRows(rows: RestCountryRow[]): CountryOption[] {
  const out: CountryOption[] = [];
  for (const r of rows) {
    const code = (r.cca2 ?? '').trim().toUpperCase();
    const name = (r.name?.common ?? '').trim();
    if (code.length !== 2 || !name) continue;
    out.push({ code, name });
  }
  out.sort((a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }));
  return out;
}

export function getFallbackCountryOptions(): CountryOption[] {
  return [...FALLBACK_COUNTRIES];
}

export async function fetchCountryOptions(fetchImpl: typeof fetch): Promise<CountryOption[]> {
  const res = await fetchImpl(PRIMARY_URL);
  if (!res.ok) {
    throw new Error(`Country list HTTP ${res.status}`);
  }
  const data = (await res.json()) as RestCountryRow[];
  if (!Array.isArray(data) || data.length === 0) {
    throw new Error('Country list empty');
  }
  return normalizeRows(data);
}

let cached: CountryOption[] | null = null;
let inflight: Promise<CountryOption[]> | null = null;

export async function getCountryOptionsCached(fetchImpl: typeof fetch): Promise<CountryOption[]> {
  if (cached) return cached;
  if (inflight) return inflight;
  inflight = fetchCountryOptions(fetchImpl)
    .then((opts) => {
      cached = opts;
      return opts;
    })
    .catch((e) => {
      console.warn('[country-list] API failed, using fallback', e);
      const fb = getFallbackCountryOptions();
      cached = fb;
      return fb;
    })
    .finally(() => {
      inflight = null;
    });
  return inflight;
}
