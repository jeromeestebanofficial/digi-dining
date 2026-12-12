/**
 * Permission constants — must match the backend Permission::MATRIX names exactly.
 * Used for UI guards (hiding/showing elements based on user permissions).
 *
 * The actual permission check uses the `permissions` array from the auth user,
 * which is resolved server-side (role permissions + user overrides, cached in Redis).
 */

export const PERMISSIONS = {
  // Dashboard
  DASHBOARD_VIEW: 'dashboard.view',

  // Branches
  BRANCHES_VIEW: 'branches.view',
  BRANCHES_CREATE: 'branches.create',
  BRANCHES_UPDATE: 'branches.update',

  // Staff
  STAFF_VIEW: 'staff.view',
  STAFF_INVITE: 'staff.invite',
  STAFF_UPDATE: 'staff.update',
  STAFF_DEACTIVATE: 'staff.deactivate',
  STAFF_TRANSFER: 'staff.transfer',

  // Menu
  MENU_VIEW: 'menu.view',
  MENU_CREATE: 'menu.create',
  MENU_UPDATE: 'menu.update',
  MENU_DELETE: 'menu.delete',
  MENU_BULK_TOGGLE: 'menu.bulk_toggle',

  // Orders
  ORDERS_VIEW: 'orders.view',
  ORDERS_CREATE: 'orders.create',
  ORDERS_CANCEL: 'orders.cancel',
  ORDERS_VOID: 'orders.void',

  // KDS
  KDS_VIEW: 'kds.view',
  KDS_ADVANCE: 'kds.advance',

  // Payments
  PAYMENTS_VIEW: 'payments.view',
  PAYMENTS_REFUND: 'payments.refund',

  // Reports
  REPORTS_VIEW: 'reports.view',
  REPORTS_EXPORT: 'reports.export',

  // Inventory
  INVENTORY_VIEW: 'inventory.view',
  INVENTORY_ADJUST: 'inventory.adjust',
  INVENTORY_MANAGE: 'inventory.manage',

  // Billing
  BILLING_VIEW: 'billing.view',
  BILLING_MANAGE: 'billing.manage',

  // Settings
  SETTINGS_VIEW: 'settings.view',
  SETTINGS_UPDATE: 'settings.update',

  // In-app feedback (staff reports; owner triage)
  FEEDBACK_SUBMIT: 'feedback.submit',
  FEEDBACK_REVIEW: 'feedback.review',

  // Sync
  SYNC_VIEW: 'sync.view',

  // Tables
  TABLES_VIEW: 'tables.view',
  TABLES_CREATE: 'tables.create',
  TABLES_UPDATE: 'tables.update',
  TABLES_DELETE: 'tables.delete',
  TABLES_QR_MANAGE: 'tables.qr.manage',
  TABLES_TRANSFER: 'tables.transfer',
  TABLES_SESSION_START: 'tables.session.start',
  TABLES_SESSION_END: 'tables.session.end',
  TABLES_TIMER: 'tables.timer',
} as const;

export type PermissionName = (typeof PERMISSIONS)[keyof typeof PERMISSIONS];

/** All permission strings the frontend knows about (parity with backend `Permission::MATRIX`). Used for tenant-owner UI access. */
export const ALL_UI_PERMISSION_NAMES: readonly string[] = Object.values(PERMISSIONS);
