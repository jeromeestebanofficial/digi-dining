export type KdsMockStatus = 'delayed' | 'cooking' | 'queue' | 'packing';
export type KdsMockGroup = 'active' | 'scheduled' | 'completed';

export type KdsMockLine = { q: number; n: string; m?: string[] };

export type KdsMockOrder = {
  id: string;
  no: string;
  venue: string;
  group: KdsMockGroup;
  kind: string;
  due: string;
  status: KdsMockStatus;
  cta: 'finish' | 'start';
  timer: string;
  items: KdsMockLine[];
  pax: number;
};

export const mockOrders: KdsMockOrder[] = [
  {
    id: 'mock-329',
    no: 'T9',
    venue: 'Samior Thai',
    group: 'active',
    kind: 'Pickup',
    due: 'Due 11:28PM',
    status: 'delayed',
    cta: 'finish',
    timer: '00:18:00',
    pax: 1,
    items: [
      { q: 1, n: 'Shrimp Dumpling Miso Soup' },
      { q: 1, n: 'Real Crab California Roll', m: ['1 Premium White Rice', '1 Spicy Mayo'] },
    ],
  },
  {
    id: 'mock-330',
    no: '15',
    venue: 'Amazebowls',
    group: 'active',
    kind: 'Pickup',
    due: 'Due 11:33PM',
    status: 'cooking',
    cta: 'finish',
    timer: '00:12:00',
    pax: 2,
    items: [
      { q: 1, n: 'Acai Bowl', m: ['1 Granola', '1 Honey Drizzle'] },
      { q: 1, n: 'Green Smoothie' },
    ],
  },
  {
    id: 'mock-331',
    no: 'A1',
    venue: 'Mama Musubi',
    group: 'active',
    kind: 'Pickup',
    due: 'Due 11:33PM',
    status: 'cooking',
    cta: 'finish',
    timer: '00:05:00',
    pax: 3,
    items: [
      { q: 2, n: 'Spam Musubi' },
      { q: 1, n: 'Teriyaki Chicken Musubi', m: ['1 Extra Nori'] },
    ],
  },
  {
    id: 'mock-332',
    no: 'B3',
    venue: 'Bad-Ass Breakfast',
    group: 'active',
    kind: 'Pickup',
    due: 'Due 11:44PM',
    status: 'queue',
    cta: 'start',
    timer: '00:00:00',
    pax: 4,
    items: [
      { q: 1, n: 'Breakfast Burrito', m: ['1 Hot Sauce', '1 Sour Cream'] },
      { q: 2, n: 'Hash Browns' },
    ],
  },
  {
    id: 'mock-333',
    no: 'T3',
    venue: 'The Halal Guys',
    group: 'active',
    kind: 'Pickup',
    due: 'Due 11:45 AM',
    status: 'queue',
    cta: 'start',
    timer: '00:00:00',
    pax: 5,
    items: [
      { q: 1, n: 'Beef Gyro Sandwich', m: ['1 Tomato', '1 Hummus Scoop 1'] },
      { q: 1, n: 'Vegan salad' },
    ],
  },
  {
    id: 'mock-334',
    no: 'C2',
    venue: 'Sushirrito',
    group: 'active',
    kind: 'Dine-in',
    due: 'Due 11:51PM',
    status: 'packing',
    cta: 'finish',
    timer: '00:02:10',
    pax: 2,
    items: [{ q: 2, n: 'Salmon Hand Roll' }, { q: 1, n: 'Miso Soup' }],
  },
  {
    id: 'mock-335',
    no: 'T12',
    venue: 'Bowl & Broth',
    group: 'scheduled',
    kind: 'Dine-in',
    due: 'Due 12:05AM',
    status: 'queue',
    cta: 'start',
    timer: '00:00:00',
    pax: 4,
    items: [{ q: 1, n: 'Chicken Ramen' }, { q: 1, n: 'Gyoza (6 pcs)' }],
  },
  {
    id: 'mock-336',
    no: 'T4',
    venue: 'Amazebowls',
    group: 'scheduled',
    kind: 'Pickup',
    due: 'Due 12:15AM',
    status: 'queue',
    cta: 'start',
    timer: '00:00:00',
    pax: 1,
    items: [{ q: 1, n: 'Protein Bowl', m: ['1 Avocado'] }],
  },
  {
    id: 'mock-337',
    no: 'K7',
    venue: 'Mama Musubi',
    group: 'completed',
    kind: 'Pickup',
    due: 'Done 11:20PM',
    status: 'packing',
    cta: 'finish',
    timer: '00:00:00',
    pax: 2,
    items: [{ q: 3, n: 'Spam Musubi' }],
  },
  {
    id: 'mock-338',
    no: 'T18',
    venue: 'The Halal Guys',
    group: 'completed',
    kind: 'Dine-in',
    due: 'Done 11:16PM',
    status: 'delayed',
    cta: 'finish',
    timer: '00:00:00',
    pax: 3,
    items: [{ q: 1, n: 'Combo Platter' }, { q: 2, n: 'Pita Bread' }],
  },
];

export const statusLabel: Record<KdsMockStatus, string> = {
  delayed: 'Delayed',
  cooking: 'Cooking',
  queue: 'Queue',
  packing: 'Packing',
};

export const statusColor: Record<KdsMockStatus, string> = {
  delayed: '#b91c1c',
  cooking: '#d97706',
  queue: '#1f2937',
  packing: '#0f766e',
};

export const tableDisplay = (no: string): string =>
  no.replace(/^table\s*:\s*/i, '').replace(/^#/, '').trim();
