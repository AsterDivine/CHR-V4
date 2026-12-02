import React from 'react';
import { formatExportCurrency, getReferenceNumber } from '../utils/exportProcurement.js';
import { getExcelExportReadiness } from '../utils/documentDetails.js';

/**
 * Displays a concise text value or a clear "(Blank — Not Entered)" indicator
 * so CHR Personnel can see exactly which cells will remain blank on export.
 *
 * @param {any} value
 * @returns {string}
 */
function displayExportText(value) {
  if (value === null || value === undefined || String(value).trim() === '') {
    return '— (Blank)';
  }
  return String(value).trim();
}

/**
 * Displays a monetary figure formatted as PHP currency or blank indicator.
 *
 * @param {any} value
 * @returns {string}
 */
function displayExportMoney(value) {
  if (value === null || value === undefined || String(value).trim() === '') {
    return '— (Blank)';
  }
  return formatExportCurrency(value);
}

/**
 * DocumentExportPreview Component
 * Implements the "Preview Document Information" panel on the Export Procurement
 * page, showing the exact values from the BURS/DV draft that will be populated
 * into the generated `.xlsx` workbook.
 *
 * Used by: src/pages/chr/ExportProcurement.jsx
 * Database tables affected: None (read-only preview of synchronized draft state).
 */
export default function DocumentExportPreview({
  procurement,
  draftForm,
  hasSavedDraft,
  hasUnsavedChanges,
  exportType = 'combined_burs_dv',
}) {
  if (!procurement || !draftForm) {
    return null;
  }

  const refNo = getReferenceNumber(procurement);
  const readiness = getExcelExportReadiness(draftForm, exportType);
  const signatoriesConfirmed = Boolean(draftForm.signatories_confirmed);

  const exportTypeLabelMap = {
    combined_burs_dv: 'Combined BURS and DV Workbook (.xlsx)',
    burs: 'Budget Utilization Request and Status — BURS (.xlsx)',
    dv: 'Disbursement Voucher — DV (.xlsx)',
  };
  const exportLabel = exportTypeLabelMap[exportType] || 'Combined BURS and DV Workbook (.xlsx)';

  return (
    <section
      aria-labelledby="doc-export-preview-heading"
      className="gov-card no-print"
      data-testid="document-export-preview"
    >
      <header className="gov-card-header" style={{ flexWrap: 'wrap', gap: '10px' }}>
        <div>
          <h3 id="doc-export-preview-heading">
            Preview Document Information &mdash; {refNo}
          </h3>
          <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '2px' }}>
            Exact values scheduled for export into <strong>{exportLabel}</strong>.
          </p>
        </div>
        <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
          <span
            className={readiness.isComplete ? 'badge badge-published' : 'badge badge-draft'}
          >
            {readiness.isComplete
              ? 'Ready for Official Excel Export'
              : `Incomplete Draft (${readiness.missingFields.length} Missing)`}
          </span>
          {hasUnsavedChanges && (
            <span className="badge badge-review">Unsaved Form Edits</span>
          )}
        </div>
      </header>

      <div className="gov-card-body">
        {hasUnsavedChanges && (
          <div className="notice-box warning" role="alert" style={{ marginBottom: '14px' }}>
            <div>
              <strong>Unsaved Changes Detected:</strong> The PHP Excel generator reads saved MySQL
              records. Click <strong>Save Document Draft</strong> in the Document Information form
              before exporting so your latest edits are included in the downloaded `.xlsx` file.
            </div>
          </div>
        )}

        {!hasSavedDraft && (
          <div className="notice-box info" role="note" style={{ marginBottom: '14px' }}>
            <div>
              <strong>No Saved Document Draft in MySQL Yet:</strong> Save your BURS and DV details
              first to populate the Excel workbook. Missing values are never invented automatically.
            </div>
          </div>
        )}

        {/* BURS Values Preview — Verified against templates/BURs_and_DV.xlsx (sheet2.xml) */}
        {(exportType === 'combined_burs_dv' || exportType === 'burs') && (
          <div className="doc-preview-block">
            <h4 className="export-section-heading">
              BURS Worksheet Values (Verified XLSX Anchors)
            </h4>
            <dl className="export-detail-grid">
              <div className="export-detail-item">
                <dt>BURS Serial No. (Cell AG2)</dt>
                <dd>{displayExportText(draftForm.burs_serial_no)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>BURS Date (Cell AG3)</dt>
                <dd>{displayExportText(draftForm.burs_date)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Fund Cluster (Cell AG4)</dt>
                <dd>{displayExportText(draftForm.fund_cluster)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Payee Name (Cell I7)</dt>
                <dd>{displayExportText(draftForm.payee_name)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Payee Office (Cell I8)</dt>
                <dd>{displayExportText(draftForm.payee_office)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Payee Address (Cell I9)</dt>
                <dd>{displayExportText(draftForm.payee_address)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Responsibility Center (Cell B13)</dt>
                <dd>{displayExportText(draftForm.responsibility_center)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>MFO / PAP (Cell V13)</dt>
                <dd>{displayExportText(draftForm.mfo_pap)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>UACS Object Code (Cell Z13)</dt>
                <dd>{displayExportText(draftForm.uacs_object_code)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Utilization Amount (Cell AL13)</dt>
                <dd><strong>{displayExportMoney(draftForm.utilization_amount)}</strong></dd>
              </div>
              <div className="export-detail-item" style={{ gridColumn: '1 / -1' }}>
                <dt>Particulars (Cell I13)</dt>
                <dd>{displayExportText(draftForm.particulars)}</dd>
              </div>
            </dl>
          </div>
        )}

        {/* DV, Tax, Accounting & Payment Values Preview — Verified against templates/BURs_and_DV.xlsx (sheet3.xml) */}
        {(exportType === 'combined_burs_dv' || exportType === 'dv') && (
          <div className="doc-preview-block" style={{ marginTop: '16px' }}>
            <h4 className="export-section-heading">
              DV Worksheet, Tax, Accounting &amp; Payment Values (Verified XLSX Anchors)
            </h4>
            <dl className="export-detail-grid">
              <div className="export-detail-item">
                <dt>Fund Cluster (Cell AA4)</dt>
                <dd>{displayExportText(draftForm.fund_cluster)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>DV Number (Cell AC6)</dt>
                <dd>{displayExportText(draftForm.dv_number)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>DV Date (Cell AC5)</dt>
                <dd>{displayExportText(draftForm.dv_date)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Mode of Payment (Row 9: G9/L9/R9/V9/AD9)</dt>
                <dd>
                  {draftForm.mode_of_payment === 'Others' && draftForm.mode_of_payment_other
                    ? `Others (${draftForm.mode_of_payment_other})`
                    : displayExportText(draftForm.mode_of_payment)}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>Payee / Address (Cells E10 / E12)</dt>
                <dd>
                  {displayExportText(draftForm.payee_name)} &bull;{' '}
                  {displayExportText(draftForm.payee_address)}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>TIN / Employee No. (Cell R11)</dt>
                <dd>{displayExportText(draftForm.tin_or_employee_no)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>ORS / BURS No. (Cell AA11)</dt>
                <dd>{displayExportText(draftForm.ors_burs_number)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Gross Payment Amount (Cell AC18)</dt>
                <dd>{displayExportMoney(draftForm.gross_payment_amount)}</dd>
              </div>
              <div className="export-detail-item">
                <dt>Tax Applicability / Class (Draft Record)</dt>
                <dd>
                  {draftForm.tax_applicable === 'yes'
                    ? `Applicable (${draftForm.tax_classification || 'Unspecified'})`
                    : draftForm.tax_applicable === 'no'
                    ? 'Not Applicable'
                    : '— (Not Confirmed)'}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>Confirmed Withholding (VAT / EWT / Total)</dt>
                <dd>
                  VAT: {displayExportMoney(draftForm.vat_withheld_amount)} &bull; EWT:{' '}
                  {displayExportMoney(draftForm.ewt_withheld_amount)} &bull; Total:{' '}
                  {displayExportMoney(draftForm.total_withholding_amount)}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>Net Amount Due (Cell AB27 — Formula Preserved)</dt>
                <dd><strong>{displayExportMoney(draftForm.net_amount_due)}</strong></dd>
              </div>
              <div className="export-detail-item">
                <dt>Accounting Entry (C37 / R37=BURs!Z13)</dt>
                <dd>
                  {displayExportText(draftForm.accounting_account_title)} (
                  {displayExportText(draftForm.accounting_uacs_code)})
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>Debit W37 / Due to BIR AC38 / Cash AC39=AB27</dt>
                <dd>
                  Dr: {displayExportMoney(draftForm.accounting_debit_amount)} &bull; BIR:{' '}
                  {displayExportMoney(draftForm.accounting_due_to_bir_amount)} &bull; Cash:{' '}
                  {displayExportMoney(draftForm.accounting_cash_in_bank_amount)}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>Check / ADA Ref (E58) &amp; Date (N58)</dt>
                <dd>
                  {displayExportText(draftForm.check_ada_reference_no)} &bull;{' '}
                  {displayExportText(draftForm.payment_date)}
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>JEV No. (AA58) / Receipt Ref (B61)</dt>
                <dd>
                  JEV: {displayExportText(draftForm.jev_number)} &bull; OR:{' '}
                  {displayExportText(draftForm.receipt_reference)}
                </dd>
              </div>
            </dl>
          </div>
        )}

        {/* Signatories Preview */}
        <div className="doc-preview-block" style={{ marginTop: '16px' }}>
          <h4 className="export-section-heading">
            Authorized Signatory Printed Names{' '}
            <span
              className={signatoriesConfirmed ? 'badge badge-published' : 'badge badge-draft'}
              style={{ marginLeft: '6px' }}
            >
              {signatoriesConfirmed ? 'Confirmed for Print' : 'Unconfirmed — Will Stay Blank'}
            </span>
          </h4>
          {!signatoriesConfirmed ? (
            <p style={{ fontSize: '12.5px', color: 'var(--color-text-muted)', margin: 0 }}>
              Signatory cells will remain blank in the exported Excel copy (prefilled sample names
              in DV!U51/U53 are cleared automatically) until you review and confirm them in Section F above.
            </p>
          ) : (
            <dl className="export-detail-grid">
              <div className="export-detail-item">
                <dt>BURS Box A (Cells G29 / G31)</dt>
                <dd>
                  {displayExportText(draftForm.burs_cert_a_name)} (
                  {displayExportText(draftForm.burs_cert_a_position)})
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>BURS Box B (Cells AA29 / AA31)</dt>
                <dd>
                  {displayExportText(draftForm.burs_cert_b_name)} (
                  {displayExportText(draftForm.burs_cert_b_position)})
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>DV Box A Supervisor (Cells L31 / L32)</dt>
                <dd>
                  {displayExportText(draftForm.dv_supervisor_name)} (
                  {displayExportText(draftForm.dv_supervisor_position)})
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>DV Box C Accounting (Cells E51 / E53)</dt>
                <dd>
                  {displayExportText(draftForm.dv_accounting_cert_name)} (
                  {displayExportText(draftForm.dv_accounting_cert_position)})
                </dd>
              </div>
              <div className="export-detail-item">
                <dt>DV Box D Approver (Cells U51 / U53)</dt>
                <dd>
                  {displayExportText(draftForm.dv_approver_name)} (
                  {displayExportText(draftForm.dv_approver_position)})
                </dd>
              </div>
            </dl>
          )}
        </div>

        <p
          style={{
            marginTop: '14px',
            marginBottom: 0,
            fontSize: '12px',
            color: 'var(--color-text-subtle)',
          }}
        >
          Note: Direct PDF export is not enabled for BURS/DV. Original template formulas
          (<code>BURs!M43</code>, <code>DV!AB27</code>, <code>DV!R37</code>, <code>DV!Z38</code>,{' '}
          <code>DV!Z39</code>, <code>DV!AC39</code>) are preserved untouched without overwriting.
          Open the downloaded <code>.xlsx</code> workbook in Microsoft Excel to verify formulas
          and print or save as PDF. Exporting a document never marks the procurement as paid,
          approved, or completed.
        </p>
      </div>
    </section>
  );
}
