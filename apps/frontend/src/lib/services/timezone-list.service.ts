export type TimezoneOption = { value: string; label: string };

const FALLBACK_TIMEZONES: readonly string[] = [
  'UTC',
  'Africa/Cairo',
  'Africa/Johannesburg',
  'America/Chicago',
  'America/Denver',
  'America/Los_Angeles',
  'America/New_York',
  'America/Toronto',
  'America/Vancouver',
  'Asia/Bangkok',
  'Asia/Dubai',
  'Asia/Ho_Chi_Minh',
  'Asia/Hong_Kong',
  'Asia/Jakarta',
  'Asia/Kolkata',
  'Asia/Kuala_Lumpur',
  'Asia/Manila',
  'Asia/Seoul',
  'Asia/Shanghai',
  'Asia/Singapore',
  'Asia/Tokyo',
  'Australia/Melbourne',
  'Australia/Sydney',
  'Europe/Berlin',
  'Europe/London',
  'Europe/Paris',
  'Pacific/Auckland',
];

function getSupportedTimezoneValues(): string[] {
  try {
    const fn = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf;
    if (typeof fn === 'function') {
      const values = fn.call(Intl, 'timeZone');
      if (Array.isArray(values) && values.length > 0) {
        return values;
      }
    }
  } catch {
    /* Use the curated fallback below. */
  }
  return [...FALLBACK_TIMEZONES];
}

function toOption(value: string): TimezoneOption {
  return { value, label: value.replace(/_/g, ' ') };
}

let cached: TimezoneOption[] | null = null;

export function getFallbackTimezoneOptions(): TimezoneOption[] {
  return [...FALLBACK_TIMEZONES]
    .sort((a, b) => a.localeCompare(b))
    .map(toOption);
}

export function getTimezoneOptionsCached(): TimezoneOption[] {
  if (cached) return cached;
  cached = getSupportedTimezoneValues()
    .filter((value) => typeof value === 'string' && value.trim().length > 0)
    .map((value) => value.trim())
    .sort((a, b) => a.localeCompare(b))
    .map(toOption);
  return cached;
}
