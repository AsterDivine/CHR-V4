/**
=============================================================================
CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
File: src/services/api.js
=============================================================================

Central API Service Layer for the CHR-CAR Centralized Procurement System.
- Handles all HTTP requests between the React frontend and plain PHP backend.
- Uses native browser fetch() with `credentials: 'include'` so HttpOnly PHP
  session cookies are transmitted across localhost:3000 -> localhost:8000.
- Automatically sends the per-session `X-CSRF-Token` header (held strictly in
  JavaScript memory, never localStorage) on state-changing requests.
 */

// Base URL for the plain PHP backend (default: php -S localhost:8000)
export const API_BASE_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// In-memory CSRF token populated by /api/auth/login.php and /api/auth/me.php
let currentCsrfToken = '';
let unauthorizedHandler = null;

/**
 * Registers a callback invoked whenever a protected API request receives
 * HTTP 401 Unauthorized (indicating the PHP session expired or was terminated).
 *
 * @param {(() => void)|null} handler
 * @returns {void}
 */
export function registerUnauthorizedHandler(handler) {
  unauthorizedHandler = typeof handler === 'function' ? handler : null;
}

/**
 * Returns the active per-session CSRF token stored in memory.
 *
 * @returns {string}
 */
export function getStoredCsrfToken() {
  return currentCsrfToken;
}

/**
 * Updates the active per-session CSRF token stored in memory.
 *
 * @param {string} token
 * @returns {void}
 */
export function setStoredCsrfToken(token) {
  currentCsrfToken = typeof token === 'string' ? token.trim() : '';
}

/**
 * Clears the in-memory CSRF token (e.g., on logout or session expiry).
 *
 * @returns {void}
 */
export function clearStoredCsrfToken() {
  currentCsrfToken = '';
}

/**
 * Generic fetch wrapper for HTTP requests with PHP session cookie support,
 * automatic CSRF header attachment on state-changing methods, JSON parsing,
 * and structured error handling.
 *
 * @param {string} endpoint - The relative API path (e.g., '/procurements/get_procurements.php').
 * @param {RequestInit} [options={}] - Standard fetch options (method, headers, body).
 * @param {boolean} [returnFullEnvelope=false] - When true, returns `{ success, message, data }`.
 * @returns {Promise<any>} Parsed response data payload from PHP.
 * @throws {Error} Descriptive error on network failure or HTTP non-2xx status.
 */
async function sendRequest(endpoint, options = {}, returnFullEnvelope = false) {
  const url = `${API_BASE_URL}${endpoint}`;
  const method = String(options.method || 'GET').toUpperCase();
  const isStateChanging = method !== 'GET' && method !== 'HEAD' && method !== 'OPTIONS';

  const requestHeaders = {
    Accept: 'application/json',
    ...(options.headers || {}),
  };

  if (isStateChanging && currentCsrfToken) {
    requestHeaders['X-CSRF-Token'] = currentCsrfToken;
  }

  const config = {
    ...options,
    credentials: 'include',
    headers: requestHeaders,
  };

  let response;
  try {
    response = await fetch(url, config);
  } catch (netErr) {
    // Network level error (e.g. backend server is not running or CORS blocked)
    const connError = new Error(
      `Cannot connect to PHP backend at ${url}. Please verify that the PHP development server is running (e.g. 'php -S localhost:8000') and MySQL is active.`
    );
    connError.original = netErr;
    throw connError;
  }

  let data;
  try {
    data = await response.json();
  } catch (jsonErr) {
    throw new Error(`Invalid JSON response from ${url} (HTTP ${response.status}).`);
  }

  if (!response.ok || data.success === false) {
    // If a protected endpoint returns 401, clear in-memory CSRF and notify AuthContext
    const isAuthProbeOrLogin =
      endpoint.startsWith('/auth/login.php') || endpoint.startsWith('/auth/me.php');
    if (response.status === 401 && !isAuthProbeOrLogin) {
      clearStoredCsrfToken();
      if (unauthorizedHandler) {
        unauthorizedHandler();
      }
    }

    const errorMsg = data.message || `HTTP error ${response.status}`;
    const error = new Error(errorMsg);
    error.status = response.status;
    error.data = data.data || null;
    throw error;
  }

  // Synchronize CSRF token whenever an auth endpoint issues/rotates one
  if (data?.data && typeof data.data.csrf_token === 'string') {
    setStoredCsrfToken(data.data.csrf_token);
  }

  if (returnFullEnvelope) {
    return data;
  }

  return data.data;
}

/**
 * Authenticates a user against MySQL using their assigned User ID and Password.
 * The PHP backend establishes an HttpOnly PHP session and returns the user's
 * authoritative role (`chr_personnel` or `bidder`) and CSRF token.
 *
 * Connects to: POST /api/auth/login.php
 * Database table affected: Read-only SELECT on `users`.
 *
 * @param {string} userId
 * @param {string} password
 * @returns {Promise<{ user: object, csrf_token: string }>}
 */
export async function loginUser(userId, password) {
  return sendRequest('/auth/login.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      user_id: String(userId || '').trim(),
      password: String(password || ''),
    }),
  });
}

/**
 * Logs out the currently authenticated user and destroys the PHP session cookie.
 *
 * Connects to: POST /api/auth/logout.php
 *
 * @returns {Promise<{ authenticated: boolean }>}
 */
export async function logoutUser() {
  const data = await sendRequest('/auth/logout.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({}),
  });
  clearStoredCsrfToken();
  return data;
}

/**
 * Retrieves the currently authenticated user profile and CSRF token from the
 * active PHP session. Throws HTTP 401 error when no active session exists.
 *
 * Connects to: GET /api/auth/me.php
 * Database table affected: Read-only SELECT on `users`.
 *
 * @returns {Promise<{ user: object, csrf_token: string }>}
 */
export async function fetchCurrentUser() {
  return sendRequest('/auth/me.php', { method: 'GET' });
}

/**
 *Loads all procurement records from the PHP backend, with optional status filter.
 *Used by: ProcurementTable.jsx, CHRDashboard.jsx, and BidderOpportunities.jsx.
 *Connects to: Endpoint /api/procurements/get_procurements.php
 *Database tables affected: Reads from 'procurements' and 'bids'.

 *@param {string} status - Optional status filter (e.g. 'Open', 'Awarded').
 *@returns {Promise<Array>} List of procurement objects from MySQL.
 */
export async function loadProcurements(status = '') {
  const query = status ? `?status=${encodeURIComponent(status)}` : '';
  const data = await sendRequest(`/procurements/get_procurements.php${query}`);
  return data.procurements || [];
}

/**
 *Loads a single procurement record, submitted bids, and audit trail.
 *Used by: ProcurementDetails.jsx and ProcurementForm.jsx (Edit Mode).
 *Connects to: Endpoint /api/procurements/get_procurement.php?id=X
 *Database tables affected: Reads from 'procurements', 'bids', and 'transaction_history'.

 *@param {number|string} id - Procurement primary key ID in MySQL.
 *@returns {Promise<object>} Complete procurement detail object.
 */
export async function loadProcurementDetails(id) {
  const encodedId = encodeURIComponent(String(id));
  const data = await sendRequest(`/procurements/get_procurement.php?id=${encodedId}`);
  if (!data || !data.procurement) {
    throw new Error('Complete procurement details were not returned by the server.');
  }
  return data.procurement;
}

/**
 *Creates a new procurement record in the centralized MySQL database.
 *Used by: ProcurementForm.jsx (Create Mode).
 *Connects to: Endpoint /api/procurements/create_procurement.php
 *Database tables affected: Writes to 'procurements' and 'transaction_history'.

 *@param {object} payload - Procurement fields (reference_no, title, abc, deadline, etc.).
 *@returns {Promise<object>} Result containing success, message, and procurement_id.
 */
export async function createProcurement(payload) {
  const envelope = await sendRequest(
    '/procurements/create_procurement.php',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    },
    true
  );
  return {
    ...(envelope.data || {}),
    success: envelope.success,
    message: envelope.message,
  };
}

/**
 *Updates an existing procurement record in the centralized MySQL database.
 *Used by: ProcurementForm.jsx (Edit Mode).
 *Connects to: Endpoint /api/procurements/update_procurement.php
 *Database tables affected: Updates 'procurements' and inserts into 'transaction_history'.

 *@param {object} payload - Updated procurement fields including id.
 *@returns {Promise<object>} Result containing success, message, procurement_id, and updated procurement.
 */
export async function updateProcurement(payload) {
  const envelope = await sendRequest(
    '/procurements/update_procurement.php',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    },
    true
  );
  return {
    ...(envelope.data || {}),
    success: envelope.success,
    message: envelope.message,
  };
}

/**
 *Updates a procurement's workflow status and statutory stage under R.A. 9184.
 *Used by: ProcurementStatusTracker.jsx and ProcurementTable.jsx.
 *Connects to: Endpoint /api/procurements/update_status.php
 *Database tables affected: Updates 'procurements', writes to 'transaction_history'.

 *@param {object} payload - Object containing id, status, current_stage, and remarks.
 *@returns {Promise<object>} Result confirmation.
 */
export async function updateProcurementStatus(payload) {
  const data = await sendRequest('/procurements/update_status.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  return data;
}

/**
 *Submits an official price quotation for an authenticated bidder account.
 *Bidder identity (user_id, bidder_name, company_name) is derived server-side from the PHP session.
 *Used by: BidderQuotationForm.jsx.
 *Connects to: Endpoint /api/procurements/create_bid.php
 *Database tables affected: Writes to 'bids' and 'transaction_history'. Reads from 'procurements' and 'users'.

 *@param {object} payload - Quotation details (procurement_id, bid_amount, remarks).
 *@returns {Promise<object>} Result containing the new bid_id.
 */
export async function submitBidQuotation(payload) {
  const data = await sendRequest('/procurements/create_bid.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  return data;
}

/**
 *Loads all submitted bidder quotations, optionally filtered by procurement project.
 *Used by: CHRBids.jsx, CHRBidTable.jsx, and BidderSubmittedQuotations.jsx.
 *Connects to: Endpoint /api/procurements/get_bids.php?procurement_id=X
 *Database tables affected: Reads from 'bids' joined with 'procurements'.

 *@param {number|string} procurementId - Optional procurement ID filter.
 *@returns {Promise<Array>} List of submitted bids with calculated potential savings.
 */
export async function loadBids(procurementId = '') {
  const query = procurementId ? `?procurement_id=${procurementId}` : '';
  const data = await sendRequest(`/procurements/get_bids.php${query}`);
  return data.bids || [];
}

/**
 *Selects a winning bid quotation, automatically calculates savings (ABC - Awarded Price),
 *updates project stage to "Notice of Award", and logs the award event.
 *Used by: CHRBids.jsx and CHRBidTable.jsx.
 *Connects to: Endpoint /api/procurements/select_bid.php
 *Database tables affected: Updates 'bids' and 'procurements', writes to 'transaction_history'.

 *@param {number|string} bidId   - Selected winning bid primary key ID.
 *@param {string}        remarks - Justification or BAC resolution notes.
 *@returns {Promise<object>} Updated financial details (awarded_amount, savings, status).
 */
export async function selectWinningBid(bidId, remarks = '') {
  const data = await sendRequest('/procurements/select_bid.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ bid_id: bidId, remarks }),
  });
  return data;
}

/**
Loads aggregated regional procurement financial totals and individual project metrics.
Used by: SimpleFinancialMonitoring.jsx.
Connects to: Endpoint /api/procurements/get_financial_summary.php
Database tables affected: Reads from 'procurements' and 'bids'.

*@returns {Promise<object>} Totals (total ABC, awarded, savings) and project breakdown.
 */
export async function loadFinancialSummary() {
  const data = await sendRequest('/procurements/get_financial_summary.php');
  return data;
}

/**
 *Loads the chronological transaction audit history from the backend.
 *Used by: TransactionHistoryView.jsx and ProcurementDetails.jsx.
 *Connects to: Endpoint /api/procurements/get_history.php?procurement_id=X
 *Database tables affected: Reads from 'transaction_history' and 'procurements'.

 *@param {number|string} procurementId - Optional procurement filter.
 *@returns {Promise<Array>} List of transaction history records.
 */
export async function loadTransactionHistory(procurementId = '') {
  const query = procurementId ? `?procurement_id=${procurementId}` : '';
  const data = await sendRequest(`/procurements/get_history.php${query}`);
  return data.logs || [];
}

/**
Loads KPI dashboard metrics, recent procurements, and recent history logs.
Used by: CHRDashboard.jsx.
Connects to: Endpoint /api/procurements/get_dashboard_summary.php
Database tables affected: Reads from 'procurements', 'bids', and 'transaction_history'.

*@returns {Promise<object>} Dashboard KPI counts, recent projects, and recent activity.
 */
export async function loadDashboardSummary() {
  const data = await sendRequest('/procurements/get_dashboard_summary.php');
  return data;
}

/**
 * Loads saved BURS and DV draft details alongside master procurement info
 * and unconfirmed payee/amount suggestions from MySQL.
 * Used by: ExportProcurement.jsx and DocumentDetailsForm.jsx.
 * Connects to: Endpoint /api/documents/get_document_details.php?procurement_id=X
 * Database tables affected: Reads from 'procurements', 'bids', and 'procurement_document_details'.
 *
 * @param {number|string} procurementId - Master procurement primary key ID.
 * @returns {Promise<{
 *   procurement: object,
 *   document_details: object|null,
 *   suggestions: object,
 *   has_saved_draft: boolean,
 *   prototype_scope: string
 * }>} Document details response payload from PHP.
 */
export async function loadDocumentDetails(procurementId) {
  const encodedId = encodeURIComponent(String(procurementId));
  const data = await sendRequest(
    `/documents/get_document_details.php?procurement_id=${encodedId}`
  );
  return data;
}

/**
 * Saves or updates the draft BURS and DV document details for a procurement
 * record. Incomplete drafts are permitted; empty fields are stored as NULL.
 * Used by: DocumentDetailsForm.jsx (inside ExportProcurement.jsx).
 * Connects to: Endpoint /api/documents/save_document_details.php
 * Database tables affected: Writes to 'procurement_document_details' and 'transaction_history'.
 *
 * @param {object} payload - Normalized BURS/DV draft fields including procurement_id.
 * @returns {Promise<object>} Saved draft payload along with success flag and message.
 */
export async function saveDocumentDetails(payload) {
  const envelope = await sendRequest(
    '/documents/save_document_details.php',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    },
    true
  );
  return {
    ...(envelope.data || {}),
    success: envelope.success,
    message: envelope.message,
  };
}

/**
 * Downloads a populated BURS/DV binary Excel workbook (.xlsx) from the PHP
 * PhpSpreadsheet endpoint and verifies that a real non-empty XLSX binary was
 * returned before resolving.
 * Used by: ExportProcurement.jsx.
 * Connects to: Endpoint /api/documents/export_documents.php
 * Database tables affected: Reads `procurements` and `procurement_document_details`,
 * logs export event in `transaction_history` (never changes procurement status).
 *
 * @param {{
 *   procurementId: number|string,
 *   exportType: 'combined_burs_dv'|'burs'|'dv',
 *   allowDraft?: boolean
 * }} params
 * @returns {Promise<{
 *   blob: Blob,
 *   filename: string|null,
 *   exportNote: string,
 *   exportMode: string,
 *   isDraft: boolean
 * }>}
 */
export async function downloadProcurementExcel({
  procurementId,
  exportType = 'combined_burs_dv',
  allowDraft = false,
}) {
  const params = new URLSearchParams({
    procurement_id: String(procurementId),
    export_type: String(exportType),
    allow_draft: allowDraft ? '1' : '0',
  });
  const url = `${API_BASE_URL}/documents/export_documents.php?${params.toString()}`;

  let response;
  try {
    response = await fetch(url, {
      method: 'GET',
      credentials: 'include',
      headers: {
        Accept:
          'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json',
      },
    });
  } catch (netErr) {
    const connError = new Error(
      `Cannot connect to PHP Excel export endpoint at ${url}. Verify that 'php -S localhost:8000' and MySQL are running.`
    );
    connError.original = netErr;
    throw connError;
  }

  const contentType = response.headers.get('content-type') || '';

  // Handle structured JSON error responses (422 missing fields, 404 missing template, 500 Composer missing)
  if (!response.ok || contentType.toLowerCase().includes('application/json')) {
    let errorMessage = `Excel export failed (HTTP ${response.status}).`;
    let errorData = null;
    try {
      const jsonErr = await response.json();
      if (jsonErr && jsonErr.message) {
        errorMessage = jsonErr.message;
      }
      errorData = jsonErr?.data || null;
    } catch {
      // Fallback if PHP emitted non-JSON server error
      try {
        const textBody = await response.text();
        if (textBody && textBody.trim()) {
          errorMessage = `Excel export failed (HTTP ${response.status}): ${textBody.trim().slice(0, 220)}`;
        }
      } catch {
        // Keep generic HTTP error message
      }
    }

    const err = new Error(errorMessage);
    err.status = response.status;
    err.data = errorData;
    throw err;
  }

  // Strictly verify we received an XLSX binary (never accidentally download corrupted HTML/PHP warning text)
  const lowerType = contentType.toLowerCase();
  const isXlsxBinary =
    lowerType.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') ||
    lowerType.includes('application/octet-stream');

  if (!isXlsxBinary) {
    throw new Error(
      `Unexpected response type "${contentType || 'unknown'}" from Excel export endpoint. Ensure no PHP warnings or HTML output are printed.`
    );
  }

  const blob = await response.blob();
  if (!blob || blob.size === 0) {
    throw new Error('The server returned an empty Excel file (0 bytes).');
  }

  // Extract sanitized filename from Content-Disposition if exposed by CORS
  const disposition = response.headers.get('content-disposition') || '';
  let filename = null;
  const asciiMatch = disposition.match(/filename="?([^";\n]+)"?/i);
  if (asciiMatch && asciiMatch[1]) {
    filename = asciiMatch[1].replace(/["/\\]/g, '').trim() || null;
  }

  return {
    blob,
    filename,
    exportNote: response.headers.get('x-chr-export-note') || '',
    exportMode: response.headers.get('x-chr-export-mode') || exportType,
    isDraft: (response.headers.get('x-chr-export-status') || '') === 'draft' || allowDraft,
  };
}

/**
 * Runs deterministic, rule-based Automated Validation against live MySQL data
 * for a specific procurement and its related BURS/DV document details.
 *
 * Used by: ProcurementValidation.jsx (in ProcurementDetails.jsx and ExportProcurement.jsx).
 * Connects to: Endpoint /api/procurements/validate_procurement.php
 * Database tables affected: Read-only SELECT on 'procurements', 'bids',
 * 'transaction_history', and 'procurement_document_details'.
 *
 * @param {number|string} procurementId   - Procurement primary key ID in MySQL.
 * @param {'general'|'burs'|'dv'|'combined_burs_dv'} [documentContext='general'] - Validation scope.
 * @returns {Promise<object>} Structured Automated Validation report.
 */
export async function validateProcurement(procurementId, documentContext = 'general') {
  const params = new URLSearchParams({
    procurement_id: String(procurementId),
    document_context: String(documentContext || 'general'),
  });
  return sendRequest(`/procurements/validate_procurement.php?${params.toString()}`);
}

/**
 * Initiates an on-demand AI-assisted advisory review via the PHP endpoint.
 * Supports both:
 * - Online AI Mode (`mode: 'online'`): reads live MySQL records, runs
 *   deterministic validation, strips PII, calls Google Gemini via PHP cURL,
 *   and optionally saves a successful response for Offline Demo Mode.
 * - Offline Demo Mode (`mode: 'offline_demo'`): reads live MySQL records, runs
 *   deterministic validation, and loads a matching local demonstration review
 *   from `api/data/offline_demo_ai_reviews.json` without any internet calls.
 *
 * Used by: AiAssistancePanel.jsx (in ProcurementDetails.jsx and ExportProcurement.jsx).
 * Connects to: Endpoint POST /api/procurements/ai_review.php
 * Database tables affected: Read-only SELECT on 'procurements', 'bids',
 * 'transaction_history', and 'procurement_document_details'. Never writes AI data.
 *
 * @param {number|string} procurementId   - Procurement primary key ID in MySQL.
 * @param {'general'|'burs'|'dv'|'combined_burs_dv'} [documentContext='general'] - Review scope.
 * @param {{
 *   mode?: 'online'|'offline_demo',
 *   saveToOfflineDemo?: boolean,
 * }} [options={}] - Operating mode and optional online snapshot capture flag.
 * @returns {Promise<object>} Structured AI advisory review or offline fallback payload.
 */
export async function analyzeProcurement(
  procurementId,
  documentContext = 'general',
  options = {}
) {
  const mode = options?.mode === 'offline_demo' ? 'offline_demo' : 'online';
  const saveToOfflineDemo = mode === 'online' && Boolean(options?.saveToOfflineDemo);

  return sendRequest('/procurements/ai_review.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      procurement_id: Number(procurementId),
      document_context: String(documentContext || 'general'),
      mode,
      save_to_offline_demo: saveToOfflineDemo,
    }),
  });
}




