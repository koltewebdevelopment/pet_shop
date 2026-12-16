/**
 * Cloudflare Worker D1 API Proxy for Pet Shop PHP Application.
 * Exposes /health and /query endpoints protected by D1_API_SECRET.
 */

function jsonResponse(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      'Content-Type': 'application/json; charset=utf-8',
    },
  });
}

function isAuthorized(request, env) {
  const secret = (env.D1_API_SECRET || '').trim();
  if (!secret) {
    return false;
  }
  const auth = request.headers.get('Authorization') || '';
  const bearer = auth.toLowerCase().startsWith('bearer ') ? auth.slice(7).trim() : '';
  const headerSecret = request.headers.get('X-API-Secret') || '';
  return bearer === secret || headerSecret === secret;
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    if (url.pathname === '/health' && request.method === 'GET') {
      try {
        await env.DB.prepare('SELECT 1 AS ok').first();
        return jsonResponse({ status: 'ok', database: 'connected' });
      } catch (err) {
        return jsonResponse({ status: 'error', error: err.message }, 500);
      }
    }

    if (url.pathname === '/query' && request.method === 'POST') {
      if (!isAuthorized(request, env)) {
        return jsonResponse({ success: false, errors: [{ code: 401, message: 'Unauthorized' }] }, 401);
      }

      try {
        const body = await request.json();
        const sql = typeof body.sql === 'string' ? body.sql.trim() : '';
        const params = Array.isArray(body.params) ? body.params : [];

        if (!sql) {
          return jsonResponse({ success: false, errors: [{ code: 400, message: 'Missing SQL statement' }] }, 400);
        }

        const stmt = params.length > 0 ? env.DB.prepare(sql).bind(...params) : env.DB.prepare(sql);
        const result = await stmt.all();

        return jsonResponse({
          success: true,
          errors: [],
          result: [
            {
              results: result.results || [],
              success: Boolean(result.success),
              meta: result.meta || {},
            },
          ],
        });
      } catch (err) {
        return jsonResponse({
          success: false,
          errors: [{ code: 500, message: err.message || 'D1 query failed' }],
        }, 500);
      }
    }

    return jsonResponse({ status: 'ok', service: 'pet-shop-d1-worker' });
  },
};
