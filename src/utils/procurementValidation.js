/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: src/utils/procurementValidation.js
 * =============================================================================
 *
 * Pure, deterministic frontend helpers for normalizing, grouping, filtering,
 * and presenting Automated Validation results returned by:
 *   GET /api/procurements/validate_procurement.php?procurement_id=X
 *
 * IMPORTANT BOUNDARY:
 * - This module handles Automated Validation (rule-based checks) only, NOT
 *   Artificial Intelligence.
 * - Never fabricates findings or hardcoded warnings; only transforms real
 *   validation payloads retrieved from the PHP/MySQL backend.
 */

export const VALIDATION_FILTERS = Object.freeze([
  { id: 'all', label: 'All Findings' },
  { id: 'definite_error', label: 'Definite Data Errors' },
  { id: 'needs_human_review', label: 'Needs Human Review' },
]);

/**
 * Maps an ExportProcurement document type ID into a valid backend
 * `document_context` query parameter.
 *
 * @param {string|null|undefined} documentType
 * @returns {'general'|'burs'|'dv'|'combined_burs_dv'}
 */
export function mapDocumentTypeToValidationContext(documentType) {
  switch (String(documentType || '').trim().toLowerCase()) {
    case 'burs':
      return 'burs';
    case 'dv':
      return 'dv';
    case 'combined_burs_dv':
      return 'combined_burs_dv';
    default:
      return 'general';
  }
}

/**
 * Determines whether a finding is classified as a definite data-validation error
 * vs. a possible inconsistency requiring human review.
 *
 * @param {object} finding
 * @returns {'definite_error'|'needs_human_review'}
 */
export function getFindingClassification(finding) {
  if (!finding || typeof finding !== 'object') {
    return 'needs_human_review';
  }
  if (
    finding.classification === 'definite_error' ||
    String(finding.severity || '').toLowerCase() === 'error'
  ) {
    return 'definite_error';
  }
  return 'needs_human_review';
}

/**
 * Normalizes the backend validation payload returned by `validate_procurement.php`
 * into a predictable structure without inventing any findings.
 *
 * @param {any} rawReport
 * @returns {{
 *   module_type: string,
 *   module_label: string,
 *   is_ai_generated: boolean,
 *   procurement_id: number,
 *   reference_no: string,
 *   procurement_title: string,
 *   procurement_status: string,
 *   document_context: 'general'|'burs'|'dv'|'combined_burs_dv',
 *   validated_at: string,
 *   validation_status: string,
 *   financial_scope_note: string,
 *   summary: {
 *     total_findings: number,
 *     definite_error_count: number,
 *     human_review_count: number,
 *     has_document_details: boolean,
 *     document_details_table_available: boolean,
 *     bids_evaluated: number,
 *     history_entries_evaluated: number,
 *   },
 *   findings: Array<any>,
 * }|null}
 */
export function normalizeValidationReport(rawReport) {
  if (!rawReport || typeof rawReport !== 'object') {
    return null;
  }

  const rawFindings = Array.isArray(rawReport.findings) ? rawReport.findings : [];
  const findings = rawFindings.map((item, idx) => {
    const classification = getFindingClassification(item);
    const primaryField = String(
      item.affected_field ||
        (Array.isArray(item.affected_fields) && item.affected_fields[0]) ||
        'Unspecified Field'
    );
    const affectedFields =
      Array.isArray(item.affected_fields) && item.affected_fields.length > 0
        ? item.affected_fields
            .map((f) => String(f || '').trim())
            .filter(Boolean)
        : [primaryField];

    return {
      id: `${item.warning_code || 'RULE'}-${primaryField}-${idx}`,
      warning_code: String(item.warning_code || 'UNKNOWN_RULE'),
      severity: classification === 'definite_error' ? 'error' : 'warning',
      classification,
      rule_category: String(item.rule_category || 'General Validation'),
      affected_field: primaryField,
      affected_fields: affectedFields,
      recorded_value:
        item.recorded_value !== null &&
        item.recorded_value !== undefined &&
        String(item.recorded_value).trim() !== ''
          ? String(item.recorded_value)
          : 'NULL / Blank',
      explanation: String(item.explanation || ''),
      recommended_manual_action: String(item.recommended_manual_action || ''),
    };
  });

  const definiteErrorCount = findings.filter(
    (f) => f.classification === 'definite_error'
  ).length;
  const humanReviewCount = findings.length - definiteErrorCount;

  let validationStatus = String(rawReport.validation_status || '').toLowerCase();
  if (!['passed', 'needs_review', 'errors_found'].includes(validationStatus)) {
    if (definiteErrorCount > 0) {
      validationStatus = 'errors_found';
    } else if (humanReviewCount > 0) {
      validationStatus = 'needs_review';
    } else {
      validationStatus = 'passed';
    }
  }

  return {
    module_type: String(rawReport.module_type || 'automated_validation'),
    module_label: String(
      rawReport.module_label ||
        'Automated Validation (Deterministic Rule Engine — Not Artificial Intelligence)'
    ),
    is_ai_generated: false,
    procurement_id: Number(rawReport.procurement_id || 0),
    reference_no: String(rawReport.reference_no || ''),
    procurement_title: String(rawReport.procurement_title || ''),
    procurement_status: String(rawReport.procurement_status || ''),
    document_context: mapDocumentTypeToValidationContext(rawReport.document_context),
    validated_at: String(rawReport.validated_at || ''),
    validation_status: validationStatus,
    financial_scope_note: String(
      rawReport.financial_scope_note ||
        'ABC minus Awarded Amount represents realized procurement savings only, not the remaining balance of a fund allocation.'
    ),
    summary: {
      total_findings: findings.length,
      definite_error_count: definiteErrorCount,
      human_review_count: humanReviewCount,
      has_document_details: Boolean(rawReport.summary?.has_document_details),
      document_details_table_available:
        rawReport.summary?.document_details_table_available !== false,
      bids_evaluated: Number(rawReport.summary?.bids_evaluated || 0),
      history_entries_evaluated: Number(rawReport.summary?.history_entries_evaluated || 0),
    },
    findings,
  };
}

/**
 * Separates normalized findings into Definite Data-Validation Errors and
 * Possible Inconsistencies Needing Human Review.
 *
 * @param {Array<any>} findings
 * @returns {{ definiteErrors: Array<any>, humanReviewItems: Array<any> }}
 */
export function groupFindingsByClassification(findings = []) {
  const safeFindings = Array.isArray(findings) ? findings : [];
  return {
    definiteErrors: safeFindings.filter((item) => getFindingClassification(item) === 'definite_error'),
    humanReviewItems: safeFindings.filter((item) => getFindingClassification(item) !== 'definite_error'),
  };
}

/**
 * Filters validation findings by active classification filter ID.
 *
 * @param {Array<any>} findings
 * @param {'all'|'definite_error'|'needs_human_review'} filterId
 * @returns {Array<any>}
 */
export function filterValidationFindings(findings = [], filterId = 'all') {
  const safeFindings = Array.isArray(findings) ? findings : [];
  if (filterId === 'definite_error') {
    return safeFindings.filter((item) => getFindingClassification(item) === 'definite_error');
  }
  if (filterId === 'needs_human_review') {
    return safeFindings.filter((item) => getFindingClassification(item) !== 'definite_error');
  }
  return safeFindings;
}

/**
 * Returns display label, badge class, and explanatory subtext for the overall
 * validation status.
 *
 * @param {'passed'|'needs_review'|'errors_found'|string} status
 * @returns {{ label: string, badgeClass: string, description: string }}
 */
export function getValidationStatusMeta(status) {
  switch (String(status || '').toLowerCase()) {
    case 'errors_found':
      return {
        label: 'Data Errors Found',
        badgeClass: 'badge badge-validation-error',
        description:
          'Definite data-validation errors were detected in MySQL records and require manual correction.',
      };
    case 'needs_review':
      return {
        label: 'Needs Human Review',
        badgeClass: 'badge badge-review',
        description:
          'No definite data errors were found, but possible inconsistencies or incomplete items require CHR staff review.',
      };
    case 'passed':
      return {
        label: 'Validation Passed',
        badgeClass: 'badge badge-published',
        description:
          'All deterministic automated validation rules passed against the current MySQL records.',
      };
    default:
      return {
        label: 'Not Evaluated',
        badgeClass: 'badge badge-draft',
        description: 'Run Automated Validation to inspect this procurement record.',
      };
  }
}

/**
 * Returns human-readable metadata for the active validation document context.
 *
 * @param {'general'|'burs'|'dv'|'combined_burs_dv'|string} context
 * @returns {string}
 */
export function getValidationContextLabel(context) {
  switch (mapDocumentTypeToValidationContext(context)) {
    case 'burs':
      return 'BURS Document Preparation';
    case 'dv':
      return 'Disbursement Voucher (DV) Preparation';
    case 'combined_burs_dv':
      return 'Combined BURS & DV Preparation';
    default:
      return 'General Procurement Record';
  }
}
