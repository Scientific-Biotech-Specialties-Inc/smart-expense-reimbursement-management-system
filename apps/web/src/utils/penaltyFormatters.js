import { formatDate } from "@/utils/formatters";

const MODULE_LABELS = {
  cash_advance: "Cash Advance",
  liquidation: "Liquidation",
  reimbursement: "Reimbursement",
};

const TRIGGER_LABELS = {
  ca_unsigned_overdue: "Unsigned Cash Advance Overdue",
  liquidation_overdue: "Overdue Liquidation",
  rmb_unsigned_overdue: "Unsigned Reimbursement Payout Overdue",
};

/**
 * Format a numeric value as "PHP 1,250.00" for penalty compliance displays.
 * @param {number|string|null|undefined} amount
 * @returns {string}
 */
export function formatPhpAmount(amount) {
  const num = Number(amount);
  const safe = Number.isFinite(num) ? num : 0;
  return `PHP ${safe.toLocaleString("en-US", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

/**
 * Format a date string into Medium Date format ("MMM D, YYYY", e.g. "Nov 25, 2026").
 * @param {string|Date|null|undefined} dateValue
 * @returns {string}
 */
export function formatMediumDate(dateValue) {
  if (!dateValue) return "N/A";
  const formatted = formatDate(dateValue);
  return formatted === "—" ? "N/A" : formatted;
}

/**
 * Human-readable label for a penalty source module.
 * @param {string} moduleName
 * @returns {string}
 */
export function formatSourceModule(moduleName) {
  return MODULE_LABELS[moduleName] || moduleName || "Compliance";
}

/**
 * Human-readable label for a penalty trigger type.
 * @param {string} triggerType
 * @returns {string}
 */
export function formatTriggerType(triggerType) {
  return TRIGGER_LABELS[triggerType] || triggerType || "Compliance Strike";
}

/**
 * Permit only http(s) or root-relative attachment URLs to block javascript:/data: injection.
 * @param {string|null|undefined} url
 * @returns {string|null}
 */
export function sanitizeAttachmentUrl(url) {
  const trimmed = String(url ?? "").trim();
  if (!trimmed) return null;
  if (/^(https?:\/\/|\/)/i.test(trimmed)) {
    return trimmed;
  }
  return null;
}

/**
 * Determine whether an appeal attachment should preview as a PDF.
 * @param {object|null|undefined} appeal
 * @returns {boolean}
 */
export function isPdfAttachment(appeal) {
  if (!appeal) return false;
  const mime = String(appeal.letter_mime_type || "").toLowerCase();
  const url = String(appeal.letter_url || "").toLowerCase();
  const name = String(appeal.letter_file_name || "").toLowerCase();
  return mime.includes("pdf") || url.endsWith(".pdf") || name.endsWith(".pdf");
}

/**
 * Enforce self-review prohibition; fails closed when currentAdminId is missing.
 * @param {object|number|string|null|undefined} recordOrUserId
 * @param {number|string|null|undefined} currentAdminId
 * @returns {boolean}
 */
export function isSelfPenaltyRecord(recordOrUserId, currentAdminId) {
  if (currentAdminId === null || currentAdminId === undefined || currentAdminId === "") {
    return true;
  }
  const ownerId =
    typeof recordOrUserId === "object" && recordOrUserId !== null
      ? recordOrUserId.user_id ?? recordOrUserId.user?.id ?? recordOrUserId.id
      : recordOrUserId;
  if (ownerId === null || ownerId === undefined || ownerId === "") {
    return false;
  }
  return Number(ownerId) === Number(currentAdminId);
}

/**
 * Normalize a Vue Router query value into a positive integer or null.
 * @param {unknown} rawValue
 * @returns {number|null}
 */
export function parsePositiveIntParam(rawValue) {
  const candidate = Array.isArray(rawValue) ? rawValue[0] : rawValue;
  const str = String(candidate ?? "").trim();
  if (!/^[1-9]\d*$/.test(str)) return null;
  const parsed = Number(str);
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}
