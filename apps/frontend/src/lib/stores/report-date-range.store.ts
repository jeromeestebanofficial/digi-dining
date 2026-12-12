import { writable, derived } from 'svelte/store';

export type DatePreset = 'today' | 'yesterday' | 'last7' | 'mtd' | 'last_month';

export interface DateRange {
  from: string;
  to: string;
  label: string;
}

function isoDate(d: Date): string {
  return d.toISOString().split('T')[0];
}

export function computeRangeForPreset(preset: DatePreset): DateRange {
  const now = new Date();
  const today = isoDate(now);

  switch (preset) {
    case 'today':
      return { from: today, to: today, label: 'Today' };

    case 'yesterday': {
      const d = new Date(now);
      d.setDate(d.getDate() - 1);
      const s = isoDate(d);
      return { from: s, to: s, label: 'Yesterday' };
    }

    case 'last7': {
      const d = new Date(now);
      d.setDate(d.getDate() - 6);
      return { from: isoDate(d), to: today, label: 'Last 7 days' };
    }

    case 'mtd': {
      const first = new Date(now.getFullYear(), now.getMonth(), 1);
      return { from: isoDate(first), to: today, label: 'This month' };
    }

    case 'last_month': {
      const firstThisMonth = new Date(now.getFullYear(), now.getMonth(), 1);
      const lastOfPrev = new Date(firstThisMonth);
      lastOfPrev.setDate(lastOfPrev.getDate() - 1);
      const firstOfPrev = new Date(lastOfPrev.getFullYear(), lastOfPrev.getMonth(), 1);
      return { from: isoDate(firstOfPrev), to: isoDate(lastOfPrev), label: 'Last month' };
    }
  }
}

export const dashboardDatePreset = writable<DatePreset>('today');
export const dashboardDateRange = derived(dashboardDatePreset, computeRangeForPreset);

export const DATE_PRESETS: { id: DatePreset; label: string }[] = [
  { id: 'today',      label: 'Today' },
  { id: 'yesterday',  label: 'Yesterday' },
  { id: 'last7',      label: 'Last 7 days' },
  { id: 'mtd',        label: 'This month' },
  { id: 'last_month', label: 'Last month' },
];
