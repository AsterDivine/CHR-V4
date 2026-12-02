import test from 'node:test';
import assert from 'node:assert/strict';
import {
  DEFAULT_AI_DISCLAIMER,
  AI_ASSISTANCE_MODES,
  AI_RESPONSE_ORIGINS,
  normalizeAiMode,
  mapDocumentTypeToAiContext,
  getAiContextLabel,
  getAiResponseOriginMeta,
  isGeminiUnavailableError,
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

test('normalizeAiMode and getAiResponseOriginMeta distinguish all four review sources clearly', () => {
  assert.equal(normalizeAiMode('offline_demo'), AI_ASSISTANCE_MODES.OFFLINE_DEMO);
  assert.equal(normalizeAiMode('OFFLINE'), AI_ASSISTANCE_MODES.OFFLINE_DEMO);
  assert.equal(normalizeAiMode('online'), AI_ASSISTANCE_MODES.ONLINE);
  assert.equal(normalizeAiMode('unknown'), AI_ASSISTANCE_MODES.ONLINE);

  const liveMeta = getAiResponseOriginMeta(AI_RESPONSE_ORIGINS.LIVE_GEMINI);
  assert.equal(liveMeta.isDemoData, false);
  assert.match(liveMeta.badgeLabel, /Live Google Gemini/i);

  const savedMeta = getAiResponseOriginMeta(AI_RESPONSE_ORIGINS.SAVED_GEMINI_REVIEW);
  assert.equal(savedMeta.isDemoData, true);
  assert.match(savedMeta.badgeLabel, /Saved Gemini.*Demo Data/i);

  const simulatedMeta = getAiResponseOriginMeta(AI_RESPONSE_ORIGINS.SIMULATED_SAMPLE_REVIEW);
  assert.equal(simulatedMeta.isDemoData, true);
  assert.match(simulatedMeta.badgeLabel, /Simulated Sample.*Demo Data/i);

  const rulesMeta = getAiResponseOriginMeta(AI_RESPONSE_ORIGINS.RULE_BASED_VALIDATION_ONLY);
  assert.equal(rulesMeta.isDemoData, false);
  assert.match(rulesMeta.badgeLabel, /Rule-Based.*Not AI/i);
});

test('isGeminiUnavailableError identifies network and API outage errors for Offline Demo offer', () => {
  assert.equal(isGeminiUnavailableError('GEMINI_NETWORK_ERROR', ''), true);
  assert.equal(isGeminiUnavailableError('GEMINI_API_KEY_MISSING', ''), true);
  assert.equal(isGeminiUnavailableError('', 'cURL error: Could not resolve host'), true);
  assert.equal(isGeminiUnavailableError('VALIDATION_ERROR', 'Invalid procurement ID'), false);
});

test('getAiFindingSeverityMeta maps severity values to accessible labels and modifiers', () => {
  assert.equal(getAiFindingSeverityMeta('high').label, 'High Priority');
  assert.equal(getAiFindingSeverityMeta('HIGH').cardModifier, 'is-high');
  assert.equal(getAiFindingSeverityMeta('medium').label, 'Medium Priority');
  assert.equal(getAiFindingSeverityMeta('low').label, 'Low Priority');
  assert.equal(getAiFindingSeverityMeta('unexpected').level, 'info');
});

test('normalizeAiReviewResponse validates complete structured live Gemini payload', () => {
  const normalized = normalizeAiReviewResponse({
    mode: 'online',
    response_origin: 'live_gemini',
    is_ai_generated: true,
    advisory_only: true,
    procurement_id: '7',
    reference_no: 'CHR-CAR-2024-007',
    document_context: 'combined_burs_dv',
    model_used: 'gemini-3.5-flash-lite',
    analyzed_at: '2026-12-01 10:00:00',
    saved_to_offline_demo: true,
    saved_to_offline_demo_message: 'Saved for Offline Demo Mode.',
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
  assert.equal(normalized.mode, 'online');
  assert.equal(normalized.response_origin, 'live_gemini');
  assert.equal(normalized.is_ai_generated, true);
  assert.equal(normalized.is_demo_data, false);
  assert.equal(normalized.saved_to_offline_demo, true);
  assert.equal(normalized.advisory_only, true);
  assert.equal(normalized.disclaimer, DEFAULT_AI_DISCLAIMER);
  assert.equal(normalized.procurement_id, 7);
  assert.equal(normalized.model_used, 'gemini-3.5-flash-lite');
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

test('normalizeAiReviewResponse preserves Offline Demo outdated flag and demonstration provenance', () => {
  const normalized = normalizeAiReviewResponse({
    mode: 'offline_demo',
    response_origin: 'simulated_sample_review',
    has_saved_review: true,
    is_demo_data: true,
    is_outdated: true,
    outdated_reason: 'Procurement record changed in MySQL since this review was saved.',
    procurement_id: 12,
    reference_no: 'CHR-CAR-DEMO-2026-002',
    document_context: 'combined_burs_dv',
    scenario_label: 'Scenario 2: Amount Exceeding Approved Budget (ABC)',
    model_used: 'gemini-3.5-flash-lite (offline sample)',
    captured_at: '2026-12-02 04:45:00',
    summary: 'Awarded amount exceeds ABC.',
    findings: [],
    document_readiness: { missing_fields: [], review_notes: [] },
  });

  assert.ok(normalized);
  assert.equal(normalized.mode, 'offline_demo');
  assert.equal(normalized.response_origin, 'simulated_sample_review');
  assert.equal(normalized.is_demo_data, true);
  assert.equal(normalized.is_ai_generated, false);
  assert.equal(normalized.is_outdated, true);
  assert.match(normalized.outdated_reason, /changed in MySQL/i);
});

test('normalizeAiReviewResponse supports rule_based_validation_only when no saved review exists', () => {
  const normalized = normalizeAiReviewResponse({
    mode: 'offline_demo',
    response_origin: 'rule_based_validation_only',
    has_saved_review: false,
    procurement_id: 99,
    reference_no: 'CHR-CAR-2026-UNMATCHED',
    document_context: 'general',
    deterministic_validation: {
      validation_status: 'definite_errors',
      summary: {
        definite_error_count: 1,
        human_review_count: 0,
        total_findings: 1,
      },
      findings: [
        {
          warning_code: 'AWARD_EXCEEDS_ABC',
          severity: 'error',
          classification: 'definite_error',
          rule_category: 'Budget Ceiling',
          affected_field: 'procurements.awarded_amount',
          affected_fields: ['procurements.awarded_amount', 'procurements.abc'],
          recorded_value: 'PHP 210,000.00 vs ABC PHP 200,000.00',
          explanation: 'Awarded amount exceeds ABC.',
          recommended_manual_action: 'Verify awarded amount and ABC in MySQL.',
        },
      ],
    },
  });

  assert.ok(normalized);
  assert.equal(normalized.has_saved_review, false);
  assert.equal(normalized.response_origin, 'rule_based_validation_only');
  assert.equal(normalized.is_ai_generated, false);
  assert.equal(normalized.summary, '');
  assert.ok(normalized.deterministic_validation);
  assert.equal(normalized.deterministic_validation.findings.length, 1);
  assert.equal(normalized.deterministic_validation.findings[0].warning_code, 'AWARD_EXCEEDS_ABC');
  assert.deepEqual(normalized.deterministic_validation.findings[0].affected_fields, [
    'procurements.awarded_amount',
    'procurements.abc',
  ]);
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
  assert.equal(
    normalizeAiReviewResponse({
      response_origin: 'rule_based_validation_only',
      has_saved_review: false,
      deterministic_validation: null,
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
