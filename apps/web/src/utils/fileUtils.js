const DEFAULT_SUPABASE_STORAGE_BASE_URL =
  "https://vbabvrcfqcmvvjwmzuwx.supabase.co/storage/v1/object/public";

function getSupabaseStorageBaseUrl() {
  return (
    import.meta.env?.VITE_SUPABASE_STORAGE_BASE_URL ||
    DEFAULT_SUPABASE_STORAGE_BASE_URL
  ).replace(/\/+$/, "");
}

/**
 * Resolves a full URL for a file path stored in Supabase.
 * @param {string|string[]|null|undefined} filePath - The path to the file or an already resolved URL.
 * @param {string} bucket - The Supabase storage bucket name.
 * @returns {string} The resolved file URL.
 */
export function getFileUrl(filePath, bucket = "cash_advances") {
  if (!filePath) return "";
  const resolved = Array.isArray(filePath) ? (filePath[0] ?? "") : filePath;
  if (!resolved) return "";
  const pathStr = String(resolved);
  if (
    pathStr.startsWith("http://") ||
    pathStr.startsWith("https://") ||
    pathStr.startsWith("blob:")
  ) {
    return pathStr;
  }
  return `${getSupabaseStorageBaseUrl()}/${bucket}/${pathStr.replace(/^\/+/, "")}`;
}

const MAX_PROOF_BYTES = 2 * 1024 * 1024;
const ALLOWED_PROOF_MIME = ["image/jpeg", "image/jpg", "image/png", "application/pdf"];
const ALLOWED_PROOF_EXT = [".jpg", ".jpeg", ".png", ".pdf"];

/**
 * Validate a payout proof or official statement upload against SERMS size & MIME rules.
 * @param {File|null|undefined} file
 * @param {{ pdfOnly?: boolean }} [options]
 * @returns {string|null} Error message or null when valid.
 */
export function validatePayoutProofFile(file, { pdfOnly = false } = {}) {
  if (!file) return "Please select a file to upload.";
  const name = String(file.name || "").toLowerCase();
  const type = String(file.type || "").toLowerCase();

  if (pdfOnly) {
    const isPdf = type === "application/pdf" || name.endsWith(".pdf");
    if (!isPdf) return "Only unedited PDF statements (.pdf) are accepted.";
  } else {
    const validType = ALLOWED_PROOF_MIME.includes(type);
    const validExt = ALLOWED_PROOF_EXT.some((ext) => name.endsWith(ext));
    if (!validType && !validExt) {
      return "Unsupported file format. Upload a JPEG, PNG, or PDF file.";
    }
  }

  if (typeof file.size === "number" && file.size > MAX_PROOF_BYTES) {
    return "File size exceeds the 2MB limit.";
  }
  return null;
}

