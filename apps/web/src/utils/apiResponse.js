/**
 * Unwrap Laravel `{ data: ... }` JSON payloads safely.
 * @param {any} payload
 * @returns {any}
 */
export function unwrapPayload(payload) {
  return payload?.data ?? payload;
}

/**
 * Extract the most specific validation or error message from a failed fetch Response.
 * @param {Response} response
 * @param {string} fallback
 * @returns {Promise<string>}
 */
export async function extractErrorMessage(response, fallback) {
  const errJson = await response.json().catch(() => ({}));
  if (errJson?.errors && typeof errJson.errors === "object") {
    const flattened = Object.values(errJson.errors).flat().filter(Boolean);
    if (flattened.length > 0) return flattened.join(" ");
  }
  return errJson?.message || fallback;
}
