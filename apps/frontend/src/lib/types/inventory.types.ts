/* ── Catalog ── */

export type CatalogItemType = 'raw_ingredient' | 'wip' | 'finished_good' | 'supplies';

export interface CatalogItem {
  id: string;
  tenant_id: string | null;
  name: string;
  sku?: string;
  image_path?: string;
  item_type: CatalogItemType;
  category?: string;
  description?: string;
  /** Where the item is stored in the restaurant (e.g. walk-in fridge, dry store). */
  storage_location?: string;
  purchase_unit?: string;
  usage_unit?: string;
  cost_per_purchase_unit?: number;
  track_inventory?: boolean;
  low_stock_threshold?: number;
  reorder_point?: number;
  is_global: boolean;
  is_sellable?: boolean;
  recipe?: Recipe;
  unit_conversions?: UnitConversion[];
  created_at: string;
  updated_at: string;
  deleted_at?: string;
  supplier_preference?: string;
  /** Preferred vendor for PO grouping (Smart Suggest). */
  supplier_id?: string | null;
  supplier?: { id: string; name: string; supplier_code?: string | null };
}

/* ── Inventory Items ── */

export interface InventoryItem {
  id: string;
  tenant_id: string;
  branch_id: string;
  menu_item_id?: string;
  catalog_item_id?: string;
  menu_item?: {
    id: string;
    name: string;
    sku?: string;
    image_path?: string;
    category?: { id: string; name: string };
  };
  catalog_item?: CatalogItem;
  quantity: number;
  unit: string;
  low_stock_threshold?: number;
  reorder_point?: number;
  yield_percentage?: number;
  portion_size?: number;
  portion_unit?: string;
  portions_available?: number;
  best_before_date?: string;
  prep_date?: string;
  batch_number?: string;
  last_restocked_at?: string;
  sort_order?: number;
  lots?: InventoryLot[];
  display_name?: string;
  created_at: string;
  updated_at: string;
}

/* ── Stock Movements ── */

export interface StockMovement {
  id: string;
  inventory_item_id: string;
  lot_id?: string | null;
  type: 'restock' | 'sale' | 'void' | 'manual_adjustment' | 'waste' | 'initial_balance';
  quantity_change: number;
  quantity_after: number;
  actor_type: 'user' | 'system' | 'admin';
  actor_id?: string;
  reference_type?: string;
  reference_id?: string;
  note?: string;
  created_at: string;
  /** Present when API loads nested relations (e.g. waste-movements). */
  inventory_item?: InventoryItem;
  lot?: InventoryLot;
}

/* ── Alerts ── */

export interface StockAlert {
  id: string;
  inventory_item_id: string;
  type: 'low_stock' | 'out_of_stock';
  inventory_item?: InventoryItem;
  notified_at?: string;
  resolved_at?: string;
  created_at: string;
}

export interface InventoryStats {
  total: number;
  lowStock: number;
  oos: number;
  expiring: number;
}

export type InventoryFilter = 'all' | 'low_stock' | 'oos' | 'expiring';

/* ── Physical Count ── */

export interface PhysicalCountResult {
  item: InventoryItem;
  system_qty: number;
  counted: number;
  variance: number;
  movement?: StockMovement;
}

/* ── Reports ── */

export interface VarianceEntry {
  inventory_item: InventoryItem;
  total_sold: number;
  total_waste: number;
  adjustments: number;
  net_change: number;
  theoretical_usage?: number;
  actual_usage?: number;
  usage_variance?: number;
}

export interface QrLabelData {
  id: string;
  name: string;
  sku?: string;
  batch_number?: string;
  prep_date?: string;
  best_before_date?: string;
  unit: string;
  reorder_point?: number | null;
}

/* ── Recipes ── */

export interface Recipe {
  id: string;
  tenant_id: string;
  catalog_item_id?: string | null;
  catalog_item?: CatalogItem;
  menu_item_id?: string | null;
  menu_item?: { id: string; name: string; base_price: string | number; sku?: string | null; image_path?: string | null };
  menu_item_variant_id?: string | null;
  menu_item_variant?: { id: string; name: string; price: string };
  yield_qty: number;
  yield_unit?: string;
  instructions?: string;
  lines?: RecipeLine[];
  created_at: string;
  updated_at: string;
}

export interface RecipeLine {
  id: string;
  recipe_id: string;
  catalog_item_id: string;
  catalog_item?: CatalogItem;
  quantity: number;
  unit: string;
  wastage_pct?: number;
  sort_order: number;
}

export interface RecipeCost {
  recipe: Recipe;
  lines: {
    catalog_item: CatalogItem;
    quantity: number;
    unit: string;
    wastage_pct: number;
    unit_cost: number | null;
    line_cost: number | null;
    has_recipe: boolean;
  }[];
  total_cost: number;
  cost_per_yield: number;
}

export interface IngredientCostInfo {
  cost_per_usage_unit: number | null;
  usage_unit: string | null;
  has_recipe: boolean;
  recipe_cost_per_yield: number | null;
  latest_po_unit_cost: number | null;
  catalog_purchase_cost: number | null;
  cost_change_pct: number | null;
}

/* ── UOM Conversions ── */

export interface UnitConversion {
  id: string;
  tenant_id?: string;
  catalog_item_id?: string;
  from_unit: string;
  to_unit: string;
  factor: number;
  is_global: boolean;
  created_at: string;
}

/* ── Suppliers ── */

export type SupplierPrimaryCategory = 'meat' | 'dairy' | 'produce' | 'dry_goods' | 'packaging';

export type WeekdayKey = 'sun' | 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat';

export interface Supplier {
  id: string;
  tenant_id: string;
  name: string;
  supplier_code?: string | null;
  primary_category?: SupplierPrimaryCategory | null;
  contact_name?: string;
  email?: string;
  phone?: string;
  whatsapp?: string;
  address?: string;
  delivery_days?: WeekdayKey[] | null;
  order_cutoff_time?: string | null;
  lead_time_days?: number | null;
  min_order_value?: number;
  payment_terms_days?: number;
  tax_registration?: string | null;
  bank_details?: string | null;
  default_tax_rate?: number | null;
  notes?: string;
  purchase_orders?: PurchaseOrder[];
  created_at: string;
  updated_at: string;
}

export interface SupplierInvoice {
  id: string;
  supplier_id: string;
  supplier?: { id: string; name: string };
  branch_id?: string | null;
  invoice_ref?: string | null;
  invoice_date: string;
  amount: number;
  payment_terms_days: number;
  due_date: string;
  paid_at?: string | null;
  notes?: string | null;
}

export interface PayableDashboardData {
  overdue: SupplierInvoice[];
  due_soon: SupplierInvoice[];
  upcoming: SupplierInvoice[];
  counts: { overdue: number; due_soon: number; upcoming: number };
}

/* ── Purchase Orders ── */

export type POStatus = 'draft' | 'submitted' | 'sent' | 'partial' | 'received' | 'cancelled';

export interface PurchaseOrder {
  id: string;
  tenant_id: string;
  branch_id: string;
  po_number?: string | null;
  supplier_id?: string;
  supplier?: Supplier;
  supplier_invoice_ref?: string | null;
  status: POStatus;
  order_date?: string;
  expected_date?: string;
  received_date?: string;
  notes?: string;
  tax_exempt?: boolean;
  subtotal?: number;
  tax_amount?: number;
  total_amount: number;
  lines?: PurchaseOrderLine[];
  created_at: string;
  updated_at: string;
}

export interface PurchaseOrderLine {
  id: string;
  purchase_order_id: string;
  catalog_item_id: string;
  catalog_item?: CatalogItem;
  quantity: number;
  unit: string;
  unit_cost: number;
  total_cost: number;
  is_taxable?: boolean;
  received_qty: number;
}

/* ── Inventory Lots (FEFO) ── */

export interface InventoryLot {
  id: string;
  inventory_item_id: string;
  inventory_item?: InventoryItem;
  batch_number?: string;
  quantity: number;
  received_at: string;
  prep_date?: string | null;
  best_before_date?: string | null;
  is_active: boolean;
  is_expired?: boolean;
  created_at: string;
  updated_at: string;
}

/* ── Stocktake sessions ── */

export interface StocktakeLine {
  id: string;
  stocktake_session_id: string;
  inventory_item_id: string;
  /** null = aggregate item-level line; non-null = per-lot line */
  inventory_lot_id?: string | null;
  counted: number;
  system_qty_snapshot?: number | null;
  unit_cost_snapshot?: number | null;
  value_variance?: number | null;
  high_variance?: boolean;
  batch_label?: string | null;
  inventory_item?: InventoryItem;
  lot?: InventoryLot;
}

export interface StocktakeSession {
  id: string;
  tenant_id: string;
  branch_id: string;
  user_id: string;
  status: 'draft' | 'pending_approval' | 'approved' | 'rejected';
  mode: 'blind' | 'guided';
  location_key?: string | null;
  title?: string | null;
  /** Groups multiple location sessions from the same run (optional). */
  group_id?: string | null;
  submitted_at?: string | null;
  approved_by?: string | null;
  approved_at?: string | null;
  financial_impact_total?: number | null;
  created_at: string;
  updated_at: string;
  lines?: StocktakeLine[];
  user?: { id: number; name?: string };
}

export interface LotQrLabelData {
  lot_id: string;
  inventory_item_id: string;
  name?: string;
  sku?: string;
  batch_number?: string;
  received_at?: string;
  prep_date?: string;
  best_before_date?: string;
  quantity: number;
  unit?: string;
}

/* ── Daily Snapshots ── */

export interface DailyInventorySnapshot {
  id: string;
  tenant_id: string;
  branch_id: string;
  inventory_item_id: string;
  inventory_item?: InventoryItem;
  snapshot_date: string;
  closing_quantity: number;
  closing_value: number;
}

/* ── Suggested Orders ── */

export interface SuggestedOrderItem {
  inventory_item: InventoryItem;
  catalog_item?: CatalogItem;
  /** False when inventory row has no catalog link — cannot be added to a PO until linked. */
  has_catalog?: boolean;
  current_qty: number;
  reorder_point: number;
  suggested_qty: number;
  unit: string;
  /** suggested_qty × catalog cost (purchase unit), when catalog exists */
  estimated_line_total?: number;
  /** Same as catalog cost_per_purchase_unit when linked; sent explicitly by API */
  unit_cost?: number;
}

export type SmartSuggestReasonCode = 'low_stock' | 'forecast';

export interface SmartSuggestReason {
  code: SmartSuggestReasonCode;
  label: string;
}

/** One row from the Smart Suggest engine (par + forecast BOM). */
export interface SmartSuggestLine {
  catalog_item: CatalogItem;
  inventory_item?: InventoryItem | null;
  par_level?: number | null;
  current_qty?: number | null;
  qty_from_par: number;
  qty_from_forecast: number;
  suggested_qty: number;
  unit_cost: number;
  estimated_line_total: number;
  reasons: SmartSuggestReason[];
  has_catalog: boolean;
}

export interface SmartSuggestGroup {
  supplier_id: string | null;
  supplier: Supplier | null;
  lines: SmartSuggestLine[];
}

export interface SmartSuggestPayload {
  groups: SmartSuggestGroup[];
  meta: {
    sales_window_days: number;
    forecast_horizon_days: number;
    notes: string;
  };
}

/** POST /v1/purchase-orders/preview-from-menu — menu portions × recipe BOM → purchase units. */
export interface MenuOrderMergedLine {
  catalog_item_id: string;
  catalog_item: {
    id: string;
    name: string;
    sku?: string | null;
    purchase_unit?: string | null;
    supplier_id?: string | null;
    supplier?: { id: string; name: string } | null;
  };
  quantity: number;
  unit: string;
  unit_cost: number;
  is_taxable: boolean;
  supplier_id?: string | null;
}

export interface MenuExplosionCatalogLine {
  catalog_item_id: string;
  catalog_item: {
    id: string;
    name: string;
    sku?: string | null;
    purchase_unit?: string | null;
    supplier_id?: string | null;
  };
  need_qty_purchase: number;
  unit: string;
  unit_cost: number;
  bom_line_quantity: number;
  bom_line_unit: string;
  wastage_pct: number;
}

export interface MenuExplosionRow {
  menu_item_id: string;
  menu_item_name: string;
  portion_qty: number;
  menu_item_variant_id: string | null;
  variant_label: string | null;
  yield_qty?: number;
  yield_unit?: string | null;
  used_base_recipe_fallback?: boolean;
  catalog_lines: MenuExplosionCatalogLine[];
  recipe_missing: boolean;
}

export interface MenuOrderPreviewPayload {
  merged_lines: MenuOrderMergedLine[];
  menu_explosion: MenuExplosionRow[];
  warnings: string[];
}

/* ── Waste Analytics ── */

export interface WasteAnalytics {
  total_quantity: number;
  total_cost: number;
  by_reason: Record<string, { count: number; quantity: number }>;
  by_day: Record<string, { count: number; quantity: number }>;
}

/** Response from POST /v1/inventory/waste-log */
export interface WasteLogResult {
  waste_type: 'catalog' | 'menu';
  movements: Array<{
    id: string;
    inventory_item_id: string;
    type: string;
    quantity_change: number;
    quantity_after: number;
    note?: string;
    reference_type?: string;
    reference_id?: string;
    created_at?: string;
  }>;
  total_cost_estimate: number;
}


/* ── Units ── */

export interface Unit {
  id: string;
  name: string;
  symbol: string;
  created_at: string;
  updated_at: string;
}

/* ── Inventory Analytics ── */

export interface AnalyticsDataset {
  /** Human-readable category label. */
  label: string;
  /** Raw catalog.category string (not a UUID — inventory_catalog has no category_id). */
  category_key: string;
  /** Values aligned to the parent series labels array. */
  data: number[];
}

export interface AnalyticsSeries {
  /** Date strings for each bucket (day: YYYY-MM-DD, week/month: bucket start date). */
  labels: string[];
  datasets: AnalyticsDataset[];
}

export interface InventoryAnalyticsSummary {
  /** Net COGS: PO received cost + stocktake value adjustments. */
  cogs: number;
  /** PO received cost component of COGS. */
  cogs_po: number;
  /** Stocktake value adjustment component (negative = shrinkage gain). */
  cogs_stocktake: number;
  /** Inventory turnover ratio for the period; null when average inventory is zero. */
  turnover: number | null;
  /** Recipe-theoretical vs actual usage delta in dollars. Positive = less used than expected. */
  variance_dollars: number;
  period: { from: string; to: string };
}

export interface InventoryAnalyticsResponse {
  summary: InventoryAnalyticsSummary;
  byCategoryDate: {
    /** PO received cost by category per date bucket. */
    cogs: AnalyticsSeries;
    /** Waste + negative adjustment cost by category per date bucket. */
    variance_dollars: AnalyticsSeries;
  };
}

export interface WasteForecastItem {
  inventory_catalog_id: string | null;
  name: string | null;
  /** Raw catalog.category string. */
  category_key: string;
  lot_id: string;
  quantity_uom: string;
  best_before_date: string;
  at_risk_quantity: number;
  /** Capped at 15%. */
  suggested_po_reduction_percent: number;
  message: string;
}