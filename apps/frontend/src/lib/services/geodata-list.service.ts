import { getCountryOptionsCached } from './country-list.service';

export type GeodataOption = { value: string; label: string };

const STATES_URL = 'https://countriesnow.space/api/v0.1/countries/states';
const CITIES_URL = 'https://countriesnow.space/api/v0.1/countries/state/cities';

type CountriesNowStateResponse = {
  error?: boolean;
  msg?: string;
  data?: { name?: string; iso2?: string; states?: Array<{ name?: string }> };
};

type CountriesNowCitiesResponse = {
  error?: boolean;
  msg?: string;
  data?: string[];
};

const statesCache = new Map<string, GeodataOption[]>();
const citiesCache = new Map<string, GeodataOption[]>();

function normalizeLabel(value: string): GeodataOption {
  const label = value.trim();
  return { value: label, label };
}

async function resolveCountryName(countryCode: string, fetchImpl: typeof fetch): Promise<string> {
  const countries = await getCountryOptionsCached(fetchImpl);
  const match = countries.find((c) => c.code === countryCode.toUpperCase());
  if (!match) {
    throw new Error(`Unknown country code: ${countryCode}`);
  }
  return match.name;
}

export async function getStateOptions(countryCode: string, fetchImpl: typeof fetch): Promise<GeodataOption[]> {
  const code = countryCode.trim().toUpperCase();
  if (!code) return [];
  if (statesCache.has(code)) return statesCache.get(code) ?? [];

  const countryName = await resolveCountryName(code, fetchImpl);
  const res = await fetchImpl(STATES_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ country: countryName }),
  });

  if (!res.ok) {
    throw new Error(`State lookup HTTP ${res.status}`);
  }

  const json = (await res.json()) as CountriesNowStateResponse;
  const rows = Array.isArray(json.data?.states) ? json.data?.states : [];
  const options = rows
    .map((row) => normalizeLabel(row.name ?? ''))
    .filter((row) => row.value.length > 0)
    .sort((a, b) => a.label.localeCompare(b.label));

  statesCache.set(code, options);
  return options;
}

export async function getCityOptions(
  countryCode: string,
  stateName: string,
  fetchImpl: typeof fetch,
): Promise<GeodataOption[]> {
  const code = countryCode.trim().toUpperCase();
  const state = stateName.trim();
  if (!code || !state) return [];
  const cacheKey = `${code}::${state.toLowerCase()}`;
  if (citiesCache.has(cacheKey)) return citiesCache.get(cacheKey) ?? [];

  const countryName = await resolveCountryName(code, fetchImpl);
  const res = await fetchImpl(CITIES_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ country: countryName, state }),
  });

  if (!res.ok) {
    throw new Error(`City lookup HTTP ${res.status}`);
  }

  const json = (await res.json()) as CountriesNowCitiesResponse;
  const rows = Array.isArray(json.data) ? json.data : [];
  const options = rows
    .map((value) => normalizeLabel(value))
    .filter((row) => row.value.length > 0)
    .sort((a, b) => a.label.localeCompare(b.label));

  citiesCache.set(cacheKey, options);
  return options;
}
