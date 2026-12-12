/**
 * Catalog of app areas + sub-functions for feedback/bug reports.
 * Keep in sync with routes under (app); pathPrefix is used to pre-select from current URL (longest match wins).
 */

export type FeedbackFunctionOption = {
  id: string;
  label: string;
};

export type FeedbackPageOption = {
  id: string;
  label: string;
  /** Used to guess page from $page.url.pathname — no trailing slash */
  pathPrefix: string;
  functions: FeedbackFunctionOption[];
};

const f = {
  general: { id: 'general', label: 'General / whole page' } satisfies FeedbackFunctionOption,
  loadSync: { id: 'load_sync', label: 'Loading, saving, or sync' } satisfies FeedbackFunctionOption,
  searchFilter: { id: 'search_filter', label: 'Search or filters' } satisfies FeedbackFunctionOption,
  forms: { id: 'forms', label: 'Forms, validation, or submit' } satisfies FeedbackFunctionOption,
  lists: { id: 'lists', label: 'Lists, tables, or sorting' } satisfies FeedbackFunctionOption,
  printExport: { id: 'print_export', label: 'Print, PDF, or export' } satisfies FeedbackFunctionOption,
  realtime: { id: 'realtime', label: 'Live updates or realtime' } satisfies FeedbackFunctionOption,
  payments: { id: 'payments', label: 'Payments or tenders' } satisfies FeedbackFunctionOption,
  hardware: { id: 'hardware', label: 'Printer, scanner, or hardware' } satisfies FeedbackFunctionOption,
  other: { id: 'other_fn', label: 'Other (explain below)' } satisfies FeedbackFunctionOption,
};

/** Special page when nothing matches */
export const FEEDBACK_PAGE_OTHER_ID = 'other';

export const FEEDBACK_PAGES: FeedbackPageOption[] = [
  {
    id: 'dashboard',
    label: 'Dashboard',
    pathPrefix: '/dashboard',
    functions: [f.general, f.loadSync, { id: 'nav', label: 'Navigation & branch switcher' }, f.searchFilter, f.other],
  },
  {
    id: 'branch_list',
    label: 'Branches',
    pathPrefix: '/branch',
    functions: [
      f.general,
      { id: 'create', label: 'Create branch' },
      { id: 'edit', label: 'Edit branch or settings' },
      f.forms,
      f.loadSync,
      f.other,
    ],
  },
  {
    id: 'pos',
    label: 'Point of Sale',
    pathPrefix: '/point-of-sale',
    functions: [
      f.general,
      { id: 'menu_grid', label: 'Menu & item grid' },
      { id: 'cart', label: 'Cart & line items' },
      { id: 'modifiers', label: 'Modifiers & notes' },
      f.payments,
      { id: 'discounts', label: 'Discounts or comps' },
      f.printExport,
      f.hardware,
      f.other,
    ],
  },
  {
    id: 'pos_history',
    label: 'POS order history',
    pathPrefix: '/point-of-sale/history',
    functions: [f.general, f.lists, f.searchFilter, f.loadSync, f.printExport, f.other],
  },
  {
    id: 'orders',
    label: 'Orders',
    pathPrefix: '/orders',
    functions: [
      f.general,
      f.lists,
      f.searchFilter,
      { id: 'detail', label: 'Order detail view' },
      { id: 'status', label: 'Status changes or KDS handoff' },
      f.loadSync,
      f.other,
    ],
  },
  {
    id: 'table_orders',
    label: 'Table orders',
    pathPrefix: '/table-orders',
    functions: [f.general, f.lists, f.searchFilter, f.realtime, f.other],
  },
  {
    id: 'kds',
    label: 'Kitchen display (KDS)',
    pathPrefix: '/kds',
    functions: [
      f.general,
      { id: 'queue', label: 'Order queue & cards' },
      { id: 'bump', label: 'Bump / advance status' },
      f.realtime,
      f.printExport,
      f.other,
    ],
  },
  {
    id: 'kds_print',
    label: 'KDS print ticket',
    pathPrefix: '/kds/print',
    functions: [f.general, f.printExport, f.hardware, f.other],
  },
  {
    id: 'menus',
    label: 'Menus',
    pathPrefix: '/menus',
    functions: [
      f.general,
      { id: 'categories', label: 'Categories' },
      { id: 'items', label: 'Menu items & variants' },
      { id: 'media', label: 'Images or media' },
      f.forms,
      f.loadSync,
      f.other,
    ],
  },
  {
    id: 'inventory',
    label: 'Inventory',
    pathPrefix: '/inventory',
    functions: [
      f.general,
      { id: 'stock', label: 'Stock levels & adjustments' },
      { id: 'lots', label: 'Lots, batches, or expiry' },
      { id: 'po', label: 'Purchase orders or receiving' },
      { id: 'catalog', label: 'Catalog / ingredients' },
      { id: 'recipes', label: 'Recipes & BOM' },
      { id: 'suppliers', label: 'Suppliers' },
      { id: 'waste', label: 'Waste logging' },
      { id: 'count', label: 'Stocktake / count' },
      { id: 'labels', label: 'Labels & QR' },
      { id: 'analytics', label: 'Inventory analytics' },
      f.searchFilter,
      f.forms,
      f.loadSync,
      f.other,
    ],
  },
  {
    id: 'staff',
    label: 'Staff',
    pathPrefix: '/staff',
    functions: [
      f.general,
      { id: 'invite', label: 'Invites & onboarding' },
      { id: 'roles', label: 'Roles & permissions' },
      f.forms,
      f.loadSync,
      f.other,
    ],
  },
  {
    id: 'reports',
    label: 'Reports',
    pathPrefix: '/reports',
    functions: [f.general, f.lists, f.searchFilter, f.printExport, { id: 'charts', label: 'Charts or summaries' }, f.loadSync, f.other],
  },
  {
    id: 'units',
    label: 'Units',
    pathPrefix: '/units',
    functions: [f.general, f.forms, f.lists, f.loadSync, f.other],
  },
  {
    id: 'notifications',
    label: 'Notifications',
    pathPrefix: '/notifications',
    functions: [f.general, f.lists, f.realtime, f.other],
  },
  {
    id: 'settings_account',
    label: 'Settings — Account',
    pathPrefix: '/settings/account',
    functions: [f.general, f.forms, f.loadSync, f.other],
  },
  {
    id: 'settings_security',
    label: 'Settings — Security',
    pathPrefix: '/settings/security',
    functions: [f.general, f.forms, { id: 'sessions', label: 'Sessions & devices' }, f.loadSync, f.other],
  },
  {
    id: 'settings_tenant',
    label: 'Settings — Tenant',
    pathPrefix: '/settings/tenant',
    functions: [f.general, f.forms, f.loadSync, f.other],
  },
  {
    id: 'settings_subscription',
    label: 'Settings — Subscription',
    pathPrefix: '/settings/subscription',
    functions: [f.general, f.forms, f.loadSync, f.other],
  },
  {
    id: 'billing_plan',
    label: 'Subscription & billing',
    pathPrefix: '/manage-subscription-plan',
    functions: [f.general, f.forms, f.payments, f.loadSync, f.other],
  },
];

const OTHER_PAGE: FeedbackPageOption = {
  id: FEEDBACK_PAGE_OTHER_ID,
  label: 'Other / not listed',
  pathPrefix: '',
  functions: [{ id: 'describe', label: 'Describe the area in the text box' }, f.other],
};

/** All pages including “Other” (for dropdowns). */
export function allFeedbackPages(): FeedbackPageOption[] {
  return [...FEEDBACK_PAGES, OTHER_PAGE];
}

/** Longest pathPrefix wins; ignores OTHER. */
export function guessFeedbackPageId(pathname: string): string {
  const normalized = pathname.replace(/\/+$/, '') || '/';
  const candidates = FEEDBACK_PAGES.filter((p) => p.pathPrefix.length > 0)
    .map((p) => ({ p, len: p.pathPrefix.length }))
    .sort((a, b) => b.len - a.len);

  for (const { p } of candidates) {
    const pre = p.pathPrefix.replace(/\/+$/, '') || '/';
    if (normalized === pre || normalized.startsWith(pre + '/')) {
      return p.id;
    }
  }
  return FEEDBACK_PAGE_OTHER_ID;
}

export function findFeedbackPage(id: string): FeedbackPageOption | undefined {
  return allFeedbackPages().find((p) => p.id === id);
}

export function filterPages(query: string): FeedbackPageOption[] {
  const q = query.trim().toLowerCase();
  const list = allFeedbackPages();
  if (!q) return list;
  return list.filter(
    (p) => p.label.toLowerCase().includes(q) || p.id.toLowerCase().includes(q) || p.pathPrefix.toLowerCase().includes(q),
  );
}

export function filterFunctions(pageId: string | null, query: string): FeedbackFunctionOption[] {
  const page = pageId ? findFeedbackPage(pageId) : undefined;
  const fns = page?.functions ?? [];
  const q = query.trim().toLowerCase();
  if (!q) return fns;
  return fns.filter((fn) => fn.label.toLowerCase().includes(q) || fn.id.toLowerCase().includes(q));
}

export type FeedbackLocationSelection = {
  pageId: string;
  pageLabel: string;
  functionId: string;
  functionLabel: string;
};

export function resolveLocationLabels(pageId: string, functionId: string): FeedbackLocationSelection | null {
  const page = findFeedbackPage(pageId);
  if (!page) return null;
  const fn = page.functions.find((x) => x.id === functionId);
  if (!fn) return null;
  return {
    pageId: page.id,
    pageLabel: page.label,
    functionId: fn.id,
    functionLabel: fn.label,
  };
}
