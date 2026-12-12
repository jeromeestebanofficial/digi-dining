import { PERMISSIONS } from '$lib/config/permissions.config';

type RoutePermissionRule = {
  matcher: RegExp;
  permission: string;
};

const ROUTE_PERMISSION_RULES: RoutePermissionRule[] = [
  { matcher: /^\/branch\/create(?:\/|$)/, permission: PERMISSIONS.BRANCHES_CREATE },
  { matcher: /^\/branch\/[^/]+(?:\/|$)/, permission: PERMISSIONS.BRANCHES_UPDATE },
  { matcher: /^\/branch(?:\/|$)/, permission: PERMISSIONS.BRANCHES_VIEW },

  { matcher: /^\/staff\/roles(?:\/|$)/, permission: PERMISSIONS.STAFF_UPDATE },
  { matcher: /^\/staff(?:\/|$)/, permission: PERMISSIONS.STAFF_VIEW },

  { matcher: /^\/menus\/create(?:\/|$)/, permission: PERMISSIONS.MENU_CREATE },
  { matcher: /^\/menus\/[^/]+(?:\/|$)/, permission: PERMISSIONS.MENU_UPDATE },
  { matcher: /^\/menus(?:\/|$)/, permission: PERMISSIONS.MENU_VIEW },

  { matcher: /^\/inventory\/analytics(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/catalog(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/recipes(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/suppliers(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/purchase-orders(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/purchase-orders(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/lots(?:\/|$)/, permission: PERMISSIONS.INVENTORY_MANAGE },
  { matcher: /^\/inventory\/count(?:\/|$)/, permission: PERMISSIONS.INVENTORY_ADJUST },
  { matcher: /^\/inventory(?:\/|$)/, permission: PERMISSIONS.INVENTORY_VIEW },

  { matcher: /^\/orders(?:\/|$)/, permission: PERMISSIONS.ORDERS_VIEW },
  { matcher: /^\/point-of-sale(?:\/|$)/, permission: PERMISSIONS.ORDERS_CREATE },
  { matcher: /^\/kds(?:\/|$)/, permission: PERMISSIONS.KDS_VIEW },
  { matcher: /^\/table-orders(?:\/|$)/, permission: PERMISSIONS.ORDERS_VIEW },

  { matcher: /^\/reports(?:\/|$)/, permission: PERMISSIONS.REPORTS_VIEW },
  { matcher: /^\/audit(?:\/|$)/, permission: PERMISSIONS.BRANCHES_VIEW },
  { matcher: /^\/manage-subscription-plan(?:\/|$)/, permission: PERMISSIONS.BILLING_VIEW },
];

export function requiredPermissionForPath(pathname: string): string | null {
  for (const rule of ROUTE_PERMISSION_RULES) {
    if (rule.matcher.test(pathname)) return rule.permission;
  }
  return null;
}
