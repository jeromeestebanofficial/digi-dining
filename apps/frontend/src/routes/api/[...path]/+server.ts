import type { RequestHandler } from './$types';

// Reserved endpoint for a server-side API proxy.
export const GET: RequestHandler = async () => {
  return new Response('Not implemented', { status: 501 });
};
