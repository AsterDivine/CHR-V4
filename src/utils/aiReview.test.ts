import test from 'node:test';
import assert from 'node:assert/strict';
import {
  DEFAULT_AI_DISCLAIMER,
  mapDocumentTypeToAiContext,
  getAiContextLabel,
  getAiFindingSeverityMeta,
  normalizeAiReviewResponse,
  extractRecommendedActions,
} from './aiReview.js';

test('mapDocumentTypeToAiContext normalizes export document types safely', () => {
  assert.equal(mapDocumentTypeToAiContext('burs'), 'burs');
  assert.equal(mapDocumentTypeToAiContext('DV'), 'dv');
  assert.equal(mapDocumentTypeToAiContext('combined_burs_dv'), 'combined_burs_dv');
  assert.equal(mapDocumentTypeToAiContext('procurement_summary'), 'general');
  assert.equal(mapDocumentTypeToAiContext(''), 'general');
  assert.equal(getAiContextLabel('combined_burs_dv'), 'Combined BURS & DV Export Review');
  assert.equal(getAiContextLabel('general'), 'General Procurement Review');
});

test('getAiFindingSeverityMeta maps severity values to accessible labels and modifiers', () => {
  assert.equal(getAiFindingSeverityMeta('high').label, 'High Priority');
  assert.equal(getAiFindingSeverityMeta('HIGH').cardModifier, 'is-high');
  assert.equal(getAiFindingSeverityMeta('medium').label, 'Medium Priority');
  assert.equal(getAiFindingSeverityMeta('low').label, 'Low Priority');
  assert.equal(getAiFindingSeverityMeta('unexpected').level, 'info');
});

test('normalizeAiReviewResponse validates complete structured Gemini payload', () => {
  const normalized = normalizeAiReviewResponse({
    is_ai_generated: true,
    advisory_only: true,
    procurement_id: '7',
    reference_no: 'CHR-CAR-2024-007',
    document_context: 'combined_burs_dv',
    model_used: 'gemini-4-hydrogen',
    analyzed_at: '2026-12-01 10:00:00',
    sanitization_summary: {
      payload_bytes: 1842,
      excluded_categories: ['Personal names', 'TINs and employee numbers', 'Personal names'],
    },
    deterministic_validation_summary: {
      validation_status: 'definite_errors',
      definite_error_count: 1,
      human_review_count: 2,
    },
    summary: 'This procurement is awarded below ABC, but BURS and DV confirmations remain incomplete.',
    findings: [
      {
        severity: 'high',
        title: 'Stored savings mismatch detected by automated rules',
        explanation: 'Recorded savings differ from ABC minus Awarded Amount.',
        affected_fields: ['procurements.savings', 'procurements.awarded_amount'],
        recommended_action: 'Verify the awarded amount and update stored savings in MySQL manually.',
      },
      {
        severity: 'unknown_level',
        title: 'Manual payee confirmation required',
        explanation: 'Payee confirmation flag is currently false.',
        affected_fields: ['procurement_document_details.payee_confirmed'],
        recommended_action: 'Confirm supplier details against the Notice of Award.',
      },
    ],
    document_readiness: {
      missing_fields: ['BURS Serial Number', 'Payee Confirmation', 'BURS Serial Number'],
      review_notes: ['Complete BURS serial number before generating the official workbook.'],
    },
  });

  assert.ok(normalized);
  assert.equal(normalized.is_ai_generated, true);
  assert.equal(normalized.advisory_only, true);
  assert.equal(normalized.disclaimer, DEFAULT_AI_DISCLAIMER);
  assert.equal(normalized.procurement_id, 7);
  assert.equal(normalized.model_used, 'gemini-4-hydrogen');
  assert.equal(normalized.sanitization_summary.payload_bytes, 1842);
  assert.deepEqual(normalized.sanitization_summary.excluded_categories, [
    'Personal names',
    'TINs and employee numbers',
  ]);
  assert.equal(normalized.findings.length, 2);
  assert.equal(normalized.findings[0].severity, 'high');
  assert.equal(normalized.findings[1].severity, 'info');
  assert.deepEqual(normalized.document_readiness.missing_fields, [
    'BURS Serial Number',
    'Payee Confirmation',
  ]);
  assert.equal(normalized.document_readiness.review_notes.length, 1);
});

test('normalizeAiReviewResponse rejects malformed or incomplete responses', () => {
  assert.equal(normalizeAiReviewResponse(null), null);
  assert.equal(normalizeAiReviewResponse({}), null);
  assert.equal(
    normalizeAiReviewResponse({
      summary: '   ',
      findings: [],
      document_readiness: { missing_fields: [], review_notes: [] },
    }),
    null
  );
  assert.equal(
    normalizeAiReviewResponse({
      summary: 'Valid summary',
      findings: 'not-an-array',
      document_readiness: { missing_fields: [], review_notes: [] },
    }),
    null
  );
  assert.equal(
    normalizeAiReviewResponse({
      summary: 'Valid summary',
      findings: [],
      document_readiness: null,
    }),
    null
  );
});

test('extractRecommendedActions deduplicates actions case-insensitively', () => {
  const actions = extractRecommendedActions([
    { recommended_action: 'Confirm BURS serial number with Budget Unit.' },
    { recommended_action: 'confirm burs serial number with budget unit.' },
    { recommended_action: 'Verify DV withholding tax entries manually.' },
    { recommended_action: '   ' },
  ]);

  assert.deepEqual(actions, [
    'Confirm BURS serial number with Budget Unit.',
    'Verify DV withholding tax entries manually.',
  ]);
});
