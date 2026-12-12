export interface NormalizedPaginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

type MaybeWrappedPaginated<T> =
  | NormalizedPaginated<T>
  | { data?: NormalizedPaginated<T> | T[]; current_page?: number; last_page?: number; per_page?: number; total?: number }
  | { data?: T[]; meta?: { current_page?: number; last_page?: number; per_page?: number; total?: number } };

export function normalizePaginated<T>(input: unknown): NormalizedPaginated<T> {
  const src = (input ?? {}) as MaybeWrappedPaginated<T>;
  const nested = src && typeof src === 'object' && !Array.isArray((src as { data?: unknown }).data)
    ? ((src as { data?: unknown }).data as MaybeWrappedPaginated<T> | undefined)
    : undefined;
  const candidate = nested ?? src;

  const data = Array.isArray((candidate as { data?: unknown }).data)
    ? ((candidate as { data?: unknown[] }).data as T[])
    : [];

  const meta = (candidate as { meta?: { current_page?: number; last_page?: number; per_page?: number; total?: number } }).meta;

  const current_page = Number((candidate as { current_page?: number }).current_page ?? meta?.current_page ?? 1);
  const last_page = Number((candidate as { last_page?: number }).last_page ?? meta?.last_page ?? 1);
  const per_page = Number((candidate as { per_page?: number }).per_page ?? meta?.per_page ?? data.length);
  const total = Number((candidate as { total?: number }).total ?? meta?.total ?? data.length);

  return { data, current_page, last_page, per_page, total };
}
