/**
 * useApi — native fetch() wrapper for PM REST endpoints.
 * Sends POST/PUT/DELETE as JSON, GET as query params.
 * Injects is_admin param on every request (required by PM backend).
 *
 * Base URL comes from PHP: PM_Vars.rest_url (e.g. https://site.com/wp-json/pm/v2/)
 *
 * Every failure throws one shape: an Error with `.status` (HTTP status, 0 when
 * there was no response) and `.code` ('timeout', 'aborted', 'network_error',
 * 'invalid_json', the body's `code`, or 'http_error').
 * Requests time out after 30s; pass `{ timeout }` (ms, 0 = none) or `{ signal }`
 * as the last argument to override per call. Uploads have no timeout by default.
 */

const DEFAULT_TIMEOUT = 30000

/**
 * Serialize an object into URL query string.
 * Handles flat values, arrays (key[]=val), and nested objects (key[sub]=val).
 */
function buildQueryString(obj, prefix) {
  const parts = []
  for (const key in obj) {
    if (!Object.prototype.hasOwnProperty.call(obj, key)) continue
    const value = obj[key]
    const paramKey = prefix ? `${prefix}[${key}]` : key

    if (value === undefined || value === null) continue

    if (Array.isArray(value)) {
      value.forEach((item, i) => {
        if (item !== null && typeof item === 'object') {
          parts.push(buildQueryString(item, `${paramKey}[${i}]`))
        } else {
          parts.push(`${encodeURIComponent(paramKey)}[]=${encodeURIComponent(item)}`)
        }
      })
    } else if (typeof value === 'object') {
      parts.push(buildQueryString(value, paramKey))
    } else {
      parts.push(`${encodeURIComponent(paramKey)}=${encodeURIComponent(value)}`)
    }
  }
  return parts.filter(Boolean).join('&')
}

// Callers can tell 'forbidden/missing' (403/404) from a failed request.
function apiError(message, status, code) {
  const error = new Error(message)
  error.status = status
  error.code = code
  return error
}

// `message` may be a string or a list of validation messages; wp_send_json_error()
// nests its reason under `data` (json.data.message or a bare json.data string).
function errorMessage(json, fallback) {
  // A refused field carries its own message ("Task title is required."); show it, not "Invalid parameter(s)".
  const fields = json?.code === 'rest_invalid_param' && json?.data?.params
  const fieldMessages = fields && typeof fields === 'object' ? Object.values(fields).filter((m) => typeof m === 'string' && m) : []
  if (fieldMessages.length) return fieldMessages.join(' ')
  const message = json?.message ?? json?.data?.message ?? (typeof json?.data === 'string' ? json.data : null)
  if (Array.isArray(message)) return message.filter(Boolean).join(' ') || fallback
  return message || fallback
}

// Route params are interpolated into endpoints: refuse anything that could add
// query args (rest_route, _method) to this nonce-bearing request or leave the namespace.
// The URL parser also reads %2e as a dot and drops tabs and newlines, so
// ".%2e", "%2e%2e" and ".<tab>." are dot segments too.
function assertEndpoint(endpoint) {
  if (/[?#&\\\t\n\r]|\.\.|%2e/i.test(String(endpoint))) throw new Error('Invalid API endpoint')
}

async function send(url, options, { timeout = DEFAULT_TIMEOUT, signal } = {}, fallback = 'API Error') {
  const controller = new AbortController()
  let timedOut = false
  const timer = timeout > 0 ? setTimeout(() => { timedOut = true; controller.abort() }, timeout) : null
  const onAbort = () => controller.abort()
  if (signal?.aborted) controller.abort()
  else signal?.addEventListener('abort', onAbort, { once: true })

  const failure = () => {
    if (timedOut) return apiError('Request timed out', 0, 'timeout')
    if (signal?.aborted) return Object.assign(apiError('Request aborted', 0, 'aborted'), { name: 'AbortError' })
    return apiError('Network error', 0, 'network_error')
  }

  try {
    let res, text
    try {
      res = await fetch(url, { ...options, signal: controller.signal })
      text = await res.text()
    } catch {
      throw failure()
    }

    // Parse response — gracefully handle empty or non-JSON responses
    let json
    try {
      json = text ? JSON.parse(text) : {}
    } catch {
      if (res.ok) return {}
      throw apiError(res.statusText || fallback, res.status, 'invalid_json')
    }

    if (!res.ok) {
      const code = typeof json?.code === 'string' && json.code ? json.code : 'http_error'
      throw apiError(errorMessage(json, res.statusText || fallback), res.status, code)
    }

    return json ?? {}
  } finally {
    clearTimeout(timer)
    signal?.removeEventListener('abort', onAbort)
  }
}

/**
 * Build a client for one REST namespace. `getBase` is read on every request,
 * so a base that PHP only sets in some contexts (PM_Vars.rest_url_pro) is safe.
 */
export function createApi(getBase) {
  function request(method, endpoint, data, opts) {
    assertEndpoint(endpoint)
    let url = getBase() + endpoint

    const payload = {
      is_admin: PM_Vars.is_admin,
      ...(data && typeof data === 'object' ? data : {}),
    }

    // no-store: some hosts/CDNs rewrite Cache-Control on wp-json responses
    // (e.g. `max-age=3600`), which makes the browser replay stale JSON and the
    // UI show outdated data until the cache expires.
    const options = {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'X-WP-Nonce': PM_Vars.permission,
      },
    }

    if (method === 'GET') {
      const qs = buildQueryString(payload)
      if (qs) url += (url.includes('?') ? '&' : '?') + qs
    } else {
      options.headers['Content-Type'] = 'application/json'
      options.body = JSON.stringify(payload)
    }

    return send(url, options, opts)
  }

  /**
   * Upload files via FormData — needed for discussion/comment file attachments.
   */
  function upload(endpoint, formData, { timeout = 0, signal } = {}) {
    assertEndpoint(endpoint)
    formData.append('is_admin', PM_Vars.is_admin)

    return send(getBase() + endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'X-WP-Nonce': PM_Vars.permission,
        // Do NOT set Content-Type — browser sets it with multipart boundary
      },
      body: formData,
    }, { timeout, signal }, 'Upload failed')
  }

  return {
    request,
    get:    (ep, params, opts)   => request('GET',    ep, params, opts),
    post:   (ep, body, opts)     => request('POST',   ep, body, opts),
    put:    (ep, body, opts)     => request('PUT',    ep, body, opts),
    del:    (ep, opts)           => request('DELETE', ep, undefined, opts),
    upload: (ep, formData, opts) => upload(ep, formData, opts),
  }
}

// Stable singleton — same reference every render, safe in useCallback deps
const api = createApi(() => PM_Vars.rest_url)

export function useApi() {
  return api
}

// Raw singleton for use outside React components (Redux slices, utils)
export { api }
