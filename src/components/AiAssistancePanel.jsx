import React, { useState, useEffect, useRef } from 'react';
import { analyzeProcurement } from '../services/api.js';
import {
  mapDocumentTypeToAiContext,
  getAiContextLabel,
  getAiFindingSeverityMeta,
  normalizeAiReviewResponse,
  extractRecommendedActions,
} from '../utils/aiReview.js';

/**
 * Renders a single advisory AI finding item with severity badge, explanation,
 * affected fields, and recommended manual action.
 *
 * @param {{ finding: {
 *   id: string,
 *   severity: string,
 *   title: string,
 *   explanation: string,
 *   affected_fields: string[],
 *   recommended_action: string,
 * } }} props
 */
function AiFindingCard({ finding }) {
  const meta = getAiFindingSeverityMeta(finding.severity);

  return (
    <article
      className={`ai-review-finding ${meta.cardModifier}`}
      data-testid={`ai-finding-${finding.id}`}
    >
      <header className="ai-review-finding-header">
        <div className="ai-review-finding-title-group">
          <span className={meta.badgeClass}>{meta.label}</span>
          <h5 className="ai-review-finding-title">{finding.title}</h5>
        </div>
      </header>

      <p className="ai-review-finding-text">
        <strong>Advisory Observation:</strong> {finding.explanation}
      </p>

      {finding.affected_fields.length > 0 && (
        <div className="ai-review-fields-row" aria-label="Affected fields">
          <span className="ai-review-fields-label">Affected Fields:</span>
          <div className="ai-review-fields-list">
            {finding.affected_fields.map((field) => (
              <code key={`${finding.id}-${field}`} className="validation-code-tag">
                {field}
              </code>
            ))}
          </div>
        </div>
      )}

      <p className="ai-review-finding-action">
        <strong>Recommended Manual Action:</strong> {finding.recommended_action}
      </p>
    </article>
  );
}

/**
 * AiAssistancePanel Component
 * Provides an explicit, user-triggered AI-assisted procurement review powered
 * by the Google Gemini API via the server-side PHP proxy (`api/procurements/ai_review.php`).
 *
 * Governance & Privacy Guarantees:
 * - NEVER triggers automatically on page load or selection change — only when
 *   the user explicitly clicks "Analyze Record" or "Retry Analysis".
 * - Personal names, TINs, employee numbers, addresses, bank details, signatures,
 *   and confidential attachments are excluded on the PHP server before calling Gemini.
 * - Advisory only: AI output is never saved into official MySQL tables and
 *   always displays an explicit disclaimer requiring human verification.
 * - Independent of Automated Validation and Excel Export: if Gemini fails or
 *   `GEMINI_API_KEY` is not set, all core procurement features keep working.
 *
 * Used by:
 * - src/pages/chr/ProcurementDetails.jsx
 * - src/pages/chr/ExportProcurement.jsx
 *
 * @param {{
 *   procurementId: number|string,
 *   referenceNo?: string,
 *   documentContext?: string,
 *   headingId?: string,
 *   sectionTitle?: string,
 * }} props
 */
export default function AiAssistancePanel({
  procurementId,
  referenceNo = '',
  documentContext = 'general',
  headingId = 'ai-assistance-heading',
  sectionTitle = 'AI Assistance',
}) {
  const normalizedContext = mapDocumentTypeToAiContext(documentContext);

  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [errorMessage, setErrorMessage] = useState('');
  const [errorCode, setErrorCode] = useState('');
  const [cooldownSeconds, setCooldownSeconds] = useState(0);

  // Monotonic counter to discard stale responses if the user switches records mid-request
  const latestRequestRef = useRef(0);

  // Reset AI output whenever the selected procurement changes (NEVER auto-trigger API calls)
  useEffect(() => {
    latestRequestRef.current += 1;
    setReport(null);
    setLoading(false);
    setErrorMessage('');
    setErrorCode('');
    setCooldownSeconds(0);
  }, [procurementId]);

  // Countdown timer when server returns a 429 rate-limit Retry-After delay
  useEffect(() => {
    if (cooldownSeconds <= 0) return undefined;
    const timer = window.setInterval(() => {
      setCooldownSeconds((prev) => (prev <= 1 ? 0 : prev - 1));
    }, 1000);
    return () => window.clearInterval(timer);
  }, [cooldownSeconds]);

  if (!procurementId) {
    return null;
  }

  /**
   * Explicitly invokes POST /api/procurements/ai_review.php upon user click.
   */
  const handleAnalyzeRecord = async () => {
    if (loading || cooldownSeconds > 0) return;

    const requestId = latestRequestRef.current + 1;
    latestRequestRef.current = requestId;

    setLoading(true);
    setErrorMessage('');
    setErrorCode('');

    try {
      const rawData = await analyzeProcurement(procurementId, normalizedContext);
      if (latestRequestRef.current !== requestId) {
        return;
      }

      const normalized = normalizeAiReviewResponse(rawData);
      if (!normalized) {
        throw new Error(
          'The AI review service returned an incomplete or invalid structured JSON payload. Please retry.'
        );
      }

      setReport(normalized);
    } catch (err) {
      if (latestRequestRef.current !== requestId) {
        return;
      }
      setErrorMessage(
        err.message || 'Unable to complete AI-assisted review at this time.'
      );
      setErrorCode(err?.data?.error_code || '');

      const retrySeconds = Number(err?.data?.retry_after_seconds || 0);
      if (retrySeconds > 0) {
        setCooldownSeconds(Math.min(retrySeconds, 120));
      }
    } finally {
      if (latestRequestRef.current === requestId) {
        setLoading(false);
      }
    }
  };

  const recommendedActions = report ? extractRecommendedActions(report.findings) : [];
  const contextChangedSinceRun =
    Boolean(report) && report.document_context !== normalizedContext;

  return (
    <section
      aria-labelledby={headingId}
      className="gov-card no-print ai-review-card"
      style={{ marginBottom: '24px' }}
      data-testid="ai-assistance-panel"
    >
      <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '12px' }}>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
            <h3 id={headingId} style={{ margin: 0 }}>
              {sectionTitle}
            </h3>
            <span className="badge badge-ai-advisory">
              Google Gemini &bull; Advisory Only
            </span>
            {report && !loading && (
              <span className="badge badge-draft" data-testid="ai-model-badge">
                Model: {report.model_used}
              </span>
            )}
          </div>
          <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '4px' }}>
            Scope: <strong>{getAiContextLabel(normalizedContext)}</strong>
            {referenceNo ? ` • Record: ${referenceNo}` : ''} &bull; Runs only when you click{' '}
            <strong>Analyze Record</strong>.
          </p>
        </div>

        <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
          <button
            type="button"
            className="btn btn-primary btn-sm"
            onClick={handleAnalyzeRecord}
            disabled={loading || cooldownSeconds > 0}
            data-testid="ai-analyze-btn"
          >
            {loading
              ? 'Analyzing Record...'
              : cooldownSeconds > 0
              ? `Please wait (${cooldownSeconds}s)`
              : report
              ? 'Re-analyze Record'
              : 'Analyze Record'}
          </button>
        </div>
      </header>

      <div className="gov-card-body">
        {/* Privacy, Synthetic Data & Non-Authoritative Scope Notice */}
        <div className="ai-review-privacy-note" role="note">
          <strong>Data Minimization &amp; Prototype Notice:</strong> This local demonstration uses
          synthetic procurement records only &mdash; do not process confidential CHR data. Before
          contacting Google Gemini, the PHP server strips personal names, TINs, employee numbers,
          addresses, bank details, signatures, and attachments. AI analysis never modifies database
          records, approves awards, or determines tax liability.
        </div>

        {/* Context Changed Reminder (when user switches document type after analyzing) */}
        {contextChangedSinceRun && !loading && (
          <div className="notice-box info" role="status" style={{ marginBottom: '16px' }}>
            <div>
              <strong>Review Scope Changed:</strong> The AI insights below were generated for{' '}
              <strong>{getAiContextLabel(report.document_context)}</strong>. Click{' '}
              <strong>Re-analyze Record</strong> if you want an updated review for{' '}
              <strong>{getAiContextLabel(normalizedContext)}</strong>.
            </div>
          </div>
        )}

        {/* Loading State */}
        {loading && (
          <div
            role="status"
            aria-live="polite"
            className="ai-review-loading"
            data-testid="ai-loading-indicator"
          >
            <div className="spinner" style={{ margin: '0 auto 10px' }} />
            <p style={{ margin: 0, fontWeight: 600, color: 'var(--color-primary-dark)' }}>
              Analyzing sanitized procurement record with Google Gemini...
            </p>
            <p style={{ margin: '4px 0 0', fontSize: '12px', color: 'var(--color-text-muted)' }}>
              Running deterministic checks, removing sensitive fields on the PHP server, and
              requesting structured advisory feedback.
            </p>
          </div>
        )}

        {/* Error State with Retry Button (never blocks Automated Validation or Excel Export) */}
        {!loading && errorMessage && (
          <div
            className="notice-box warning"
            role="alert"
            style={{ marginBottom: report ? '16px' : 0 }}
            data-testid="ai-error-alert"
          >
            <div style={{ flex: 1 }}>
              <strong>AI Assistance Unavailable:</strong> {errorMessage}
              {errorCode && (
                <div style={{ marginTop: '4px', fontSize: '12px', opacity: 0.9 }}>
                  Diagnostic Code: <code>{errorCode}</code>
                </div>
              )}
              <div style={{ marginTop: '6px', fontSize: '12.5px' }}>
                Rule-based <strong>Automated Validation</strong> and{' '}
                <strong>Excel Export</strong> remain completely independent and operational.
              </div>
              <div style={{ marginTop: '10px' }}>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={handleAnalyzeRecord}
                  disabled={loading || cooldownSeconds > 0}
                  data-testid="ai-retry-btn"
                >
                  {cooldownSeconds > 0
                    ? `Retry Available in ${cooldownSeconds}s`
                    : 'Retry Analysis'}
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Idle Prompt before first manual click */}
        {!loading && !errorMessage && !report && (
          <div className="ai-review-idle" data-testid="ai-idle-state">
            <p style={{ margin: '0 0 6px', fontWeight: 600, color: 'var(--color-text-main)' }}>
              On-Demand Advisory Procurement Review
            </p>
            <p style={{ margin: 0, fontSize: '13px', color: 'var(--color-text-muted)' }}>
              Click <strong>Analyze Record</strong> to generate a plain-language transaction
              summary, explanations of deterministic validation warnings, missing BURS/DV document
              readiness notes, and recommended manual follow-up steps.
            </p>
          </div>
        )}

        {/* Structured AI Review Results */}
        {!loading && report && (
          <div className="ai-review-results" data-testid="ai-review-results">
            {/* Prominent AI-Generated Disclaimer Banner */}
            <aside
              className="ai-review-disclaimer"
              role="note"
              data-testid="ai-disclaimer-banner"
            >
              <strong>Human Verification Required:</strong> {report.disclaimer}
            </aside>

            {/* 1. Transaction Summary */}
            <div className="ai-review-section">
              <h4 className="ai-review-section-heading">1. Transaction Summary</h4>
              <p className="ai-review-summary-text" data-testid="ai-summary-text">
                {report.summary}
              </p>
            </div>

            {/* 2. Possible Inconsistencies & Validation Explanations */}
            <div className="ai-review-section">
              <h4 className="ai-review-section-heading">
                2. Possible Inconsistencies &amp; Advisory Findings ({report.findings.length})
              </h4>
              {report.findings.length === 0 ? (
                <p style={{ fontSize: '13px', color: 'var(--color-text-muted)', margin: 0 }}>
                  No additional inconsistencies were flagged by the AI review for the sanitized
                  summary. Standard manual CHR verification still applies.
                </p>
              ) : (
                <div className="ai-review-findings-list" data-testid="ai-findings-list">
                  {report.findings.map((finding) => (
                    <AiFindingCard key={finding.id} finding={finding} />
                  ))}
                </div>
              )}
            </div>

            {/* 3. Missing Document Information & Export Readiness */}
            <div className="ai-review-section">
              <h4 className="ai-review-section-heading">
                3. Missing Document Information &amp; Export Readiness
              </h4>
              <div className="ai-review-readiness-grid" data-testid="ai-readiness-grid">
                <div className="ai-review-readiness-box">
                  <div className="ai-review-readiness-title">
                    Missing Information / Pending Confirmations (
                    {report.document_readiness.missing_fields.length})
                  </div>
                  {report.document_readiness.missing_fields.length === 0 ? (
                    <p className="doc-readiness-ok">
                      No missing BURS/DV readiness items flagged in the sanitized summary.
                    </p>
                  ) : (
                    <ul className="doc-missing-list">
                      {report.document_readiness.missing_fields.map((item) => (
                        <li key={`ai-missing-${item}`}>{item}</li>
                      ))}
                    </ul>
                  )}
                </div>

                <div className="ai-review-readiness-box">
                  <div className="ai-review-readiness-title">
                    Document Readiness Review Notes (
                    {report.document_readiness.review_notes.length})
                  </div>
                  {report.document_readiness.review_notes.length === 0 ? (
                    <p style={{ fontSize: '12.5px', color: 'var(--color-text-muted)', margin: 0 }}>
                      No additional readiness notes returned.
                    </p>
                  ) : (
                    <ul className="ai-review-notes-list">
                      {report.document_readiness.review_notes.map((note) => (
                        <li key={`ai-note-${note}`}>{note}</li>
                      ))}
                    </ul>
                  )}
                </div>
              </div>
            </div>

            {/* 4. Consolidated Recommended Manual Actions */}
            {recommendedActions.length > 0 && (
              <div className="ai-review-section">
                <h4 className="ai-review-section-heading">
                  4. Recommended Manual Actions for CHR Personnel
                </h4>
                <ol className="ai-review-actions-list" data-testid="ai-recommended-actions">
                  {recommendedActions.map((action) => (
                    <li key={`ai-action-${action}`}>{action}</li>
                  ))}
                </ol>
              </div>
            )}

            {/* Sanitization & Audit Footer */}
            <footer className="ai-review-meta-footer">
              <span>
                <strong>Model:</strong> {report.model_used}
              </span>
              {report.analyzed_at && (
                <span>
                  <strong>Analyzed:</strong> {report.analyzed_at}
                </span>
              )}
              {report.sanitization_summary.payload_bytes > 0 && (
                <span>
                  <strong>Sanitized Payload:</strong> {report.sanitization_summary.payload_bytes}{' '}
                  bytes (PII excluded)
                </span>
              )}
            </footer>
          </div>
        )}
      </div>
    </section>
  );
}
