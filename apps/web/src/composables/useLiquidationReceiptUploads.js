import { nextTick, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { apiFetch } from '@/utils/apiFetch'
import {
  formatDateForInput,
  formatSplitReceiptsToastMessage,
  hasSplitReceipts,
  isDuplicateOcrResponse,
  markOcrReturnedAndGetMissingWarning,
  normalizeDiscountType,
  normalizeVatClassification,
  resolveSplitSegmentIndices,
} from '@/utils/receiptUtils'
import { useToast } from '@/composables/useToast'
import { isOcrOfflineFailure } from '@/utils/ocrErrors'

const ALLOWED_IMAGE_MIME_TYPES = new Set(['image/jpeg', 'image/jpg', 'image/png'])
const ALLOWED_IMAGE_EXT_RE = /\.(jpe?g|png)$/i

/**
 * Checks whether a File object is a supported receipt image (JPG/JPEG or PNG).
 * @param {File|null|undefined} file
 * @returns {boolean}
 */
export function isAllowedLiquidationReceiptImage(file) {
  if (!file) return false
  const mime = String(file.type || '').toLowerCase()
  if (mime) {
    return ALLOWED_IMAGE_MIME_TYPES.has(mime)
  }
  return ALLOWED_IMAGE_EXT_RE.test(String(file.name || ''))
}

/**
 * Shared liquidation receipt upload, OCR scan, async polling, smart multi-receipt split,
 * duplicate/quality rejection, and cleanup composable.
 *
 * @param {object} options
 * @param {() => Array} options.getReceipts Reactive getter for the current receipts array
 * @param {(nextReceipts: Array) => void} options.onUpdateReceipts Called whenever the receipts array changes
 * @param {(payload: object) => void} [options.onUploadError] Called on validation/OCR/duplicate errors
 * @param {(ocrData: object) => void} [options.onOcrResult] Called when OCR hydrates a receipt
 * @param {(entry: object) => void} [options.onEntryAdded] Called when a new receipt entry is enqueued
 * @param {(primary: object, added: Array<object>) => void} [options.onSplitEntriesAdded] Called when multi-receipt OCR splits into multiple entries
 * @param {() => number} [options.getMaxSizeMb] Getter for max file size in MB (defaults to 2)
 */
export function useLiquidationReceiptUploads({
  getReceipts,
  onUpdateReceipts,
  onUploadError = () => {},
  onOcrResult = () => {},
  onEntryAdded = () => {},
  onSplitEntriesAdded = () => {},
  getMaxSizeMb = () => 2,
}) {
  const { addToast } = useToast()

  const files = ref([...(getReceipts() || [])])
  const localError = ref(null)
  const fileInput = ref(null)
  const uploadMode = ref('single')
  const qualityRejection = ref(null)
  const pollTimers = new Map()

  watch(
    getReceipts,
    (newValue) => {
      files.value = [...(newValue || [])]
    },
    { deep: true },
  )

  function emitReceipts() {
    onUpdateReceipts([...files.value])
  }

  function notifyMissingFieldsAfterTick(entry) {
    nextTick(() => {
      const warning = markOcrReturnedAndGetMissingWarning(entry, {
        requireEventType: true,
      })
      if (warning) {
        addToast({ message: warning, type: 'warning' })
      }
    })
  }

  function dispatchDuplicateDetected(entry) {
    window.dispatchEvent(
      new CustomEvent('receipt-duplicate-detected', {
        detail: {
          receiptId: entry.id || entry.localId,
          source: 'liquidation',
          message: entry.rejectionReason,
        },
      }),
    )
  }

  function handleRemoveDuplicateEvent(event) {
    const targetId = event?.detail?.receiptId
    if (!targetId) return
    const index = files.value.findIndex(
      (entry) =>
        String(entry?.id ?? '') === String(targetId) ||
        String(entry?.localId ?? '') === String(targetId),
    )
    if (index !== -1) {
      removeFile(index)
    }
  }

  function handleOpenReceiptUpload() {
    triggerFileInput(uploadMode.value || 'single')
  }

  onMounted(() => {
    window.addEventListener('remove-duplicate-receipt', handleRemoveDuplicateEvent)
    window.addEventListener('open-receipt-upload', handleOpenReceiptUpload)
  })

  onBeforeUnmount(() => {
    window.removeEventListener('remove-duplicate-receipt', handleRemoveDuplicateEvent)
    window.removeEventListener('open-receipt-upload', handleOpenReceiptUpload)
    pollTimers.forEach(clearInterval)
    pollTimers.clear()
  })

  function clearQualityRejection() {
    qualityRejection.value = null
  }

  function handleRetake() {
    const rejectedEntry = qualityRejection.value?.entry
    if (rejectedEntry) {
      const idx = files.value.indexOf(rejectedEntry)
      if (idx !== -1) {
        removeFile(idx)
      }
    }
    clearQualityRejection()
    setTimeout(() => fileInput.value?.click(), 100)
  }

  async function handleRejectedEntry(
    entry,
    { isDuplicate = false, rejectionCode = 'quality_failed', rejectionReason = 'Receipt rejected.' } = {},
  ) {
    entry.ocrStatus = 'rejected'
    entry.rejectionCode = rejectionCode
    entry.rejectionReason = rejectionReason
    if (isDuplicate) {
      dispatchDuplicateDetected(entry)
    } else {
      qualityRejection.value = {
        entry,
        file: entry.pages?.[0] || null,
        rejectionCode,
        rejectionReason,
      }
    }
    onUploadError({
      type: isDuplicate ? 'duplicate' : 'quality',
      message: rejectionReason,
      code: rejectionCode,
      entry,
    })

    const idx = files.value.findIndex(
      (f) =>
        f === entry ||
        (entry.localId && f.localId === entry.localId) ||
        (entry.id && f.id === entry.id),
    )
    if (idx !== -1) {
      await removeFile(idx)
    } else if (entry.id && !String(entry.id).startsWith('temp-')) {
      await apiFetch(`/api/serms/reimbursements/receipts/${entry.id}`, {
        method: 'DELETE',
      }).catch(() => {})
    }
  }

  function buildPrefilledOcrData() {
    return {
      id: null,
      amount: '',
      vat: '',
      tin: '',
      vendor: '',
      invoiceNumber: '',
      date: '',
      location: '',
      confidence: 0,
    }
  }

  function createUploadEntry(pages, displayName, size, existingPreviews = null) {
    const previews =
      Array.isArray(existingPreviews) && existingPreviews.length === pages.length
        ? existingPreviews
        : pages.map((f) => (f?.type?.startsWith('image/') ? URL.createObjectURL(f) : null))
    return {
      localId: `temp-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
      pages,
      name: displayName,
      fileName: displayName,
      fileType: pages[0]?.type || '',
      size,
      previews,
      thumbnail: previews[0] || null,
      ocrStatus: 'idle',
      isUploading: false,
      isProcessing: false,
      hasOcrReturned: false,
      merchantName: '',
      date: '',
      tin: '',
      invoiceNumber: '',
      location: '',
      notes: '',
      category: '',
      categoryId: null,
      eventType: '',
      currency: 'PHP',
      vatClassification: 'vat',
      discountType: 'none',
      discountAmount: '0.00',
      subtotal: '0.00',
      tax: '0.00',
      amount: 0,
      items: [],
      ocrData: buildPrefilledOcrData(),
    }
  }

  function validateFiles(fileList) {
    localError.value = null
    const maxSizeMb = getMaxSizeMb()

    const validFiles = []
    for (const file of fileList) {
      if (!isAllowedLiquidationReceiptImage(file)) {
        const message = `${file.name} is not a supported image file. Only JPG and PNG images are allowed.`
        localError.value = message
        onUploadError({
          type: 'invalid-type',
          message,
          fileName: file.name,
        })
        continue
      }
      if (file.size > maxSizeMb * 1024 * 1024) {
        onUploadError({
          type: 'size-exceeded',
          message: `${file.name} exceeds the ${maxSizeMb}MB size limit.`,
          fileName: file.name,
          maxSizeMb,
        })
        continue
      }
      validFiles.push(file)
    }

    return validFiles
  }

  function enqueueValidFiles(validFiles, mode) {
    if (validFiles.length === 0) return null

    let entry
    if (mode === 'single') {
      const file = validFiles[0]
      entry = createUploadEntry([file], file.name, file.size)
    } else {
      const segmentFiles = validFiles.slice(0, 6)
      const displayName =
        segmentFiles.length > 1
          ? `Multi-page Receipt (${segmentFiles.length} pages)`
          : segmentFiles[0].name
      const totalSize = segmentFiles.reduce((acc, f) => acc + f.size, 0)
      entry = createUploadEntry(segmentFiles, displayName, totalSize)
    }

    files.value.push(entry)
    onEntryAdded(entry)
    simulateOCR(entry)
    emitReceipts()
    return entry
  }

  function processFiles(fileList, mode) {
    return enqueueValidFiles(validateFiles(fileList), mode)
  }

  function triggerFileInput(mode) {
    uploadMode.value = mode
    if (fileInput.value) {
      fileInput.value.multiple = mode === 'multi'
      fileInput.value.value = ''
      fileInput.value.click()
    }
  }

  function onFileInput(event) {
    const selected = Array.from(event.target.files || [])
    processFiles(selected, uploadMode.value)
    event.target.value = ''
  }

  function hydrateEntry(entry, ocrData) {
    entry.ocrStatus = 'done'
    entry.isUploading = false
    entry.isProcessing = false
    entry.hasOcrReturned = true
    entry.id = ocrData.id
    let rawConf = ocrData.ocr_confidence_score ?? ocrData.confidence ?? 85
    if (rawConf > 0 && rawConf <= 1) rawConf = rawConf * 100
    const confidence = Math.round(rawConf)
    const rawDiscount =
      Number(ocrData.discount_amount ?? ocrData.discountAmount ?? entry.discountAmount ?? 0) || 0
    const discountType = normalizeDiscountType(
      ocrData.discount_type ?? ocrData.discountType ?? entry.discountType,
      rawDiscount,
    )
    const vatClassification = normalizeVatClassification(
      ocrData.vat_classification ?? entry.vatClassification,
    )
    // Preserve values the user manually typed while OCR was running
    const hasManualText = (val) => Boolean(String(val || '').trim())
    const resolvedVendor = hasManualText(entry.merchantName)
      ? entry.merchantName
      : (ocrData.vendor_name ?? ocrData.vendor ?? entry.ocrData?.vendor ?? '')
    const resolvedDate = hasManualText(entry.date)
      ? entry.date
      : formatDateForInput(ocrData.transaction_date ?? ocrData.date ?? entry.ocrData?.date)
    const resolvedTin = hasManualText(entry.tin)
      ? entry.tin
      : (ocrData.tin ?? entry.ocrData?.tin ?? '')
    const resolvedInvoice = hasManualText(entry.invoiceNumber)
      ? entry.invoiceNumber
      : (ocrData.invoice_number ?? ocrData.invoiceNumber ?? entry.ocrData?.invoiceNumber ?? '')
    const resolvedLocation = hasManualText(entry.location)
      ? entry.location
      : (ocrData.location ?? '')
    const categoryId = entry.categoryId
      ? Number(entry.categoryId)
      : (ocrData.expense_category_id ? Number(ocrData.expense_category_id) : null)
    const eventType = hasManualText(entry.eventType)
      ? entry.eventType
      : (ocrData.event_type ?? '')
    const manualAmount = Number(entry.amount)
    const resolvedAmount = Number.isFinite(manualAmount) && manualAmount > 0
      ? manualAmount
      : (Number(ocrData.total_amount ?? ocrData.amount ?? entry.ocrData?.amount) || 0)

    entry.ocrData = {
      id: ocrData.id,
      amount: resolvedAmount > 0 ? resolvedAmount : '',
      vat: ocrData.vat_amount ?? ocrData.vat ?? entry.ocrData?.vat ?? '',
      tin: resolvedTin,
      vendor: resolvedVendor,
      invoiceNumber: resolvedInvoice,
      date: resolvedDate,
      location: resolvedLocation,
      notes: entry.notes || ocrData.notes || '',
      expense_category_id: categoryId,
      event_type: eventType,
      discount_amount: rawDiscount > 0 ? rawDiscount.toFixed(2) : '0.00',
      discount_type: discountType,
      confidence,
      file_path: ocrData.file_path,
      file_hash: ocrData.file_hash,
      file_type: ocrData.file_type,
      file_size_bytes: ocrData.file_size_bytes,
      rejection_code: ocrData.rejection_code,
      rejection_reason: ocrData.rejection_reason,
    }
    entry.merchantName = resolvedVendor
    entry.date = resolvedDate
    entry.tin = resolvedTin
    entry.invoiceNumber = resolvedInvoice
    entry.location = resolvedLocation
    entry.notes = entry.notes || ocrData.notes || ''
    entry.categoryId = categoryId
    entry.category = ocrData.category?.name ?? entry.category ?? ''
    entry.eventType = eventType
    entry.vatClassification = vatClassification
    entry.currency = ocrData.currency || entry.currency || 'PHP'
    entry.discountType = discountType
    entry.discountAmount = entry.ocrData.discount_amount
    entry.amount = resolvedAmount
    entry.tax =
      vatClassification === 'non-vat'
        ? '0.00'
        : entry.ocrData.vat !== '' && entry.ocrData.vat != null
          ? String(entry.ocrData.vat)
          : '0.00'
    entry.subtotal =
      ocrData.subtotal != null && ocrData.subtotal !== ''
        ? Number(ocrData.subtotal).toFixed(2)
        : Math.max(Number(entry.amount || 0) - Number(entry.tax || 0), 0).toFixed(2)
    entry.ocrData.subtotal = entry.subtotal
    if (Array.isArray(ocrData.items) && ocrData.items.length > 0 && (!entry.items || entry.items.length === 0)) {
      entry.items = ocrData.items.map((item) => ({
        name: item.name || '',
        qty: Number(item.qty ?? item.quantity ?? 1) || 1,
        price: Number(item.price) || 0,
      }))
    }
    entry.thumbnail = entry.previews?.[0] || null
    onOcrResult(entry.ocrData)
    emitReceipts()
    notifyMissingFieldsAfterTick(entry)
  }

  function buildGroupMeta(groupPages, payload, indexFallback) {
    const displayName =
      groupPages.length > 1
        ? `Multi-page Receipt (${groupPages.length} pages)`
        : groupPages[0]?.name || payload?.vendor_name || `Receipt-${payload?.id ?? indexFallback + 1}`
    const size = groupPages.reduce((acc, f) => acc + (f?.size || 0), 0)
    return { displayName, size }
  }

  async function applySingleOcrOutcome(targetEntry, payload) {
    if (payload?.id) targetEntry.id = payload.id
    const status = String(payload?.status || '').toLowerCase()
    const reason = payload?.rejection_reason || payload?.error || ''

    if (
      status === 'failed' ||
      (status === 'rejected' &&
        isOcrOfflineFailure({
          status,
          rejectionCode: payload?.rejection_code,
          rejectionReason: reason,
        }))
    ) {
      targetEntry.ocrStatus = 'failed'
      targetEntry.isUploading = false
      targetEntry.isProcessing = false
      targetEntry.rejectionCode = payload?.rejection_code || 'ocr_failed'
      targetEntry.rejectionReason =
        reason || 'OCR processing failed. You can retry OCR.'
      emitReceipts()
      onUploadError({
        type: 'failed',
        message: targetEntry.rejectionReason,
        code: targetEntry.rejectionCode,
        entry: targetEntry,
      })
      return
    }

    if (status === 'rejected') {
      const isDup = isDuplicateOcrResponse(payload)
      await handleRejectedEntry(targetEntry, {
        isDuplicate: isDup,
        rejectionCode:
          payload?.rejection_code || (isDup ? 'duplicate' : 'quality_failed'),
        rejectionReason: reason || 'Receipt rejected.',
      })
      return
    }

    hydrateEntry(targetEntry, payload)
  }

  async function applySplitEntries(entry, data) {
    const allPayloads = [data, ...data.split_receipts]
    addToast({
      message: formatSplitReceiptsToastMessage(allPayloads.length),
      type: 'info',
    })

    const origPages = Array.isArray(entry.pages) ? [...entry.pages] : []
    const origPreviews = Array.isArray(entry.previews) ? [...entry.previews] : []
    const segmentGroups = resolveSplitSegmentIndices(allPayloads, origPages.length)

    const entryIdx = files.value.findIndex(
      (f) => f === entry || (entry.localId && f.localId === entry.localId),
    )
    const primaryEntry = entryIdx !== -1 ? files.value[entryIdx] : entry
    const newEntries = []
    const targetEntries = []

    allPayloads.forEach((payload, i) => {
      const indices = segmentGroups[i] || []
      const groupPages = indices.map((idx) => origPages[idx]).filter(Boolean)
      const groupPreviews = indices
        .map((idx) => origPreviews[idx])
        .filter((u) => u !== undefined)
      const { displayName, size } = buildGroupMeta(groupPages, payload, i)

      if (i === 0) {
        primaryEntry.pages = groupPages
        primaryEntry.previews =
          groupPreviews.length === groupPages.length
            ? groupPreviews
            : groupPages.map((f) =>
                f?.type?.startsWith('image/') ? URL.createObjectURL(f) : null,
              )
        primaryEntry.name = displayName
        primaryEntry.fileName = displayName
        primaryEntry.fileType = groupPages[0]?.type || primaryEntry.fileType || ''
        primaryEntry.size = origPages.length > 0 ? size : primaryEntry.size
        primaryEntry.thumbnail = primaryEntry.previews[0] || null
        if (primaryEntry.previews.length > 1) {
          primaryEntry.isMultiReceipt = true
          primaryEntry.images = primaryEntry.previews
        } else {
          primaryEntry.isMultiReceipt = false
          primaryEntry.images = undefined
        }
        if (payload?.id) primaryEntry.id = payload.id
        targetEntries.push(primaryEntry)
      } else {
        const created = createUploadEntry(
          groupPages,
          displayName,
          size,
          groupPreviews.length === groupPages.length ? groupPreviews : null,
        )
        if (payload?.id) created.id = payload.id
        if (created.previews.length > 1) {
          created.isMultiReceipt = true
          created.images = created.previews
        } else {
          created.isMultiReceipt = false
        }
        newEntries.push(created)
        targetEntries.push(created)
      }
    })

    if (entryIdx !== -1) {
      files.value.splice(entryIdx + 1, 0, ...newEntries)
    } else {
      files.value.push(primaryEntry, ...newEntries)
    }
    if (newEntries.length > 0) {
      onSplitEntriesAdded(primaryEntry, newEntries)
    }
    emitReceipts()

    for (let i = 0; i < allPayloads.length; i++) {
      await applySingleOcrOutcome(targetEntries[i], allPayloads[i])
    }
  }

  async function resolveOcrPayload(entry, data) {
    if (hasSplitReceipts(data)) {
      await applySplitEntries(entry, data)
      return
    }
    await applySingleOcrOutcome(entry, data)
  }

  function startPolling(entry) {
    if (!entry?.id) return
    const key = String(entry.id)
    if (pollTimers.has(key)) return
    const timer = setInterval(async () => {
      try {
        let data = null
        const res = await apiFetch(`/api/serms/reimbursements/receipts/${entry.id}`, {
          method: 'GET',
        })
        if (pollTimers.get(key) !== timer) return
        if (res.ok) {
          const json = await res.json()
          data = json.data ?? json
        } else {
          const alt = await apiFetch(`/api/serms/liquidations/receipts/${entry.id}`, {
            method: 'GET',
          })
          if (pollTimers.get(key) !== timer) return
          if (alt.ok) {
            const json = await alt.json()
            data = json.data ?? json
          } else {
            return
          }
        }

        if (pollTimers.get(key) !== timer) return
        const status = String(data.status || '').toLowerCase()
        if (status !== 'processing' && status !== 'pending-ocr' && status !== '') {
          clearInterval(timer)
          pollTimers.delete(key)

          await resolveOcrPayload(entry, data)
        }
      } catch (e) {
        console.error('Polling error for liquidation receipt', entry.id, e)
      }
    }, 3000)
    pollTimers.set(key, timer)
  }

  async function retryOcr(entry) {
    if (!entry?.id) return
    entry.ocrStatus = 'processing'
    entry.isUploading = false
    entry.isProcessing = true
    entry.hasOcrReturned = false
    entry.rejectionCode = null
    entry.rejectionReason = null
    emitReceipts()
    try {
      const res = await apiFetch(`/api/serms/liquidations/receipts/${entry.id}/retry-ocr`, {
        method: 'POST',
      })
      if (!res.ok) {
        const body = await res.json().catch(() => ({}))
        throw new Error(body.message || 'Retry OCR failed')
      }
      startPolling(entry)
    } catch (e) {
      console.error('Retry OCR failed', e)
      entry.ocrStatus = 'failed'
      entry.isUploading = false
      entry.isProcessing = false
      entry.rejectionReason = e.message || 'Retry OCR failed.'
      emitReceipts()
      onUploadError({ type: 'failed', message: entry.rejectionReason, entry })
    }
  }

  async function simulateOCR(entry) {
    entry.ocrStatus = 'processing'
    entry.isUploading = true
    entry.isProcessing = false
    emitReceipts()
    try {
      const formData = new FormData()
      entry.pages.forEach((file) => {
        formData.append('files[]', file)
      })
      const response = await apiFetch('/api/serms/liquidations/scan', {
        method: 'POST',
        body: formData,
      })

      if (!response.ok) {
        const errorBody = await response.json().catch(() => ({}))
        const rawMsg = errorBody.message || errorBody.msg || ''
        const hasDuplicate =
          errorBody?.errors?.file_hash ||
          (rawMsg && rawMsg.toLowerCase().includes('duplicate')) ||
          String(JSON.stringify(errorBody.errors || '')).toLowerCase().includes('duplicate')

        if (response.status === 422) {
          const reason422 = errorBody.rejection_reason || rawMsg || ''
          if (
            isOcrOfflineFailure({
              rejectionCode: errorBody.rejection_code,
              rejectionReason: reason422,
            })
          ) {
            entry.ocrStatus = 'failed'
            entry.rejectionCode = errorBody.rejection_code || 'ocr_failed'
            entry.rejectionReason = reason422 || 'OCR processing failed. You can retry OCR.'
            emitReceipts()
            onUploadError({
              type: 'failed',
              message: entry.rejectionReason,
              code: entry.rejectionCode,
              entry,
            })
            return
          }
          const isDuplicate422 =
            hasDuplicate ||
            errorBody?.rejection_code === 'duplicate' ||
            errorBody?.is_duplicate === true ||
            String(errorBody?.rejection_reason || '').toLowerCase().includes('duplicate')
          if (isDuplicate422) {
            await handleRejectedEntry(entry, {
              isDuplicate: true,
              rejectionCode: 'duplicate',
              rejectionReason:
                errorBody.rejection_reason ||
                errorBody.message ||
                errorBody?.errors?.file_hash?.[0] ||
                'Duplicate receipt detected.',
            })
            return
          }
          await handleRejectedEntry(entry, {
            isDuplicate: false,
            rejectionCode: errorBody.rejection_code || 'quality_failed',
            rejectionReason:
              errorBody.rejection_reason ||
              errorBody.message ||
              'Image quality is too low for accurate OCR.',
          })
          return
        }

        throw new Error(rawMsg || 'OCR scan failed')
      }

      const result = await response.json()
      const ocrData = result.data

      const status = String(ocrData.status || '').toLowerCase()
      if (status === 'processing') {
        entry.id = ocrData.id
        entry.isUploading = false
        entry.isProcessing = true
        entry.ocrData = { ...entry.ocrData, id: ocrData.id }
        emitReceipts()
        startPolling(entry)
        return
      }

      entry.isUploading = false
      entry.isProcessing = false
      await resolveOcrPayload(entry, ocrData)
    } catch (error) {
      console.error('OCR processing failed:', error)
      entry.ocrStatus = 'failed'
      entry.isUploading = false
      entry.isProcessing = false
      entry.rejectionReason = error.message || 'OCR processing failed.'
      entry.ocrData = entry.ocrData || buildPrefilledOcrData()
      emitReceipts()
      onUploadError({ type: 'failed', message: entry.rejectionReason, entry })
    }
  }

  async function removeFile(index) {
    if (index < 0 || index >= files.value.length) return
    const entry = files.value[index]
    if (entry?.id && pollTimers.has(String(entry.id))) {
      clearInterval(pollTimers.get(String(entry.id)))
      pollTimers.delete(String(entry.id))
    }
    const isBlobUsedElsewhere = (url) => {
      if (!url) return false
      return files.value.some((other, otherIdx) => {
        if (otherIdx === index || other === entry) return false
        if (other.thumbnail === url) return true
        return Array.isArray(other.previews) && other.previews.includes(url)
      })
    }
    if (entry?.previews && typeof URL.revokeObjectURL === 'function') {
      entry.previews.forEach((preview) => {
        if (preview && !isBlobUsedElsewhere(preview)) URL.revokeObjectURL(preview)
      })
    }
    if (
      entry?.thumbnail?.startsWith('blob:') &&
      typeof URL.revokeObjectURL === 'function' &&
      !isBlobUsedElsewhere(entry.thumbnail)
    ) {
      URL.revokeObjectURL(entry.thumbnail)
    }
    const receiptId = entry?.id
    files.value.splice(index, 1)
    emitReceipts()

    if (receiptId && !String(receiptId).startsWith('temp-')) {
      try {
        await apiFetch(`/api/serms/reimbursements/receipts/${receiptId}`, {
          method: 'DELETE',
        })
      } catch (err) {
        console.error('Failed to delete removed receipt draft:', err)
      }
    }
  }

  async function cleanupUploadedFiles() {
    const idsToDelete = files.value
      .map((f) => f?.id)
      .filter((id) => id && !String(id).startsWith('temp-'))
    if (idsToDelete.length === 0) return

    await Promise.allSettled(
      idsToDelete.map(async (id) => {
        try {
          await apiFetch(`/api/serms/reimbursements/receipts/${id}`, {
            method: 'DELETE',
          })
        } catch (err) {
          console.error(`Failed to delete receipt draft ${id}:`, err)
        }
      }),
    )
  }

  return {
    files,
    localError,
    fileInput,
    uploadMode,
    qualityRejection,
    clearQualityRejection,
    handleRetake,
    validateFiles,
    enqueueValidFiles,
    processFiles,
    triggerFileInput,
    onFileInput,
    hydrateEntry,
    startPolling,
    retryOcr,
    removeFile,
    cleanupUploadedFiles,
  }
}
