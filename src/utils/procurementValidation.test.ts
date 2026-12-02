import test from 'node:test';
import assert from 'node:assert/strict';
import {
  mapDocumentTypeToValidationContext,
  getFindingClassification,
  normalizeValidationReport,
  groupFindingsByClassification,
  filterValidationFindings,
  getValidationStatusMeta,
  getValidationContextLabel,
} from './procurementValidation.js';

test('mapDocumentTypeToValidationContext maps export document types safely', () => {
  assert.equal(mapDocumentTypeToValidationContext('burs'), 'burs');
  assert.equal(mapDocumentTypeToValidationContext('dv'), 'dv');
  assert.equal(mapDocumentTypeToValidationContext('combined_burs_dv'), 'combined_burs_dv');
  assert.equal(mapDocumentTypeToValidationContext('procurement_summary'), 'general');
  assert.equal(mapDocumentTypeToValidationContext('unknown'), 'general');
  assert.equal(mapDocumentTypeToValidationContext(null), 'general');
});

test('normalizeValidationReport distinguishes definite errors from human review warnings without fabricating findings', () => {
  const report = normalizeValidationReport({
    procurement_id: 1,
    reference_no: 'CHR-CAR-2026-001',
    procurement_title: 'Office Supplies',
    procurement_status: 'Awarded',
    document_context: 'combined_burs_dv',
    validation_status: 'errors_found',
    summary: {
      has_document_details: true,
      bids_evaluated: 2,
      history_entries_evaluated: 4,
    },
    findings: [
      {
        warning_code: 'AWARD_EXCEEDS_ABC',
        severity: 'error',
        classification: 'definite_error',
        rule_category: 'ABC vs Awarded Ceiling',
        affected_field: 'procurements.awarded_amount',
        recorded_value: 'PHP 160,000.00 (ABC: PHP 150,000.00)',
        explanation: 'Awarded amount exceeds ABC.',
        recommended_manual_action: 'Verify BAC Resolution and ABC.',
      },
      {
        warning_code: 'PAYEE_DIFFERS_FROM_WINNING_BIDDER',
        severity: 'warning',
        classification: 'needs_human_review',
        rule_category: 'Confirmed Payee Information',
        affected_field: 'procurement_document_details.payee_name',
        recorded_value: 'Payee: "ABC Corp" vs Winning Bid: "ABC Trading"',
        explanation: 'Payee name differs from winning bidder.',
        recommended_manual_action: 'Verify BIR registration.',
      },
    ],
  });

  assert.ok(report);
  assert.equal(report.is_ai_generated, false);
  assert.equal(report.validation_status, 'errors_found');
  assert.equal(report.summary.total_findings, 2);
  assert.equal(report.summary.definite_error_count, 1);
  assert.equal(report.summary.human_review_count, 1);

  const grouped = groupFindingsByClassification(report.findings);
  assert.equal(grouped.definiteErrors.length, 1);
  assert.equal(grouped.definiteErrors[0].warning_code, 'AWARD_EXCEEDS_ABC');
  assert.equal(grouped.humanReviewItems.length, 1);
  assert.equal(grouped.humanReviewItems[0].warning_code, 'PAYEE_DIFFERS_FROM_WINNING_BIDDER');

  assert.equal(filterValidationFindings(report.findings, 'all').length, 2);
  assert.equal(filterValidationFindings(report.findings, 'definite_error').length, 1);
  assert.equal(filterValidationFindings(report.findings, 'needs_human_review').length, 1);
});

test('normalizeValidationReport handles passed validation with zero findings cleanly', () => {
  const report = normalizeValidationReport({
    procurement_id: 2,
    reference_no: 'CHR-CAR-2026-002',
    validation_status: 'passed',
    findings: [],
  });

  assert.ok(report);
  assert.equal(report.validation_status, 'passed');
  assert.equal(report.summary.total_findings, 0);
  assert.equal(report.summary.definite_error_count, 0);
  assert.equal(report.summary.human_review_count, 0);
  assert.match(report.financial_scope_note, /NOT the remaining balance/i);
});

test('getFindingClassification, getValidationStatusMeta, and getValidationContextLabel handle all variants', () => {
  assert.equal(getFindingClassification({ severity: 'error' }), 'definite_error');
  assert.equal(getFindingClassification({ severity: 'warning' }), 'needs_human_review');
  assert.equal(getValidationStatusMeta('errors_found').label, 'Data Errors Found');
  assert.equal(getValidationStatusMeta('needs_review').label, 'Needs Human Review');
  assert.equal(getValidationStatusMeta('passed').label, 'Validation Passed');
  assert.equal(getValidationContextLabel('burs'), 'BURS Document Preparation');
  assert.equal(getValidationContextLabel('dv'), 'Disbursement Voucher (DV) Preparation');
  assert.equal(getValidationContextLabel('combined_burs_dv'), 'Combined BURS & DV Preparation');
  assert.equal(getValidationContextLabel('general'), 'General Procurement Record');
  assert.equal(normalizeValidationReport(null), null);
});

test('normalizeValidationReport preserves multi-field affected_fields arrays and falls back safely', () => {
  const report = normalizeValidationReport({
    procurement_id: 5,
    reference_no: 'CHR-CAR-2026-005',
    findings: [
      {
        warning_code: 'SAVINGS_MISMATCH',
        severity: 'error',
        classification: 'definite_error',
        rule_category: 'Savings Verification',
        affected_field: 'procurements.savings',
        affected_fields: ['procurements.savings', 'procurements.abc', 'procurements.awarded_amount'],
        recorded_value: 'PHP 1,000.00 (Expected ABC − Awarded: PHP 7,500.00)',
        explanation: 'Stored savings does not match ABC minus Awarded Amount.',
        recommended_manual_action: 'Reconcile stored savings manually.',
      },
      {
        warning_code: 'DOC_UTILIZATION_DIFFERS_FROM_AWARD',
        severity: 'warning',
        classification: 'needs_human_review',
        rule_category: 'Document Amount Reconciliation',
        affected_fields: ['procurement_document_details.utilization_amount', 'procurements.awarded_amount'],
        recorded_value: 'BURS: PHP 100,000.00 vs Awarded: PHP 142,500.00',
        explanation: 'BURS utilization differs from awarded amount.',
        recommended_manual_action: 'Verify whether partial billing applies.',
      },
    ],
  });

  assert.ok(report);
  assert.deepEqual(report.findings[0].affected_fields, [
    'procurements.savings',
    'procurements.abc',
    'procurements.awarded_amount',
  ]);
  assert.equal(report.findings[1].affected_field, 'procurement_document_details.utilization_amount');
  assert.deepEqual(report.findings[1].affected_fields, [
    'procurement_document_details.utilization_amount',
    'procurements.awarded_amount',
  ]);
});
