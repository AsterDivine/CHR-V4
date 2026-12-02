/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: src/utils/documentDetails.js
 * =============================================================================
 *
 * Pure deterministic utilities for managing BURS (Budget Utilization Request
 * and Status) and DV (Disbursement Voucher) draft details linked to a master
 * procurement record.
 *
 * DESIGN RULES:
 * - Never invent official accounting codes, payment references, tax values,
 *   or signatory names. Blank fields remain empty until explicitly entered.
 * - Preserve leading zeroes in serial numbers, TINs, UACS codes, MFO/PAP,
 *   fund clusters, and payment reference numbers by keeping them as strings.
 * - Perform all tax calculations deterministically using the exact formulas
 *   documented in the official CHR `BURs and DV.csv` template.
 */

export const MODE_OF_PAYMENT_OPTIONS = [
  'MDS Check',
  'Commercial Check',
  'ADA',
  'Others',
];

export const TAX_CLASSIFICATION_OPTIONS = [
  'Not Applicable',
  'Non-VAT',
  'VAT',
];

/**
 * Rounds a finite numeric value to 2 decimal places deterministically.
 *
 * @param {number} value
 * @returns {number}
 */
function roundCurrency(value) {
  return Math.round((value + Number.EPSILON) * 100) / 100;
}

/**
 * Formats a numeric value to a plain fixed 2-decimal string suitable for
 * controlled HTML number/text inputs without commas.
 *
 * @param {number|string|null|undefined} value
 * @returns {string}
 */
export function formatDecimalInput(value) {
  if (value === null || value === undefined || value === '') {
    return '';
  }
  const num = Number(value);
  if (!Number.isFinite(num)) {
    return '';
  }
  return roundCurrency(num).toFixed(2);
}

/**
 * Returns a clean, completely blank BURS/DV draft form state.
 * Intentionally leaves all codes, tax values, and signatories empty so no
 * official government data is ever fabricated.
 *
 * @returns {Record<string, any>}
 */
export function createEmptyDocumentDetailsForm() {
  return {
    // 1. BURS Information
    burs_serial_no: '',
    burs_date: '',
    fund_cluster: '',
    payee_name: '',
    payee_office: '',
    payee_address: '',
    responsibility_center: '',
    particulars: '',
    mfo_pap: '',
    uacs_object_code: '',
    utilization_amount: '',

    // 2. DV Core Information
    dv_number: '',
    dv_date: '',
    mode_of_payment: '',
    mode_of_payment_other: '',
    tin_or_employee_no: '',
    ors_burs_number: '',
    gross_payment_amount: '',

    // 3. Tax Applicability & Confirmed Withholding
    // '' = not yet decided, 'yes' = tax applies, 'no' = no tax deduction
    tax_applicable: '',
    tax_classification: '',
    tax_base_amount: '',
    vat_withheld_amount: '',
    ewt_withheld_amount: '',
    total_withholding_amount: '',
    net_amount_due: '',

    // 4. Accounting Entry Information (DV Section B)
    accounting_account_title: '',
    accounting_uacs_code: '',
    accounting_debit_amount: '',
    accounting_due_to_bir_amount: '',
    accounting_cash_in_bank_amount: '',
    jev_number: '',
    accounting_notes: '',

    // 5. Payment & Receipt Information (DV Section E)
    check_ada_reference_no: '',
    payment_date: '',
    bank_name_account_no: '',
    receipt_reference: '',
    receipt_date: '',
    receipt_printed_name: '',

    // 6. Authorized Signatory Information (Confirmed separately; no e-signatures)
    burs_cert_a_name: '',
    burs_cert_a_position: '',
    burs_cert_b_name: '',
    burs_cert_b_position: '',
    dv_supervisor_name: '',
    dv_supervisor_position: '',
    dv_accounting_cert_name: '',
    dv_accounting_cert_position: '',
    dv_approver_name: '',
    dv_approver_position: '',

    // 7. Explicit Administrative Confirmations
    payee_confirmed: false,
    amount_confirmed: false,
    signatories_confirmed: false,
  };
}

/**
 * Hydrates controlled React form state from a saved `procurement_document_details`
 * MySQL record. Null values become empty strings so inputs remain controlled
 * without inserting fabricated defaults.
 *
 * @param {Record<string, any>|null|undefined} savedDetails
 * @returns {Record<string, any>}
 */
export function hydrateDocumentDetailsForm(savedDetails) {
  const base = createEmptyDocumentDetailsForm();
  if (!savedDetails || typeof savedDetails !== 'object') {
    return base;
  }

  const stringFields = [
    'burs_serial_no',
    'burs_date',
    'fund_cluster',
    'payee_name',
    'payee_office',
    'payee_address',
    'responsibility_center',
    'particulars',
    'mfo_pap',
    'uacs_object_code',
    'dv_number',
    'dv_date',
    'mode_of_payment',
    'mode_of_payment_other',
    'tin_or_employee_no',
    'ors_burs_number',
    'tax_classification',
    'accounting_account_title',
    'accounting_uacs_code',
    'jev_number',
    'accounting_notes',
    'check_ada_reference_no',
    'payment_date',
    'bank_name_account_no',
    'receipt_reference',
    'receipt_date',
    'receipt_printed_name',
    'burs_cert_a_name',
    'burs_cert_a_position',
    'burs_cert_b_name',
    'burs_cert_b_position',
    'dv_supervisor_name',
    'dv_supervisor_position',
    'dv_accounting_cert_name',
    'dv_accounting_cert_position',
    'dv_approver_name',
    'dv_approver_position',
  ];

  const decimalFields = [
    'utilization_amount',
    'gross_payment_amount',
    'tax_base_amount',
    'vat_withheld_amount',
    'ewt_withheld_amount',
    'total_withholding_amount',
    'net_amount_due',
    'accounting_debit_amount',
    'accounting_due_to_bir_amount',
    'accounting_cash_in_bank_amount',
  ];

  for (const field of stringFields) {
    if (savedDetails[field] !== null && savedDetails[field] !== undefined) {
      base[field] = String(savedDetails[field]);
    }
  }

  for (const field of decimalFields) {
    base[field] = formatDecimalInput(savedDetails[field]);
  }

  if (savedDetails.tax_applicable === true || savedDetails.tax_applicable === 1) {
    base.tax_applicable = 'yes';
  } else if (savedDetails.tax_applicable === false || savedDetails.tax_applicable === 0) {
    base.tax_applicable = 'no';
  } else {
    base.tax_applicable = '';
  }

  base.payee_confirmed = Boolean(savedDetails.payee_confirmed);
  base.amount_confirmed = Boolean(savedDetails.amount_confirmed);
  base.signatories_confirmed = Boolean(savedDetails.signatories_confirmed);

  return base;
}

/**
 * Converts controlled React form state into a clean JSON payload for
 * `POST /api/documents/save_document_details.php`.
 * Empty strings are converted to `null` so incomplete drafts do not store
 * misleading empty text or zero amounts, while leading zeroes in VARCHAR codes
 * are strictly preserved.
 *
 * @param {Record<string, any>} formState
 * @param {number|string} procurementId
 * @returns {Record<string, any>}
 */
export function buildDocumentDetailsPayload(formState, procurementId) {
  const trimOrNull = (val) => {
    if (val === null || val === undefined) return null;
    const str = String(val).trim();
    return str === '' ? null : str;
  };

  let taxApplicable = null;
  if (formState.tax_applicable === 'yes') {
    taxApplicable = true;
  } else if (formState.tax_applicable === 'no') {
    taxApplicable = false;
  }

  return {
    procurement_id: Number(procurementId),
    // 1. BURS
    burs_serial_no: trimOrNull(formState.burs_serial_no),
    burs_date: trimOrNull(formState.burs_date),
    fund_cluster: trimOrNull(formState.fund_cluster),
    payee_name: trimOrNull(formState.payee_name),
    payee_office: trimOrNull(formState.payee_office),
    payee_address: trimOrNull(formState.payee_address),
    responsibility_center: trimOrNull(formState.responsibility_center),
    particulars: trimOrNull(formState.particulars),
    mfo_pap: trimOrNull(formState.mfo_pap),
    uacs_object_code: trimOrNull(formState.uacs_object_code),
    utilization_amount: trimOrNull(formState.utilization_amount),
    // 2. DV Core
    dv_number: trimOrNull(formState.dv_number),
    dv_date: trimOrNull(formState.dv_date),
    mode_of_payment: trimOrNull(formState.mode_of_payment),
    mode_of_payment_other:
      formState.mode_of_payment === 'Others'
        ? trimOrNull(formState.mode_of_payment_other)
        : null,
    tin_or_employee_no: trimOrNull(formState.tin_or_employee_no),
    ors_burs_number: trimOrNull(formState.ors_burs_number),
    gross_payment_amount: trimOrNull(formState.gross_payment_amount),
    // 3. Tax & Confirmed Withholding
    tax_applicable: taxApplicable,
    tax_classification: trimOrNull(formState.tax_classification),
    tax_base_amount: trimOrNull(formState.tax_base_amount),
    vat_withheld_amount: trimOrNull(formState.vat_withheld_amount),
    ewt_withheld_amount: trimOrNull(formState.ewt_withheld_amount),
    total_withholding_amount: trimOrNull(formState.total_withholding_amount),
    net_amount_due: trimOrNull(formState.net_amount_due),
    // 4. Accounting Entry
    accounting_account_title: trimOrNull(formState.accounting_account_title),
    accounting_uacs_code: trimOrNull(formState.accounting_uacs_code),
    accounting_debit_amount: trimOrNull(formState.accounting_debit_amount),
    accounting_due_to_bir_amount: trimOrNull(formState.accounting_due_to_bir_amount),
    accounting_cash_in_bank_amount: trimOrNull(formState.accounting_cash_in_bank_amount),
    jev_number: trimOrNull(formState.jev_number),
    accounting_notes: trimOrNull(formState.accounting_notes),
    // 5. Payment & Receipt
    check_ada_reference_no: trimOrNull(formState.check_ada_reference_no),
    payment_date: trimOrNull(formState.payment_date),
    bank_name_account_no: trimOrNull(formState.bank_name_account_no),
    receipt_reference: trimOrNull(formState.receipt_reference),
    receipt_date: trimOrNull(formState.receipt_date),
    receipt_printed_name: trimOrNull(formState.receipt_printed_name),
    // 6. Signatories
    burs_cert_a_name: trimOrNull(formState.burs_cert_a_name),
    burs_cert_a_position: trimOrNull(formState.burs_cert_a_position),
    burs_cert_b_name: trimOrNull(formState.burs_cert_b_name),
    burs_cert_b_position: trimOrNull(formState.burs_cert_b_position),
    dv_supervisor_name: trimOrNull(formState.dv_supervisor_name),
    dv_supervisor_position: trimOrNull(formState.dv_supervisor_position),
    dv_accounting_cert_name: trimOrNull(formState.dv_accounting_cert_name),
    dv_accounting_cert_position: trimOrNull(formState.dv_accounting_cert_position),
    dv_approver_name: trimOrNull(formState.dv_approver_name),
    dv_approver_position: trimOrNull(formState.dv_approver_position),
    // 7. Confirmation Flags
    payee_confirmed: Boolean(formState.payee_confirmed),
    amount_confirmed: Boolean(formState.amount_confirmed),
    signatories_confirmed: Boolean(formState.signatories_confirmed),
  };
}

/**
 * Deterministically calculates suggested withholding tax figures using the
 * exact formulas documented in the official CHR `BURs and DV.csv` template:
 * - Non-VAT: Tax Base = Gross Amount; VAT (Percentage) = 3% of Tax Base; EWT = 2% of Tax Base
 * - VAT:     Tax Base = Gross Amount / 1.12; VAT = 5% of Tax Base; EWT = 2% of Tax Base
 * - Not Applicable: Withholding = 0.00; Net Amount Due = Gross Amount
 *
 * Returns null if grossAmount is missing/invalid or classification is unrecognized.
 * Values are only applied when CHR Personnel explicitly requests the calculation.
 *
 * @param {number|string} grossAmountInput
 * @param {string} taxClassification - 'Not Applicable' | 'Non-VAT' | 'VAT'
 * @returns {{
 *   tax_base_amount: string,
 *   vat_withheld_amount: string,
 *   ewt_withheld_amount: string,
 *   total_withholding_amount: string,
 *   net_amount_due: string,
 *   formulaSummary: string
 * } | null}
 */
export function calculateSuggestedTaxBreakdown(grossAmountInput, taxClassification) {
  if (grossAmountInput === null || grossAmountInput === undefined || String(grossAmountInput).trim() === '') {
    return null;
  }
  const gross = Number(grossAmountInput);
  if (!Number.isFinite(gross) || gross <= 0) {
    return null;
  }

  if (taxClassification === 'Not Applicable') {
    const roundedGross = roundCurrency(gross);
    return {
      tax_base_amount: roundedGross.toFixed(2),
      vat_withheld_amount: '0.00',
      ewt_withheld_amount: '0.00',
      total_withholding_amount: '0.00',
      net_amount_due: roundedGross.toFixed(2),
      formulaSummary: 'No tax deduction applied (Net Amount Due = Gross Payment Amount).',
    };
  }

  if (taxClassification === 'Non-VAT') {
    const taxBase = roundCurrency(gross);
    const vatWithheld = roundCurrency(taxBase * 0.03);
    const ewtWithheld = roundCurrency(taxBase * 0.02);
    const totalWithholding = roundCurrency(vatWithheld + ewtWithheld);
    const netAmountDue = roundCurrency(gross - totalWithholding);
    return {
      tax_base_amount: taxBase.toFixed(2),
      vat_withheld_amount: vatWithheld.toFixed(2),
      ewt_withheld_amount: ewtWithheld.toFixed(2),
      total_withholding_amount: totalWithholding.toFixed(2),
      net_amount_due: netAmountDue.toFixed(2),
      formulaSummary: 'Non-VAT template formula: Tax Base = Gross; VAT 3% + EWT 2%.',
    };
  }

  if (taxClassification === 'VAT') {
    const taxBase = roundCurrency(gross / 1.12);
    const vatWithheld = roundCurrency(taxBase * 0.05);
    const ewtWithheld = roundCurrency(taxBase * 0.02);
    const totalWithholding = roundCurrency(vatWithheld + ewtWithheld);
    const netAmountDue = roundCurrency(gross - totalWithholding);
    return {
      tax_base_amount: taxBase.toFixed(2),
      vat_withheld_amount: vatWithheld.toFixed(2),
      ewt_withheld_amount: ewtWithheld.toFixed(2),
      total_withholding_amount: totalWithholding.toFixed(2),
      net_amount_due: netAmountDue.toFixed(2),
      formulaSummary: 'VAT template formula: Tax Base = Gross / 1.12; VAT 5% + EWT 2%.',
    };
  }

  return null;
}

/**
 * Checks whether a controlled form field contains a non-empty value.
 *
 * @param {any} value
 * @returns {boolean}
 */
function hasText(value) {
  return value !== null && value !== undefined && String(value).trim() !== '';
}

/**
 * Checks whether a monetary input contains a valid non-negative number.
 *
 * @param {any} value
 * @param {boolean} requirePositive
 * @returns {boolean}
 */
function hasValidAmount(value, requirePositive = false) {
  if (!hasText(value)) return false;
  const num = Number(value);
  if (!Number.isFinite(num)) return false;
  return requirePositive ? num > 0 : num >= 0;
}

/**
 * Evaluates which required BURS, DV, and confirmation fields are still missing
 * before final official document export. Incomplete drafts can always be saved,
 * but this checklist gives CHR Personnel full visibility into remaining gaps.
 *
 * @param {Record<string, any>} formState
 * @returns {{
 *   bursMissing: string[],
 *   dvMissing: string[],
 *   confirmationMissing: string[],
 *   isBursComplete: boolean,
 *   isDvComplete: boolean,
 *   isCombinedComplete: boolean
 * }}
 */
export function getMissingDocumentFields(formState) {
  const bursMissing = [];
  const dvMissing = [];
  const confirmationMissing = [];

  // Required BURS fields
  if (!hasText(formState.burs_serial_no)) bursMissing.push('BURS Serial Number');
  if (!hasText(formState.burs_date)) bursMissing.push('BURS Date');
  if (!hasText(formState.fund_cluster)) bursMissing.push('Fund Cluster');
  if (!hasText(formState.payee_name)) bursMissing.push('Payee Name');
  if (!hasText(formState.payee_office)) bursMissing.push('Payee Office');
  if (!hasText(formState.payee_address)) bursMissing.push('Payee Address');
  if (!hasText(formState.responsibility_center)) bursMissing.push('Responsibility Center');
  if (!hasText(formState.particulars)) bursMissing.push('Particulars');
  if (!hasText(formState.mfo_pap)) bursMissing.push('MFO/PAP');
  if (!hasText(formState.uacs_object_code)) bursMissing.push('UACS Object Code');
  if (!hasValidAmount(formState.utilization_amount, true)) {
    bursMissing.push('Utilization Amount (> 0)');
  }

  // Required DV fields
  if (!hasText(formState.dv_number)) dvMissing.push('DV Number');
  if (!hasText(formState.dv_date)) dvMissing.push('DV Date');
  if (!hasText(formState.mode_of_payment)) {
    dvMissing.push('Mode of Payment');
  } else if (
    formState.mode_of_payment === 'Others' &&
    !hasText(formState.mode_of_payment_other)
  ) {
    dvMissing.push('Specify Other Mode of Payment');
  }
  if (!hasText(formState.tin_or_employee_no)) dvMissing.push('TIN / Employee Number');
  if (!hasText(formState.ors_burs_number)) dvMissing.push('ORS/BURS Number');
  if (!hasText(formState.payee_name)) dvMissing.push('Payee Name');
  if (!hasText(formState.payee_address)) dvMissing.push('Payee Address');
  if (!hasText(formState.particulars)) dvMissing.push('Particulars');
  if (!hasValidAmount(formState.gross_payment_amount, true)) {
    dvMissing.push('Gross Payment Amount (> 0)');
  }

  // Tax applicability & confirmed withholding checks
  if (formState.tax_applicable !== 'yes' && formState.tax_applicable !== 'no') {
    dvMissing.push('Tax Applicability (Yes/No)');
  } else if (formState.tax_applicable === 'yes') {
    if (
      formState.tax_classification !== 'Non-VAT' &&
      formState.tax_classification !== 'VAT'
    ) {
      dvMissing.push('Tax Classification (Non-VAT or VAT)');
    }
    if (!hasValidAmount(formState.vat_withheld_amount, false)) {
      dvMissing.push('Confirmed VAT/Percentage Withholding');
    }
    if (!hasValidAmount(formState.ewt_withheld_amount, false)) {
      dvMissing.push('Confirmed EWT Withholding');
    }
    if (!hasValidAmount(formState.total_withholding_amount, false)) {
      dvMissing.push('Confirmed Total Withholding');
    }
  }

  if (!hasValidAmount(formState.net_amount_due, true)) {
    dvMissing.push('Net Amount Due (> 0)');
  }

  // Accounting entry required fields
  if (!hasText(formState.accounting_account_title)) {
    dvMissing.push('Accounting Entry Account Title');
  }
  if (!hasText(formState.accounting_uacs_code)) {
    dvMissing.push('Accounting Entry UACS Code');
  }
  if (!hasValidAmount(formState.accounting_debit_amount, true)) {
    dvMissing.push('Accounting Entry Debit Amount');
  }
  if (!hasValidAmount(formState.accounting_cash_in_bank_amount, true)) {
    dvMissing.push('Accounting Entry Cash in Bank Credit');
  }

  // Separate explicit confirmations required before final export
  if (!formState.payee_confirmed) {
    confirmationMissing.push('Confirm Payee Name & Details');
  }
  if (!formState.amount_confirmed) {
    confirmationMissing.push('Confirm Utilization & Payable Amounts');
  }
  if (!formState.signatories_confirmed) {
    confirmationMissing.push('Confirm Authorized Signatory Names & Positions');
  }

  const isBursComplete = bursMissing.length === 0 && confirmationMissing.length === 0;
  const isDvComplete = dvMissing.length === 0 && confirmationMissing.length === 0;

  return {
    bursMissing,
    dvMissing,
    confirmationMissing,
    isBursComplete,
    isDvComplete,
    isCombinedComplete: isBursComplete && isDvComplete,
  };
}

/**
 * Returns missing required fields specifically for the chosen Excel export type
 * ('combined_burs_dv', 'burs', or 'dv') so the UI knows whether final export is
 * ready or must be clearly identified as an incomplete Draft export.
 *
 * @param {Record<string, any>} formState
 * @param {string} exportType - 'combined_burs_dv' | 'burs' | 'dv'
 * @returns {{
 *   isComplete: boolean,
 *   isDraftRequired: boolean,
 *   missingFields: string[],
 *   bursMissing: string[],
 *   dvMissing: string[],
 *   confirmationMissing: string[]
 * }}
 */
export function getExcelExportReadiness(formState, exportType = 'combined_burs_dv') {
  const check = getMissingDocumentFields(formState || createEmptyDocumentDetailsForm());

  let combinedMissing = [];
  if (exportType === 'burs') {
    combinedMissing = [...check.bursMissing, ...check.confirmationMissing];
  } else if (exportType === 'dv') {
    combinedMissing = [...check.dvMissing, ...check.confirmationMissing];
  } else {
    combinedMissing = [
      ...check.bursMissing,
      ...check.dvMissing,
      ...check.confirmationMissing,
    ];
  }

  const uniqueMissing = Array.from(new Set(combinedMissing));
  const isComplete = uniqueMissing.length === 0;

  return {
    isComplete,
    isDraftRequired: !isComplete,
    missingFields: uniqueMissing,
    bursMissing: check.bursMissing,
    dvMissing: check.dvMissing,
    confirmationMissing: check.confirmationMissing,
  };
}

