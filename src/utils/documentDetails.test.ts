import test from 'node:test';
import assert from 'node:assert/strict';
import {
  createEmptyDocumentDetailsForm,
  hydrateDocumentDetailsForm,
  buildDocumentDetailsPayload,
  calculateSuggestedTaxBreakdown,
  getMissingDocumentFields,
} from './documentDetails';

test('createEmptyDocumentDetailsForm leaves all codes, taxes, and signatories blank without fabricating data', () => {
  const empty = createEmptyDocumentDetailsForm();
  assert.equal(empty.fund_cluster, '');
  assert.equal(empty.uacs_object_code, '');
  assert.equal(empty.tin_or_employee_no, '');
  assert.equal(empty.tax_applicable, '');
  assert.equal(empty.dv_approver_name, '');
  assert.equal(empty.payee_confirmed, false);
  assert.equal(empty.amount_confirmed, false);
  assert.equal(empty.signatories_confirmed, false);
});

test('hydrateDocumentDetailsForm and buildDocumentDetailsPayload preserve leading zeroes and convert blanks to null', () => {
  const saved = {
    burs_serial_no: '01-2026-00045',
    fund_cluster: '01',
    tin_or_employee_no: '000-123-456-000',
    uacs_object_code: '0502030100',
    mfo_pap: '0000010000',
    dv_number: '101-26-11-508',
    utilization_amount: 142500,
    gross_payment_amount: null,
    tax_applicable: true,
    tax_classification: 'VAT',
    check_ada_reference_no: '00098765',
    payee_confirmed: true,
    amount_confirmed: false,
    signatories_confirmed: false,
  };

  const form = hydrateDocumentDetailsForm(saved);
  assert.equal(form.burs_serial_no, '01-2026-00045');
  assert.equal(form.fund_cluster, '01');
  assert.equal(form.tin_or_employee_no, '000-123-456-000');
  assert.equal(form.uacs_object_code, '0502030100');
  assert.equal(form.utilization_amount, '142500.00');
  assert.equal(form.gross_payment_amount, '');
  assert.equal(form.tax_applicable, 'yes');

  const payload = buildDocumentDetailsPayload(form, 1);
  assert.equal(payload.procurement_id, 1);
  assert.equal(payload.burs_serial_no, '01-2026-00045');
  assert.equal(payload.fund_cluster, '01');
  assert.equal(payload.tin_or_employee_no, '000-123-456-000');
  assert.equal(payload.uacs_object_code, '0502030100');
  assert.equal(payload.check_ada_reference_no, '00098765');
  assert.equal(payload.gross_payment_amount, null);
  assert.equal(payload.dv_approver_name, null);
  assert.equal(payload.tax_applicable, true);
});

test('calculateSuggestedTaxBreakdown matches CHR template formulas for Non-VAT, VAT, and Not Applicable', () => {
  // Non-VAT: Tax Base = Gross (10000), VAT 3% = 300, EWT 2% = 200, Total = 500, Net = 9500
  const nonVat = calculateSuggestedTaxBreakdown('10000', 'Non-VAT');
  assert.ok(nonVat);
  assert.equal(nonVat.tax_base_amount, '10000.00');
  assert.equal(nonVat.vat_withheld_amount, '300.00');
  assert.equal(nonVat.ewt_withheld_amount, '200.00');
  assert.equal(nonVat.total_withholding_amount, '500.00');
  assert.equal(nonVat.net_amount_due, '9500.00');

  // VAT: Gross = 112000 -> Tax Base = 100000, VAT 5% = 5000, EWT 2% = 2000, Total = 7000, Net = 105000
  const vat = calculateSuggestedTaxBreakdown('112000', 'VAT');
  assert.ok(vat);
  assert.equal(vat.tax_base_amount, '100000.00');
  assert.equal(vat.vat_withheld_amount, '5000.00');
  assert.equal(vat.ewt_withheld_amount, '2000.00');
  assert.equal(vat.total_withholding_amount, '7000.00');
  assert.equal(vat.net_amount_due, '105000.00');

  // Not Applicable: Zero tax withheld, Net = Gross
  const noTax = calculateSuggestedTaxBreakdown('50000', 'Not Applicable');
  assert.ok(noTax);
  assert.equal(noTax.total_withholding_amount, '0.00');
  assert.equal(noTax.net_amount_due, '50000.00');

  // Missing or zero amount returns null
  assert.equal(calculateSuggestedTaxBreakdown('', 'VAT'), null);
  assert.equal(calculateSuggestedTaxBreakdown('0', 'Non-VAT'), null);
});

test('getMissingDocumentFields flags incomplete BURS, DV, and confirmation gaps clearly', () => {
  const empty = createEmptyDocumentDetailsForm();
  const emptyCheck = getMissingDocumentFields(empty);
  assert.equal(emptyCheck.isBursComplete, false);
  assert.equal(emptyCheck.isDvComplete, false);
  assert.equal(emptyCheck.isCombinedComplete, false);
  assert.ok(emptyCheck.bursMissing.includes('BURS Serial Number'));
  assert.ok(emptyCheck.dvMissing.includes('DV Number'));
  assert.ok(emptyCheck.confirmationMissing.includes('Confirm Payee Name & Details'));

  // Complete all required BURS + DV + confirmation fields
  const complete = {
    ...empty,
    burs_serial_no: '01-2026-0001',
    burs_date: '2026-11-15',
    fund_cluster: '01',
    payee_name: 'Highland Paper & Office Depot',
    payee_office: 'Baguio Branch',
    payee_address: 'Session Road, Baguio City',
    responsibility_center: '01-001',
    particulars: 'To payment of general office supplies for Q3-Q4.',
    mfo_pap: '100000100001000',
    uacs_object_code: '5020301000',
    utilization_amount: '142500.00',
    dv_number: '101-26-11-508',
    dv_date: '2026-11-16',
    mode_of_payment: 'MDS Check',
    tin_or_employee_no: '000-456-789-000',
    ors_burs_number: '01-2026-0001',
    gross_payment_amount: '142500.00',
    tax_applicable: 'yes',
    tax_classification: 'VAT',
    vat_withheld_amount: '6361.61',
    ewt_withheld_amount: '2544.64',
    total_withholding_amount: '8906.25',
    net_amount_due: '133593.75',
    accounting_account_title: 'Office Supplies Expenses',
    accounting_uacs_code: '5020301000',
    accounting_debit_amount: '142500.00',
    accounting_due_to_bir_amount: '8906.25',
    accounting_cash_in_bank_amount: '133593.75',
    payee_confirmed: true,
    amount_confirmed: true,
    signatories_confirmed: true,
  };

  const fullCheck = getMissingDocumentFields(complete);
  assert.equal(fullCheck.bursMissing.length, 0);
  assert.equal(fullCheck.dvMissing.length, 0);
  assert.equal(fullCheck.confirmationMissing.length, 0);
  assert.equal(fullCheck.isBursComplete, true);
  assert.equal(fullCheck.isDvComplete, true);
  assert.equal(fullCheck.isCombinedComplete, true);
});

test('getExcelExportReadiness scopes missing fields accurately per export type', async () => {
  const { getExcelExportReadiness } = await import('./documentDetails');
  const bursOnlyComplete = {
    ...createEmptyDocumentDetailsForm(),
    burs_serial_no: '01-2026-0001',
    burs_date: '2026-11-15',
    fund_cluster: '01',
    payee_name: 'Highland Paper & Office Depot',
    payee_office: 'Baguio Branch',
    payee_address: 'Session Road, Baguio City',
    responsibility_center: '01-001',
    particulars: 'To payment of general office supplies.',
    mfo_pap: '100000100001000',
    uacs_object_code: '5020301000',
    utilization_amount: '142500.00',
    payee_confirmed: true,
    amount_confirmed: true,
    signatories_confirmed: true,
  };

  const bursStatus = getExcelExportReadiness(bursOnlyComplete, 'burs');
  assert.equal(bursStatus.isComplete, true);
  assert.equal(bursStatus.isDraftRequired, false);

  const dvStatus = getExcelExportReadiness(bursOnlyComplete, 'dv');
  assert.equal(dvStatus.isComplete, false);
  assert.equal(dvStatus.isDraftRequired, true);
  assert.ok(dvStatus.missingFields.includes('DV Number'));

  const combinedStatus = getExcelExportReadiness(bursOnlyComplete, 'combined_burs_dv');
  assert.equal(combinedStatus.isComplete, false);
  assert.equal(combinedStatus.isDraftRequired, true);
});

