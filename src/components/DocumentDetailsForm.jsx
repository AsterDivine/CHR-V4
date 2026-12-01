import React, { useState, useEffect, useRef } from 'react';
import { loadDocumentDetails, saveDocumentDetails } from '../services/api.js';
import {
  MODE_OF_PAYMENT_OPTIONS,
  TAX_CLASSIFICATION_OPTIONS,
  createEmptyDocumentDetailsForm,
  hydrateDocumentDetailsForm,
  buildDocumentDetailsPayload,
  calculateSuggestedTaxBreakdown,
  getMissingDocumentFields,
  formatDecimalInput,
} from '../utils/documentDetails.js';
import { formatExportCurrency, getReferenceNumber } from '../utils/exportProcurement.js';

/**
 * DocumentDetailsForm Component
 * Renders the organized BURS & DV Document Information form inside the
 * Export Procurement page.
 *
 * RESPONSIBILITIES:
 * - Loads saved draft details from MySQL via `loadDocumentDetails(procurementId)`.
 * - Displays read-only master procurement information retrieved through the
 *   relational link with `procurements` (without duplicating master fields).
 * - Offers explicit one-click buttons to copy suggested payee (`awarded_bidder_name`)
 *   and payable amount (`awarded_amount`) while still requiring CHR Personnel
 *   confirmation before final export.
 * - Separates BURS, DV, Tax, Accounting, Payment/Receipt, and Signatory details
 *   into semantic HTML `<fieldset>` and `<legend>` sections.
 * - Allows saving incomplete drafts via `saveDocumentDetails(payload)` and
 *   clearly lists missing required fields prior to final official export.
 * - Never invents official accounting codes, tax figures, payment references,
 *   electronic signatures, or automatic approvals/certifications.
 *
 * PROTOTYPE LIMITATION:
 * Supports one draft BURS and one draft DV per procurement record.
 *
 * Used by: src/pages/chr/ExportProcurement.jsx
 * Connects to:
 *   - GET  /api/documents/get_document_details.php?procurement_id=X
 *   - POST /api/documents/save_document_details.php
 * Database tables affected: Reads/writes `procurement_document_details`,
 * reads `procurements` and `bids`, logs updates in `transaction_history`.
 */
export default function DocumentDetailsForm({
  procurement,
  selectedDocumentType = 'combined_burs_dv',
  onDraftSaved,
  onFormStateChange,
}) {
  const procurementId = procurement?.id ?? null;

  const [formState, setFormState] = useState(createEmptyDocumentDetailsForm);
  const [masterInfo, setMasterInfo] = useState(procurement || null);
  const [suggestions, setSuggestions] = useState({
    payee_name: null,
    payee_representative: null,
    payment_amount: null,
    particulars_hint: null,
  });
  const [hasSavedDraft, setHasSavedDraft] = useState(false);
  const [lastUpdatedAt, setLastUpdatedAt] = useState(null);

  const [loadingDraft, setLoadingDraft] = useState(false);
  const [loadError, setLoadError] = useState(null);
  const [savingDraft, setSavingDraft] = useState(false);
  const [saveSuccess, setSaveSuccess] = useState('');
  const [saveError, setSaveError] = useState('');
  const [fieldErrors, setFieldErrors] = useState({});
  const [taxFormulaNote, setTaxFormulaNote] = useState('');
  const [hasUnsavedChanges, setHasUnsavedChanges] = useState(false);

  // Monotonic request ID prevents out-of-order responses from overwriting a newer selection
  const latestLoadRef = useRef(0);

  /**
   * Fetches saved BURS/DV draft details and unconfirmed procurement suggestions
   * from the PHP backend for the currently selected procurement ID.
   */
  const fetchDraftDetails = async (targetId, fallbackProcurement) => {
    if (!targetId) return;

    const requestId = latestLoadRef.current + 1;
    latestLoadRef.current = requestId;

    setLoadingDraft(true);
    setLoadError(null);
    setSaveSuccess('');
    setSaveError('');
    setFieldErrors({});
    setTaxFormulaNote('');
    setHasUnsavedChanges(false);
    // Reset form immediately to avoid leaking values from a previously viewed procurement
    setFormState(createEmptyDocumentDetailsForm());
    setHasSavedDraft(false);
    setLastUpdatedAt(null);

    try {
      const response = await loadDocumentDetails(targetId);
      if (latestLoadRef.current !== requestId) {
        return;
      }

      const loadedMaster = response?.procurement || fallbackProcurement || null;
      setMasterInfo(loadedMaster);
      setSuggestions({
        payee_name:
          response?.suggestions?.payee_name ??
          loadedMaster?.awarded_bidder_name ??
          null,
        payee_representative:
          response?.suggestions?.payee_representative ??
          loadedMaster?.awarded_representative_name ??
          null,
        payment_amount:
          response?.suggestions?.payment_amount ??
          loadedMaster?.awarded_amount ??
          null,
        particulars_hint:
          response?.suggestions?.particulars_hint ??
          (loadedMaster?.title
            ? `To payment of ${loadedMaster.title} (${getReferenceNumber(loadedMaster)})`
            : null),
      });

      if (response?.document_details) {
        setFormState(hydrateDocumentDetailsForm(response.document_details));
        setHasSavedDraft(true);
        setLastUpdatedAt(response.document_details.updated_at || null);
      } else {
        setFormState(createEmptyDocumentDetailsForm());
        setHasSavedDraft(false);
        setLastUpdatedAt(null);
      }
    } catch (err) {
      if (latestLoadRef.current !== requestId) {
        return;
      }
      // Keep master info & suggestions available from the loaded procurement object even if draft table isn't migrated yet
      setMasterInfo(fallbackProcurement || null);
      setSuggestions({
        payee_name: fallbackProcurement?.awarded_bidder_name || null,
        payee_representative: fallbackProcurement?.awarded_representative_name || null,
        payment_amount: fallbackProcurement?.awarded_amount ?? null,
        particulars_hint: fallbackProcurement?.title
          ? `To payment of ${fallbackProcurement.title} (${getReferenceNumber(fallbackProcurement)})`
          : null,
      });
      setLoadError(err.message);
    } finally {
      if (latestLoadRef.current === requestId) {
        setLoadingDraft(false);
      }
    }
  };

  useEffect(() => {
    if (procurementId) {
      fetchDraftDetails(procurementId, procurement);
    } else {
      latestLoadRef.current += 1;
      setFormState(createEmptyDocumentDetailsForm());
      setMasterInfo(null);
      setHasSavedDraft(false);
      setLoadError(null);
      setSaveSuccess('');
      setSaveError('');
    }
  }, [procurementId]);

  // Synchronize live draft state with parent ExportProcurement for Document Export Preview and Draft Gating
  useEffect(() => {
    if (typeof onFormStateChange === 'function') {
      onFormStateChange({
        procurementId,
        formState,
        hasSavedDraft,
        hasUnsavedChanges,
        loadingDraft,
      });
    }
  }, [procurementId, formState, hasSavedDraft, hasUnsavedChanges, loadingDraft, onFormStateChange]);

  /**
   * Updates an individual form field and clears stale validation errors for that field.
   *
   * @param {string} field - Form field key.
   * @param {any} value    - New controlled input value.
   */
  const updateField = (field, value) => {
    setFormState((prev) => {
      const next = { ...prev, [field]: value };

      // Keep tax_classification aligned when user explicitly chooses "No Tax"
      if (field === 'tax_applicable' && value === 'no') {
        next.tax_classification = 'Not Applicable';
      } else if (
        field === 'tax_applicable' &&
        value === 'yes' &&
        prev.tax_classification === 'Not Applicable'
      ) {
        next.tax_classification = '';
      }

      // Clear confirmation flag if user modifies payee name or payment amount after confirming
      if (field === 'payee_name') {
        next.payee_confirmed = false;
      }
      if (field === 'utilization_amount' || field === 'gross_payment_amount') {
        next.amount_confirmed = false;
      }

      return next;
    });

    setHasUnsavedChanges(true);
    setSaveSuccess('');
    setSaveError('');
    if (fieldErrors[field]) {
      setFieldErrors((prev) => {
        const copy = { ...prev };
        delete copy[field];
        return copy;
      });
    }
  };

  /**
   * Copies the suggested awarded supplier from MySQL into Payee Name without
   * auto-confirming it (CHR Personnel must still verify and confirm).
   */
  const handleApplySuggestedPayee = () => {
    if (!suggestions.payee_name) return;
    setFormState((prev) => ({
      ...prev,
      payee_name: String(suggestions.payee_name),
      payee_confirmed: false,
    }));
    setHasUnsavedChanges(true);
    setSaveSuccess('');
  };

  /**
   * Copies the suggested awarded contract amount from MySQL into BURS Utilization
   * Amount and DV Gross Payment Amount without auto-confirming it.
   */
  const handleApplySuggestedAmount = () => {
    if (suggestions.payment_amount === null || suggestions.payment_amount === undefined) {
      return;
    }
    const formatted = formatDecimalInput(suggestions.payment_amount);
    setFormState((prev) => ({
      ...prev,
      utilization_amount: formatted,
      gross_payment_amount: formatted,
      amount_confirmed: false,
    }));
    setHasUnsavedChanges(true);
    setSaveSuccess('');
  };

  /**
   * Copies a starter Particulars sentence from the master procurement title.
   */
  const handleApplySuggestedParticulars = () => {
    if (!suggestions.particulars_hint) return;
    updateField('particulars', suggestions.particulars_hint);
  };

  /**
   * Copies the entered BURS Serial Number into the DV ORS/BURS Number field.
   */
  const handleCopyBursToDv = () => {
    if (!formState.burs_serial_no.trim()) return;
    updateField('ors_burs_number', formState.burs_serial_no.trim());
  };

  /**
   * Runs the deterministic tax formula from the CHR DV template ONLY when
   * explicitly clicked by CHR Personnel. User may still review/adjust each field.
   */
  const handleCalculateTemplateTax = () => {
    const classification =
      formState.tax_applicable === 'no'
        ? 'Not Applicable'
        : formState.tax_classification;
    const result = calculateSuggestedTaxBreakdown(
      formState.gross_payment_amount,
      classification
    );

    if (!result) {
      setTaxFormulaNote(
        'Enter a Gross Payment Amount greater than 0 and choose Tax Applicability / Classification first.'
      );
      return;
    }

    setFormState((prev) => ({
      ...prev,
      tax_classification: classification,
      tax_base_amount: result.tax_base_amount,
      vat_withheld_amount: result.vat_withheld_amount,
      ewt_withheld_amount: result.ewt_withheld_amount,
      total_withholding_amount: result.total_withholding_amount,
      net_amount_due: result.net_amount_due,
    }));
    setTaxFormulaNote(
      `${result.formulaSummary} Review and confirm these withholding values before saving.`
    );
    setHasUnsavedChanges(true);
    setSaveSuccess('');
  };

  /**
   * Persists the current BURS/DV draft (complete or incomplete) to MySQL via PHP.
   */
  const handleSaveDraft = async (e) => {
    e.preventDefault();
    if (!procurementId || savingDraft) return;

    setSavingDraft(true);
    setSaveSuccess('');
    setSaveError('');
    setFieldErrors({});

    try {
      const payload = buildDocumentDetailsPayload(formState, procurementId);
      const result = await saveDocumentDetails(payload);

      if (result?.document_details) {
        setFormState(hydrateDocumentDetailsForm(result.document_details));
        setHasSavedDraft(true);
        setLastUpdatedAt(result.document_details.updated_at || null);
      } else {
        setHasSavedDraft(true);
      }

      setHasUnsavedChanges(false);
      setSaveSuccess(result?.message || 'Document details draft saved successfully.');
      if (typeof onDraftSaved === 'function') {
        onDraftSaved(result?.document_details || null);
      }
    } catch (err) {
      setSaveError(err.message || 'Unable to save document details draft.');
      if (err?.data?.errors && typeof err.data.errors === 'object') {
        setFieldErrors(err.data.errors);
      }
    } finally {
      setSavingDraft(false);
    }
  };

  if (!procurementId) {
    return null;
  }

  const readiness = getMissingDocumentFields(formState);
  const displayMaster = masterInfo || procurement;
  const masterRefNo = getReferenceNumber(displayMaster);

  const renderFieldError = (key) =>
    fieldErrors[key] ? (
      <div className="doc-field-error" role="alert">
        {fieldErrors[key]}
      </div>
    ) : null;

  return (
    <section
      aria-labelledby="doc-details-section-heading"
      className="gov-card no-print"
      data-testid="document-details-section"
    >
      <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '10px' }}>
        <div>
          <h3 id="doc-details-section-heading">
            Document Information (BURS &amp; DV Draft) &mdash; {masterRefNo}
          </h3>
          <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '2px' }}>
            Enter and confirm BURS, DV, tax, accounting, payment, and signatory details linked to this procurement record.
          </p>
        </div>
        <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
          {hasSavedDraft ? (
            <span className="badge badge-published">
              {hasUnsavedChanges ? 'Draft Modified (Unsaved)' : 'Draft Saved in MySQL'}
            </span>
          ) : (
            <span className="badge badge-draft">No Saved Draft Yet</span>
          )}
          <span
            className={
              readiness.isCombinedComplete ? 'badge badge-selected' : 'badge badge-review'
            }
          >
            {readiness.isCombinedComplete
              ? 'BURS & DV Ready'
              : `Missing: ${readiness.bursMissing.length} BURS / ${readiness.dvMissing.length} DV`}
          </span>
        </div>
      </header>

      <div className="gov-card-body">
        {/* Prototype Limitation & Integrity Notice */}
        <div className="notice-box info" role="note" style={{ marginBottom: '16px' }}>
          <div>
            <strong>Prototype Scope &amp; Official Data Safeguard:</strong> This local demonstration
            supports <strong>one draft BURS and one draft DV per procurement record</strong>.
            Incomplete drafts may be saved at any time. Official accounting codes, tax figures,
            payment references, and signatory names are never auto-generated or invented; no
            electronic signatures or automatic certifications/approvals are created.
          </div>
        </div>

        {/* Loading Draft Indicator */}
        {loadingDraft && (
          <div className="notice-box info" role="status" aria-live="polite">
            <div>Loading saved BURS &amp; DV draft details from MySQL for {masterRefNo}...</div>
          </div>
        )}

        {/* Load / Migration Error Notice */}
        {loadError && (
          <div className="notice-box warning" role="alert">
            <div style={{ flex: 1 }}>
              <strong>Document Details Load Notice:</strong> {loadError}
              <div style={{ marginTop: '8px' }}>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={() => fetchDraftDetails(procurementId, procurement)}
                >
                  Retry Loading Draft
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Read-Only Master Procurement Context (No Duplication) */}
        <div className="doc-master-summary" aria-label="Linked Master Procurement Information">
          <div className="doc-master-summary-header">
            <strong>Linked Master Procurement Record (from MySQL <code>procurements</code>)</strong>
            {lastUpdatedAt && (
              <span style={{ fontSize: '12px', color: 'var(--color-text-subtle)' }}>
                Last draft saved: {lastUpdatedAt}
              </span>
            )}
          </div>
          <dl className="export-detail-grid" style={{ marginTop: '10px' }}>
            <div className="export-detail-item">
              <dt>Reference No.</dt>
              <dd><strong>{masterRefNo}</strong></dd>
            </div>
            <div className="export-detail-item">
              <dt>Project Title</dt>
              <dd>{displayMaster?.title || '—'}</dd>
            </div>
            <div className="export-detail-item">
              <dt>Budget Source</dt>
              <dd>{displayMaster?.budget_source || '—'}</dd>
            </div>
            <div className="export-detail-item">
              <dt>Approved Budget (ABC)</dt>
              <dd>{formatExportCurrency(displayMaster?.abc)}</dd>
            </div>
            <div className="export-detail-item">
              <dt>Suggested Payee (Awarded Supplier)</dt>
              <dd>{suggestions.payee_name || 'No awarded supplier yet'}</dd>
            </div>
            <div className="export-detail-item">
              <dt>Suggested Amount (Awarded Price)</dt>
              <dd>{formatExportCurrency(suggestions.payment_amount)}</dd>
            </div>
          </dl>

          {/* Explicit Suggestion Buttons (Require Manual Confirmation) */}
          <div className="doc-suggestion-bar">
            <span className="doc-suggestion-label">
              Optional suggestions from master record (must still be verified &amp; confirmed):
            </span>
            <div className="doc-suggestion-actions">
              <button
                type="button"
                className="btn btn-outline btn-sm"
                onClick={handleApplySuggestedPayee}
                disabled={!suggestions.payee_name}
              >
                Use Suggested Payee
              </button>
              <button
                type="button"
                className="btn btn-outline btn-sm"
                onClick={handleApplySuggestedAmount}
                disabled={
                  suggestions.payment_amount === null ||
                  suggestions.payment_amount === undefined
                }
              >
                Use Suggested Awarded Amount
              </button>
              <button
                type="button"
                className="btn btn-outline btn-sm"
                onClick={handleApplySuggestedParticulars}
                disabled={!suggestions.particulars_hint}
              >
                Use Suggested Particulars
              </button>
            </div>
          </div>
        </div>

        {/* Save Feedback Banners */}
        {saveSuccess && (
          <div
            role="status"
            aria-live="polite"
            className="notice-box"
            style={{
              borderLeftColor: 'var(--color-success)',
              backgroundColor: 'var(--color-success-bg)',
              color: 'var(--color-success)',
              fontWeight: 600,
            }}
          >
            <div>{saveSuccess}</div>
          </div>
        )}

        {saveError && (
          <div role="alert" className="notice-box warning">
            <div>
              <strong>Save Failed:</strong> {saveError}
            </div>
          </div>
        )}

        {/* Main Semantic Document Details Form */}
        <form onSubmit={handleSaveDraft} noValidate className="doc-details-form">
          {/* ================================================================= */}
          {/* SECTION 1: BURS INFORMATION                                       */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              A. BURS Information (Budget Utilization Request and Status)
            </legend>
            <p className="doc-fieldset-help">
              Leading zeroes in serial numbers, fund cluster, responsibility center, MFO/PAP, and UACS object codes are preserved as text.
            </p>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-burs-serial-no" className="form-label">
                  BURS Serial Number
                </label>
                <input
                  id="doc-burs-serial-no"
                  type="text"
                  className="form-input"
                  placeholder="e.g., 01-2026-0001"
                  maxLength={60}
                  value={formState.burs_serial_no}
                  onChange={(e) => updateField('burs_serial_no', e.target.value)}
                />
                {renderFieldError('burs_serial_no')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-burs-date" className="form-label">
                  BURS Date
                </label>
                <input
                  id="doc-burs-date"
                  type="date"
                  className="form-input"
                  value={formState.burs_date}
                  onChange={(e) => updateField('burs_date', e.target.value)}
                />
                {renderFieldError('burs_date')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-fund-cluster" className="form-label">
                  Fund Cluster
                </label>
                <input
                  id="doc-fund-cluster"
                  type="text"
                  className="form-input"
                  placeholder="e.g., 01 - Regular Agency Fund"
                  maxLength={60}
                  value={formState.fund_cluster}
                  onChange={(e) => updateField('fund_cluster', e.target.value)}
                />
                {renderFieldError('fund_cluster')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-payee-name" className="form-label">
                  Payee Name
                </label>
                <input
                  id="doc-payee-name"
                  type="text"
                  className="form-input"
                  placeholder="Confirmed payee or supplier name"
                  maxLength={180}
                  value={formState.payee_name}
                  onChange={(e) => updateField('payee_name', e.target.value)}
                />
                {renderFieldError('payee_name')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-payee-office" className="form-label">
                  Payee Office
                </label>
                <input
                  id="doc-payee-office"
                  type="text"
                  className="form-input"
                  placeholder="Payee office or branch"
                  maxLength={180}
                  value={formState.payee_office}
                  onChange={(e) => updateField('payee_office', e.target.value)}
                />
                {renderFieldError('payee_office')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-payee-address" className="form-label">
                  Payee Address
                </label>
                <input
                  id="doc-payee-address"
                  type="text"
                  className="form-input"
                  placeholder="Complete business or mailing address"
                  maxLength={255}
                  value={formState.payee_address}
                  onChange={(e) => updateField('payee_address', e.target.value)}
                />
                {renderFieldError('payee_address')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-responsibility-center" className="form-label">
                  Responsibility Center
                </label>
                <input
                  id="doc-responsibility-center"
                  type="text"
                  className="form-input"
                  placeholder="Official responsibility center code"
                  maxLength={120}
                  value={formState.responsibility_center}
                  onChange={(e) => updateField('responsibility_center', e.target.value)}
                />
                {renderFieldError('responsibility_center')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-mfo-pap" className="form-label">
                  MFO / PAP
                </label>
                <input
                  id="doc-mfo-pap"
                  type="text"
                  className="form-input"
                  placeholder="Official MFO/PAP code"
                  maxLength={120}
                  value={formState.mfo_pap}
                  onChange={(e) => updateField('mfo_pap', e.target.value)}
                />
                {renderFieldError('mfo_pap')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-uacs-object-code" className="form-label">
                  UACS Object Code
                </label>
                <input
                  id="doc-uacs-object-code"
                  type="text"
                  className="form-input"
                  placeholder="e.g., 5020301000"
                  maxLength={80}
                  value={formState.uacs_object_code}
                  onChange={(e) => updateField('uacs_object_code', e.target.value)}
                />
                {renderFieldError('uacs_object_code')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-utilization-amount" className="form-label">
                  Utilization Amount (PHP)
                </label>
                <input
                  id="doc-utilization-amount"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.utilization_amount}
                  onChange={(e) => updateField('utilization_amount', e.target.value)}
                />
                {renderFieldError('utilization_amount')}
              </div>
            </div>

            <div className="form-group" style={{ marginTop: '12px' }}>
              <label htmlFor="doc-particulars" className="form-label">
                Particulars
              </label>
              <textarea
                id="doc-particulars"
                className="form-input"
                rows={3}
                placeholder="To payment of ..."
                value={formState.particulars}
                onChange={(e) => updateField('particulars', e.target.value)}
              />
              {renderFieldError('particulars')}
            </div>

            <div className="doc-confirmation-row">
              <label className="doc-checkbox-label" htmlFor="doc-payee-confirmed">
                <input
                  id="doc-payee-confirmed"
                  type="checkbox"
                  checked={formState.payee_confirmed}
                  onChange={(e) => updateField('payee_confirmed', e.target.checked)}
                />
                <span>
                  I confirm that the Payee Name, Office, and Address above match the actual payee for this voucher.
                </span>
              </label>

              <label className="doc-checkbox-label" htmlFor="doc-amount-confirmed">
                <input
                  id="doc-amount-confirmed"
                  type="checkbox"
                  checked={formState.amount_confirmed}
                  onChange={(e) => updateField('amount_confirmed', e.target.checked)}
                />
                <span>
                  I confirm that the Utilization Amount and Gross Payment Amount reflect the verified payable amount.
                </span>
              </label>
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* SECTION 2: DV CORE INFORMATION                                    */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              B. DV Information (Disbursement Voucher)
            </legend>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-dv-number" className="form-label">
                  DV Number
                </label>
                <input
                  id="doc-dv-number"
                  type="text"
                  className="form-input"
                  placeholder="e.g., 101-26-11-508"
                  maxLength={60}
                  value={formState.dv_number}
                  onChange={(e) => updateField('dv_number', e.target.value)}
                />
                {renderFieldError('dv_number')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-date" className="form-label">
                  DV Date
                </label>
                <input
                  id="doc-dv-date"
                  type="date"
                  className="form-input"
                  value={formState.dv_date}
                  onChange={(e) => updateField('dv_date', e.target.value)}
                />
                {renderFieldError('dv_date')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-mode-of-payment" className="form-label">
                  Mode of Payment
                </label>
                <select
                  id="doc-mode-of-payment"
                  className="form-select"
                  value={formState.mode_of_payment}
                  onChange={(e) => updateField('mode_of_payment', e.target.value)}
                >
                  <option value="">-- Select Mode of Payment --</option>
                  {MODE_OF_PAYMENT_OPTIONS.map((mode) => (
                    <option key={mode} value={mode}>
                      {mode}
                    </option>
                  ))}
                </select>
                {renderFieldError('mode_of_payment')}
              </div>

              {formState.mode_of_payment === 'Others' && (
                <div className="form-group">
                  <label htmlFor="doc-mode-other" className="form-label">
                    Specify Other Mode of Payment
                  </label>
                  <input
                    id="doc-mode-other"
                    type="text"
                    className="form-input"
                    placeholder="Specify payment mode"
                    maxLength={120}
                    value={formState.mode_of_payment_other}
                    onChange={(e) => updateField('mode_of_payment_other', e.target.value)}
                  />
                  {renderFieldError('mode_of_payment_other')}
                </div>
              )}

              <div className="form-group">
                <label htmlFor="doc-tin-employee-no" className="form-label">
                  TIN / Employee Number
                </label>
                <input
                  id="doc-tin-employee-no"
                  type="text"
                  className="form-input"
                  placeholder="e.g., 000-123-456-000"
                  maxLength={60}
                  value={formState.tin_or_employee_no}
                  onChange={(e) => updateField('tin_or_employee_no', e.target.value)}
                />
                {renderFieldError('tin_or_employee_no')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-ors-burs-number" className="form-label">
                  ORS / BURS Number
                </label>
                <div style={{ display: 'flex', gap: '6px' }}>
                  <input
                    id="doc-ors-burs-number"
                    type="text"
                    className="form-input"
                    style={{ flex: 1, minWidth: 0 }}
                    placeholder="Referenced ORS/BURS No."
                    maxLength={60}
                    value={formState.ors_burs_number}
                    onChange={(e) => updateField('ors_burs_number', e.target.value)}
                  />
                  <button
                    type="button"
                    className="btn btn-outline btn-sm"
                    style={{ whiteSpace: 'nowrap', flexShrink: 0 }}
                    onClick={handleCopyBursToDv}
                    disabled={!formState.burs_serial_no.trim()}
                    title="Copy BURS Serial Number entered in Section A"
                  >
                    Copy BURS
                  </button>
                </div>
                {renderFieldError('ors_burs_number')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-gross-payment-amount" className="form-label">
                  Gross Payment Amount (PHP)
                </label>
                <input
                  id="doc-gross-payment-amount"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.gross_payment_amount}
                  onChange={(e) => updateField('gross_payment_amount', e.target.value)}
                />
                {renderFieldError('gross_payment_amount')}
              </div>
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* SECTION 3: TAX APPLICABILITY & CONFIRMED WITHHOLDING              */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              C. Tax Computation &amp; Confirmed Withholding
            </legend>
            <p className="doc-fieldset-help">
              Per the official CHR DV template: not all payments require tax deductions.
              Non-VAT uses Tax Base = Gross (3% Percentage Tax + 2% EWT); VAT uses Tax Base = Gross &divide; 1.12 (5% VAT + 2% EWT).
              Values are never auto-invented—use the optional deterministic calculator below or enter confirmed accounting figures manually.
            </p>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-tax-applicable" className="form-label">
                  Tax Applicability
                </label>
                <select
                  id="doc-tax-applicable"
                  className="form-select"
                  value={formState.tax_applicable}
                  onChange={(e) => updateField('tax_applicable', e.target.value)}
                >
                  <option value="">-- Select Tax Applicability --</option>
                  <option value="yes">Yes — Tax Withholding Applies</option>
                  <option value="no">No — Not Subject to Tax Withholding</option>
                </select>
                {renderFieldError('tax_applicable')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-tax-classification" className="form-label">
                  Tax Classification
                </label>
                <select
                  id="doc-tax-classification"
                  className="form-select"
                  value={formState.tax_classification}
                  onChange={(e) => updateField('tax_classification', e.target.value)}
                  disabled={formState.tax_applicable === 'no'}
                >
                  <option value="">-- Select Classification --</option>
                  {TAX_CLASSIFICATION_OPTIONS.map((cls) => (
                    <option key={cls} value={cls}>
                      {cls}
                    </option>
                  ))}
                </select>
                {renderFieldError('tax_classification')}
              </div>

              <div className="form-group" style={{ display: 'flex', alignItems: 'flex-end' }}>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={handleCalculateTemplateTax}
                  disabled={
                    !formState.gross_payment_amount ||
                    (!formState.tax_classification && formState.tax_applicable !== 'no')
                  }
                >
                  Calculate Suggested Tax (Template Formula)
                </button>
              </div>
            </div>

            {taxFormulaNote && (
              <div className="doc-formula-note" role="status">
                {taxFormulaNote}
              </div>
            )}

            <div className="doc-form-grid" style={{ marginTop: '12px' }}>
              <div className="form-group">
                <label htmlFor="doc-tax-base" className="form-label">
                  Confirmed Tax Base (PHP)
                </label>
                <input
                  id="doc-tax-base"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.tax_base_amount}
                  onChange={(e) => updateField('tax_base_amount', e.target.value)}
                />
                {renderFieldError('tax_base_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-vat-withheld" className="form-label">
                  Confirmed VAT / Percentage Withheld (PHP)
                </label>
                <input
                  id="doc-vat-withheld"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.vat_withheld_amount}
                  onChange={(e) => updateField('vat_withheld_amount', e.target.value)}
                />
                {renderFieldError('vat_withheld_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-ewt-withheld" className="form-label">
                  Confirmed EWT Withheld (PHP)
                </label>
                <input
                  id="doc-ewt-withheld"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.ewt_withheld_amount}
                  onChange={(e) => updateField('ewt_withheld_amount', e.target.value)}
                />
                {renderFieldError('ewt_withheld_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-total-withholding" className="form-label">
                  Confirmed Total Withholding (PHP)
                </label>
                <input
                  id="doc-total-withholding"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.total_withholding_amount}
                  onChange={(e) => updateField('total_withholding_amount', e.target.value)}
                />
                {renderFieldError('total_withholding_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-net-amount-due" className="form-label">
                  Net Amount Due (PHP)
                </label>
                <input
                  id="doc-net-amount-due"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.net_amount_due}
                  onChange={(e) => updateField('net_amount_due', e.target.value)}
                />
                {renderFieldError('net_amount_due')}
              </div>
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* SECTION 4: ACCOUNTING ENTRY INFORMATION (DV SECTION B)            */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              D. Accounting Entry Information (DV Section B)
            </legend>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-acct-title" className="form-label">
                  Account Title (Debit Line)
                </label>
                <input
                  id="doc-acct-title"
                  type="text"
                  className="form-input"
                  placeholder="Official NGAS / UACS account title"
                  maxLength={180}
                  value={formState.accounting_account_title}
                  onChange={(e) => updateField('accounting_account_title', e.target.value)}
                />
                {renderFieldError('accounting_account_title')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-acct-uacs" className="form-label">
                  Accounting UACS Code
                </label>
                <input
                  id="doc-acct-uacs"
                  type="text"
                  className="form-input"
                  placeholder="Official UACS code"
                  maxLength={80}
                  value={formState.accounting_uacs_code}
                  onChange={(e) => updateField('accounting_uacs_code', e.target.value)}
                />
                {renderFieldError('accounting_uacs_code')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-acct-debit" className="form-label">
                  Debit Amount (PHP)
                </label>
                <input
                  id="doc-acct-debit"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.accounting_debit_amount}
                  onChange={(e) => updateField('accounting_debit_amount', e.target.value)}
                />
                {renderFieldError('accounting_debit_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-acct-bir" className="form-label">
                  Due to BIR &mdash; Credit (PHP)
                </label>
                <input
                  id="doc-acct-bir"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.accounting_due_to_bir_amount}
                  onChange={(e) => updateField('accounting_due_to_bir_amount', e.target.value)}
                />
                {renderFieldError('accounting_due_to_bir_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-acct-cash" className="form-label">
                  Cash in Bank &mdash; Credit (PHP)
                </label>
                <input
                  id="doc-acct-cash"
                  type="number"
                  step="0.01"
                  min="0"
                  className="form-input"
                  placeholder="0.00"
                  value={formState.accounting_cash_in_bank_amount}
                  onChange={(e) => updateField('accounting_cash_in_bank_amount', e.target.value)}
                />
                {renderFieldError('accounting_cash_in_bank_amount')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-jev-number" className="form-label">
                  JEV Number
                </label>
                <input
                  id="doc-jev-number"
                  type="text"
                  className="form-input"
                  placeholder="Journal Entry Voucher No."
                  maxLength={60}
                  value={formState.jev_number}
                  onChange={(e) => updateField('jev_number', e.target.value)}
                />
                {renderFieldError('jev_number')}
              </div>
            </div>

            <div className="form-group" style={{ marginTop: '12px' }}>
              <label htmlFor="doc-acct-notes" className="form-label">
                Accounting Entry Notes / Additional Lines (Optional)
              </label>
              <textarea
                id="doc-acct-notes"
                className="form-input"
                rows={2}
                placeholder="Additional accounting entry remarks or supporting breakdown"
                value={formState.accounting_notes}
                onChange={(e) => updateField('accounting_notes', e.target.value)}
              />
              {renderFieldError('accounting_notes')}
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* SECTION 5: PAYMENT & RECEIPT INFORMATION (DV SECTION E)           */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              E. Payment &amp; Receipt Information (DV Section E)
            </legend>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-check-ada-no" className="form-label">
                  Check / ADA Reference Number
                </label>
                <input
                  id="doc-check-ada-no"
                  type="text"
                  className="form-input"
                  placeholder="Check or ADA reference no."
                  maxLength={100}
                  value={formState.check_ada_reference_no}
                  onChange={(e) => updateField('check_ada_reference_no', e.target.value)}
                />
                {renderFieldError('check_ada_reference_no')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-payment-date" className="form-label">
                  Payment Date
                </label>
                <input
                  id="doc-payment-date"
                  type="date"
                  className="form-input"
                  value={formState.payment_date}
                  onChange={(e) => updateField('payment_date', e.target.value)}
                />
                {renderFieldError('payment_date')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-bank-account" className="form-label">
                  Bank Name &amp; Account Number
                </label>
                <input
                  id="doc-bank-account"
                  type="text"
                  className="form-input"
                  placeholder="Bank name and account number"
                  maxLength={180}
                  value={formState.bank_name_account_no}
                  onChange={(e) => updateField('bank_name_account_no', e.target.value)}
                />
                {renderFieldError('bank_name_account_no')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-receipt-reference" className="form-label">
                  Receipt Reference (OR No. / Supporting Docs)
                </label>
                <input
                  id="doc-receipt-reference"
                  type="text"
                  className="form-input"
                  placeholder="Official Receipt No. & Date / Other Documents"
                  maxLength={180}
                  value={formState.receipt_reference}
                  onChange={(e) => updateField('receipt_reference', e.target.value)}
                />
                {renderFieldError('receipt_reference')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-receipt-date" className="form-label">
                  Receipt Date
                </label>
                <input
                  id="doc-receipt-date"
                  type="date"
                  className="form-input"
                  value={formState.receipt_date}
                  onChange={(e) => updateField('receipt_date', e.target.value)}
                />
                {renderFieldError('receipt_date')}
              </div>

              <div className="form-group">
                <label htmlFor="doc-receipt-printed-name" className="form-label">
                  Recipient Printed Name
                </label>
                <input
                  id="doc-receipt-printed-name"
                  type="text"
                  className="form-input"
                  placeholder="Printed name of authorized recipient"
                  maxLength={180}
                  value={formState.receipt_printed_name}
                  onChange={(e) => updateField('receipt_printed_name', e.target.value)}
                />
                {renderFieldError('receipt_printed_name')}
              </div>
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* SECTION 6: AUTHORIZED SIGNATORY INFORMATION (CONFIRMED SEPARATELY) */}
          {/* ================================================================= */}
          <fieldset className="doc-fieldset">
            <legend className="doc-legend">
              F. Authorized Signatory Information (Confirmed Separately)
            </legend>
            <p className="doc-fieldset-help">
              Enter printed names and official designations only. This system{' '}
              <strong>never creates electronic signatures</strong> and{' '}
              <strong>never automatically certifies or approves</strong> BURS or DV documents.
              Physical signatures remain required on the printed forms.
            </p>

            <div className="doc-form-grid">
              <div className="form-group">
                <label htmlFor="doc-burs-a-name" className="form-label">
                  BURS Box A &mdash; Printed Name (Requesting Office)
                </label>
                <input
                  id="doc-burs-a-name"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.burs_cert_a_name}
                  onChange={(e) => updateField('burs_cert_a_name', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-burs-a-pos" className="form-label">
                  BURS Box A &mdash; Official Position
                </label>
                <input
                  id="doc-burs-a-pos"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.burs_cert_a_position}
                  onChange={(e) => updateField('burs_cert_a_position', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-burs-b-name" className="form-label">
                  BURS Box B &mdash; Printed Name (Budget Unit)
                </label>
                <input
                  id="doc-burs-b-name"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.burs_cert_b_name}
                  onChange={(e) => updateField('burs_cert_b_name', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-burs-b-pos" className="form-label">
                  BURS Box B &mdash; Official Position
                </label>
                <input
                  id="doc-burs-b-pos"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.burs_cert_b_position}
                  onChange={(e) => updateField('burs_cert_b_position', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-sup-name" className="form-label">
                  DV Box A &mdash; Immediate Supervisor Printed Name
                </label>
                <input
                  id="doc-dv-sup-name"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_supervisor_name}
                  onChange={(e) => updateField('dv_supervisor_name', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-sup-pos" className="form-label">
                  DV Box A &mdash; Supervisor Designation
                </label>
                <input
                  id="doc-dv-sup-pos"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_supervisor_position}
                  onChange={(e) => updateField('dv_supervisor_position', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-acct-name" className="form-label">
                  DV Box C &mdash; Accounting Unit Printed Name
                </label>
                <input
                  id="doc-dv-acct-name"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_accounting_cert_name}
                  onChange={(e) => updateField('dv_accounting_cert_name', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-acct-pos" className="form-label">
                  DV Box C &mdash; Accounting Unit Position
                </label>
                <input
                  id="doc-dv-acct-pos"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_accounting_cert_position}
                  onChange={(e) => updateField('dv_accounting_cert_position', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-approver-name" className="form-label">
                  DV Box D &mdash; Approving Officer Printed Name
                </label>
                <input
                  id="doc-dv-approver-name"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_approver_name}
                  onChange={(e) => updateField('dv_approver_name', e.target.value)}
                />
              </div>

              <div className="form-group">
                <label htmlFor="doc-dv-approver-pos" className="form-label">
                  DV Box D &mdash; Approving Officer Position
                </label>
                <input
                  id="doc-dv-approver-pos"
                  type="text"
                  className="form-input"
                  maxLength={150}
                  value={formState.dv_approver_position}
                  onChange={(e) => updateField('dv_approver_position', e.target.value)}
                />
              </div>
            </div>

            <div className="doc-confirmation-row">
              <label className="doc-checkbox-label" htmlFor="doc-signatories-confirmed">
                <input
                  id="doc-signatories-confirmed"
                  type="checkbox"
                  checked={formState.signatories_confirmed}
                  onChange={(e) => updateField('signatories_confirmed', e.target.checked)}
                />
                <span>
                  I confirm that the authorized signatory printed names and positions above have been reviewed separately (no electronic signatures or automatic approvals will be applied).
                </span>
              </label>
            </div>
          </fieldset>

          {/* ================================================================= */}
          {/* MISSING REQUIRED FIELDS CHECKLIST BEFORE FINAL EXPORT             */}
          {/* ================================================================= */}
          <aside
            className="doc-readiness-panel"
            aria-label="Missing Required Fields Checklist"
            data-testid="doc-readiness-panel"
          >
            <div className="doc-readiness-header">
              <strong>
                Final Document Export Readiness Checklist
                {selectedDocumentType !== 'procurement_summary' && ' (Active Selection)'}
              </strong>
              <span style={{ fontSize: '12px', color: 'var(--color-text-muted)' }}>
                Incomplete drafts can be saved now; all required fields below must be completed prior to final BURS/DV export.
              </span>
            </div>

            <div className="doc-readiness-grid">
              <div className="doc-readiness-col">
                <div className="doc-readiness-title">
                  BURS Required Fields{' '}
                  <span
                    className={
                      readiness.bursMissing.length === 0
                        ? 'badge badge-published'
                        : 'badge badge-draft'
                    }
                  >
                    {readiness.bursMissing.length === 0
                      ? 'Complete'
                      : `${readiness.bursMissing.length} Missing`}
                  </span>
                </div>
                {readiness.bursMissing.length === 0 ? (
                  <p className="doc-readiness-ok">All required BURS fields are filled.</p>
                ) : (
                  <ul className="doc-missing-list">
                    {readiness.bursMissing.map((item) => (
                      <li key={`burs-${item}`}>{item}</li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="doc-readiness-col">
                <div className="doc-readiness-title">
                  DV Required Fields{' '}
                  <span
                    className={
                      readiness.dvMissing.length === 0
                        ? 'badge badge-published'
                        : 'badge badge-draft'
                    }
                  >
                    {readiness.dvMissing.length === 0
                      ? 'Complete'
                      : `${readiness.dvMissing.length} Missing`}
                  </span>
                </div>
                {readiness.dvMissing.length === 0 ? (
                  <p className="doc-readiness-ok">All required DV fields are filled.</p>
                ) : (
                  <ul className="doc-missing-list">
                    {readiness.dvMissing.map((item) => (
                      <li key={`dv-${item}`}>{item}</li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="doc-readiness-col">
                <div className="doc-readiness-title">
                  Separate Confirmations{' '}
                  <span
                    className={
                      readiness.confirmationMissing.length === 0
                        ? 'badge badge-published'
                        : 'badge badge-draft'
                    }
                  >
                    {readiness.confirmationMissing.length === 0
                      ? 'Confirmed'
                      : `${readiness.confirmationMissing.length} Pending`}
                  </span>
                </div>
                {readiness.confirmationMissing.length === 0 ? (
                  <p className="doc-readiness-ok">
                    Payee, amounts, and signatory names confirmed.
                  </p>
                ) : (
                  <ul className="doc-missing-list">
                    {readiness.confirmationMissing.map((item) => (
                      <li key={`conf-${item}`}>{item}</li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
          </aside>

          {/* Form Footer Actions */}
          <div className="doc-form-actions">
            <button
              type="submit"
              className="btn btn-primary"
              disabled={savingDraft || loadingDraft}
            >
              {savingDraft ? 'Saving Draft to MySQL...' : 'Save Document Draft'}
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => fetchDraftDetails(procurementId, procurement)}
              disabled={loadingDraft || savingDraft}
            >
              Reload Saved Draft
            </button>
          </div>
        </form>
      </div>
    </section>
  );
}
