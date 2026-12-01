<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/template_mapping.php
 * =============================================================================
 *
 * PURPOSE:
 * Centralized, documented mapping between MySQL (`procurements` +
 * `procurement_document_details`) and the official CHR Excel workbook
 * (`templates/BURs_and_DV.xlsx`).
 *
 * WORKBOOK STRUCTURE & VERIFICATION NOTES:
 * - Worksheet 1: `BURs` — Budget Utilization Request and Status.
 *   Includes merged value ranges beginning at I7 (Payee), I8 (Office), and
 *   I9 (Address), as cited by CHR. Run `php api/documents/inspect_template.php`
 *   after placing `templates/BURs_and_DV.xlsx` in `/templates` to confirm all
 *   exact merged ranges, writable cells, and formula cells on the `BURs` sheet.
 * - Worksheet 2: `DV` — Disbursement Voucher.
 *   Directly inspected against the attached DV worksheet export
 *   (`BURs_and_DV_b405ffae.csv`), which confirmed:
 *     * Labels: Z3 (Fund Cluster), Z5 (Date), Z6 (DV No. : 101-26-11-508),
 *       A8/G9/L9/R9/V9 (Mode of Payment), A10 (Payee), Q10 (TIN/Employee No.),
 *       Z10 (ORS/BURS No.), A12 (Address), A14/Q14/U14/Z14 (Particulars/RC/MFO/Amount),
 *       A17 (To payment of), A27/AA27 (Amount Due), A28..B33 (Box A Supervisor),
 *       A35..AB39 (Box B Accounting Entry), A40..T55 (Boxes C & D Certification/Approval),
 *       A57..A61 (Box E Receipt of Payment & JEV No.).
 *     * Sample / Prefilled Values That MUST Be Cleared on Generated Copies:
 *         - DV!Z6  contains sample `DV No. : 101-26-11-508`
 *         - DV!K9  contains sample `'x'` next to Commercial Check
 *         - DV!T51 contains prefilled signatory `ATTY. ROMEL P. DAGUIMOL`
 *         - DV!T53 contains prefilled position `Regional HR Director`
 * - Worksheet 3 (Hidden): `Copy of Form Responses 1`.
 *   Excluded from exported copies ONLY AFTER scanning all formulas on `BURs`
 *   and `DV` to verify zero cross-sheet formula dependencies reference it.
 *
 * QUESTIONABLE FORMULAS & CHR CONFIRMATION ITEMS (DO NOT SILENTLY OVERWRITE):
 * 1. DV!AK12:AQ24 containsCHR tax instruction notes (Non-VAT 3% + 2% on Gross;
 *    VAT 5% + 2% on Gross/1.12). Confirm with CHR Accounting whether tax lines
 *    should be appended inside the Particulars text block and whether DV!AA27
 *    computes Amount Due via formula or expects confirmed `net_amount_due`.
 * 2. DV Section B (Accounting Entry): CSV inspection revealed `Q37='0'`,
 *    `B38='Due to BIR' | Y38='0.00'`, and `C39='Cash in Bank' | Y39='0.00' | AB39='0.00'`.
 *    Because `AB39` and `Y39` both show `0.00` while Credit header is at `AA36`,
 *    confirm those formula cells via `inspect_template.php` with CHR Accounting
 *    before modifying or replacing any existing formula.
 * 3. Cross-Sheet Dependencies (`DV` -> `BURs`): By default, every mapped cell
 *    sets `'preserve_if_formula' => true` so PhpSpreadsheet will NEVER silently
 *    overwrite a validated Excel formula referencing `BURs`.
 *
 * FORMULA INJECTION & LEADING-ZERO PROTECTION:
 * - Every string cell is written via PhpSpreadsheet `DataType::TYPE_STRING`
 *   using `setCellValueExplicit()` so leading zeroes (e.g. `01`, `000-123-456-000`,
 *   `0502030100`) are retained and user text starting with `=`, `+`, `-`, `@`
 *   can never execute as an Excel formula.
 * - Monetary fields are written with `DataType::TYPE_NUMERIC` only when a
 *   confirmed numeric value exists; missing values remain blank (never invented).
 */

/**
 * Resolves the protected server-side path to the official master Excel template
 * using strict realpath() confinement inside the `/templates` directory.
 * Never accepts user-supplied paths or filenames.
 *
 * @return array{ok: bool, path: string|null, checked: string[], error: string|null}
 */
function resolveMasterTemplatePath() {
    $templatesDir = realpath(__DIR__ . '/../../templates');
    if ($templatesDir === false || !is_dir($templatesDir)) {
        return [
            'ok'      => false,
            'path'    => null,
            'checked' => [],
            'error'   => 'The protected server-side /templates directory was not found.',
        ];
    }

    // Allow either underscore or original spaced filename inside /templates/
    $candidateNames = [
        'BURs_and_DV.xlsx',
        'BURs and DV.xlsx',
    ];

    $checked = [];
    foreach ($candidateNames as $filename) {
        $fullPath = $templatesDir . DIRECTORY_SEPARATOR . $filename;
        $checked[] = 'templates/' . $filename;
        $resolved = realpath($fullPath);
        if (
            $resolved !== false &&
            is_file($resolved) &&
            is_readable($resolved) &&
            strpos($resolved, $templatesDir . DIRECTORY_SEPARATOR) === 0
        ) {
            return [
                'ok'      => true,
                'path'    => $resolved,
                'checked' => $checked,
                'error'   => null,
            ];
        }
    }

    return [
        'ok'      => false,
        'path'    => null,
        'checked' => $checked,
        'error'   => 'Official master Excel template not found. Place a read-only copy of your workbook at templates/BURs_and_DV.xlsx (or templates/BURs and DV.xlsx).',
    ];
}

/**
 * Returns top-level workbook configuration including worksheet names,
 * prefilled sample cells to clear on generated copies, hidden sheets eligible
 * for dependency-checked removal, and questionable formulas flagged for CHR review.
 *
 * @return array<string, mixed>
 */
function getTemplateWorkbookConfig() {
    return [
        'worksheets' => [
            'burs'   => 'BURs',
            'dv'     => 'DV',
            'hidden' => ['Copy of Form Responses 1'],
        ],

        // Supported API export types (combined_burs_dv is prioritized to preserve cross-sheet formulas)
        'supported_export_types' => [
            'combined_burs_dv',
            'burs',
            'dv',
        ],

        // Cells containing sample transaction values or unauthorized prefilled signatories
        // that MUST be cleared on each generated copy (master file is never altered).
        'prefilled_cells_to_clear' => [
            'DV' => [
                // Sample DV number baked into label cell ("DV No. : 101-26-11-508") -> reset to clean label
                ['cell' => 'Z6',  'reset_to' => 'DV No. :', 'reason' => 'Clear sample DV number 101-26-11-508'],
                // Sample Commercial Check selection ('x')
                ['cell' => 'F9',  'reset_to' => '',         'reason' => 'Clear MDS Check selection box'],
                ['cell' => 'K9',  'reset_to' => '',         'reason' => 'Clear prefilled x on Commercial Check'],
                ['cell' => 'Q9',  'reset_to' => '',         'reason' => 'Clear ADA selection box'],
                ['cell' => 'U9',  'reset_to' => '',         'reason' => 'Clear Others selection box'],
                // Unauthorized prefilled Box D signatory data from master template
                ['cell' => 'T51', 'reset_to' => '',         'reason' => 'Clear prefilled signatory ATTY. ROMEL P. DAGUIMOL unless confirmed'],
                ['cell' => 'T53', 'reset_to' => '',         'reason' => 'Clear prefilled position Regional HR Director unless confirmed'],
            ],
        ],

        // Questionable formulas / instructional ranges identified during inspection
        // that require CHR Accounting confirmation before altering.
        'questionable_formulas_requiring_chr_confirmation' => [
            [
                'sheet'  => 'DV',
                'range'  => 'AK12:AQ24',
                'issue'  => 'Side-margin tax instruction notes (Non-VAT 3%+2% on Gross; VAT 5%+2% on Gross/1.12). Confirm with CHR whether these notes should remain hidden outside Print Area or be cleared on exported copies, and whether tax breakdown lines must be appended to Particulars.',
            ],
            [
                'sheet'  => 'DV',
                'range'  => 'AA27',
                'issue'  => 'Amount Due cell displays 0.00 in CSV export. Confirm whether DV!AA27 uses a formula referencing BURs/DV amount and withholding tax cells; generator preserves any formula by default.',
            ],
            [
                'sheet'  => 'DV',
                'range'  => 'Q37, Y38, Y39, AB39',
                'issue'  => 'Accounting Entry (Section B) shows Q37=0, Y38=0.00 (Due to BIR), and both Y39=0.00 and AB39=0.00 on Cash in Bank while Credit header is at AA36. Inspect actual formulas in BURs_and_DV.xlsx with CHR Accounting before overwriting.',
            ],
        ],

        // Non-destructive draft watermark banner cells (written ONLY when exporting an incomplete draft)
        'draft_notice_cells' => [
            'BURs' => 'A1',
            'DV'   => 'A1',
        ],
    ];
}

/**
 * Mapping between `procurement_document_details` + `procurements` fields and
 * cells on the `BURs` (Budget Utilization Request and Status) worksheet.
 *
 * NOTE:
 * Coordinates I7 (Payee), I8 (Office), and I9 (Address) match the merged value
 * ranges cited from the real workbook. All other BURs coordinates below follow
 * the standard CHR-CAR GAM Appendix 14 grid and MUST be verified against your
 * local `templates/BURs_and_DV.xlsx` using `php api/documents/inspect_template.php`.
 *
 * Every entry includes:
 * - `cell`: Top-left cell coordinate of the target/merged range
 * - `type`: 'string' | 'numeric' | 'date_string' | 'label_prefix'
 * - `preserve_if_formula`: true => never overwrite if the template cell holds an Excel formula
 * - `verification`: tracks whether verified from attached CSV or pending local XLSX inspection
 *
 * @return array<string, array<string, mixed>>
 */
function getBursTemplateCellMapping() {
    return [
        // Header block (Serial No., Date, Fund Cluster)
        'burs_serial_no' => [
            'cell'                => 'AC3',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Serial No. (VARCHAR preserves leading zeroes)',
        ],
        'burs_date' => [
            'cell'                => 'AC4',
            'type'                => 'date_string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Date (YYYY-MM-DD formatted for display)',
        ],
        'fund_cluster' => [
            'cell'                => 'AC5',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Fund Cluster code (VARCHAR preserves leading zeroes like 01)',
        ],

        // Payee merged value areas confirmed by CHR: I7, I8, I9
        'payee_name' => [
            'cell'                => 'I7',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'user_cited_confirm_in_xlsx',
            'notes'               => 'Merged value area starting at I7 for confirmed Payee Name',
        ],
        'payee_office' => [
            'cell'                => 'I8',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'user_cited_confirm_in_xlsx',
            'notes'               => 'Merged value area starting at I8 for Payee Office',
        ],
        'payee_address' => [
            'cell'                => 'I9',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'user_cited_confirm_in_xlsx',
            'notes'               => 'Merged value area starting at I9 for Payee Address',
        ],

        // Line-item obligation table (Responsibility Center, Particulars, MFO/PAP, UACS, Amount)
        'responsibility_center' => [
            'cell'                => 'A13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Responsibility Center code (string)',
        ],
        'particulars' => [
            'cell'                => 'F13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Payment/utilization Particulars',
        ],
        'mfo_pap' => [
            'cell'                => 'U13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'MFO/PAP code (string preserves leading zeroes)',
        ],
        'uacs_object_code' => [
            'cell'                => 'Y13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'UACS Object Code (string preserves leading zeroes)',
        ],
        'utilization_amount' => [
            'cell'                => 'AC13',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Confirmed BURS utilization amount (numeric; Total row formula preserved)',
        ],

        // Authorized Signatory Printed Names & Positions (Confirmed Separately; NO electronic signatures)
        'burs_cert_a_name' => [
            'cell'                => 'F32',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Box A Printed Name (Requesting Office) — written only if confirmed',
        ],
        'burs_cert_a_position' => [
            'cell'                => 'F34',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Box A Position — written only if confirmed',
        ],
        'burs_cert_b_name' => [
            'cell'                => 'V32',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Box B Printed Name (Budget Unit) — written only if confirmed',
        ],
        'burs_cert_b_position' => [
            'cell'                => 'V34',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'BURS Box B Position — written only if confirmed',
        ],
    ];
}

/**
 * Mapping between `procurement_document_details` + `procurements` fields and
 * cells on the `DV` (Disbursement Voucher) worksheet.
 *
 * Coordinates are grounded directly in the attached DV worksheet structure
 * (`BURs_and_DV_b405ffae.csv`). Every cell defaults to `preserve_if_formula => true`
 * so any existing cross-sheet `=BURs!...` formula on `DV` stays untouched!
 *
 * @return array<string, array<string, mixed>>
 */
function getDvTemplateCellMapping() {
    return [
        // Top-right metadata block (Rows 3, 5, 6 in attached DV CSV)
        'fund_cluster' => [
            'cell'                => 'Z3',
            'type'                => 'label_prefix',
            'prefix'              => 'Fund Cluster : ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'CSV Z3 holds "Fund Cluster :"; preserves if DV!Z3/AC3 uses a BURs formula',
        ],
        'dv_date' => [
            'cell'                => 'Z5',
            'type'                => 'label_prefix',
            'prefix'              => 'Date : ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'CSV Z5 holds "Date :"',
        ],
        'dv_number' => [
            'cell'                => 'Z6',
            'type'                => 'label_prefix',
            'prefix'              => 'DV No. : ',
            'preserve_if_formula' => false, // Z6 contains static sample "DV No. : 101-26-11-508"
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Replaces sample "DV No. : 101-26-11-508" with confirmed DV No.',
        ],

        // Mode of Payment checkboxes (Row 9 in attached DV CSV: F9=MDS, K9=Commercial, Q9=ADA, U9=Others)
        'mode_of_payment_boxes' => [
            'type'                => 'mode_checkbox_group',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'boxes'               => [
                'MDS Check'        => 'F9',
                'Commercial Check' => 'K9',
                'ADA'              => 'Q9',
                'Others'           => 'U9',
            ],
            'other_text_cell'     => 'AC9',
        ],

        // Payee, TIN, ORS/BURS, Address (Rows 10-13 in attached DV CSV)
        'payee_name' => [
            'cell'                => 'E10',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Payee value next to A10 label; preserves cross-sheet formula =BURs!I7 if present',
        ],
        'tin_or_employee_no' => [
            'cell'                => 'Q11',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'TIN/Employee No. value cell below Q10 label (VARCHAR preserves leading zeroes)',
        ],
        'ors_burs_number' => [
            'cell'                => 'Z11',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'ORS/BURS No. value cell below Z10 label; preserves formula if linked to BURs',
        ],
        'payee_address' => [
            'cell'                => 'E12',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Address value next to A12 label; preserves cross-sheet formula =BURs!I9 if present',
        ],

        // Particulars, Responsibility Center, MFO/PAP, Gross Amount (Rows 17-18 in attached DV CSV)
        'particulars' => [
            'cell'                => 'A17',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Particulars area starting at A17 ("To payment of ...")',
        ],
        'responsibility_center' => [
            'cell'                => 'Q17',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Under Q14 Responsibility Center; preserves formula if linked to BURs',
        ],
        'mfo_pap' => [
            'cell'                => 'U17',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Under U14 MFO/PAP; preserves formula if linked to BURs',
        ],
        'gross_payment_amount' => [
            'cell'                => 'AA18',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Numeric amount next to currency symbol at Z18; preserves formula if linked to BURs',
        ],

        // Confirmed Net Amount Due (Row 27: A27="Amount Due", Z27=₱, AA27=value/formula)
        'net_amount_due' => [
            'cell'                => 'AA27',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Preserves formula in AA27 if workbook calculates it; writes confirmed net amount only if AA27 is not a formula',
        ],

        // Box B: Accounting Entry (Rows 36-39 in attached DV CSV)
        'accounting_account_title' => [
            'cell'                => 'A37',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Primary Debit Account Title below A36 header',
        ],
        'accounting_uacs_code' => [
            'cell'                => 'Q37',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'UACS Code below Q36 header (preserves formula if linked to BURs)',
        ],
        'accounting_debit_amount' => [
            'cell'                => 'V37',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Debit amount under V36 header',
        ],
        'accounting_due_to_bir_amount' => [
            'cell'                => 'AA38',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Due to BIR Credit row 38 (confirm exact column AA38 vs Y38 via inspect_template.php)',
        ],
        'accounting_cash_in_bank_amount' => [
            'cell'                => 'AA39',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'confirm_via_inspect_template',
            'notes'               => 'Cash in Bank Credit row 39 (confirm exact column AA39 vs Y39/AB39 via inspect_template.php)',
        ],

        // Boxes A, C, D Authorized Signatory Printed Names & Positions (Written ONLY when signatories_confirmed = true)
        'dv_supervisor_name' => [
            'cell'                => 'B31',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box A Supervisor printed name above B33 label',
        ],
        'dv_supervisor_position' => [
            'cell'                => 'B32',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box A Supervisor designation above B33 label',
        ],
        'dv_accounting_cert_name' => [
            'cell'                => 'D51',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box C Accounting Unit Printed Name (aligned with row 51)',
        ],
        'dv_accounting_cert_position' => [
            'cell'                => 'D53',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box C Accounting Unit Position (aligned with row 53)',
        ],
        'dv_approver_name' => [
            'cell'                => 'T51',
            'type'                => 'string',
            'preserve_if_formula' => false, // Prefilled ATTY. ROMEL P. DAGUIMOL is cleared first
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box D Approving Officer Printed Name (row 51) — cleared unless confirmed',
        ],
        'dv_approver_position' => [
            'cell'                => 'T53',
            'type'                => 'string',
            'preserve_if_formula' => false,
            'requires_signatory_confirmation' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'DV Box D Approving Officer Position (row 53) — cleared unless confirmed',
        ],

        // Box E: Receipt of Payment & JEV No. (Rows 57-61 in attached DV CSV)
        'jev_number' => [
            'cell'                => 'Z58',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'JEV No. value below Z57 label',
        ],
        'check_ada_reference_no' => [
            'cell'                => 'E58',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Check / ADA No. next to A58 label (VARCHAR preserves leading zeroes)',
        ],
        'payment_date' => [
            'cell'                => 'N58',
            'type'                => 'date_string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Payment Date next to M58 label',
        ],
        'bank_name_account_no' => [
            'cell'                => 'Q59',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Bank Name & Account Number below Q58 label',
        ],
        'receipt_printed_name' => [
            'cell'                => 'U60',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Recipient Printed Name next to Q60 label',
        ],
        'receipt_date' => [
            'cell'                => 'AA60',
            'type'                => 'date_string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Receipt Date next to Z60 label',
        ],
        'receipt_reference' => [
            'cell'                => 'A62',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_dv_csv',
            'notes'               => 'Official Receipt No. & Date / Other Documents below A61 label',
        ],
    ];
}

/**
 * Evaluates missing required fields deterministically on the PHP backend before
 * allowing a non-draft export. Mirrors `getMissingDocumentFields()` on the frontend.
 *
 * @param array|null $details    Saved row from `procurement_document_details` (or null).
 * @param string     $exportType One of 'combined_burs_dv', 'burs', or 'dv'.
 * @return array{
 *   burs_missing: string[],
 *   dv_missing: string[],
 *   confirmation_missing: string[],
 *   required_missing: string[],
 *   is_complete: bool
 * }
 */
function evaluateExportMissingFields($details, $exportType) {
    $d = is_array($details) ? $details : [];
    $hasText = function ($key) use ($d) {
        return isset($d[$key]) && trim((string)$d[$key]) !== '';
    };
    $hasPositiveNum = function ($key) use ($d) {
        return isset($d[$key]) && $d[$key] !== '' && is_numeric($d[$key]) && (float)$d[$key] > 0;
    };
    $hasNonNegativeNum = function ($key) use ($d) {
        return isset($d[$key]) && $d[$key] !== '' && is_numeric($d[$key]) && (float)$d[$key] >= 0;
    };

    $bursMissing = [];
    if (!$hasText('burs_serial_no')) $bursMissing[] = 'BURS Serial Number';
    if (!$hasText('burs_date')) $bursMissing[] = 'BURS Date';
    if (!$hasText('fund_cluster')) $bursMissing[] = 'Fund Cluster';
    if (!$hasText('payee_name')) $bursMissing[] = 'Payee Name';
    if (!$hasText('payee_office')) $bursMissing[] = 'Payee Office';
    if (!$hasText('payee_address')) $bursMissing[] = 'Payee Address';
    if (!$hasText('responsibility_center')) $bursMissing[] = 'Responsibility Center';
    if (!$hasText('particulars')) $bursMissing[] = 'Particulars';
    if (!$hasText('mfo_pap')) $bursMissing[] = 'MFO/PAP';
    if (!$hasText('uacs_object_code')) $bursMissing[] = 'UACS Object Code';
    if (!$hasPositiveNum('utilization_amount')) $bursMissing[] = 'Utilization Amount (> 0)';

    $dvMissing = [];
    if (!$hasText('dv_number')) $dvMissing[] = 'DV Number';
    if (!$hasText('dv_date')) $dvMissing[] = 'DV Date';
    if (!$hasText('mode_of_payment')) {
        $dvMissing[] = 'Mode of Payment';
    } elseif (($d['mode_of_payment'] ?? '') === 'Others' && !$hasText('mode_of_payment_other')) {
        $dvMissing[] = 'Specify Other Mode of Payment';
    }
    if (!$hasText('tin_or_employee_no')) $dvMissing[] = 'TIN / Employee Number';
    if (!$hasText('ors_burs_number')) $dvMissing[] = 'ORS/BURS Number';
    if (!$hasText('payee_name')) $dvMissing[] = 'Payee Name';
    if (!$hasText('payee_address')) $dvMissing[] = 'Payee Address';
    if (!$hasText('particulars')) $dvMissing[] = 'Particulars';
    if (!$hasPositiveNum('gross_payment_amount')) $dvMissing[] = 'Gross Payment Amount (> 0)';

    $taxApp = $d['tax_applicable'] ?? null;
    if ($taxApp === null || $taxApp === '') {
        $dvMissing[] = 'Tax Applicability (Yes/No)';
    } elseif ($taxApp === true || (int)$taxApp === 1) {
        $taxClass = (string)($d['tax_classification'] ?? '');
        if (!in_array($taxClass, ['Non-VAT', 'VAT'], true)) {
            $dvMissing[] = 'Tax Classification (Non-VAT or VAT)';
        }
        if (!$hasNonNegativeNum('vat_withheld_amount')) $dvMissing[] = 'Confirmed VAT/Percentage Withholding';
        if (!$hasNonNegativeNum('ewt_withheld_amount')) $dvMissing[] = 'Confirmed EWT Withholding';
        if (!$hasNonNegativeNum('total_withholding_amount')) $dvMissing[] = 'Confirmed Total Withholding';
    }

    if (!$hasPositiveNum('net_amount_due')) $dvMissing[] = 'Net Amount Due (> 0)';
    if (!$hasText('accounting_account_title')) $dvMissing[] = 'Accounting Entry Account Title';
    if (!$hasText('accounting_uacs_code')) $dvMissing[] = 'Accounting Entry UACS Code';
    if (!$hasPositiveNum('accounting_debit_amount')) $dvMissing[] = 'Accounting Entry Debit Amount';
    if (!$hasPositiveNum('accounting_cash_in_bank_amount')) $dvMissing[] = 'Accounting Entry Cash in Bank Credit';

    $confirmationMissing = [];
    if (empty($d['payee_confirmed'])) $confirmationMissing[] = 'Confirm Payee Name & Details';
    if (empty($d['amount_confirmed'])) $confirmationMissing[] = 'Confirm Utilization & Payable Amounts';
    if (empty($d['signatories_confirmed'])) $confirmationMissing[] = 'Confirm Authorized Signatory Names & Positions';

    $requiredMissing = [];
    if ($exportType === 'burs') {
        $requiredMissing = array_values(array_unique(array_merge($bursMissing, $confirmationMissing)));
    } elseif ($exportType === 'dv') {
        $requiredMissing = array_values(array_unique(array_merge($dvMissing, $confirmationMissing)));
    } else {
        $requiredMissing = array_values(array_unique(array_merge($bursMissing, $dvMissing, $confirmationMissing)));
    }

    return [
        'burs_missing'         => $bursMissing,
        'dv_missing'           => $dvMissing,
        'confirmation_missing' => $confirmationMissing,
        'required_missing'     => $requiredMissing,
        'is_complete'          => count($requiredMissing) === 0,
    ];
}

/**
 * Generates a safe, clean download filename based on the sanitized procurement
 * reference number, export type, and draft status.
 *
 * @param string $referenceNo Procurement reference number (e.g., CHR-CAR-2024-001).
 * @param string $exportType  'combined_burs_dv' | 'burs' | 'dv'.
 * @param bool   $isDraft     True when exporting an incomplete draft.
 * @return string Sanitized `.xlsx` filename.
 */
function buildSanitizedExcelFilename($referenceNo, $exportType, $isDraft = false) {
    $cleanRef = preg_replace('/[^A-Za-z0-9_-]+/', '-', trim((string)$referenceNo));
    $cleanRef = trim((string)$cleanRef, '-_');
    if ($cleanRef === '') {
        $cleanRef = 'CHR-PROCUREMENT';
    }

    $suffixMap = [
        'combined_burs_dv' => 'BURS_DV',
        'burs'             => 'BURS',
        'dv'               => 'DV',
    ];
    $suffix = $suffixMap[$exportType] ?? 'BURS_DV';
    $draftTag = $isDraft ? '_DRAFT' : '';

    return sprintf('%s_%s%s.xlsx', $cleanRef, $suffix, $draftTag);
}
