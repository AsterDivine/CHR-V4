import React, { useState, useEffect, useRef } from 'react';
import { analyzeProcurement } from '../services/api.js';
import {
  AI_ASSISTANCE_MODES,
  AI_RESPONSE_ORIGINS,
  mapDocumentTypeToAiContext,
  getAiContextLabel,
  getAiResponseOriginMeta,
  isGeminiUnavailableError,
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
 * Renders live PHP/MySQL deterministic Automated Validation findings when
 * Offline Demo Mode is active for a procurement record that has no matching
 * saved AI demonstration review.
 *
 * @param {{
 *   validation: {
 *     validation_status: string,
 *     definite_error_count: number,
 *     human_review_count: number,
 *     total_findings: number,
 *     findings: Array<object>,
 *   },
 *   referenceNo: string,
 * }} props
 */
function OfflineRuleBasedFallbackView({ validation, referenceNo }) {
  return (
    <section
      className="ai-offline-rules-fallback"
      aria-label="Offline Rule-Based Automated Validation Results"
      data-testid="ai-offline-validation-fallback"
    >
      <header className="ai-offline-rules-header">
        <h4 className="ai-review-section-heading" style={{ borderBottom: 'none', paddingBottom: 0 }}>
          Live Rule-Based Automated Validation Results ({validation.total_findings})
        </h4>
        <div className="ai-offline-rules-counts">
          <span className="badge badge-validation-error">
            Definite Errors: {validation.definite_error_count}
          </span>
          <span className="badge badge-review">
            Needs Manual Review: {validation.human_review_count}
          </span>
        </div>
      </header>

      <p className="ai-offline-rules-note">
        No saved offline demonstration AI review exists for{' '}
        <strong>{referenceNo || 'this procurement'}</strong>. Saved sample reviews from other
        demonstration records are never applied to unrelated procurements. Showing actual, live
        PHP/MySQL rule-based validation results only.
      </p>

      {validation.findings.length === 0 ? (
        <div className="notice-box success" role="status">
          <div>
            <strong>All Automated Validation Checks Passed:</strong> No definite errors or manual
            review discrepancies were found on the current MySQL record.
          </div>
        </div>
      ) : (
        <div className="validation-findings-list">
          {validation.findings.map((item) => {
            const isError = item.classification === 'definite_error';
            return (
              <article
                key={item.id}
                className={`validation-finding-item ${isError ? 'is-error' : 'is-review'}`}
                data-testid={`offline-rule-finding-${item.warning_code}`}
              >
                <header className="validation-finding-header">
                  <div className="validation-finding-badges">
                    <span className={`badge ${isError ? 'badge-validation-error' : 'badge-review'}`}>
                      {isError ? 'Definite Validation Error' : 'Manual Review Recommended'}
                    </span>
                    <code className="validation-code-tag">{item.warning_code}</code>
                  </div>
                  <span className="validation-category-label">{item.rule_category}</span>
                </header>
                <dl className="validation-finding-grid">
                  <div className="validation-finding-meta">
                    <dt>{item.affected_fields.length > 1 ? 'Affected Fields' : 'Affected Field'}</dt>
                    <dd className="validation-affected-fields">
                      {item.affected_fields.map((field) => (
                        <code key={`${item.id}-${field}`}>{field}</code>
                      ))}
                    </dd>
                  </div>
                  <div className="validation-finding-meta">
                    <dt>Recorded Value (MySQL)</dt>
                    <dd>
                      <strong>{item.recorded_value}</strong>
                    </dd>
                  </div>
                </dl>
                <p className="validation-finding-explanation">
                  <strong>Explanation:</strong> {item.explanation}
                </p>
                {item.recommended_manual_action && (
                  <p className="validation-finding-action">
                    <strong>Recommended Manual Action:</strong> {item.recommended_manual_action}
                  </p>
                )}
              </article>
            );
          })}
        </div>
      )}
    </section>
  );
}

/**
 * AiAssistancePanel Component
 * Provides an explicit, user-triggered AI-assisted procurement review supporting:
 * 1. Online AI Mode: calls Google Gemini (`gemini-3.5-flash-lite` or configured
 *    `GEMINI_MODEL`) via `api/procurements/ai_review.php` with PII stripping and
 *    optional saving of verified responses for Offline Demo Mode.
 * 2. Offline Demo Mode: loads matching local demonstration reviews from
 *    `api/data/offline_demo_ai_reviews.json` without calling Gemini, detects
 *    outdated records via SHA-256 fingerprint, and falls back strictly to live
 *    rule-based Automated Validation if no matching saved review exists.
 *
 * Governance & Honesty Guarantees:
 * - NEVER triggers automatically on page load or selection change — only when
 *   the user explicitly clicks the action button.
 * - NEVER silently substitutes a dummy response when Online AI Mode fails;
 *   instead offers an explicit "Switch to Offline Demo Mode" button.
 * - Always distinguishes Live Gemini AI, Saved Gemini Demo Review, Simulated
 *   Sample Demo Review, and Rule-Based Automated Validation Only.
 * - Never writes AI output into official MySQL procurement tables.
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

  const [mode, setMode] = useState(AI_ASSISTANCE_MODES.ONLINE);
  const [saveToOfflineDemo, setSaveToOfflineDemo] = useState(false);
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
   * Switches between Online AI Mode and Offline Demo Mode and clears stale
   * errors/reports so the displayed provenance always matches the active mode.
   *
   * @param {'online'|'offline_demo'} nextMode
   */
  const handleSelectMode = (nextMode) => {
    if (nextMode === mode) return;
    latestRequestRef.current += 1;
    setMode(nextMode);
    setReport(null);
    setLoading(false);
    setErrorMessage('');
    setErrorCode('');
    setCooldownSeconds(0);
  };

  /**
   * Explicitly invokes POST /api/procurements/ai_review.php upon user click
   * using either Online AI Mode or Offline Demo Mode.
   *
   * @param {'online'|'offline_demo'} [overrideMode]
   */
  const executeReviewRequest = async (overrideMode) => {
    const activeMode = overrideMode || mode;
    if (loading || (activeMode === AI_ASSISTANCE_MODES.ONLINE && cooldownSeconds > 0)) {
      return;
    }

    const requestId = latestRequestRef.current + 1;
    latestRequestRef.current = requestId;

    setLoading(true);
    setErrorMessage('');
    setErrorCode('');

    try {
      const rawData = await analyzeProcurement(procurementId, normalizedContext, {
        mode: activeMode,
        saveToOfflineDemo: activeMode === AI_ASSISTANCE_MODES.ONLINE && saveToOfflineDemo,
      });

      if (latestRequestRef.current !== requestId) {
        return;
      }

      const normalized = normalizeAiReviewResponse(rawData);
      if (!normalized) {
        throw new Error(
          'The review endpoint returned an incomplete or invalid structured JSON payload. Please retry.'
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
      if (retrySeconds > 0 && activeMode === AI_ASSISTANCE_MODES.ONLINE) {
        setCooldownSeconds(Math.min(retrySeconds, 120));
      }
    } finally {
      if (latestRequestRef.current === requestId) {
        setLoading(false);
      }
    }
  };

  /**
   * Explicit user-triggered fallback offered when Online AI Mode fails due to
   * missing internet access or Gemini API unavailability.
   */
  const handleSwitchToOfflineDemoAndRun = () => {
    setMode(AI_ASSISTANCE_MODES.OFFLINE_DEMO);
    setCooldownSeconds(0);
    setReport(null);
    executeReviewRequest(AI_ASSISTANCE_MODES.OFFLINE_DEMO);
  };

  const isOfflineMode = mode === AI_ASSISTANCE_MODES.OFFLINE_DEMO;
  const recommendedActions = report ? extractRecommendedActions(report.findings) : [];
  const contextChangedSinceRun =
    Boolean(report) && report.document_context !== normalizedContext;
  const originMeta = report ? getAiResponseOriginMeta(report.response_origin) : null;
  const offerOfflineSwitch =
    !isOfflineMode &&
    Boolean(errorMessage) &&
    (isGeminiUnavailableError(errorCode, errorMessage) || true);

  return (
    <section
      aria-labelledby={headingId}
      className={`gov-card no-print ai-review-card ${isOfflineMode ? 'is-offline-mode' : ''}`}
      style={{ marginBottom: '24px' }}
      data-testid="ai-assistance-panel"
    >
      <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '12px' }}>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
            <h3 id={headingId} style={{ margin: 0 }}>
              {sectionTitle}
            </h3>

            {report && !loading && originMeta ? (
              <span className={originMeta.badgeClass} data-testid="ai-origin-badge">
                {originMeta.badgeLabel}
              </span>
            ) : (
              <span
                className={`badge ${isOfflineMode ? 'badge-origin-simulated' : 'badge-ai-advisory'}`}
                data-testid="ai-mode-badge"
              >
                {isOfflineMode
                  ? 'Offline Demo Mode • No Internet Needed'
                  : 'Google Gemini • Advisory Only'}
              </span>
            )}

            {report && !loading && report.has_saved_review && (
              <span className="badge badge-draft" data-testid="ai-model-badge">
                Model: {report.model_used}
              </span>
            )}
          </div>
          <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '4px' }}>
            Scope: <strong>{getAiContextLabel(normalizedContext)}</strong>
            {referenceNo ? ` • Record: ${referenceNo}` : ''} &bull;{' '}
            {isOfflineMode
              ? 'Uses local demonstration JSON + live MySQL rule-based validation (zero Gemini calls).'
              : 'Calls Google Gemini on demand only when you click Analyze Record.'}
          </p>
        </div>

        <div className="ai-header-controls">
          {/* Online AI / Offline Demo Mode Selector */}
          <div
            className="ai-mode-selector"
            role="group"
            aria-label="AI Assistance operating mode"
            data-testid="ai-mode-selector"
          >
            <button
              type="button"
              className={`ai-mode-option ${!isOfflineMode ? 'is-active' : ''}`}
              aria-pressed={!isOfflineMode}
              onClick={() => handleSelectMode(AI_ASSISTANCE_MODES.ONLINE)}
              disabled={loading}
              data-testid="ai-mode-online-btn"
            >
              Online AI
            </button>
            <button
              type="button"
              className={`ai-mode-option ${isOfflineMode ? 'is-active is-offline' : ''}`}
              aria-pressed={isOfflineMode}
              onClick={() => handleSelectMode(AI_ASSISTANCE_MODES.OFFLINE_DEMO)}
              disabled={loading}
              data-testid="ai-mode-offline-btn"
            >
              Offline Demo
            </button>
          </div>

          <button
            type="button"
            className="btn btn-primary btn-sm"
            onClick={() => executeReviewRequest()}
            disabled={loading || (!isOfflineMode && cooldownSeconds > 0)}
            data-testid="ai-analyze-btn"
          >
            {loading
              ? isOfflineMode
                ? 'Loading Offline Review...'
                : 'Analyzing Record...'
              : !isOfflineMode && cooldownSeconds > 0
              ? `Please wait (${cooldownSeconds}s)`
              : isOfflineMode
              ? report
                ? 'Reload Offline Review'
                : 'Load Offline Demo Review'
              : report
              ? 'Re-analyze Record'
              : 'Analyze Record'}
          </button>
        </div>
      </header>

      <div className="gov-card-body">
        {/* Online Mode Option: Save verified live Gemini response for Offline Defense */}
        {!isOfflineMode && (
          <div className="ai-save-snapshot-bar">
            <label className="ai-save-snapshot-label">
              <input
                type="checkbox"
                checked={saveToOfflineDemo}
                onChange={(e) => setSaveToOfflineDemo(e.target.checked)}
                disabled={loading}
                data-testid="ai-save-offline-checkbox"
              />
              <span>
                Save successful Gemini response to local Offline Demo store (use for fictional
                demonstration records while online)
              </span>
            </label>
          </div>
        )}

        {/* Offline Demo Mode Active Banner (shown before results load its specific provenance banner) */}
        {isOfflineMode && !report && (
          <div
            className="ai-offline-mode-banner"
            role="note"
            data-testid="ai-offline-mode-banner"
          >
            <strong>Offline Demo Mode Active:</strong> Requests are NOT sent to the Google Gemini
            API. This mode loads saved or simulated demonstration reviews strictly matching{' '}
            <code>{referenceNo || `ID #${procurementId}`}</code>, checks whether the MySQL record
            changed since saving, and shows live rule-based Automated Validation if no matching
            saved review exists.
          </div>
        )}

        {/* Saved Snapshot Confirmation (Online Mode) */}
        {!loading && report && report.saved_to_offline_demo && (
          <div
            className="notice-box success"
            role="status"
            style={{ marginBottom: '16px' }}
            data-testid="ai-saved-demo-confirmation"
          >
            <div>
              <strong>Saved for Offline Defense:</strong>{' '}
              {report.saved_to_offline_demo_message ||
                'This live Google Gemini response has been saved to api/data/offline_demo_ai_reviews.json for Offline Demo Mode.'}
            </div>
          </div>
        )}

        {/* Context Changed Reminder (when user switches document type after analyzing) */}
        {contextChangedSinceRun && !loading && (
          <div className="notice-box info" role="status" style={{ marginBottom: '16px' }}>
            <div>
              <strong>Review Scope Changed:</strong> The results below were loaded for{' '}
              <strong>{getAiContextLabel(report.document_context)}</strong>. Click{' '}
              <strong>{isOfflineMode ? 'Reload Offline Review' : 'Re-analyze Record'}</strong> to
              refresh for <strong>{getAiContextLabel(normalizedContext)}</strong>.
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
              {isOfflineMode
                ? 'Checking local Offline Demo reviews and live MySQL validation...'
                : 'Analyzing sanitized procurement record with Google Gemini...'}
            </p>
            <p style={{ margin: '4px 0 0', fontSize: '12px', color: 'var(--color-text-muted)' }}>
              {isOfflineMode
                ? 'Running deterministic PHP/MySQL rules and checking local demonstration JSON without contacting the internet.'
                : 'Running deterministic checks, removing sensitive fields on the PHP server, and requesting structured advisory feedback.'}
            </p>
          </div>
        )}

        {/* Error State with Retry + Explicit Option to Switch to Offline Demo Mode */}
        {!loading && errorMessage && (
          <div
            className="notice-box warning"
            role="alert"
            style={{ marginBottom: report ? '16px' : 0 }}
            data-testid="ai-error-alert"
          >
            <div style={{ flex: 1 }}>
              <strong>
                {isOfflineMode ? 'Offline Demo Review Error:' : 'Online Gemini AI Unavailable:'}
              </strong>{' '}
              {errorMessage}
              {errorCode && (
                <div style={{ marginTop: '4px', fontSize: '12px', opacity: 0.9 }}>
                  Diagnostic Code: <code>{errorCode}</code>
                </div>
              )}
              <div style={{ marginTop: '6px', fontSize: '12.5px' }}>
                Rule-based <strong>Automated Validation</strong> and{' '}
                <strong>Excel Export</strong> remain completely independent and operational offline.
                {!isOfflineMode &&
                  ' No dummy response was substituted automatically — you may explicitly switch to Offline Demo Mode below.'}
              </div>
              <div className="ai-error-actions">
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={() => executeReviewRequest()}
                  disabled={loading || (!isOfflineMode && cooldownSeconds > 0)}
                  data-testid="ai-retry-btn"
                >
                  {!isOfflineMode && cooldownSeconds > 0
                    ? `Retry Available in ${cooldownSeconds}s`
                    : 'Retry Analysis'}
                </button>
                {offerOfflineSwitch && (
                  <button
                    type="button"
                    className="btn btn-primary btn-sm"
                    onClick={handleSwitchToOfflineDemoAndRun}
                    disabled={loading}
                    data-testid="ai-switch-offline-btn"
                  >
                    Switch to Offline Demo Mode
                  </button>
                )}
              </div>
            </div>
          </div>
        )}

        {/* Idle Prompt before first manual click */}
        {!loading && !errorMessage && !report && (
          <div className="ai-review-idle" data-testid="ai-idle-state">
            <p style={{ margin: '0 0 6px', fontWeight: 600, color: 'var(--color-text-main)' }}>
              {isOfflineMode
                ? 'Offline Demonstration Review Ready (Local Mode)'
                : 'On-Demand Advisory Procurement Review (Online AI Mode)'}
            </p>
            <p style={{ margin: 0, fontSize: '13px', color: 'var(--color-text-muted)' }}>
              {isOfflineMode
                ? 'Click Load Offline Demo Review to load a matching saved or simulated demonstration review for this procurement without an internet connection. If no saved review exists for this record, live PHP/MySQL rule-based Automated Validation will be shown instead.'
                : 'Click Analyze Record to send a sanitized, non-confidential summary to Google Gemini for a plain-language transaction summary, explanations of deterministic validation warnings, missing BURS/DV document readiness notes, and recommended manual follow-up steps.'}
            </p>
          </div>
        )}

        {/* Results Area */}
        {!loading && report && (
          <div className="ai-review-results" data-testid="ai-review-results">
            {/* Explicit Origin & Demonstration Provenance Banner */}
            {originMeta && (
              <aside
                className={originMeta.bannerClass}
                role="note"
                data-testid="ai-disclaimer-banner"
              >
                <div className="ai-origin-banner-title">
                  <strong>{originMeta.bannerHeading}</strong>
                  {report.scenario_label && (
                    <span className="ai-scenario-tag">{report.scenario_label}</span>
                  )}
                </div>
                <p style={{ margin: '4px 0 0' }}>{report.disclaimer}</p>
              </aside>
            )}

            {/* Outdated Saved Review Warning Banner (SHA-256 fingerprint mismatch) */}
            {report.is_outdated && (
              <div
                className="notice-box warning ai-outdated-banner"
                role="alert"
                data-testid="ai-outdated-warning"
              >
                <div>
                  <strong>Saved Demonstration Review Is Outdated:</strong>{' '}
                  {report.outdated_reason ||
                    'This procurement record has been modified in MySQL since this offline review was saved. Rely on live Automated Validation or re-analyze online.'}
                </div>
              </div>
            )}

            {/* Case A: Offline Demo Mode with NO matching saved review -> Rule-Based Only */}
            {report.response_origin === AI_RESPONSE_ORIGINS.RULE_BASED_VALIDATION_ONLY &&
            report.deterministic_validation ? (
              <OfflineRuleBasedFallbackView
                validation={report.deterministic_validation}
                referenceNo={report.reference_no || referenceNo}
              />
            ) : (
              <>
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
                      No additional inconsistencies were flagged in this review. Standard manual
                      CHR verification still applies.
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
                          No missing BURS/DV readiness items flagged in this summary.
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
              </>
            )}

            {/* Provenance, Live Validation Summary & Audit Footer */}
            <footer className="ai-review-meta-footer">
              <span>
                <strong>Source:</strong> {originMeta ? originMeta.badgeLabel : report.response_origin}
              </span>
              <span>
                <strong>Model:</strong> {report.model_used}
              </span>
              {report.captured_at && (
                <span>
                  <strong>Demo Snapshot Saved:</strong> {report.captured_at}
                </span>
              )}
              {report.analyzed_at && (
                <span>
                  <strong>Loaded:</strong> {report.analyzed_at}
                </span>
              )}
              {report.deterministic_validation_summary && (
                <span>
                  <strong>Live MySQL Validation:</strong>{' '}
                  {report.deterministic_validation_summary.definite_error_count} error(s),{' '}
                  {report.deterministic_validation_summary.human_review_count} review item(s)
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
