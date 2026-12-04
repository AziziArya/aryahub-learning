// Typed API error plus the mapping from server error codes to Persian text.
// The server's own messages are English and are never shown to people; the `code` decides what they read.
import { fa } from './fa.js';

export class ApiError extends Error {
  constructor({ status = 0, code = 'NETWORK', message = '', details = null, requestId = null, retryAfter = null } = {}) {
    super(message || code);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
    this.requestId = requestId;
    this.retryAfter = retryAfter;
  }
}

export function messageFor(error) {
  const code = error instanceof ApiError ? error.code : 'INTERNAL';
  return fa.errors[code] ?? (error?.status >= 500 ? fa.errors.INTERNAL : fa.errors.GENERIC);
}

/** @returns {Record<string, string>} field name -> Persian message (server detail texts are English, so a neutral line is used). */
export function fieldErrors(error) {
  const out = {};
  if (error instanceof ApiError && Array.isArray(error.details)) {
    for (const d of error.details) { if (d && typeof d.field === 'string' && d.field !== '') { out[d.field] = fa.errors.FIELD_REJECTED; } }
  }
  return out;
}
