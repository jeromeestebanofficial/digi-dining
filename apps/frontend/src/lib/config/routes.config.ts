import { ROUTES } from '$lib/utils/constants';
import { PERMISSIONS } from '$lib/config/permissions.config';

// Public routes — accessible without authentication
export const PUBLIC_ROUTES: string[] = [ROUTES.HOME, ROUTES.LOGIN, ROUTES.REGISTER];

// Route metadata for navigation (label, icon key, required permission)
export interface RouteConfig {
  path: string;
  label: string;
  icon: string;
  /** Permission required to see this nav item. undefined = visible to all authenticated users. */
  permission?: string;
}

export const NAV_ROUTES: RouteConfig[] = [
  { path: ROUTES.DASHBOARD,    label: 'Dashboard',     icon: 'grid',          permission: PERMISSIONS.DASHBOARD_VIEW },
  { path: ROUTES.NOTIFICATIONS, label: 'Notifications', icon: 'bell',       permission: PERMISSIONS.DASHBOARD_VIEW },
  { path: ROUTES.POS,          label: 'Point of Sale', icon: 'shopping-cart',  permission: PERMISSIONS.ORDERS_CREATE },
  { path: ROUTES.KDS,          label: 'KDS Monitor',   icon: 'monitor',       permission: PERMISSIONS.KDS_VIEW },
  { path: ROUTES.TABLE_ORDERS, label: 'Table Orders',  icon: 'clipboard',     permission: PERMISSIONS.ORDERS_VIEW },
  { path: ROUTES.MENUS,        label: 'Menus',         icon: 'menu',          permission: PERMISSIONS.MENU_VIEW },
  { path: ROUTES.INVENTORY,    label: 'Inventory',     icon: 'package',       permission: PERMISSIONS.INVENTORY_VIEW },
  { path: ROUTES.ORDERS,       label: 'Orders',        icon: 'list',          permission: PERMISSIONS.ORDERS_VIEW },
  { path: ROUTES.REPORTS,      label: 'Reports',       icon: 'bar-chart',     permission: PERMISSIONS.REPORTS_VIEW },
  { path: ROUTES.AUDIT,        label: 'Audit Log',     icon: 'shield',        permission: PERMISSIONS.BRANCHES_VIEW },
  { path: ROUTES.BRANCH,       label: 'Branches',      icon: 'map-pin',       permission: PERMISSIONS.BRANCHES_VIEW },
  { path: '/staff',            label: 'Staff',         icon: 'users',         permission: PERMISSIONS.STAFF_VIEW },
];
