import { api } from './api';
import type { QrCode, TableSession, CreateTablePayload, UpdateTablePayload } from '$lib/types';
import type { RestaurantTable, TableSessionSummary, TablesApiMeta } from '$lib/types/table.types';

function bq(path: string, branchId?: string): string {
  if (!branchId) return path;
  const sep = path.includes('?') ? '&' : '?';
  return `${path}${sep}branch_id=${encodeURIComponent(branchId)}`;
}

export const tableService = {
  getAll: (branchId?: string) =>
    api.get<{ data: RestaurantTable[]; meta?: TablesApiMeta }>(bq('/v1/tables?all=1', branchId)),

  getOne: (id: string, branchId?: string) =>
    api.get<{ data: RestaurantTable; meta?: TablesApiMeta }>(bq(`/v1/tables/${id}`, branchId)),

  create: (payload: CreateTablePayload) =>
    api.post<{ data: RestaurantTable; message: string }>('/v1/tables', payload),

  update: (id: string, payload: UpdateTablePayload & { branch_id?: string }) =>
    api.patch<{ data: RestaurantTable; message: string }>(`/v1/tables/${id}`, payload),

  delete: (id: string, branchId?: string) =>
    api.delete<{ message: string }>(bq(`/v1/tables/${id}`, branchId)),

  generateQr: (tableId: string, branchId?: string) =>
    api.post<{ data: QrCode }>(bq(`/v1/tables/${tableId}/qr`, branchId), {}),

  regenerateQr: (tableId: string, branchId?: string) =>
    api.post<{ data: QrCode }>(bq(`/v1/tables/${tableId}/qr/regenerate`, branchId), {}),

  getActiveSession: (tableId: string, branchId?: string) =>
    api.get<{ data: TableSession }>(bq(`/v1/tables/${tableId}/session`, branchId)),

  transfer: (tableId: string, targetTableId: string, branchId?: string) =>
    api.post<{ message: string; source_table: RestaurantTable; target_table: RestaurantTable }>(
      bq(`/v1/tables/${tableId}/transfer`, branchId),
      { target_table_id: targetTableId },
    ),

  timerStart: (tableId: string, branchId?: string) =>
    api.post<{ message: string; data: TableSessionSummary }>(
      bq(`/v1/tables/${tableId}/session/timer/start`, branchId), {},
    ),

  timerStop: (tableId: string, branchId?: string) =>
    api.post<{ message: string; data: TableSessionSummary }>(
      bq(`/v1/tables/${tableId}/session/timer/stop`, branchId), {},
    ),

  /** Manually open an active session when no QR scan or POS order started one (floor / mark occupied). */
  sessionStart: (tableId: string, branchId?: string) =>
    api.post<{
      message: string;
      data: RestaurantTable;
      meta?: TablesApiMeta;
    }>(bq(`/v1/tables/${tableId}/session/start`, branchId), {}),

  /** Close active session(s); table shows available. Next order creates a new session. */
  sessionEnd: (tableId: string, branchId?: string) =>
    api.post<{
      message: string;
      data: RestaurantTable;
      meta?: TablesApiMeta;
    }>(bq(`/v1/tables/${tableId}/session/end`, branchId), {}),
};
