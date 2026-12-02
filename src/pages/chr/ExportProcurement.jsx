import React, { useState, useEffect, useRef, useCallback } from 'react';
import { Link } from 'react-router-dom';
import {
  loadProcurements,
  loadProcurementDetails,
  downloadProcurementExcel,
} from '../../services/api.js';
import DocumentDetailsForm from '../../components/DocumentDetailsForm.jsx';
import DocumentExportPreview from '../../components/DocumentExportPreview.jsx';
import ProcurementValidation from '../../components/ProcurementValidation.jsx';
import AiAssistancePanel from '../../components/AiAssistancePanel.jsx';
import {
  EXPORT_DOCUMENT_TYPES,
  getDocumentTypeById,
  isExcelDocumentType,
  buildExcelExportFilename,
  canExportProcurementRecord,
  filterProcurementsForExport,
  getReferenceNumber,
  formatExportCurrency,
  computeFinancialSummary,
  buildExportFilename,
  buildProcurementCsv,
  buildProcurementJson,
} from '../../utils/exportProcurement.js';
import {
  createEmptyDocumentDetailsForm,
  getExcelExportReadiness,
} from '../../utils/documentDetails.js';

/**
 *Maps procurement status strings to clean CSS badge classes.

 *@param {string} status - Procurement status string.
 *@returns {string} CSS class name.
 */
function getStatusBadgeClass(status) {
  switch (status) {
    case 'Open':
    case 'Published / Open':
      return 'badge badge-published';
    case 'Awarded':
      return 'badge badge-selected';
    case 'For Evaluation':
    case 'Under Evaluation':
      return 'badge badge-review';
    case 'In Progress':
      return 'badge badge-auth';
    case 'Completed':
      return 'badge badge-paid';
    default:
      return 'badge badge-draft';
  }
}

/**
 * Triggers a browser file download from string content.
 * Defers URL.revokeObjectURL slightly so browsers finish reading the Blob
 * before the temporary object URL is released.
 *
 * @param {string} content  - File text content.
 * @param {string} filename - Download file name.
 * @param {string} mimeType - MIME type string.
 */
function triggerFileDownload(content, filename, mimeType) {
  const blob = new Blob([content], { type: mimeType });
  triggerBlobDownload(blob, filename);
}

/**
 * Triggers a browser download from an already-validated binary Blob (such as
 * a server-generated `.xlsx` workbook). Defers URL.revokeObjectURL() so the
 * browser completes reading the binary before releasing memory.
 *
 * @param {Blob}   blob     - Validated binary Blob.
 * @param {string} filename - Sanitized download filename.
 */
function triggerBlobDownload(blob, filename) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  window.setTimeout(() => {
    URL.revokeObjectURL(url);
  }, 1000);
}

/**
 * ExportProcurement Component
 * Allows CHR Personnel to search and select a procurement record by Reference No.
 * or Project Title, choose an export document type, preview exact BURS/DV values
 * scheduled for export, and download actual Excel (.xlsx) workbooks generated from
 * the server-side CHR template via PhpSpreadsheet (or export Procurement Summary
 * as CSV, JSON, or Print).
 *
 * Used by: App.jsx at route /chr/export.
 * Connects to:
 *  - /api/procurements/get_procurements.php
 *  - /api/procurements/get_procurement.php?id=X
 *  - /api/documents/get_document_details.php?procurement_id=X
 *  - /api/documents/save_document_details.php
 *  - /api/documents/export_documents.php?procurement_id=X&export_type=Y&allow_draft=0|1
 * Database tables affected: Reads 'procurements', 'bids', 'transaction_history',
 * and 'procurement_document_details'; logs export audit entries without mutating status.
 */
export default function ExportProcurement() {
  const [procurements, setProcurements] = useState([]);
  const [loadingList, setLoadingList] = useState(true);
  const [listError, setListError] = useState(null);

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedId, setSelectedId] = useState(null);
  // Summary row chosen from the list (used only for heading context while full details load)
  const [selectedSummary, setSelectedSummary] = useState(null);
  // Complete record returned by loadProcurementDetails() (includes bids and history)
  const [selectedDetails, setSelectedDetails] = useState(null);
  const [loadingDetails, setLoadingDetails] = useState(false);
  const [detailsError, setDetailsError] = useState(null);

  // Selected document type — prioritizes Combined BURS and DV Workbook (.xlsx)
  const [selectedDocumentType, setSelectedDocumentType] = useState('combined_burs_dv');
  const [exportNotice, setExportNotice] = useState('');
  const [exportError, setExportError] = useState('');
  const [exportErrorMissingFields, setExportErrorMissingFields] = useState([]);
  const [exportNote, setExportNote] = useState('');
  const [exportingExcelType, setExportingExcelType] = useState(null);
  const [confirmIncompleteDraft, setConfirmIncompleteDraft] = useState(false);

  // Synchronized draft state from DocumentDetailsForm for live Preview Document Information & Draft Gating
  const [draftSync, setDraftSync] = useState({
    procurementId: null,
    formState: createEmptyDocumentDetailsForm(),
    hasSavedDraft: false,
    hasUnsavedChanges: false,
    loadingDraft: false,
  });

  // Incremented when a BURS/DV draft is saved so Automated Validation immediately re-checks MySQL
  const [validationRefreshKey, setValidationRefreshKey] = useState(0);

  // Monotonic request counter to ignore stale/out-of-order responses when switching selections quickly
  const latestDetailRequestRef = useRef(0);

  const handleDraftSync = useCallback((snapshot) => {
    setDraftSync(snapshot);
  }, []);

  const handleDraftSaved = useCallback(() => {
    setValidationRefreshKey((prev) => prev + 1);
  }, []);

  /**
   * Fetches the complete procurement record (including bids and transaction history)
   * from the PHP backend using loadProcurementDetails().
   * Clears any previous complete record before loading so stale data cannot be exported.
   *
   * @param {object} procurement - Summary procurement row chosen by the user.
   */
  const fetchCompleteProcurementDetails = async (procurement) => {
    const requestId = latestDetailRequestRef.current + 1;
    latestDetailRequestRef.current = requestId;

    setSelectedId(procurement.id);
    setSelectedSummary(procurement);
    // Clear previous complete details immediately to prevent stale exports while loading
    setSelectedDetails(null);
    setExportNotice('');
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');
    setConfirmIncompleteDraft(false);
    setDetailsError(null);
    setLoadingDetails(true);

    try {
      const fullRecord = await loadProcurementDetails(procurement.id);
      // Ignore response if the user already selected another procurement or cleared selection
      if (latestDetailRequestRef.current !== requestId) {
        return;
      }

      if (!fullRecord || !Array.isArray(fullRecord.bids) || !Array.isArray(fullRecord.history)) {
        throw new Error('The server returned an incomplete procurement detail payload.');
      }

      setSelectedDetails(fullRecord);
    } catch (err) {
      if (latestDetailRequestRef.current !== requestId) {
        return;
      }
      setSelectedDetails(null);
      setDetailsError(
        `Unable to load complete procurement details, bids, and audit trail: ${err.message}`
      );
    } finally {
      if (latestDetailRequestRef.current === requestId) {
        setLoadingDetails(false);
      }
    }
  };

  /**
   * Loads all procurement records from MySQL via the PHP backend so users can search and select a project.
   * If a procurement is currently selected, refreshes its complete record as well to prevent stale data.
   */
  const fetchProcurementList = async () => {
    setLoadingList(true);
    setListError(null);
    try {
      const records = await loadProcurements();
      const normalizedRecords = Array.isArray(records) ? records : [];
      setProcurements(normalizedRecords);

      // Keep the active selection synchronized with fresh MySQL records
      if (selectedId !== null) {
        const refreshedMatch = normalizedRecords.find(
          (item) => Number(item.id) === Number(selectedId)
        );
        if (refreshedMatch) {
          fetchCompleteProcurementDetails(refreshedMatch);
        } else {
          latestDetailRequestRef.current += 1;
          setSelectedId(null);
          setSelectedSummary(null);
          setSelectedDetails(null);
          setDetailsError(null);
          setLoadingDetails(false);
        }
      }
    } catch (err) {
      setProcurements([]);
      setListError(err.message);
    } finally {
      setLoadingList(false);
    }
  };

  useEffect(() => {
    fetchProcurementList();
  }, []);

  /**
   * Handles user selection of a procurement from the search results list.
   *
   * @param {object} procurement - Summary procurement row chosen from the list.
   */
  const handleSelectProcurement = (procurement) => {
    fetchCompleteProcurementDetails(procurement);
  };

  /**
   * Clears the selected procurement and invalidates any in-flight detail fetch.
   */
  const handleClearSelection = () => {
    latestDetailRequestRef.current += 1;
    setSelectedId(null);
    setSelectedSummary(null);
    setSelectedDetails(null);
    setLoadingDetails(false);
    setDetailsError(null);
    setExportNotice('');
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');
    setConfirmIncompleteDraft(false);
  };

  /**
   * Updates the chosen document type and clears any previous export status banner.
   *
   * @param {string} docTypeId - Identifier from EXPORT_DOCUMENT_TYPES.
   */
  const handleDocumentTypeChange = (docTypeId) => {
    setSelectedDocumentType(docTypeId);
    setExportNotice('');
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');
    setConfirmIncompleteDraft(false);
  };

  const activeDocumentType = getDocumentTypeById(selectedDocumentType);
  const isExcelSelected = isExcelDocumentType(selectedDocumentType);

  // Strict readiness check: only true when full record is loaded and matches selectedId
  const isReadyToExport = canExportProcurementRecord({
    selectedId,
    selectedDetails,
    loadingDetails,
    detailsError,
    documentType: selectedDocumentType,
  });

  // Deterministic completeness checks per Excel export mode based on synchronized draft form
  const activeDraftForm =
    Number(draftSync.procurementId) === Number(selectedId)
      ? draftSync.formState
      : createEmptyDocumentDetailsForm();
  const activeExcelExportType = isExcelSelected ? selectedDocumentType : 'combined_burs_dv';
  const combinedReadiness = getExcelExportReadiness(activeDraftForm, 'combined_burs_dv');
  const bursReadiness = getExcelExportReadiness(activeDraftForm, 'burs');
  const dvReadiness = getExcelExportReadiness(activeDraftForm, 'dv');
  const excelReadiness =
    activeExcelExportType === 'burs'
      ? bursReadiness
      : activeExcelExportType === 'dv'
      ? dvReadiness
      : combinedReadiness;
  const anyExcelDraftRequired =
    combinedReadiness.isDraftRequired ||
    bursReadiness.isDraftRequired ||
    dvReadiness.isDraftRequired;

  /**
   * Requests an actual binary `.xlsx` workbook from `api/documents/export_documents.php`
   * and triggers browser download ONLY after verifying a valid non-empty XLSX file.
   *
   * @param {'combined_burs_dv'|'burs'|'dv'} targetExportType
   * @param {boolean} allowDraft
   */
  const handleExportExcel = async (targetExportType, allowDraft = false) => {
    if (!isReadyToExport || !selectedDetails || exportingExcelType) {
      return;
    }

    setExportingExcelType(targetExportType);
    setExportNotice('');
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');

    try {
      const result = await downloadProcurementExcel({
        procurementId: selectedDetails.id,
        exportType: targetExportType,
        allowDraft,
      });

      const finalFilename =
        result.filename ||
        buildExcelExportFilename(selectedDetails, targetExportType, result.isDraft);

      triggerBlobDownload(result.blob, finalFilename);

      // Display success notice ONLY after a valid non-empty binary XLSX has been received
      setExportNotice(
        result.isDraft
          ? `Downloaded incomplete DRAFT Excel workbook: ${finalFilename} (For review only — not for final certification or payment).`
          : `Downloaded official Excel workbook: ${finalFilename}. Open in Microsoft Excel to verify formulas and print or save as PDF.`
      );
      if (result.exportNote) {
        setExportNote(result.exportNote);
      }
    } catch (err) {
      setExportError(err.message || 'Unable to generate Excel workbook.');
      if (Array.isArray(err?.data?.missing_fields)) {
        setExportErrorMissingFields(err.data.missing_fields);
      }
    } finally {
      setExportingExcelType(null);
    }
  };

  const handleExportCsv = () => {
    if (!isReadyToExport) return;
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');
    const filename = buildExportFilename(selectedDetails, 'csv');
    const csvContent = '\uFEFF' + buildProcurementCsv(selectedDetails);
    triggerFileDownload(csvContent, filename, 'text/csv;charset=utf-8;');
    setExportNotice(`Exported CSV report: ${filename}`);
  };

  const handleExportJson = () => {
    if (!isReadyToExport) return;
    setExportError('');
    setExportErrorMissingFields([]);
    setExportNote('');
    const filename = buildExportFilename(selectedDetails, 'json');
    const jsonContent = buildProcurementJson(selectedDetails);
    triggerFileDownload(jsonContent, filename, 'application/json;charset=utf-8;');
    setExportNotice(`Exported JSON report: ${filename}`);
  };

  const handlePrintReport = () => {
    if (!isReadyToExport) return;
    setExportError('');
    setExportNote('');
    setExportNotice(
      `Opened browser print dialog for Procurement Summary (${getReferenceNumber(selectedDetails)}).`
    );
    window.print();
  };

  const matchingProcurements = filterProcurementsForExport(procurements, searchQuery);
  const activeHeaderRecord = selectedDetails || selectedSummary;
  const selectedRefNo = activeHeaderRecord ? getReferenceNumber(activeHeaderRecord) : '';
  const financialSummary = selectedDetails ? computeFinancialSummary(selectedDetails) : null;
  const selectedBids = Array.isArray(selectedDetails?.bids) ? selectedDetails.bids : [];
  const selectedHistory = Array.isArray(selectedDetails?.history) ? selectedDetails.history : [];

  return (
    <article aria-labelledby="export-page-heading">
      {/* Official Print-Only Masthead */}
      <div className="print-header">
        <p style={{ fontSize: '10pt', textTransform: 'uppercase', letterSpacing: '0.5px' }}>
          Republic of the Philippines
        </p>
        <h3>Commission on Human Rights &mdash; Cordillera Administrative Region (CHR-CAR)</h3>
        <h2>Official Procurement Summary &amp; Financial Export Report</h2>
        {selectedDetails && (
          <p style={{ fontSize: '10pt' }}>
            Reference No.: <strong>{selectedRefNo}</strong> &bull; Generated:{' '}
            {new Date().toLocaleString('en-PH')}
          </p>
        )}
      </div>

      {/* Semantic Page Header (Screen Only) */}
      <header
        className="page-header no-print"
        style={{
          display: 'flex',
          justifyContent: 'space-between',
          alignItems: 'flex-start',
          gap: '16px',
          flexWrap: 'wrap',
        }}
      >
        <div>
          <h1 id="export-page-heading" className="page-title">
            Export Procurement Record
          </h1>
          <p className="page-subtitle">
            Search and select a procurement project by Reference No. or Project Title to preview and export its official report.
          </p>
        </div>
        <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            onClick={fetchProcurementList}
            disabled={loadingList}
          >
            {loadingList ? 'Refreshing...' : 'Refresh Records'}
          </button>
          <Link to="/chr/history" className="btn btn-outline btn-sm">
            &larr; Transaction History
          </Link>
        </div>
      </header>

      {/* Backend Connection Notice */}
      {listError && (
        <div className="notice-box warning no-print" role="alert">
          <div>
            <strong>Backend Connection Notice:</strong> {listError}
            <div style={{ fontSize: '12px', marginTop: '4px' }}>
              Start your PHP development server (e.g. <code>php -S localhost:8000</code>) and ensure MySQL is active to load procurement records for export.
            </div>
          </div>
        </div>
      )}

      {/* Search & Select Procurement Card */}
      <section aria-labelledby="export-search-heading" className="gov-card no-print">
        <header className="gov-card-header">
          <h3 id="export-search-heading">1. Search &amp; Select Procurement</h3>
          <span style={{ fontSize: '12px', color: 'var(--color-text-subtle)' }}>
            {loadingList
              ? 'Loading records...'
              : `Showing ${matchingProcurements.length} of ${procurements.length} ${
                  procurements.length === 1 ? 'record' : 'records'
                }`}
          </span>
        </header>

        <div className="gov-card-body">
          {/* Search Input Bar */}
          <form onSubmit={(e) => e.preventDefault()} style={{ marginBottom: '16px' }}>
            <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-end', flexWrap: 'wrap' }}>
              <div style={{ flex: '1 1 320px' }}>
                <label
                  htmlFor="export-procurement-search"
                  className="form-label"
                  style={{ display: 'block', marginBottom: '6px' }}
                >
                  Search by Reference No. or Project Title
                </label>
                <input
                  id="export-procurement-search"
                  type="search"
                  className="form-input"
                  style={{ width: '100%' }}
                  placeholder="Enter Reference No. (e.g. CHR-CAR-2024-001) or Project Title..."
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  autoComplete="off"
                />
              </div>

              {searchQuery && (
                <div>
                  <button
                    type="button"
                    className="btn btn-secondary"
                    onClick={() => setSearchQuery('')}
                  >
                    Clear Search
                  </button>
                </div>
              )}

              {activeHeaderRecord && (
                <div>
                  <button
                    type="button"
                    className="btn btn-outline"
                    onClick={handleClearSelection}
                  >
                    Clear Selection
                  </button>
                </div>
              )}
            </div>
          </form>

          {/* Selectable Matching Procurements List */}
          {loadingList ? (
            <div style={{ padding: '28px', textAlign: 'center', color: 'var(--color-text-muted)' }}>
              <div className="spinner" style={{ margin: '0 auto 10px' }} />
              Loading procurement records from MySQL...
            </div>
          ) : matchingProcurements.length === 0 ? (
            <div className="export-empty-results" role="status">
              {procurements.length === 0
                ? 'No procurement records are currently stored in the database.'
                : `No procurement records matched "${searchQuery}". Try searching another Reference No. or Project Title.`}
            </div>
          ) : (
            <div
              className="export-selector-list"
              role="region"
              aria-label="Matching procurement records"
              data-testid="export-procurement-results"
            >
              {matchingProcurements.map((proc) => {
                const refNo = getReferenceNumber(proc);
                const isSelected = Number(selectedId) === Number(proc.id);

                return (
                  <button
                    key={proc.id}
                    type="button"
                    className={`export-selector-item ${isSelected ? 'selected' : ''}`}
                    onClick={() => handleSelectProcurement(proc)}
                    aria-pressed={isSelected}
                  >
                    <div className="export-selector-main">
                      <div className="export-selector-ref-row">
                        <strong className="export-selector-ref">{refNo}</strong>
                        <span className={getStatusBadgeClass(proc.status)}>{proc.status}</span>
                        {isSelected && (
                          <span className="export-selected-tag">Selected</span>
                        )}
                      </div>
                      <div className="export-selector-title">{proc.title}</div>
                      <div className="export-selector-meta">
                        <span>{proc.procurement_type || proc.procurement_mode || 'Standard Procurement'}</span>
                        <span>&bull;</span>
                        <span>ABC: {formatExportCurrency(proc.abc)}</span>
                        {proc.deadline && (
                          <>
                            <span>&bull;</span>
                            <span>Deadline: {String(proc.deadline).substring(0, 10)}</span>
                          </>
                        )}
                      </div>
                    </div>
                    <div className="export-selector-action">
                      {isSelected ? 'Selected ✓' : 'Select'}
                    </div>
                  </button>
                );
              })}
            </div>
          )}
        </div>
      </section>

      {/* Document Type Selection Section */}
      <section aria-labelledby="export-doc-type-heading" className="gov-card no-print">
        <header className="gov-card-header">
          <h3 id="export-doc-type-heading">2. Select Document Type</h3>
          <span style={{ fontSize: '12px', color: 'var(--color-text-subtle)' }}>
            Selected: <strong>{activeDocumentType.label}</strong>
          </span>
        </header>

        <div className="gov-card-body">
          <fieldset style={{ border: 'none', padding: 0, margin: 0 }}>
            <legend
              style={{
                fontSize: '13px',
                color: 'var(--color-text-muted)',
                marginBottom: '12px',
              }}
            >
              Choose the report or official CHR document format to prepare for the selected procurement:
            </legend>

            <div className="export-doc-type-grid" role="radiogroup" aria-label="Export document type">
              {EXPORT_DOCUMENT_TYPES.map((docType) => {
                const isSelectedDoc = selectedDocumentType === docType.id;
                return (
                  <label
                    key={docType.id}
                    htmlFor={`doc-type-${docType.id}`}
                    className={`export-doc-type-option ${isSelectedDoc ? 'active' : ''} ${
                      docType.pending ? 'pending' : ''
                    }`}
                  >
                    <input
                      id={`doc-type-${docType.id}`}
                      type="radio"
                      name="export-document-type"
                      value={docType.id}
                      checked={isSelectedDoc}
                      onChange={() => handleDocumentTypeChange(docType.id)}
                    />
                    <div className="export-doc-type-content">
                      <div className="export-doc-type-header">
                        <span className="export-doc-type-title">{docType.label}</span>
                        <span
                          className={
                            docType.recommended
                              ? 'badge badge-selected'
                              : 'badge badge-published'
                          }
                        >
                          {docType.recommended
                            ? 'Recommended (.xlsx)'
                            : docType.format === 'xlsx'
                            ? 'Excel (.xlsx)'
                            : 'CSV / JSON / Print'}
                        </span>
                      </div>
                      <div className="export-doc-type-desc">{docType.description}</div>
                    </div>
                  </label>
                );
              })}
            </div>
          </fieldset>
        </div>
      </section>

      {/* Export Confirmation Alert (shown ONLY after valid file download) */}
      {exportNotice && (
        <aside
          role="status"
          aria-live="polite"
          className="notice-box no-print"
          style={{
            borderLeftColor: 'var(--color-success)',
            backgroundColor: 'var(--color-success-bg)',
            color: 'var(--color-success)',
            fontWeight: 600,
          }}
        >
          <div>
            <div>{exportNotice}</div>
            {exportNote && (
              <div style={{ fontSize: '12.5px', fontWeight: 400, marginTop: '4px' }}>
                {exportNote}
              </div>
            )}
          </div>
        </aside>
      )}

      {/* Excel Export Error Alert */}
      {exportError && (
        <aside role="alert" className="notice-box warning no-print">
          <div style={{ flex: 1 }}>
            <strong>Excel Export Error:</strong> {exportError}
            {exportErrorMissingFields.length > 0 && (
              <ul className="doc-missing-list" style={{ marginTop: '6px' }}>
                {exportErrorMissingFields.map((item) => (
                  <li key={`err-missing-${item}`}>{item}</li>
                ))}
              </ul>
            )}
          </div>
        </aside>
      )}

      {/* Full Record Load Error Banner (Export stays blocked to prevent incomplete data) */}
      {detailsError && (
        <aside role="alert" className="notice-box warning no-print">
          <div style={{ flex: 1 }}>
            <strong>Complete Record Required for Export:</strong> {detailsError}
            <div style={{ marginTop: '8px' }}>
              {selectedSummary && (
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={() => fetchCompleteProcurementDetails(selectedSummary)}
                >
                  Retry Loading Complete Record
                </button>
              )}
            </div>
          </div>
        </aside>
      )}

      {/* Selected Procurement Export Workspace & Preview */}
      {!activeHeaderRecord ? (
        <section aria-label="Export selection prompt" className="gov-card no-print">
          <div
            className="gov-card-body"
            style={{ textAlign: 'center', padding: '36px 24px', color: 'var(--color-text-muted)' }}
          >
            <p style={{ fontSize: '15px', fontWeight: 600, color: 'var(--color-primary-dark)', marginBottom: '6px' }}>
              No Procurement Selected Yet
            </p>
            <p style={{ fontSize: '13.5px', maxWidth: '520px', margin: '0 auto' }}>
              Use the search bar above to find a procurement by <strong>Reference No.</strong> or{' '}
              <strong>Project Title</strong>, then select it to preview and export its full report.
            </p>
          </div>
        </section>
      ) : (
        <section aria-labelledby="export-preview-heading" className="reports-container">
          {/* Export Action Toolbar */}
          <div className="gov-card no-print">
            <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '12px' }}>
              <div>
                <h3 id="export-preview-heading">
                  3. Export Options &mdash; {selectedRefNo}
                </h3>
                <p style={{ fontSize: '12.5px', color: 'var(--color-text-muted)', marginTop: '2px' }}>
                  {activeHeaderRecord.title} &bull; Document: <strong>{activeDocumentType.label}</strong>
                </p>
              </div>
              <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap', alignItems: 'center' }}>
                {isExcelSelected ? (
                  <>
                    <button
                      type="button"
                      className="btn btn-primary"
                      onClick={() =>
                        handleExportExcel(
                          'combined_burs_dv',
                          combinedReadiness.isDraftRequired && confirmIncompleteDraft
                        )
                      }
                      disabled={
                        !isReadyToExport ||
                        Boolean(exportingExcelType) ||
                        draftSync.loadingDraft ||
                        (combinedReadiness.isDraftRequired && !confirmIncompleteDraft)
                      }
                    >
                      {exportingExcelType === 'combined_burs_dv'
                        ? 'Generating Combined .xlsx...'
                        : combinedReadiness.isDraftRequired
                        ? 'Export Combined BURS and DV as Draft (.xlsx)'
                        : 'Export Combined BURS and DV (.xlsx)'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() =>
                        handleExportExcel(
                          'burs',
                          bursReadiness.isDraftRequired && confirmIncompleteDraft
                        )
                      }
                      disabled={
                        !isReadyToExport ||
                        Boolean(exportingExcelType) ||
                        draftSync.loadingDraft ||
                        (bursReadiness.isDraftRequired && !confirmIncompleteDraft)
                      }
                    >
                      {exportingExcelType === 'burs'
                        ? 'Generating BURS...'
                        : bursReadiness.isDraftRequired
                        ? 'Export BURS (Draft)'
                        : 'Export BURS'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() =>
                        handleExportExcel(
                          'dv',
                          dvReadiness.isDraftRequired && confirmIncompleteDraft
                        )
                      }
                      disabled={
                        !isReadyToExport ||
                        Boolean(exportingExcelType) ||
                        draftSync.loadingDraft ||
                        (dvReadiness.isDraftRequired && !confirmIncompleteDraft)
                      }
                    >
                      {exportingExcelType === 'dv'
                        ? 'Generating DV...'
                        : dvReadiness.isDraftRequired
                        ? 'Export DV (Draft)'
                        : 'Export DV'}
                    </button>
                  </>
                ) : (
                  <>
                    <button
                      type="button"
                      className="btn btn-primary"
                      onClick={handleExportCsv}
                      disabled={!isReadyToExport}
                    >
                      Export CSV (.csv)
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={handleExportJson}
                      disabled={!isReadyToExport}
                    >
                      Export JSON (.json)
                    </button>
                    <button
                      type="button"
                      className="btn btn-outline"
                      onClick={handlePrintReport}
                      disabled={!isReadyToExport}
                    >
                      Print Summary
                    </button>
                  </>
                )}
                <Link
                  to={`/chr/procurements/${activeHeaderRecord.id}`}
                  className="btn btn-secondary btn-sm"
                >
                  View Record &rarr;
                </Link>
              </div>
            </header>

            {isExcelSelected && (
              <div className="gov-card-body" style={{ paddingTop: '14px', paddingBottom: '14px' }}>
                {!excelReadiness.isDraftRequired && (
                  <div
                    className="notice-box"
                    style={{
                      marginBottom: anyExcelDraftRequired ? '10px' : 0,
                      borderLeftColor: 'var(--color-success)',
                      backgroundColor: 'var(--color-success-bg)',
                      color: 'var(--color-success)',
                    }}
                  >
                    <div>
                      <strong>All Required Fields Confirmed ({activeDocumentType.label}):</strong>{' '}
                      Ready to generate the official Excel workbook. Print or save as PDF directly
                      from Microsoft Excel after reviewing the formulas.
                    </div>
                  </div>
                )}

                {anyExcelDraftRequired && (
                  <div className="doc-draft-gate" role="region" aria-label="Incomplete draft export confirmation">
                    <div style={{ fontSize: '13px', color: '#78350f', marginBottom: '8px' }}>
                      {excelReadiness.isDraftRequired ? (
                        <>
                          <strong>
                            Incomplete {activeDocumentType.label} ({excelReadiness.missingFields.length} required{' '}
                            {excelReadiness.missingFields.length === 1 ? 'item' : 'items'} missing):
                          </strong>{' '}
                          Complete the missing BURS/DV fields and confirmations below for an official export,
                          or check the box below to export a clearly labeled <strong>DRAFT</strong> copy for review only.
                        </>
                      ) : (
                        <>
                          <strong>Other Excel Sheet Incomplete:</strong> While {activeDocumentType.label} is ready,
                          other workbook sheets still have {combinedReadiness.missingFields.length} missing{' '}
                          {combinedReadiness.missingFields.length === 1 ? 'item' : 'items'}. Check below to allow
                          downloading incomplete sheets as a clearly labeled <strong>DRAFT</strong> copy.
                        </>
                      )}
                    </div>
                    <label className="doc-checkbox-label" htmlFor="export-allow-draft-checkbox">
                      <input
                        id="export-allow-draft-checkbox"
                        type="checkbox"
                        checked={confirmIncompleteDraft}
                        onChange={(e) => setConfirmIncompleteDraft(e.target.checked)}
                      />
                      <span>
                        I understand incomplete document sheets will be exported as a clearly labeled{' '}
                        <strong>DRAFT</strong> Excel workbook (<code>_DRAFT.xlsx</code>).
                      </span>
                    </label>
                  </div>
                )}
              </div>
            )}
          </div>

          {/* Loading Complete Details Banner */}
          {loadingDetails && (
            <div className="notice-box info no-print" role="status" aria-live="polite">
              <div>
                Loading complete procurement details, bids, and transaction history for{' '}
                <strong>{selectedRefNo}</strong>... Export controls remain disabled until the
                complete MySQL record finishes loading.
              </div>
            </div>
          )}

          {/* Automated Procurement Validation (Deterministic Rule-Based Checks — Not Artificial Intelligence) */}
          {!loadingDetails && selectedDetails && (
            <ProcurementValidation
              procurementId={selectedDetails.id}
              documentContext={isExcelSelected ? selectedDocumentType : 'general'}
              refreshKey={validationRefreshKey}
              headingId="export-automated-validation-heading"
              sectionTitle="Automated Procurement Validation"
            />
          )}

          {/* AI Assistance (On-Demand Google Gemini Advisory Review — Never Auto-Runs) */}
          {!loadingDetails && selectedDetails && (
            <AiAssistancePanel
              procurementId={selectedDetails.id}
              referenceNo={selectedRefNo}
              documentContext={isExcelSelected ? selectedDocumentType : 'general'}
              headingId="export-ai-assistance-heading"
              sectionTitle="AI Assistance"
            />
          )}

          {/* Preview Document Information Section (Shows Exact Values Scheduled for Excel Export) */}
          {!loadingDetails && selectedDetails && isExcelSelected && (
            <DocumentExportPreview
              procurement={selectedDetails}
              draftForm={activeDraftForm}
              hasSavedDraft={draftSync.hasSavedDraft}
              hasUnsavedChanges={draftSync.hasUnsavedChanges}
              exportType={activeExcelExportType}
            />
          )}

          {/* BURS & DV Document Information Draft Form (MySQL-backed) */}
          {!loadingDetails && selectedDetails && (
            <DocumentDetailsForm
              procurement={selectedDetails}
              selectedDocumentType={selectedDocumentType}
              onDraftSaved={handleDraftSaved}
              onFormStateChange={handleDraftSync}
            />
          )}

          {/* Printable Report Preview Card (rendered only when complete details are loaded) */}
          {!loadingDetails && selectedDetails && financialSummary && (
          <div className="gov-card">
            <header className="gov-card-header">
              <h3>Report Preview: {selectedRefNo}</h3>
              <span className={getStatusBadgeClass(selectedDetails.status)}>
                {selectedDetails.status}
              </span>
            </header>

            <div className="gov-card-body">
              {/* Financial Summary KPI Cards */}
              <div className="stats-grid" style={{ marginBottom: '20px' }}>
                <div className="stat-card">
                  <div className="stat-label">Approved Budget (ABC)</div>
                  <div className="stat-value">
                    {formatExportCurrency(financialSummary.abc)}
                  </div>
                  <div className="stat-help">Authorized contract ceiling</div>
                </div>

                <div className="stat-card stat-info">
                  <div className="stat-label">Awarded Contract Price</div>
                  <div className="stat-value">
                    {formatExportCurrency(financialSummary.awardedAmount)}
                  </div>
                  <div className="stat-help">
                    {selectedDetails.awarded_bidder_name
                      ? `Supplier: ${selectedDetails.awarded_bidder_name}`
                      : 'Pending winning bid selection'}
                  </div>
                </div>

                <div className="stat-card stat-accent">
                  <div className="stat-label">Realized Savings</div>
                  <div
                    className="stat-value"
                    style={{
                      color:
                        financialSummary.savings !== null
                          ? 'var(--color-success)'
                          : 'var(--color-text-main)',
                    }}
                  >
                    {formatExportCurrency(financialSummary.savings)}
                  </div>
                  <div className="stat-help">
                    {financialSummary.savingsRate
                      ? `${financialSummary.savingsRate} saved below ABC`
                      : 'Calculated upon bid award'}
                  </div>
                </div>
              </div>

              {/* Procurement Metadata Details */}
              <h4 className="export-section-heading">Procurement Information</h4>
              <dl className="export-detail-grid">
                <div className="export-detail-item">
                  <dt>Reference No.</dt>
                  <dd><strong>{selectedRefNo}</strong></dd>
                </div>
                <div className="export-detail-item">
                  <dt>Project Title</dt>
                  <dd>{selectedDetails.title}</dd>
                </div>
                <div className="export-detail-item">
                  <dt>Procurement Mode</dt>
                  <dd>{selectedDetails.procurement_type || selectedDetails.procurement_mode || '—'}</dd>
                </div>
                <div className="export-detail-item">
                  <dt>Budget Source</dt>
                  <dd>{selectedDetails.budget_source || '—'}</dd>
                </div>
                <div className="export-detail-item">
                  <dt>Submission Deadline</dt>
                  <dd>{selectedDetails.deadline ? String(selectedDetails.deadline).substring(0, 10) : '—'}</dd>
                </div>
                <div className="export-detail-item">
                  <dt>Winning Supplier</dt>
                  <dd>{selectedDetails.awarded_bidder_name || 'Pending Award'}</dd>
                </div>
              </dl>

              {selectedDetails.description && (
                <div style={{ marginTop: '14px', marginBottom: '22px' }}>
                  <div className="export-description-label">Scope / Description</div>
                  <p style={{ fontSize: '13.5px', color: 'var(--color-text-muted)' }}>
                    {selectedDetails.description}
                  </p>
                </div>
              )}

              {/* Submitted Bids Table */}
              <h4 className="export-section-heading" style={{ marginTop: '22px' }}>
                Submitted Supplier Quotations ({selectedBids.length})
              </h4>
              {selectedBids.length === 0 ? (
                <p style={{ fontSize: '13px', color: 'var(--color-text-muted)', marginBottom: '20px' }}>
                  No supplier quotations have been submitted for this procurement.
                </p>
              ) : (
                <div className="table-responsive" style={{ marginBottom: '24px' }}>
                  <table className="gov-table print-table">
                    <thead>
                      <tr>
                        <th scope="col">Supplier / Company</th>
                        <th scope="col">Representative</th>
                        <th scope="col">Quoted Amount</th>
                        <th scope="col">Variance from ABC</th>
                        <th scope="col">Status</th>
                        <th scope="col">Submitted At</th>
                      </tr>
                    </thead>
                    <tbody>
                      {selectedBids.map((bid) => {
                        const variance = financialSummary.abc - Number(bid.bid_amount || 0);
                        return (
                          <tr key={bid.id}>
                            <td><strong>{bid.company_name || bid.bidder_name}</strong></td>
                            <td>{bid.bidder_name || bid.representative_name || '—'}</td>
                            <td style={{ whiteSpace: 'nowrap' }}>
                              <strong>{formatExportCurrency(bid.bid_amount)}</strong>
                            </td>
                            <td style={{ whiteSpace: 'nowrap' }}>
                              {variance >= 0 ? (
                                <span style={{ color: 'var(--color-success)', fontWeight: 600 }}>
                                  - {formatExportCurrency(variance)}
                                </span>
                              ) : (
                                <span style={{ color: 'var(--color-danger)', fontWeight: 600 }}>
                                  + {formatExportCurrency(Math.abs(variance))}
                                </span>
                              )}
                            </td>
                            <td>{bid.status || 'Submitted'}</td>
                            <td style={{ whiteSpace: 'nowrap' }}>
                              <small>{bid.submitted_at || bid.created_at || '—'}</small>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}

              {/* Transaction History Table */}
              <h4 className="export-section-heading">
                Transaction History &amp; Audit Trail ({selectedHistory.length})
              </h4>
              {selectedHistory.length === 0 ? (
                <p style={{ fontSize: '13px', color: 'var(--color-text-muted)' }}>
                  No transaction history entries recorded for this procurement.
                </p>
              ) : (
                <div className="table-responsive">
                  <table className="gov-table print-table">
                    <thead>
                      <tr>
                        <th scope="col">Date &amp; Time</th>
                        <th scope="col">Action Taken</th>
                        <th scope="col">Status Transition</th>
                        <th scope="col">Remarks</th>
                      </tr>
                    </thead>
                    <tbody>
                      {selectedHistory.map((entry) => {
                        const prevVal = entry.previous_status ?? entry.old_value;
                        const nextVal = entry.new_status ?? entry.new_value;
                        return (
                          <tr key={entry.id}>
                            <td style={{ whiteSpace: 'nowrap' }}>
                              <small>{entry.created_at}</small>
                            </td>
                            <td><strong>{entry.action}</strong></td>
                            <td style={{ whiteSpace: 'nowrap' }}>
                              {prevVal && nextVal
                                ? `${prevVal} → ${nextVal}`
                                : nextVal || 'Initial'}
                            </td>
                            <td>{entry.remarks || '—'}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}

              {/* Print-Only Official Signatory Block */}
              <div className="print-signatories">
                <div className="signatory-col">
                  <div>Prepared by:</div>
                  <div className="signature-line" />
                  <strong>Procurement Officer</strong>
                  <div>CHR-CAR Regional Office</div>
                </div>
                <div className="signatory-col">
                  <div>Reviewed by:</div>
                  <div className="signature-line" />
                  <strong>BAC Secretariat</strong>
                  <div>Bids and Awards Committee</div>
                </div>
                <div className="signatory-col">
                  <div>Approved by:</div>
                  <div className="signature-line" />
                  <strong>Regional Director</strong>
                  <div>CHR-CAR</div>
                </div>
              </div>
            </div>
          </div>
          )}
        </section>
      )}
    </article>
  );
}
