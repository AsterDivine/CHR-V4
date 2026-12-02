import React, { useState, useEffect, useCallback, useRef } from 'react';
import { validateProcurement } from '../services/api.js';
import {
  VALIDATION_FILTERS,
  mapDocumentTypeToValidationContext,
  normalizeValidationReport,
  groupFindingsByClassification,
  filterValidationFindings,
  getValidationStatusMeta,
  getValidationContextLabel,
} from '../utils/procurementValidation.js';

/**
 * Renders an individual structured Automated Procurement Validation finding
 * using semantic HTML (<article>, <header>, <dl>, <dt>, <dd>, <p>).
 * Displays Warning Code, Severity, Classification, Affected Field(s),
 * Recorded MySQL Value, Explanation, and Recommended Manual Action.
 *
 * @param {{ finding: object }} props
 */
function ValidationFindingCard({ finding }) {
  const isError = finding.classification === 'definite_error';
  const affectedFields =
    Array.isArray(finding.affected_fields) && finding.affected_fields.length > 0
      ? finding.affected_fields
      : [finding.affected_field];

  return (
    <article
      className={`validation-finding-item ${isError ? 'is-error' : 'is-review'}`}
      data-testid={`validation-finding-${finding.warning_code}`}
    >
      <header className="validation-finding-header">
        <div className="validation-finding-badges">
          <span className={isError ? 'badge badge-validation-error' : 'badge badge-review'}>
            {isError ? 'Definite Validation Error' : 'Manual Review Recommended'}
          </span>
          <span className="validation-severity-tag">
            Severity: <strong>{isError ? 'ERROR' : 'WARNING'}</strong>
          </span>
          <code className="validation-code-tag">{finding.warning_code}</code>
        </div>
        <span className="validation-category-label">{finding.rule_category}</span>
      </header>

      <dl className="validation-finding-grid">
        <div className="validation-finding-meta">
          <dt>{affectedFields.length > 1 ? 'Affected Fields' : 'Affected Field'}</dt>
          <dd className="validation-affected-fields">
            {affectedFields.map((fieldName) => (
              <code key={fieldName}>{fieldName}</code>
            ))}
          </dd>
        </div>
        <div className="validation-finding-meta">
          <dt>Recorded Value (MySQL)</dt>
          <dd>
            <strong>{finding.recorded_value}</strong>
          </dd>
        </div>
      </dl>

      <p className="validation-finding-explanation">
        <strong>Explanation:</strong> {finding.explanation}
      </p>

      <p className="validation-finding-action">
        <strong>Recommended Manual Action:</strong> {finding.recommended_manual_action}
      </p>
    </article>
  );
}

/**
 * ProcurementValidation Component
 * Reusable, semantic-HTML component that runs deterministic, rule-based
 * server-side validation against live MySQL records via:
 *   GET /api/procurements/validate_procurement.php
 *
 * GOVERNANCE & SCOPE:
 * - Works completely offline with plain PHP + MySQLi (no Gemini or internet needed).
 * - Explicitly labeled as deterministic rule-based Automated Validation,
 *   never as Artificial Intelligence.
 * - Distinguishes definite mathematical/validation errors from possible
 *   discrepancies requiring manual CHR review.
 * - Strictly read-only: never modifies records, auto-approves procurements,
 *   or authorizes disbursements.
 *
 * Connected to:
 * - src/pages/chr/ProcurementDetails.jsx
 * - src/pages/chr/ExportProcurement.jsx
 * - src/services/api.js (`validateProcurement`)
 *
 * @param {{
 *   procurementId: number|string,
 *   documentContext?: string,
 *   refreshKey?: number,
 *   headingId?: string,
 *   sectionTitle?: string,
 * }} props
 */
export default function ProcurementValidation({
  procurementId,
  documentContext = 'general',
  refreshKey = 0,
  headingId = 'procurement-validation-heading',
  sectionTitle = 'Automated Procurement Validation',
}) {
  const normalizedContext = mapDocumentTypeToValidationContext(documentContext);
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [errorMessage, setErrorMessage] = useState('');
  const [activeFilter, setActiveFilter] = useState('all');

  // Monotonic counter prevents out-of-order responses when switching procurements quickly
  const latestRequestRef = useRef(0);

  /**
   * Fetches deterministic server-side validation results from the PHP backend
   * for the currently selected procurement ID and document context.
   */
  const runValidation = useCallback(async () => {
    if (!procurementId) {
      setReport(null);
      setErrorMessage('');
      return;
    }

    const requestId = latestRequestRef.current + 1;
    latestRequestRef.current = requestId;

    setLoading(true);
    setErrorMessage('');

    try {
      const rawData = await validateProcurement(procurementId, normalizedContext);
      if (latestRequestRef.current !== requestId) {
        return;
      }
      const normalized = normalizeValidationReport(rawData);
      if (!normalized) {
        throw new Error('The validation endpoint returned an empty payload.');
      }
      setReport(normalized);
    } catch (err) {
      if (latestRequestRef.current !== requestId) {
        return;
      }
      setReport(null);
      setErrorMessage(err.message || 'Unable to run automated procurement validation.');
    } finally {
      if (latestRequestRef.current === requestId) {
        setLoading(false);
      }
    }
  }, [procurementId, normalizedContext]);

  useEffect(() => {
    setActiveFilter('all');
    runValidation();
  }, [runValidation, refreshKey]);

  if (!procurementId) {
    return null;
  }

  const statusMeta = getValidationStatusMeta(report?.validation_status);
  const filteredFindings = filterValidationFindings(report?.findings || [], activeFilter);
  const { definiteErrors, humanReviewItems } = groupFindingsByClassification(filteredFindings);

  return (
    <section
      aria-labelledby={headingId}
      className="gov-card no-print"
      style={{ marginBottom: '24px' }}
      data-testid="procurement-validation-panel"
    >
      <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '12px' }}>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
            <h3 id={headingId} style={{ margin: 0 }}>
              {sectionTitle}
            </h3>
            <span className="badge badge-draft" title="Programmed deterministic rule checks">
              Deterministic Rules &bull; Offline &bull; Not AI
            </span>
            {report && !loading && (
              <span className={statusMeta.badgeClass} data-testid="validation-status-badge">
                {statusMeta.label}
              </span>
            )}
          </div>
          <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '4px' }}>
            Scope: <strong>{getValidationContextLabel(normalizedContext)}</strong> &bull; Evaluates
            live MySQL records using programmed validation rules without Gemini or internet access.
          </p>
        </div>

        <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            onClick={runValidation}
            disabled={loading}
          >
            {loading ? 'Validating...' : 'Re-run Validation'}
          </button>
        </div>
      </header>

      <div className="gov-card-body">
        {/* Explicit Non-AI / Manual Governance Notice */}
        <div className="notice-box info" role="note" style={{ marginBottom: '16px' }}>
          <div>
            <strong>Rule-Based Procurement Validation (Not Artificial Intelligence):</strong> Findings
            below are generated by deterministic PHP/MySQL rules and work fully offline. Definite
            mathematical or data errors are separated from potential discrepancies that require
            manual CHR review. This module never alters records or auto-approves payments.
          </div>
        </div>

        {/* Loading State */}
        {loading && (
          <div
            role="status"
            aria-live="polite"
            style={{ padding: '24px', textAlign: 'center', color: 'var(--color-text-muted)' }}
          >
            <div className="spinner" style={{ margin: '0 auto 10px' }} />
            Running deterministic validation rules against live MySQL records...
          </div>
        )}

        {/* Backend Error State */}
        {!loading && errorMessage && (
          <div className="notice-box warning" role="alert" style={{ marginBottom: 0 }}>
            <div style={{ flex: 1 }}>
              <strong>Automated Validation Unavailable:</strong> {errorMessage}
              <div style={{ marginTop: '8px' }}>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={runValidation}
                >
                  Retry Automated Validation
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Validation Results */}
        {!loading && !errorMessage && report && (
          <div>
            {/* Summary Metrics Grid */}
            <div className="validation-summary-grid" data-testid="validation-summary-grid">
              <div className="validation-metric-card">
                <span className="validation-metric-label">Validation Status</span>
                <strong className="validation-metric-value">{statusMeta.label}</strong>
                <span className="validation-metric-sub">{statusMeta.description}</span>
              </div>

              <div className="validation-metric-card is-error">
                <span className="validation-metric-label">Definite Validation Errors</span>
                <strong className="validation-metric-value">
                  {report.summary.definite_error_count}
                </strong>
                <span className="validation-metric-sub">
                  Mathematical or required-field errors to fix manually
                </span>
              </div>

              <div className="validation-metric-card is-review">
                <span className="validation-metric-label">Needs Manual Review</span>
                <strong className="validation-metric-value">
                  {report.summary.human_review_count}
                </strong>
                <span className="validation-metric-sub">
                  Possible discrepancies or pending document items
                </span>
              </div>

              <div className="validation-metric-card">
                <span className="validation-metric-label">MySQL Records Checked</span>
                <strong className="validation-metric-value">
                  {report.summary.bids_evaluated} Bids &bull;{' '}
                  {report.summary.history_entries_evaluated} Logs
                </strong>
                <span className="validation-metric-sub">
                  BURS/DV Draft:{' '}
                  {report.summary.has_document_details ? 'Saved in MySQL' : 'Not yet saved'}
                </span>
              </div>
            </div>

            {/* Financial Concept Clarification Note */}
            <div className="doc-formula-note" style={{ marginBottom: '16px' }}>
              <strong>Financial Monitoring Scope:</strong> {report.financial_scope_note}
            </div>

            {/* Zero-Finding Passed State */}
            {report.findings.length === 0 ? (
              <div
                className="notice-box"
                role="status"
                style={{
                  marginBottom: 0,
                  borderLeftColor: 'var(--color-success)',
                  backgroundColor: 'var(--color-success-bg)',
                  color: 'var(--color-success)',
                }}
              >
                <div>
                  <strong>No Validation Issues Detected:</strong> All deterministic rules passed for{' '}
                  <strong>{report.reference_no || `Procurement #${report.procurement_id}`}</strong>{' '}
                  ({getValidationContextLabel(report.document_context)}). Standard manual review and
                  physical authorization still apply.
                </div>
              </div>
            ) : (
              <div>
                {/* Filter Controls */}
                <div
                  className="filter-bar"
                  role="group"
                  aria-label="Filter validation findings by classification"
                >
                  {VALIDATION_FILTERS.map((filter) => {
                    const count =
                      filter.id === 'all'
                        ? report.summary.total_findings
                        : filter.id === 'definite_error'
                        ? report.summary.definite_error_count
                        : report.summary.human_review_count;
                    const isActive = activeFilter === filter.id;
                    return (
                      <button
                        key={filter.id}
                        type="button"
                        className={`filter-btn ${isActive ? 'active' : ''}`}
                        aria-pressed={isActive}
                        onClick={() => setActiveFilter(filter.id)}
                      >
                        {filter.label} ({count})
                      </button>
                    );
                  })}
                  {report.validated_at && (
                    <span
                      style={{
                        marginLeft: 'auto',
                        fontSize: '12px',
                        color: 'var(--color-text-subtle)',
                      }}
                    >
                      Checked at: {report.validated_at}
                    </span>
                  )}
                </div>

                {filteredFindings.length === 0 ? (
                  <p style={{ fontSize: '13px', color: 'var(--color-text-muted)', margin: '8px 0 0' }}>
                    No findings match the selected filter.
                  </p>
                ) : (
                  <div className="validation-groups-stack">
                    {/* Group 1: Definite Mathematical & Data-Validation Errors */}
                    {definiteErrors.length > 0 && (
                      <section className="validation-group-block" aria-label="Definite Validation Errors">
                        <h4 className="validation-group-heading is-error">
                          Definite Mathematical &amp; Validation Errors ({definiteErrors.length})
                        </h4>
                        <div className="validation-findings-list">
                          {definiteErrors.map((finding) => (
                            <ValidationFindingCard key={finding.id} finding={finding} />
                          ))}
                        </div>
                      </section>
                    )}

                    {/* Group 2: Potential Discrepancies Requiring Manual Review */}
                    {humanReviewItems.length > 0 && (
                      <section
                        className="validation-group-block"
                        aria-label="Potential Discrepancies Requiring Manual Review"
                      >
                        <h4 className="validation-group-heading is-review">
                          Potential Discrepancies Requiring Manual Review ({humanReviewItems.length})
                        </h4>
                        <div className="validation-findings-list">
                          {humanReviewItems.map((finding) => (
                            <ValidationFindingCard key={finding.id} finding={finding} />
                          ))}
                        </div>
                      </section>
                    )}
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </div>
    </section>
  );
}
