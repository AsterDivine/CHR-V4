<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/documents/inspect_template.php
 * =============================================================================
 *
 * PURPOSE (CLI-ONLY DIAGNOSTIC TOOL):
 * Inspects the protected master Excel workbook (`templates/BURs_and_DV.xlsx`)
 * using PhpSpreadsheet and outputs a complete structural audit:
 *   - Document metadata / properties
 *   - Worksheet names and visibility (visible / hidden / veryHidden)
 *   - Merged cell ranges
 *   - Formula cells (flagging cross-sheet references and hidden-sheet dependencies)
 *   - Non-empty labels & prefilled sample values with number formats
 *   - Print areas, page orientation, paper size, and fit-to-page setup
 *   - Cell comments
 *   - Cross-check of every coordinate defined in `api/documents/template_mapping.php`
 *
 * USAGE (Run locally from project root after `composer install`):
 *   php api/documents/inspect_template.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This inspection script is CLI-only. Run: php api/documents/inspect_template.php\n";
    exit(1);
}

$autoloadPath = __DIR__ . '/../../vendor/autoload.php';
if (!is_readable($autoloadPath)) {
    fwrite(STDERR, "ERROR: vendor/autoload.php not found. Run: composer require phpoffice/phpspreadsheet\n");
    exit(1);
}

require_once $autoloadPath;
require_once __DIR__ . '/template_mapping.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

$templateLookup = resolveMasterTemplatePath();
if (!$templateLookup['ok']) {
    fwrite(STDERR, "ERROR: " . $templateLookup['error'] . "\n");
    exit(1);
}

$templatePath = $templateLookup['path'];
echo "=========================================================================\n";
echo "CHR-CAR EXCEL TEMPLATE INSPECTION REPORT\n";
echo "Master File: {$templatePath}\n";
echo "=========================================================================\n\n";

$reader = IOFactory::createReader('Xlsx');
$spreadsheet = $reader->load($templatePath);

// 1. Workbook Metadata
$props = $spreadsheet->getProperties();
echo "[1] WORKBOOK METADATA\n";
echo "  Title           : " . $props->getTitle() . "\n";
echo "  Creator         : " . $props->getCreator() . "\n";
echo "  Last Modified By: " . $props->getLastModifiedBy() . "\n";
echo "  Subject         : " . $props->getSubject() . "\n";
echo "  Company         : " . $props->getCompany() . "\n\n";

// 2. Worksheet Inventory & Formula Cross-Reference Audit
echo "[2] WORKSHEETS, PAGE SETUP, MERGED CELLS, FORMULAS & COMMENTS\n";
foreach ($spreadsheet->getAllSheets() as $idx => $sheet) {
    $title      = $sheet->getTitle();
    $state      = $sheet->getSheetState();
    $pageSetup  = $sheet->getPageSetup();
    $printArea  = $pageSetup->isPrintAreaSet() ? $pageSetup->getPrintArea() : '(not set)';
    $merged     = $sheet->getMergeCells();
    $comments   = $sheet->getComments();

    echo "-------------------------------------------------------------------------\n";
    echo sprintf(
        "Sheet #%d: '%s' | State: %s | Highest Cell: %s%d\n",
        $idx + 1,
        $title,
        $state,
        $sheet->getHighestColumn(),
        $sheet->getHighestRow()
    );
    echo sprintf(
        "  Print Area: %s | Orientation: %s | PaperSize: %d | FitToPage: %s (%dx%d)\n",
        $printArea,
        $pageSetup->getOrientation(),
        $pageSetup->getPaperSize(),
        $pageSetup->getFitToPage() ? 'Yes' : 'No',
        $pageSetup->getFitToWidth(),
        $pageSetup->getFitToHeight()
    );
    echo "  Merged Cell Ranges (" . count($merged) . "):\n";
    foreach ($merged as $range) {
        echo "    - {$range}\n";
    }

    $formulas = [];
    $labelsAndValues = [];
    foreach ($sheet->getRowIterator() as $row) {
        $cellIterator = $row->getCellIterator();
        $cellIterator->setIterateOnlyExistingCells(true);
        foreach ($cellIterator as $cell) {
            $coord = $cell->getCoordinate();
            $raw   = $cell->getValue();
            if ($raw === null || $raw === '') {
                continue;
            }
            $numFmt = $cell->getStyle()->getNumberFormat()->getFormatCode();
            if ($cell->isFormula()) {
                $formulas[] = sprintf("    - %-6s | Formula: %-45s | Format: %s", $coord, (string)$raw, $numFmt);
            } else {
                $preview = preg_replace('/\s+/', ' ', trim((string)$raw));
                if (strlen($preview) > 70) {
                    $preview = substr($preview, 0, 67) . '...';
                }
                $labelsAndValues[] = sprintf("    - %-6s | Value: %-52s | Format: %s", $coord, $preview, $numFmt);
            }
        }
    }

    echo "  Formula Cells (" . count($formulas) . "):\n";
    foreach ($formulas as $line) {
        echo $line . "\n";
    }

    echo "  Non-Empty Labels / Prefilled Values (" . count($labelsAndValues) . "):\n";
    foreach ($labelsAndValues as $line) {
        echo $line . "\n";
    }

    echo "  Comments (" . count($comments) . "):\n";
    foreach ($comments as $coord => $comment) {
        $commentText = preg_replace('/\s+/', ' ', trim($comment->getText()->getPlainText()));
        echo "    - {$coord}: {$commentText}\n";
    }
    echo "\n";
}

// 3. Cross-check template_mapping.php coordinates against actual workbook cells
echo "[3] MAPPING VERIFICATION CHECK (template_mapping.php)\n";
$checkMap = [
    'BURs' => getBursTemplateCellMapping(),
    'DV'   => getDvTemplateCellMapping(),
];

foreach ($checkMap as $sheetName => $mapping) {
    $ws = $spreadsheet->getSheetByName($sheetName);
    if (!$ws instanceof Worksheet) {
        echo "  [WARN] Worksheet '{$sheetName}' not found in workbook!\n";
        continue;
    }
    echo "  Checking Worksheet '{$sheetName}':\n";
    foreach ($mapping as $field => $cfg) {
        if (($cfg['type'] ?? '') === 'mode_checkbox_group') {
            foreach ($cfg['boxes'] as $modeLabel => $boxCoord) {
                $cell = $ws->getCell($boxCoord);
                echo sprintf(
                    "    - %-28s -> %-5s | Current: %-20s | IsFormula: %s\n",
                    "mode[{$modeLabel}]",
                    $boxCoord,
                    var_export($cell->getValue(), true),
                    $cell->isFormula() ? 'YES' : 'no'
                );
            }
            continue;
        }
        $coord = $cfg['cell'];
        $cell  = $ws->getCell($coord);
        echo sprintf(
            "    - %-28s -> %-5s | Current: %-25s | IsFormula: %s | Status: %s\n",
            $field,
            $coord,
            substr((string)var_export($cell->getValue(), true), 0, 25),
            $cell->isFormula() ? 'YES (will preserve)' : 'no',
            $cfg['verification'] ?? 'unknown'
        );
    }
    echo "\n";
}

echo "Inspection complete.\n";
