// Application-wide constants

export const APP_NAME = 'DigiDining';

export const ORDER_STATUSES = [
  'received',
  'preparing',
  'ready',
  'served',
  'canceled',
  'voided',
] as const;
export const ORDER_TYPES = ['dine_in', 'takeout'] as const;

export const USER_ROLES = ['owner', 'manager', 'cashier', 'staff'] as const;

export const ROUTES = {
  HOME: '/',
  LOGIN: '/login',
  REGISTER: '/register',
  DASHBOARD: '/dashboard',
  NOTIFICATIONS: '/notifications',
  POS: '/point-of-sale',
  POS_HISTORY: '/point-of-sale/history',
  KDS: '/kds',
  BRANCH: '/branch',
  BRANCH_CREATE: '/branch/create',
  MENUS: '/menus',
  INVENTORY: '/inventory',
  ORDERS: '/orders',
  TABLE_ORDERS: '/table-orders',
  REPORTS: '/reports',
  AUDIT: '/audit',
  REPORTS_SALES: '/reports/sales',
  REPORTS_INVENTORY: '/reports/inventory',
  STAFF: '/staff',
  SETTINGS_ACCOUNT: '/settings/account',
  SETTINGS_SECURITY: '/settings/security',
  SETTINGS_SUBSCRIPTION: '/settings/subscription'
} as const;
