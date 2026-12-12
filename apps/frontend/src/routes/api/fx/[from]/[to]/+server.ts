import type { RequestHandler } from './$types';

const UPSTREAM = 'https://fxapi.app/api';
const FETCH_TIMEOUT_MS = 12_000;

function isIso3(s: string): boolean {
  return /^[A-Za-z]{3}$/.test(s);
}

export const GET: RequestHandler = async ({ params }) => {
  const from = String(params.from ?? '').toUpperCase();
  const to = String(params.to ?? '').toUpperCase();
  if (!isIso3(from) || !isIso3(to)) {
    return new Response(JSON.stringify({ error: 'Invalid currency codes' }), {
      status: 400,
      headers: { 'Content-Type': 'application/json' },
    });
  }

  const url = `${UPSTREAM}/${from}/${to}.json`;
  const ac = new AbortController();
  const t = setTimeout(() => ac.abort(), FETCH_TIMEOUT_MS);

  try {
    const res = await fetch(url, {
      signal: ac.signal,
      headers: { Accept: 'application/json' },
    });
    clearTimeout(t);
    if (!res.ok) {
      return new Response(JSON.stringify({ error: 'Upstream rate unavailable' }), {
        status: 502,
        headers: { 'Content-Type': 'application/json' },
      });
    }
    const body = (await res.json()) as { base?: string; target?: string; rate?: number };
    const rate = typeof body.rate === 'number' && Number.isFinite(body.rate) ? body.rate : null;
    if (rate == null) {
      return new Response(JSON.stringify({ error: 'Invalid upstream payload' }), {
        status: 502,
        headers: { 'Content-Type': 'application/json' },
      });
    }
    return new Response(
      JSON.stringify({
        rate,
        base: body.base ?? from,
        target: body.target ?? to,
      }),
      { status: 200, headers: { 'Content-Type': 'application/json' } },
    );
  } catch {
    clearTimeout(t);
    return new Response(JSON.stringify({ error: 'Rate fetch failed' }), {
      status: 502,
      headers: { 'Content-Type': 'application/json' },
    });
  }
};
