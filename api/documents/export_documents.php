<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/export_documents.php
 * =============================================================================
 *
 * PURPOSE:
 * Deterministic plain PHP + PhpSpreadsheet endpoint that loads a fresh copy of
 * the protected CHR Excel template (`templates/BURs_and_DV.xlsx`), populates
 * confirmed BURS and DV fields from MySQL, preserves original formatting,
 * merged cells, print settings, and validated Excel formulas, and streams a
 * downloadable `.xlsx` file.
 *
 * ENDPOINT:
 * GET /api/documents/export_documents.php?procurement_id=X&export_type=combined_burs_dv&allow_draft=0
 *
 * SUPPORTED EXPORT TYPES:
 * - combined_burs_dv (Prioritized; preserves all cross-sheet DV -> BURs formulas)
 * - burs             (Exports BURs sheet, or retains combined workbook if cross-sheet formulas depend on DV)
 * - dv               (If DV formulas reference BURs, automatically retains combined workbook with DV active for Excel printing)
 *
 * STRICT SAFETY & CORRUPTION PREVENTION:
 * - Output buffering (`ob_start()`) + `display_errors = 0` ensures zero PHP
 *   notices, warnings, whitespace, or JSON leak into the binary `.xlsx` stream.
 * - Never overwrites or modifies `templates/BURs_and_DV.xlsx`.
 * - Uses `DataType::TYPE_STRING` for all reference numbers, serial numbers,
 *   TINs, UACS codes, MFO/PAP, and user text to preserve leading zeroes and
 *   prevent Excel formula injection.
 * - Uses `DataType::TYPE_NUMERIC` for confirmed monetary amounts only; never
 *   invents missing transaction values.
 * - Never marks a procurement as paid, approved, or completed on export.
 * - Incomplete documents are rejected (HTTP 422 JSON) unless `allow_draft=1`
 *   is explicitly requested, in which case the output is clearly labeled as a DRAFT.
 */

// Prevent stray PHP warnings/notices from corrupting binary XLSX output
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/audit.php';
require_once __DIR__ . '/template_mapping.php';

/**
 * Safely aborts with a clean JSON error response, discarding any buffered output.
 *
 * @param string $message
 * @param mixed  $data
 * @param int    $statusCode
 * @return void
 */
function sendExportJsonError($message, $data = null, $statusCode = 400) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    sendError($message, $data, $statusCode);
}

// Enforce CHR Personnel role via reusable auth helper (automatically clears OB on 401/403)
$exportAuthUser = requireRole(CHR_ROLE_PERSONNEL);

// Allow GET requests only (OPTIONS preflight is already handled in cors.php)
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendExportJsonError('Method not allowed. Use GET.', null, 405);
}

// 1. Validate PhpSpreadsheet Composer dependency
$autoloadPath = __DIR__ . '/../../vendor/autoload.php';
if (!is_readable($autoloadPath)) {
    sendExportJsonError(
        'PhpSpreadsheet is not installed yet. Run "composer require phpoffice/phpspreadsheet" from the project root and retry.',
        ['setup_command' => 'composer require phpoffice/phpspreadsheet'],
        500
    );
}
require_once $autoloadPath;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Fetches master procurement record from `procurements` using prepared statements.
 *
 * @param mysqli $conn
 * @param int    $procurementId
 * @return array|null
 */
function fetchProcurementForExport($conn, $procurementId) {
    $stmt = $conn->prepare('
        SELECT id, reference_no, title, description, procurement_type, abc,
               budget_source, deadline, status, awarded_amount, savings
        FROM procurements
        WHERE id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

/**
 * Fetches saved BURS/DV document details from `procurement_document_details`.
 *
 * @param mysqli $conn
 * @param int    $procurementId
 * @return array|null
 */
function fetchSavedDocumentDetailsForExport($conn, $procurementId) {
    $checkStmt = $conn->prepare('
        SELECT COUNT(*) AS table_count
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = ?
    ');
    if (!$checkStmt) {
        return null;
    }
    $tableName = 'procurement_document_details';
    $checkStmt->bind_param('s', $tableName);
    $checkStmt->execute();
    $res = $checkStmt->get_result();
    $tableRow = $res ? $res->fetch_assoc() : null;
    $checkStmt->close();

    if (!$tableRow || (int)$tableRow['table_count'] === 0) {
        sendExportJsonError(
            'The procurement_document_details table was not found. Import database/migrations/001_document_details.sql before exporting.',
            ['migration_required' => 'database/migrations/001_document_details.sql'],
            500
        );
    }

    $stmt = $conn->prepare('
        SELECT *
        FROM procurement_document_details
        WHERE procurement_id = ?
        LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $procurementId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

/**
 * Scans all formula cells in a given worksheet to detect whether any formula
 * references another target worksheet name (e.g., `BURs!I7` or `'Copy of Form Responses 1'!A1`).
 *
 * @param Worksheet $sourceSheet
 * @param string    $targetSheetName
 * @return bool True if at least one formula references $targetSheetName.
 */
function worksheetReferencesSheet(Worksheet $sourceSheet, $targetSheetName) {
    $escaped = preg_quote($targetSheetName, '/');
    // Match both unquoted SheetName! and single-quoted 'Sheet Name'!
    $pattern = "/(?:'{$escaped}'|\\b{$escaped})!/i";

    foreach ($sourceSheet->getRowIterator() as $row) {
        $cellIterator = $row->getCellIterator();
        $cellIterator->setIterateOnlyExistingCells(true);
        foreach ($cellIterator as $cell) {
            if ($cell->isFormula()) {
                $formula = (string)$cell->getValue();
                if (preg_match($pattern, $formula) === 1) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Checks whether ANY worksheet other than $targetSheetName contains a formula
 * referencing $targetSheetName. Used before removing hidden worksheets so we
 * never break formula dependencies.
 *
 * @param Spreadsheet $spreadsheet
 * @param string      $targetSheetName
 * @return bool True if any other sheet depends on $targetSheetName.
 */
function hasExternalFormulaDependency(Spreadsheet $spreadsheet, $targetSheetName) {
    foreach ($spreadsheet->getAllSheets() as $sheet) {
        if (strcasecmp($sheet->getTitle(), $targetSheetName) === 0) {
            continue;
        }
        if (worksheetReferencesSheet($sheet, $targetSheetName)) {
            return true;
        }
    }
    return false;
}

/**
 * Formats an ISO YYYY-MM-DD date string cleanly for Excel text display while
 * returning empty string when unset.
 *
 * @param string|null $dateStr
 * @return string
 */
function formatExportDateText($dateStr) {
    if ($dateStr === null || trim((string)$dateStr) === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d', trim((string)$dateStr));
    if ($dt && $dt->format('Y-m-d') === trim((string)$dateStr)) {
        return $dt->format('F d, Y');
    }
    return trim((string)$dateStr);
}

/**
 * Resolves any worksheet cell coordinate to its merged-cell top-left anchor.
 * Guarantees that PhpSpreadsheet ALWAYS writes into the primary anchor of a
 * merged range and never corrupts a workbook by writing into a merged slave cell.
 *
 * @param Worksheet $sheet Active worksheet to inspect.
 * @param string    $coord Target cell coordinate (e.g., 'I13' or 'AC18').
 * @return string Top-left merged anchor coordinate, or $coord if unmerged.
 */
function resolveMergedAnchorCoordinate(Worksheet $sheet, $coord) {
    $normalized = strtoupper(trim((string)$coord));
    if ($normalized === '') {
        return $normalized;
    }

    try {
        [$targetColIdx, $targetRow] = Coordinate::indexesFromString($normalized);
    } catch (Throwable $e) {
        return $normalized;
    }

    foreach ($sheet->getMergeCells() as $mergeRange) {
        $bounds = Coordinate::splitRange($mergeRange);
        if (empty($bounds[0]) || count($bounds[0]) < 2) {
            continue;
        }
        [$startCoord, $endCoord] = $bounds[0];
        [$startCol, $startRow] = Coordinate::indexesFromString($startCoord);
        [$endCol, $endRow]     = Coordinate::indexesFromString($endCoord);

        if (
            $targetColIdx >= $startCol && $targetColIdx <= $endCol &&
            $targetRow >= $startRow && $targetRow <= $endRow
        ) {
            return strtoupper($startCoord);
        }
    }

    return $normalized;
}

/**
 * Writes a single mapped value into the verified merged-cell anchor of a
 * worksheet using explicit Excel data types (TYPE_STRING for text/codes;
 * TYPE_NUMERIC for monetary figures) while honoring `preserve_if_formula`
 * so original Excel formulas are never overwritten without CHR confirmation.
 *
 * @param Worksheet $sheet
 * @param array     $cfg
 * @param mixed     $rawValue
 * @param bool      $signatoriesConfirmed
 * @return void
 */
function writeMappedCell(Worksheet $sheet, $cfg, $rawValue, $signatoriesConfirmed) {
    // Signatory fields are written ONLY when CHR Personnel explicitly confirmed them
    if (!empty($cfg['requires_signatory_confirmation']) && !$signatoriesConfirmed) {
        return;
    }

    // Always resolve to the top-left merged anchor before inspecting or writing
    $coord = resolveMergedAnchorCoordinate($sheet, $cfg['cell']);
    $cell  = $sheet->getCell($coord);

    // Protect existing Excel formulas unless mapping explicitly allows replacement
    $preserveFormula = array_key_exists('preserve_if_formula', $cfg)
        ? (bool)$cfg['preserve_if_formula']
        : true;
    if ($preserveFormula && $cell->isFormula()) {
        return;
    }

    $type = $cfg['type'] ?? 'string';

    // Never invent missing values — leave blank when database value is NULL/empty
    if ($rawValue === null || trim((string)$rawValue) === '') {
        return;
    }

    if ($type === 'numeric') {
        if (is_numeric($rawValue)) {
            $sheet->setCellValueExplicit($coord, round((float)$rawValue, 2), DataType::TYPE_NUMERIC);
        }
        return;
    }

    if ($type === 'date_string') {
        $formattedDate = formatExportDateText((string)$rawValue);
        if ($formattedDate !== '') {
            $sheet->setCellValueExplicit($coord, $formattedDate, DataType::TYPE_STRING);
        }
        return;
    }

    if ($type === 'label_prefix') {
        $prefix = (string)($cfg['prefix'] ?? '');
        $valStr = $prefix . trim((string)$rawValue);
        $sheet->setCellValueExplicit($coord, $valStr, DataType::TYPE_STRING);
        return;
    }

    // Default: explicit Excel string prevents formula execution & preserves leading zeroes
    $sheet->setCellValueExplicit($coord, (string)$rawValue, DataType::TYPE_STRING);
}

/**
 * Populates a worksheet using its verified mapping table from `template_mapping.php`.
 * Preserves existing labels, leading zeroes, merged-cell anchors, and Excel formulas.
 *
 * @param Worksheet $sheet
 * @param array     $mapping
 * @param array     $documentDetails
 * @return void
 */
function populateWorksheetFromMapping(Worksheet $sheet, $mapping, $documentDetails) {
    $signatoriesConfirmed = !empty($documentDetails['signatories_confirmed']);

    // Label-prefixed date fields whose ISO YYYY-MM-DD value should render cleanly after their label
    $prefixedDateFields = ['payment_date', 'receipt_date'];

    foreach ($mapping as $fieldKey => $cfg) {
        // Special handling for DV Mode of Payment checkbox group (Row 9: G9, L9, R9, V9, AD9)
        if (($cfg['type'] ?? '') === 'mode_checkbox_group') {
            $selectedMode = trim((string)($documentDetails['mode_of_payment'] ?? ''));
            foreach ($cfg['boxes'] as $modeLabel => $boxCoord) {
                $anchorCoord = resolveMergedAnchorCoordinate($sheet, $boxCoord);
                $boxCell     = $sheet->getCell($anchorCoord);
                if (!empty($cfg['preserve_if_formula']) && $boxCell->isFormula()) {
                    continue;
                }
                $mark = ($selectedMode !== '' && strcasecmp($selectedMode, $modeLabel) === 0) ? 'x' : '';
                $sheet->setCellValueExplicit($anchorCoord, $mark, DataType::TYPE_STRING);
            }
            if (
                strcasecmp($selectedMode, 'Others') === 0 &&
                !empty($cfg['other_text_cell']) &&
                !empty($documentDetails['mode_of_payment_other'])
            ) {
                $otherAnchor = resolveMergedAnchorCoordinate($sheet, $cfg['other_text_cell']);
                $otherCell   = $sheet->getCell($otherAnchor);
                if (!$otherCell->isFormula()) {
                    $sheet->setCellValueExplicit(
                        $otherAnchor,
                        (string)$documentDetails['mode_of_payment_other'],
                        DataType::TYPE_STRING
                    );
                }
            }
            continue;
        }

        $value = $documentDetails[$fieldKey] ?? null;

        // Format label-prefixed date fields (e.g., Box E Payment Date & Receipt Date) cleanly
        if (in_array($fieldKey, $prefixedDateFields, true) && $value !== null && trim((string)$value) !== '') {
            $value = formatExportDateText((string)$value);
        }

        writeMappedCell($sheet, $cfg, $value, $signatoriesConfirmed);
    }
}

/**
 * Clears prefilled sample values and unauthorized prefilled signatory cells
 * listed in `template_mapping.php` on the generated workbook copy only.
 * Resolves merged anchors and never overwrites original formula cells.
 *
 * @param Spreadsheet $spreadsheet
 * @param array       $config
 * @return void
 */
function clearPrefilledTemplateSamples(Spreadsheet $spreadsheet, $config) {
    $clearMap = $config['prefilled_cells_to_clear'] ?? [];
    foreach ($clearMap as $sheetName => $entries) {
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (!$sheet instanceof Worksheet) {
            continue;
        }
        foreach ($entries as $entry) {
            $coord   = resolveMergedAnchorCoordinate($sheet, $entry['cell']);
            $resetTo = (string)($entry['reset_to'] ?? '');
            $cell    = $sheet->getCell($coord);
            // Never clear a formula cell accidentally
            if ($cell->isFormula()) {
                continue;
            }
            $sheet->setCellValueExplicit($coord, $resetTo, DataType::TYPE_STRING);
        }
    }
}

// =============================================================================
// MAIN REQUEST EXECUTION
// =============================================================================

$config = getTemplateWorkbookConfig();

// 2. Validate query parameters
$procurementId = filter_input(INPUT_GET, 'procurement_id', FILTER_VALIDATE_INT);
if (!$procurementId || $procurementId <= 0) {
    sendExportJsonError('A valid procurement_id parameter is required.', null, 422);
}

$exportType = trim((string)($_GET['export_type'] ?? 'combined_burs_dv'));
if (!in_array($exportType, $config['supported_export_types'], true)) {
    sendExportJsonError(
        'Unsupported export_type. Allowed values: combined_burs_dv, burs, dv.',
        ['allowed_export_types' => $config['supported_export_types']],
        422
    );
}

$allowDraft = isset($_GET['allow_draft']) && in_array((string)$_GET['allow_draft'], ['1', 'true', 'yes'], true);

// 3. Connect to MySQL and load procurement + saved document draft
$conn = getDbConnection();
$procurement = fetchProcurementForExport($conn, $procurementId);
if (!$procurement) {
    sendExportJsonError('Procurement record not found.', null, 404);
}

$documentDetails = fetchSavedDocumentDetailsForExport($conn, $procurementId);

// 4. Deterministically check required fields before exporting
$readiness = evaluateExportMissingFields($documentDetails, $exportType);
$isDraft   = !$readiness['is_complete'];

if ($isDraft && !$allowDraft) {
    sendExportJsonError(
        'Cannot export final document because required fields or confirmations are still missing. Save all required fields first, or explicitly choose Draft Export.',
        [
            'is_complete'          => false,
            'missing_fields'       => $readiness['required_missing'],
            'burs_missing'         => $readiness['burs_missing'],
            'dv_missing'           => $readiness['dv_missing'],
            'confirmation_missing' => $readiness['confirmation_missing'],
            'can_export_as_draft'  => true,
        ],
        422
    );
}

// 5. Locate the protected server-side master Excel template (read-only)
$templateLookup = resolveMasterTemplatePath();
if (!$templateLookup['ok']) {
    sendExportJsonError(
        $templateLookup['error'],
        ['checked_paths' => $templateLookup['checked']],
        404
    );
}

// 6. Load a fresh in-memory copy of the master workbook via PhpSpreadsheet
try {
    $reader = IOFactory::createReader('Xlsx');
    $spreadsheet = $reader->load($templateLookup['path']);
} catch (Throwable $e) {
    error_log('Failed to load CHR Excel template: ' . $e->getMessage());
    sendExportJsonError(
        'Unable to load the master CHR Excel workbook. Verify that templates/BURs_and_DV.xlsx is a valid XLSX file.',
        null,
        500
    );
}

// 7. Clear sample transaction values and unauthorized prefilled signatory data on the copy
clearPrefilledTemplateSamples($spreadsheet, $config);

// 8. Populate confirmed input cells on BURs and DV sheets while preserving formulas & formatting
$bursSheetName = $config['worksheets']['burs'];
$dvSheetName   = $config['worksheets']['dv'];
$bursSheet     = $spreadsheet->getSheetByName($bursSheetName);
$dvSheet       = $spreadsheet->getSheetByName($dvSheetName);

if (!$bursSheet instanceof Worksheet && !$dvSheet instanceof Worksheet) {
    sendExportJsonError(
        'The loaded Excel template does not contain expected "BURs" or "DV" worksheets.',
        null,
        500
    );
}

$safeDetails = is_array($documentDetails) ? $documentDetails : [];

if ($bursSheet instanceof Worksheet) {
    populateWorksheetFromMapping($bursSheet, getBursTemplateCellMapping(), $safeDetails);
}
if ($dvSheet instanceof Worksheet) {
    populateWorksheetFromMapping($dvSheet, getDvTemplateCellMapping(), $safeDetails);
}

// 9. Exclude unnecessary hidden worksheets ONLY after verifying zero formula dependencies
foreach ($config['worksheets']['hidden'] as $hiddenName) {
    $hiddenSheet = $spreadsheet->getSheetByName($hiddenName);
    if ($hiddenSheet instanceof Worksheet) {
        if (!hasExternalFormulaDependency($spreadsheet, $hiddenName)) {
            $hiddenIdx = $spreadsheet->getIndex($hiddenSheet);
            $spreadsheet->removeSheetByIndex($hiddenIdx);
        }
    }
}

// 10. Handle combined vs individual sheet exports without breaking cross-sheet formulas
$exportNote = '';
$effectiveExportMode = $exportType;

if ($exportType === 'dv' && $dvSheet instanceof Worksheet) {
    $dvDependsOnBurs = ($bursSheet instanceof Worksheet) && worksheetReferencesSheet($dvSheet, $bursSheetName);
    if ($dvDependsOnBurs) {
        // Retain both sheets so DV -> BURs formulas remain intact; activate DV sheet for printing
        $spreadsheet->setActiveSheetIndexByName($dvSheetName);
        $effectiveExportMode = 'combined_burs_dv';
        $exportNote = 'Retained both BURs and DV sheets because DV contains cross-sheet formulas referencing BURs. Print the active DV sheet directly from Microsoft Excel.';
    } else {
        if ($bursSheet instanceof Worksheet) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($bursSheet));
        }
        $spreadsheet->setActiveSheetIndexByName($dvSheetName);
    }
} elseif ($exportType === 'burs' && $bursSheet instanceof Worksheet) {
    $bursDependsOnDv = ($dvSheet instanceof Worksheet) && worksheetReferencesSheet($bursSheet, $dvSheetName);
    if ($bursDependsOnDv) {
        $spreadsheet->setActiveSheetIndexByName($bursSheetName);
        $effectiveExportMode = 'combined_burs_dv';
        $exportNote = 'Retained both BURs and DV sheets because BURs contains cross-sheet formulas referencing DV. Print the active BURs sheet directly from Microsoft Excel.';
    } else {
        if ($dvSheet instanceof Worksheet) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($dvSheet));
        }
        $spreadsheet->setActiveSheetIndexByName($bursSheetName);
    }
} elseif ($bursSheet instanceof Worksheet) {
    $spreadsheet->setActiveSheetIndexByName($bursSheetName);
}

// 11. Clearly identify incomplete exports as DRAFT without altering official data cells
if ($isDraft) {
    $draftLabel = 'DRAFT COPY — INCOMPLETE DOCUMENT (FOR REVIEW ONLY; NOT FOR FINAL CERTIFICATION OR PAYMENT)';
    foreach ($spreadsheet->getAllSheets() as $sheet) {
        $sheet->getHeaderFooter()->setOddHeader('&C&B&10' . $draftLabel);
    }
}

// 12. Clean unnecessary personal metadata on the generated copy only (never alters master template)
$props = $spreadsheet->getProperties();
$props->setCreator('CHR-CAR Centralized Procurement System (Local Prototype)');
$props->setLastModifiedBy('CHR-CAR Procurement Unit');
$props->setTitle(
    sprintf(
        '%s %s%s',
        $procurement['reference_no'],
        strtoupper($exportType),
        $isDraft ? ' (DRAFT)' : ''
    )
);
$props->setSubject('CHR-CAR BURS / DV Generated Workbook');
$props->setDescription(
    $isDraft
        ? 'Incomplete draft copy generated for CHR Personnel review. Physical certification and approval remain required.'
        : 'Generated from confirmed CHR-CAR MySQL procurement document details. Physical signatures remain required.'
);

// 13. Record non-intrusive audit trail entry (NEVER changes procurement status to paid/approved/completed)
recordTransactionHistory(
    $conn,
    (int)$procurement['id'],
    $isDraft ? 'Draft Excel Exported' : 'Excel Document Exported',
    null,
    sprintf('%s (%s)', strtoupper($exportType), $isDraft ? 'DRAFT' : 'COMPLETE'),
    sprintf(
        'Generated %s workbook (%s) for %s. Procurement status unchanged.',
        $exportType,
        $isDraft ? 'incomplete draft copy' : 'confirmed fields',
        $procurement['reference_no']
    )
);

// 14. Stream clean binary XLSX file to browser
$downloadFilename = buildSanitizedExcelFilename($procurement['reference_no'], $exportType, $isDraft);

try {
    // Discard any prior buffered whitespace or output before sending binary headers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-CHR-Export-Mode: ' . $effectiveExportMode);
    header('X-CHR-Export-Status: ' . ($isDraft ? 'draft' : 'complete'));
    if ($exportNote !== '') {
        header('X-CHR-Export-Note: ' . $exportNote);
    }

    $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
    // Preserve formulas rather than stripping them; Excel recalculates on open
    $writer->setPreCalculateFormulas(false);
    $writer->save('php://output');
    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);
    exit;
} catch (Throwable $e) {
    error_log('Failed to stream XLSX output: ' . $e->getMessage());
    sendExportJsonError('Failed to generate downloadable XLSX file.', null, 500);
}
