export type CountryLocaleDefaults = { timezone: string; currency: string };

const COUNTRY_DEFAULTS: Record<string, CountryLocaleDefaults> = {
  SG: { timezone: 'Asia/Singapore', currency: 'SGD' },
  MY: { timezone: 'Asia/Kuala_Lumpur', currency: 'MYR' },
  US: { timezone: 'America/New_York', currency: 'USD' },
  GB: { timezone: 'Europe/London', currency: 'GBP' },
  AU: { timezone: 'Australia/Sydney', currency: 'AUD' },
  PH: { timezone: 'Asia/Manila', currency: 'PHP' },
  TH: { timezone: 'Asia/Bangkok', currency: 'THB' },
  ID: { timezone: 'Asia/Jakarta', currency: 'IDR' },
  IN: { timezone: 'Asia/Kolkata', currency: 'INR' },
  JP: { timezone: 'Asia/Tokyo', currency: 'JPY' },
  HK: { timezone: 'Asia/Hong_Kong', currency: 'HKD' },
  NZ: { timezone: 'Pacific/Auckland', currency: 'NZD' },
  CA: { timezone: 'America/Toronto', currency: 'CAD' },
  VN: { timezone: 'Asia/Ho_Chi_Minh', currency: 'VND' },
};

export function getCountryLocaleDefaults(countryCode: string): CountryLocaleDefaults | undefined {
  return COUNTRY_DEFAULTS[countryCode.trim().toUpperCase()];
}
