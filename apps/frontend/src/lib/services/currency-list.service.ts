/**
 * Currency labels from the public currency list (fawazahmed0/currency-api on jsDelivr).
 * Codes are restricted to ISO 4217 via Intl.supportedValuesOf('currency') when available.
 */

export type CurrencyOption = { code: string; name: string };

const SOURCES = [
  'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies.min.json',
  'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies.json',
  'https://cdn.jsdelivr.net/gh/fawazahmed0/currency-api@1/latest/currencies.json',
] as const;

/** If Intl.supportedValuesOf is unavailable (very old runtimes). */
const FALLBACK_ISO4217: readonly string[] = [
  'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
  'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD',
  'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK',
  'DJF', 'DKK', 'DOP', 'DZD',
  'EGP', 'ERN', 'ETB', 'EUR',
  'FJD', 'FKP',
  'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD',
  'HKD', 'HNL', 'HRK', 'HTG', 'HUF',
  'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK',
  'JMD', 'JOD', 'JPY',
  'KES', 'KGS', 'KHR', 'KMF', 'KRW', 'KWD', 'KYD', 'KZT',
  'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD',
  'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN',
  'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD',
  'OMR',
  'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG',
  'QAR',
  'RON', 'RSD', 'RUB', 'RWF',
  'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SLL', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SZL',
  'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS',
  'UAH', 'UGX', 'USD', 'UYU', 'UZS',
  'VES', 'VND', 'VUV',
  'WST',
  'XAF', 'XCD', 'XOF', 'XPF',
  'YER', 'ZAR', 'ZMW', 'ZWL',
];

function getIso4217CodeSet(): Set<string> {
  try {
    const fn = (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf;
    if (typeof fn === 'function') {
      return new Set(fn.call(Intl, 'currency'));
    }
  } catch {
    /* ignore */
  }
  return new Set(FALLBACK_ISO4217);
}

function buildOptionsFromJson(
  data: Record<string, string>,
  iso: Set<string>,
): CurrencyOption[] {
  const out: CurrencyOption[] = [];
  for (const [k, name] of Object.entries(data)) {
    const raw = k.trim();
    if (raw.length !== 3) continue;
    const code = raw.toUpperCase();
    if (!iso.has(code)) continue;
    const label = (name ?? '').trim();
    if (!label) continue;
    out.push({ code, name: label });
  }
  out.sort((a, b) => a.code.localeCompare(b.code));
  return out;
}

/** Minimal list if the network fails entirely. */
export function getFallbackCurrencyOptions(): CurrencyOption[] {
  const iso = getIso4217CodeSet();
  const codes = [...iso].sort((a, b) => a.localeCompare(b));
  return codes.map((code) => ({ code, name: code }));
}

let cached: CurrencyOption[] | null = null;
let inflight: Promise<CurrencyOption[]> | null = null;

export async function fetchCurrencyOptions(fetchImpl: typeof fetch): Promise<CurrencyOption[]> {
  const iso = getIso4217CodeSet();
  let lastErr: unknown;
  for (const url of SOURCES) {
    try {
      const res = await fetchImpl(url);
      if (!res.ok) continue;
      const data = (await res.json()) as Record<string, string>;
      return buildOptionsFromJson(data, iso);
    } catch (e) {
      lastErr = e;
    }
  }
  console.warn('[currency-list] CDN fetch failed, using ISO fallback', lastErr);
  return getFallbackCurrencyOptions();
}

export async function getCurrencyOptionsCached(fetchImpl: typeof fetch): Promise<CurrencyOption[]> {
  if (cached) return cached;
  if (inflight) return inflight;
  inflight = fetchCurrencyOptions(fetchImpl)
    .then((opts) => {
      cached = opts;
      return opts;
    })
    .finally(() => {
      inflight = null;
    });
  return inflight;
}
