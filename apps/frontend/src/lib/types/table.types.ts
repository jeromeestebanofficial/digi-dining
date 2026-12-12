/** Included on GET /v1/tables and GET /v1/tables/{id} so staff can read timer flags without branches.settings. */
export interface TablesApiMeta {
  seat_timer_enabled: boolean;
  seat_timer_limit_minutes: string | null;
  seat_timer_auto_start_on_served: boolean;
}

export interface TableSessionSummary {
  id: string;
  status: string;
  opened_at: string;
  seat_timer_started_at: string | null;
  seat_timer_deadline_at: string | null;
}

export interface RestaurantTable {
  id: string;
  tenant_id: string;
  branch_id: string;
  name: string;
  capacity: number | null;
  is_active: boolean;
  active_session_count: number;
  active_session: TableSessionSummary | null;
  active_qr_code: QrCode | null;
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface QrCode {
  id: string;
  table_id: string;
  token: string;
  qr_url: string;
  is_active: boolean;
  expires_at: string;
  invalidated_at: string | null;
  created_at: string;
}

export interface TableSession {
  id: string;
  table_id: string;
  token: string;
  status: 'active' | 'closed' | 'expired';
  opened_at: string;
  closed_at: string | null;
  expires_at: string;
}

export interface CreateTablePayload {
  name: string;
  capacity?: number | null;
  is_active?: boolean;
  branch_id?: string;
}

export interface UpdateTablePayload {
  name?: string;
  capacity?: number | null;
  is_active?: boolean;
}
