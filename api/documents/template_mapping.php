<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/template_mapping.php
 * =============================================================================
 *
 * PURPOSE:
 * Centralized, workbook-verified mapping between MySQL (`procurements` +
 * `procurement_document_details`) and the authoritative CHR Excel workbook
 * (`BURs_and_DV.xlsx`).
 *
 * AUTHORITATIVE WORKBOOK VERIFICATION (DIRECTLY INSPECTED FROM `BURs_and_DV.xlsx`):
 * Every coordinate below was verified against the actual XLSX XML structure
 * (merged cell ranges, anchors, labels, number formats, and formulas) — NOT
 * from the shifted CSV export (where empty Column A had shifted DV columns
 * left by one column).
 *
 * WORKSHEET INVENTORY IN `BURs_and_DV.xlsx`:
 * 1. `Copy of Form Responses 1` (state: hidden, 1 header row, zero formulas
 *    referencing it from `BURs` or `DV` — safely excluded from generated copies
 *    after dependency verification).
 * 2. `BURs` — Budget Utilization Request and Status (COA GAM 2016 Appendix 14):
 *    - Header value anchors: AG2:AO2 (Serial No.), AG3:AO3 (Date, fmt `mmmm d, yyyy`),
 *      AG4:AO4 (Fund Cluster).
 *    - Payee value anchors: I7:AP7 (Payee), I8:AP8 (Office), I9:AP9 (Address).
 *    - Obligation row 13 anchors:
 *        * B13:H13  -> Responsibility Center (under B10:H11)
 *        * I13:U13  -> Particulars (under I10:U11; prefilled prompt 'To payment of')
 *        * V13:Y13  -> MFO/PAP (under V10:Y11)
 *        * Z13:AK13 -> UACS Object Code/Expenditures (under Z10:AK11; referenced by DV!R37 `=BURs!Z13`)
 *        * AL13:AP13-> Utilization Amount (under AL10:AP11; numeric fmt `#,##0.00`)
 *    - Box A & Box B signatory anchors:
 *        * G29:U29 (Box A Printed Name), G31:U31 (Box A Position)
 *        * AA29:AO29 (Box B Printed Name), AA31:AO31 (Box B Position)
 *    - Existing formula on `BURs`:
 *        * M43 (merged M43:Q43) = `=AI2` (PRESERVED; flagged below for CHR confirmation
 *          because AI2 is a non-anchor slave cell inside AG2:AO2).
 * 3. `DV` — Disbursement Voucher:
 *    - Top-right metadata anchors:
 *        * AA4:AF4 (Fund Cluster value below AA3:AF3 `'Fund Cluster :'`)
 *        * AC5:AF5 (DV Date next to AA5 `'Date :'`, fmt `mmmm d, yyyy`)
 *        * AC6:AF6 (DV No. next to AA6; sample `'DV No. : 101-26-11-508'` in AA6 is reset to `'DV No. :'`)
 *    - Mode of Payment checkboxes (Row 9):
 *        * G9 (MDS Check), L9 (Commercial Check — sample `'x'` cleared),
 *          R9 (ADA), V9 (Others), AD9 (Other mode specification).
 *    - Payee / TIN / ORS-BURS / Address anchors:
 *        * E10:Q11 (Payee), R11:Z11 (TIN/Employee No.), AA11:AF11 (ORS/BURS No.),
 *          E12:AF13 (Address).
 *    - Particulars / RC / MFO / Amount anchors:
 *        * B17:Q17 (Particulars, replaces `'To payment of '`), R17 (Responsibility Center),
 *          V17 (MFO/PAP), AC18:AF18 (Gross Payment Amount, numeric `#,##0.00`, next to AA18 `'₱'`).
 *    - Original formulas on `DV` (ALL PRESERVED — NEVER overwritten without CHR confirmation):
 *        * AB27 (AB27:AF27) = `=AC18+AC20` (Amount Due, next to AA27 `'₱'`)
 *        * R37  (R37:U37)   = `=BURs!Z13`  (Section B UACS Code linked to BURS UACS cell)
 *        * Z38              = `=AC18`      (Section B row 38 Debit column)
 *        * Z39              = `=AC19`      (Section B row 39 Debit column)
 *        * AC39 (AC39:AE39) = `=AB27`      (Section B row 39 Cash in Bank Credit)
 *    - Prefilled sample / unauthorized signatory cells cleared on every generated copy:
 *        * DV!AA6  ('DV No. : 101-26-11-508' -> 'DV No. :')
 *        * DV!L9   ('x' -> '')
 *        * DV!U51  ('ATTY. ROMEL P. DAGUIMOL' -> '')
 *        * DV!U53  ('Regional HR Director' -> '')
 *
 * SECURITY & INTEGRITY:
 * - Supports storing the master template OUTSIDE the publicly accessible web
 *   directory via the server-side `CHR_EXCEL_TEMPLATE_PATH` environment variable.
 * - Writes all strings via `DataType::TYPE_STRING` to preserve leading zeroes
 *   and prevent Excel formula injection (`=`, `+`, `-`, `@`).
 * - Writes confirmed monetary values via `DataType::TYPE_NUMERIC`; never invents
 *   missing amounts, tax rates, accounting codes, or signatory names.
 */

/**
 * Loads a single server-side environment variable safely from OS environment
 * first, falling back to the gitignored project-root `.env` file without
 * overriding already-set server environment variables.
 *
 * @param string $varName Environment variable name to look up.
 * @return string Trimmed value or empty string if unset.
 */
function readTemplateServerEnv($varName) {
    $val = getenv($varName);
    if ($val !== false && trim((string)$val) !== '') {
        return trim((string)$val);
    }
    if (isset($_ENV[$varName]) && trim((string)$_ENV[$varName]) !== '') {
        return trim((string)$_ENV[$varName]);
    }
    if (isset($_SERVER[$varName]) && trim((string)$_SERVER[$varName]) !== '') {
        return trim((string)$_SERVER[$varName]);
    }

    // Safe fallback to project-root .env file (never exposed to browser)
    $envFile = __DIR__ . '/../../.env';
    if (!is_file($envFile) || !is_readable($envFile)) {
        return '';
    }

    $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return '';
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '#') === 0) {
            continue;
        }
        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $eqPos));
        if ($key !== $varName) {
            continue;
        }
        $rawVal = trim(substr($trimmed, $eqPos + 1));
        if (
            strlen($rawVal) >= 2 &&
            (
                ($rawVal[0] === '"' && $rawVal[strlen($rawVal) - 1] === '"') ||
                ($rawVal[0] === "'" && $rawVal[strlen($rawVal) - 1] === "'")
            )
        ) {
            $rawVal = substr($rawVal, 1, -1);
        }
        return trim($rawVal);
    }

    return '';
}

/**
 * Resolves the protected server-side path to the official master Excel template.
 *
 * Resolution priority (never accepts HTTP/user-supplied paths):
 * 1. Explicit server-side `CHR_EXCEL_TEMPLATE_PATH` environment variable
 *    (recommended for storing the master workbook outside the webroot, e.g.,
 *    `/var/chr_private_templates/BURs_and_DV.xlsx` or `C:\chr_private\BURs_and_DV.xlsx`).
 * 2. Automatic private sibling directory outside project webroot
 *    (`../chr_private_templates/BURs_and_DV.xlsx`), if present.
 * 3. Protected project `/templates` directory (`templates/BURs_and_DV.xlsx` or
 *    `templates/BURs and DV.xlsx`), confined via `realpath()` boundary check.
 *
 * @return array{
 *   ok: bool,
 *   path: string|null,
 *   source: string,
 *   checked: string[],
 *   error: string|null
 * }
 */
function resolveMasterTemplatePath() {
    $checked = [];

    // 1. Check explicit server-configured path (allows storage outside public webroot)
    $configuredPath = readTemplateServerEnv('CHR_EXCEL_TEMPLATE_PATH');
    if ($configuredPath !== '') {
        // Reject null bytes or malformed paths
        if (strpos($configuredPath, "\0") !== false) {
            return [
                'ok'      => false,
                'path'    => null,
                'source'  => 'env:CHR_EXCEL_TEMPLATE_PATH',
                'checked' => ['CHR_EXCEL_TEMPLATE_PATH (invalid)'],
                'error'   => 'CHR_EXCEL_TEMPLATE_PATH contains invalid characters.',
            ];
        }

        // Resolve relative configured path against project root, or keep absolute path as-is
        $projectRoot = realpath(__DIR__ . '/../../');
        $isAbsolute  = (bool)preg_match('/^(?:[A-Za-z]:[\\\\\\/]|[\\\\\\/])/', $configuredPath);
        $candidate   = $isAbsolute
            ? $configuredPath
            : (($projectRoot ?: (__DIR__ . '/../..')) . DIRECTORY_SEPARATOR . $configuredPath);

        $checked[] = 'CHR_EXCEL_TEMPLATE_PATH';
        $resolved  = realpath($candidate);

        if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
            return [
                'ok'      => false,
                'path'    => null,
                'source'  => 'env:CHR_EXCEL_TEMPLATE_PATH',
                'checked' => $checked,
                'error'   => 'The workbook configured in CHR_EXCEL_TEMPLATE_PATH was not found or is not readable by PHP.',
            ];
        }

        // Strictly require an .xlsx extension
        if (strtolower((string)pathinfo($resolved, PATHINFO_EXTENSION)) !== 'xlsx') {
            return [
                'ok'      => false,
                'path'    => null,
                'source'  => 'env:CHR_EXCEL_TEMPLATE_PATH',
                'checked' => $checked,
                'error'   => 'CHR_EXCEL_TEMPLATE_PATH must point to a valid .xlsx Excel workbook.',
            ];
        }

        return [
            'ok'      => true,
            'path'    => $resolved,
            'source'  => 'env:CHR_EXCEL_TEMPLATE_PATH',
            'checked' => $checked,
            'error'   => null,
        ];
    }

    // 2. Check optional sibling private directory outside the project webroot
    $projectRoot = realpath(__DIR__ . '/../../');
    $candidateNames = [
        'BURs_and_DV.xlsx',
        'BURs and DV.xlsx',
    ];

    if ($projectRoot !== false) {
        $outsidePrivateDir = realpath(dirname($projectRoot) . DIRECTORY_SEPARATOR . 'chr_private_templates');
        if ($outsidePrivateDir !== false && is_dir($outsidePrivateDir)) {
            foreach ($candidateNames as $filename) {
                $fullPath = $outsidePrivateDir . DIRECTORY_SEPARATOR . $filename;
                $checked[] = '../chr_private_templates/' . $filename;
                $resolved = realpath($fullPath);
                if (
                    $resolved !== false &&
                    is_file($resolved) &&
                    is_readable($resolved) &&
                    strpos($resolved, $outsidePrivateDir . DIRECTORY_SEPARATOR) === 0
                ) {
                    return [
                        'ok'      => true,
                        'path'    => $resolved,
                        'source'  => 'outside_webroot:../chr_private_templates',
                        'checked' => $checked,
                        'error'   => null,
                    ];
                }
            }
        }
    }

    // 3. Fallback to protected local `/templates` directory inside the project
    $templatesDir = realpath(__DIR__ . '/../../templates');
    if ($templatesDir === false || !is_dir($templatesDir)) {
        return [
            'ok'      => false,
            'path'    => null,
            'source'  => 'none',
            'checked' => $checked,
            'error'   => 'No master Excel template found. Set CHR_EXCEL_TEMPLATE_PATH to a private directory outside the webroot or place BURs_and_DV.xlsx inside /templates.',
        ];
    }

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
                'source'  => 'project_templates',
                'checked' => $checked,
                'error'   => null,
            ];
        }
    }

    return [
        'ok'      => false,
        'path'    => null,
        'source'  => 'none',
        'checked' => $checked,
        'error'   => 'Official master Excel template not found. Configure CHR_EXCEL_TEMPLATE_PATH (recommended outside public webroot) or place BURs_and_DV.xlsx in /templates.',
    ];
}

/**
 * Returns top-level workbook configuration including worksheet names,
 * prefilled sample cells to clear on generated copies, hidden sheets eligible
 * for dependency-checked removal, and questionable original formulas flagged
 * for CHR Accounting/Budget confirmation.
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

        // Supported API export types (combined_burs_dv is prioritized to preserve DV!R37 =BURs!Z13)
        'supported_export_types' => [
            'combined_burs_dv',
            'burs',
            'dv',
        ],

        // Exact workbook-verified cells containing sample transaction values or unauthorized
        // prefilled signatories that MUST be cleared on each generated copy (master file is never altered).
        'prefilled_cells_to_clear' => [
            'DV' => [
                // Sample DV number baked into label cell AA6 ("DV No. : 101-26-11-508") -> reset to clean label
                ['cell' => 'AA6', 'reset_to' => 'DV No. :', 'reason' => 'Clear sample DV number 101-26-11-508 while preserving label'],
                ['cell' => 'AC6', 'reset_to' => '',         'reason' => 'Clear DV number value range AC6:AF6 before writing confirmed DV No.'],
                // Mode of Payment checkboxes on Row 9 (L9 contains prefilled sample 'x' on Commercial Check)
                ['cell' => 'G9',  'reset_to' => '',         'reason' => 'Clear MDS Check box'],
                ['cell' => 'L9',  'reset_to' => '',         'reason' => 'Clear prefilled sample x on Commercial Check'],
                ['cell' => 'R9',  'reset_to' => '',         'reason' => 'Clear ADA box'],
                ['cell' => 'V9',  'reset_to' => '',         'reason' => 'Clear Others box'],
                ['cell' => 'AD9', 'reset_to' => '',         'reason' => 'Clear Others specify area'],
                // Unauthorized prefilled Box D signatory data from master template (U51:AF52 & U53:AF53)
                ['cell' => 'U51', 'reset_to' => '',         'reason' => 'Clear prefilled signatory ATTY. ROMEL P. DAGUIMOL unless confirmed'],
                ['cell' => 'U53', 'reset_to' => '',         'reason' => 'Clear prefilled position Regional HR Director unless confirmed'],
            ],
        ],

        // Questionable original formulas & side notes discovered during direct XLSX XML inspection.
        // These are STRICTLY PRESERVED on export until CHR explicitly confirms whether to modify them.
        'questionable_formulas_requiring_chr_confirmation' => [
            [
                'sheet'   => 'BURs',
                'cell'    => 'M43 (merged M43:Q43)',
                'formula' => '=AI2',
                'issue'   => 'BURs!M43 references AI2, which is a non-anchor slave cell inside merged range AG2:AO2 (Serial No. anchor is AG2), causing Excel to evaluate M43 as 0. Preserved untouched pending CHR Budget Unit confirmation to update to =AG2.',
            ],
            [
                'sheet'   => 'DV',
                'cell'    => 'AB27 (merged AB27:AF27)',
                'formula' => '=AC18+AC20',
                'issue'   => 'Amount Due adds AC18 (Gross Payment) + AC20 (currently blank). Confirm with CHR Accounting whether negative withholding tax should be entered in AC20 or whether AB27 should remain formula-driven.',
            ],
            [
                'sheet'   => 'DV',
                'cell'    => 'Z38 (=AC18), Z39 (=AC19), AC39 (=AB27)',
                'formula' => 'Z38:=AC18 | Z39:=AC19 | AC39:=AB27',
                'issue'   => 'In DV Section B (Accounting Entry), Z38 and Z39 lie in the Debit column (W36:AA36) on the Credit rows ("Due to BIR" and "Cash in Bank") while AC39 (=AB27) lies in the Credit column (AB36:AF36). All original formulas are preserved pending CHR Accounting confirmation.',
            ],
            [
                'sheet'   => 'DV',
                'cell'    => 'R37 (merged R37:U37)',
                'formula' => '=BURs!Z13',
                'issue'   => 'Cross-sheet reference pulling UACS Object Code from BURs!Z13 (anchor of Z13:AK13). Preserved automatically; combined BURS+DV export keeps this formula live.',
            ],
            [
                'sheet'   => 'DV',
                'cell'    => 'AL12:BA24',
                'formula' => '(Static tax instruction notes)',
                'issue'   => 'Side-margin tax formula notes (Non-VAT 3%+2% on Gross; VAT 5%+2% on Gross/1.12) sit to the right of the voucher grid (cols B..AF). Preserved untouched; confirm with CHR whether to keep outside print area.',
            ],
        ],
    ];
}

/**
 * Authoritative mapping between `procurement_document_details` fields and
 * verified merged-cell anchors on the `BURs` worksheet of `BURs_and_DV.xlsx`.
 *
 * Every entry includes:
 * - `cell`: Exact top-left anchor of the merged range (or unmerged writable cell)
 * - `merged_range`: Verified merged cell span in `BURs_and_DV.xlsx` (or null if unmerged)
 * - `type`: 'string' | 'numeric' | 'date_string'
 * - `preserve_if_formula`: true => never overwrite an existing Excel formula
 * - `requires_signatory_confirmation`: true => only written when `signatories_confirmed = 1`
 * - `verification`: 'verified_from_xlsx'
 *
 * @return array<string, array<string, mixed>>
 */
function getBursTemplateCellMapping() {
    return [
        // Top-right header block (Rows 2-4, value ranges AG2:AO2, AG3:AO3, AG4:AO4)
        'burs_serial_no' => [
            'cell'                => 'AG2',
            'merged_range'        => 'AG2:AO2',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AG2:AO2 next to Z2:AC2 "Serial No." (VARCHAR preserves leading zeroes)',
        ],
        'burs_date' => [
            'cell'                => 'AG3',
            'merged_range'        => 'AG3:AO3',
            'type'                => 'date_string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AG3:AO3 next to Z3:AA3 "Date:" (formatted mmmm d, yyyy)',
        ],
        'fund_cluster' => [
            'cell'                => 'AG4',
            'merged_range'        => 'AG4:AO4',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AG4:AO4 next to Z4:AD4 "Fund Cluster:" (preserves leading zeroes like 01)',
        ],

        // Payee merged value areas (Rows 7-9: I7:AP7, I8:AP8, I9:AP9)
        'payee_name' => [
            'cell'                => 'I7',
            'merged_range'        => 'I7:AP7',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of I7:AP7 next to B7:H7 "Payee"',
        ],
        'payee_office' => [
            'cell'                => 'I8',
            'merged_range'        => 'I8:AP8',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of I8:AP8 next to B8:H8 "Office"',
        ],
        'payee_address' => [
            'cell'                => 'I9',
            'merged_range'        => 'I9:AP9',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of I9:AP9 next to B9:H9 "Address"',
        ],

        // Obligation line-item table Row 13 (Headers at B10:H11, I10:U11, V10:Y11, Z10:AK11, AL10:AP11)
        'responsibility_center' => [
            'cell'                => 'B13',
            'merged_range'        => 'B13:H13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of B13:H13 under B10:H11 "Responsibility Center"',
        ],
        'particulars' => [
            'cell'                => 'I13',
            'merged_range'        => 'I13:U13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of I13:U13 under I10:U11 "Particulars" (replaces prompt "To payment of"; wrapText enabled)',
        ],
        'mfo_pap' => [
            'cell'                => 'V13',
            'merged_range'        => 'V13:Y13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of V13:Y13 under V10:Y11 "MFO/PAP" (preserves leading zeroes)',
        ],
        'uacs_object_code' => [
            'cell'                => 'Z13',
            'merged_range'        => 'Z13:AK13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of Z13:AK13 under Z10:AK11 "UACS Object Code/Expenditures" (referenced by DV!R37 =BURs!Z13)',
        ],
        'utilization_amount' => [
            'cell'                => 'AL13',
            'merged_range'        => 'AL13:AP13',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AL13:AP13 under AL10:AP11 "Amount" (numeric format #,##0.00)',
        ],

        // Box A & Box B Authorized Signatory Printed Names & Positions (Confirmed Separately; NO e-signatures)
        'burs_cert_a_name' => [
            'cell'                            => 'G29',
            'merged_range'                    => 'G29:U29',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of G29:U29 next to B29:F29 "Printed Name:" (Box A)',
        ],
        'burs_cert_a_position' => [
            'cell'                            => 'G31',
            'merged_range'                    => 'G31:U31',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of G31:U31 next to B31:D31 "Position:" (Box A)',
        ],
        'burs_cert_b_name' => [
            'cell'                            => 'AA29',
            'merged_range'                    => 'AA29:AO29',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of AA29:AO29 next to V29:Z29 "Printed Name:" (Box B)',
        ],
        'burs_cert_b_position' => [
            'cell'                            => 'AA31',
            'merged_range'                    => 'AA31:AO31',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of AA31:AO31 next to V31:X31 "Position:" (Box B)',
        ],
    ];
}

/**
 * Authoritative mapping between `procurement_document_details` fields and
 * verified merged-cell anchors on the `DV` worksheet of `BURs_and_DV.xlsx`.
 *
 * Every coordinate accounts for empty Column A in the real XLSX workbook
 * (correcting the 1-column leftward shift from the earlier CSV export) and
 * protects every original workbook formula (`AB27`, `R37`, `Z38`, `Z39`, `AC39`).
 *
 * @return array<string, array<string, mixed>>
 */
function getDvTemplateCellMapping() {
    return [
        // Top-right metadata block (Rows 3-6: AA3:AF3 label -> AA4:AF4 value; AA5 label -> AC5:AF5 value; AA6 label -> AC6:AF6 value)
        'fund_cluster' => [
            'cell'                => 'AA4',
            'merged_range'        => 'AA4:AF4',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AA4:AF4 value box directly beneath AA3:AF3 "Fund Cluster :" (preserves AA3 label)',
        ],
        'dv_date' => [
            'cell'                => 'AC5',
            'merged_range'        => 'AC5:AF5',
            'type'                => 'date_string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AC5:AF5 value box next to AA5 "Date :" (preserves AA5 label; fmt mmmm d, yyyy)',
        ],
        'dv_number' => [
            'cell'                => 'AC6',
            'merged_range'        => 'AC6:AF6',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AC6:AF6 center-aligned value box next to cleaned AA6 "DV No. :" (preserves leading zeroes)',
        ],

        // Mode of Payment square checkboxes on Row 9 (G9=MDS, L9=Commercial [sample x cleared], R9=ADA, V9=Others)
        'mode_of_payment_boxes' => [
            'type'                => 'mode_checkbox_group',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'boxes'               => [
                'MDS Check'        => 'G9',
                'Commercial Check' => 'L9',
                'ADA'              => 'R9',
                'Others'           => 'V9',
            ],
            'other_text_cell'     => 'AD9',
            'notes'               => 'Verified bordered checkbox cells G9, L9, R9, V9; Other specification written to AD9 right of W9:AC9',
        ],

        // Payee, TIN/Employee No., ORS/BURS No., Address (Rows 10-13)
        'payee_name' => [
            'cell'                => 'E10',
            'merged_range'        => 'E10:Q11',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of E10:Q11 next to B10:D11 "Payee"',
        ],
        'tin_or_employee_no' => [
            'cell'                => 'R11',
            'merged_range'        => 'R11:Z11',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of R11:Z11 beneath R10:Z10 "TIN/Employee No.:" (preserves leading zeroes)',
        ],
        'ors_burs_number' => [
            'cell'                => 'AA11',
            'merged_range'        => 'AA11:AF11',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AA11:AF11 beneath AA10:AF10 "ORS/BURS No.:" (preserves leading zeroes)',
        ],
        'payee_address' => [
            'cell'                => 'E12',
            'merged_range'        => 'E12:AF13',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of E12:AF13 next to B12:D13 "Address"',
        ],

        // Particulars, Responsibility Center, MFO/PAP, Gross Payment Amount (Rows 17-18)
        'particulars' => [
            'cell'                => 'B17',
            'merged_range'        => 'B17:Q17',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of B17:Q17 under B14:Q14 "Particulars" (replaces prompt "To payment of ")',
        ],
        'responsibility_center' => [
            'cell'                => 'R17',
            'merged_range'        => null,
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Left column under R14:U14 "Responsibility Center"',
        ],
        'mfo_pap' => [
            'cell'                => 'V17',
            'merged_range'        => null,
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Left column under V14:Z14 "MFO/PAP" (preserves leading zeroes)',
        ],
        'gross_payment_amount' => [
            'cell'                => 'AC18',
            'merged_range'        => 'AC18:AF18',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AC18:AF18 (numeric #,##0.00) next to AA18 "₱"; feeds original formulas AB27 (=AC18+AC20) and Z38 (=AC18)',
        ],

        // Amount Due (Row 27: B27:Q27="Amount Due", AA27="₱", AB27:AF27 = FORMULA =AC18+AC20)
        'net_amount_due' => [
            'cell'                => 'AB27',
            'merged_range'        => 'AB27:AF27',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AB27:AF27; ORIGINAL FORMULA (=AC18+AC20) IS PRESERVED UNTOUCHED (never overwrites AA27 "₱" or AB27 formula)',
        ],

        // Box B: Accounting Entry (Rows 36-39: B36:Q36 Account Title, R36:V36 UACS, W36:AA36 Debit, AB36:AF36 Credit)
        'accounting_account_title' => [
            'cell'                => 'C37',
            'merged_range'        => 'C37:Q37',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of C37:Q37 Debit Account Title beneath B36:Q36',
        ],
        'accounting_uacs_code' => [
            'cell'                => 'R37',
            'merged_range'        => 'R37:U37',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of R37:U37; ORIGINAL CROSS-SHEET FORMULA (=BURs!Z13) IS PRESERVED UNTOUCHED',
        ],
        'accounting_debit_amount' => [
            'cell'                => 'W37',
            'merged_range'        => null,
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Row 37 Debit column beneath W36:AA36 "Debit" (never touches Z38=AC18 or Z39=AC19 formulas)',
        ],
        'accounting_due_to_bir_amount' => [
            'cell'                => 'AC38',
            'merged_range'        => 'AC38:AE38',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AC38:AE38 Credit column on Row 38 "Due to BIR"',
        ],
        'accounting_cash_in_bank_amount' => [
            'cell'                => 'AC39',
            'merged_range'        => 'AC39:AE39',
            'type'                => 'numeric',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AC39:AE39 Credit column on Row 39 "Cash in Bank"; ORIGINAL FORMULA (=AB27) IS PRESERVED UNTOUCHED',
        ],

        // Boxes A, C, D Authorized Signatory Printed Names & Positions (Written ONLY when signatories_confirmed = true)
        'dv_supervisor_name' => [
            'cell'                            => 'L31',
            'merged_range'                    => 'L31:V31',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of L31:V31 above C33:AE33 Supervisor label (Box A)',
        ],
        'dv_supervisor_position' => [
            'cell'                            => 'L32',
            'merged_range'                    => 'L32:V32',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of L32:V32 above C33:AE33 Supervisor label (Box A)',
        ],
        'dv_accounting_cert_name' => [
            'cell'                            => 'E51',
            'merged_range'                    => 'E51:Q52',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of E51:Q52 next to B51:D52 "Printed Name" (Box C)',
        ],
        'dv_accounting_cert_position' => [
            'cell'                            => 'E53',
            'merged_range'                    => 'E53:Q53',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of E53:Q53 next to B53:D54 "Position" (Box C)',
        ],
        'dv_approver_name' => [
            'cell'                            => 'U51',
            'merged_range'                    => 'U51:AF52',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of U51:AF52 (prefilled ATTY. ROMEL P. DAGUIMOL is cleared first; written only if confirmed)',
        ],
        'dv_approver_position' => [
            'cell'                            => 'U53',
            'merged_range'                    => 'U53:AF53',
            'type'                            => 'string',
            'preserve_if_formula'             => true,
            'requires_signatory_confirmation' => true,
            'verification'                    => 'verified_from_xlsx',
            'notes'                           => 'Anchor of U53:AF53 (prefilled Regional HR Director is cleared first; written only if confirmed)',
        ],

        // Box E: Receipt of Payment & JEV No. (Rows 57-61)
        'jev_number' => [
            'cell'                => 'AA58',
            'merged_range'        => null,
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Writable JEV No. area directly below AA57:AD57 "JEV No." (preserves leading zeroes)',
        ],
        'check_ada_reference_no' => [
            'cell'                => 'E58',
            'merged_range'        => 'E58:M59',
            'type'                => 'string',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of E58:M59 next to B58:D59 "Check/ ADA No. :" (preserves leading zeroes)',
        ],
        'payment_date' => [
            'cell'                => 'N58',
            'merged_range'        => 'N58:Q59',
            'type'                => 'label_prefix',
            'prefix'              => 'Date : ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of N58:Q59 (preserves "Date :" label inside merged cell)',
        ],
        'bank_name_account_no' => [
            'cell'                => 'R58',
            'merged_range'        => 'R58:Z59',
            'type'                => 'label_prefix',
            'prefix'              => "Bank Name & Account Number:\n",
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of R58:Z59 (preserves "Bank Name & Account Number:" label inside merged cell)',
        ],
        'receipt_printed_name' => [
            'cell'                => 'R60',
            'merged_range'        => 'R60:Z60',
            'type'                => 'label_prefix',
            'prefix'              => 'Printed Name: ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of R60:Z60 (preserves "Printed Name: " label inside merged cell)',
        ],
        'receipt_date' => [
            'cell'                => 'AA60',
            'merged_range'        => 'AA60:AF61',
            'type'                => 'label_prefix',
            'prefix'              => 'Date: ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of AA60:AF61 (preserves "Date:" label inside merged cell)',
        ],
        'receipt_reference' => [
            'cell'                => 'B61',
            'merged_range'        => 'B61:Z61',
            'type'                => 'label_prefix',
            'prefix'              => 'Official Receipt No. & Date/Other Documents: ',
            'preserve_if_formula' => true,
            'verification'        => 'verified_from_xlsx',
            'notes'               => 'Anchor of B61:Z61 (preserves Official Receipt label inside Box E bottom row)',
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
