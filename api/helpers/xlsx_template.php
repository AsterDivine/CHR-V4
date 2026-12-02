<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/xlsx_template.php
 * =============================================================================
 *
 * Lightweight, zero-dependency Excel (.xlsx) template filler written in plain PHP.
 * Uses PHP's built-in ZipArchive and DOMDocument extensions (included in XAMPP /
 * PHP 8.x by default) to clone an official `.xlsx` template workbook and inject
 * deterministic values into designated BURS and DV worksheet cells while keeping
 * 100% of the template's original borders, merged cells, fonts, and page setup.
 *
 * HOW STUDENTS CAN CUSTOMIZE CELL COORDINATES:
 * If CHR-CAR provides a revised Excel template, place it at:
 *   templates/chr_burs_dv_template.xlsx
 * and update the sheet names / cell coordinates in getBursDvCellMap() below.
 */

/**
 * Returns the deterministic cell mapping for the CHR BURS and DV Excel template.
 * Keys correspond to worksheet names inside `templates/chr_burs_dv_template.xlsx`.
 *
 * @return array<string, array<string, array{cell: string, type: string}>>
 */
function getBursDvCellMap() {
    return [
        // Sheet 1: Budget Utilization Request and Status (BURS) - GAM Appendix 14 layout
        'BURS' => [
            'burs_no'               => ['cell' => 'F5',  'type' => 'string'],
            'voucher_date'          => ['cell' => 'F6',  'type' => 'string'],
            'fund_cluster'          => ['cell' => 'F7',  'type' => 'string'],
            'payee_name'            => ['cell' => 'C9',  'type' => 'string'],
            'payee_office'          => ['cell' => 'C10', 'type' => 'string'],
            'payee_address'         => ['cell' => 'C11', 'type' => 'string'],
            'responsibility_center' => ['cell' => 'A14', 'type' => 'string'],
            'particulars'           => ['cell' => 'B14', 'type' => 'string'],
            'mfo_pap'               => ['cell' => 'D14', 'type' => 'string'],
            'uacs_object_code'      => ['cell' => 'E14', 'type' => 'string'],
            'gross_amount'          => ['cell' => 'F14', 'type' => 'number'],
            'total_amount'          => ['cell' => 'F16', 'type' => 'number'],
            'reference_no'          => ['cell' => 'C18', 'type' => 'string'],
            'procurement_mode'      => ['cell' => 'F18', 'type' => 'string'],
            'certified_a_name'      => ['cell' => 'B22', 'type' => 'string'],
            'certified_a_position'  => ['cell' => 'B23', 'type' => 'string'],
            'certified_b_name'      => ['cell' => 'E22', 'type' => 'string'],
            'certified_b_position'  => ['cell' => 'E23', 'type' => 'string'],
        ],

        // Sheet 2: Disbursement Voucher (DV) - GAM Appendix 32 layout
        'DV' => [
            'fund_cluster'          => ['cell' => 'F5',  'type' => 'string'],
            'voucher_date'          => ['cell' => 'F6',  'type' => 'string'],
            'dv_no'                 => ['cell' => 'F7',  'type' => 'string'],
            'payee_name'            => ['cell' => 'C9',  'type' => 'string'],
            'payee_tin'             => ['cell' => 'F9',  'type' => 'string'],
            'payee_address'         => ['cell' => 'C10', 'type' => 'string'],
            'burs_no'               => ['cell' => 'F10', 'type' => 'string'],
            'particulars'           => ['cell' => 'A13', 'type' => 'string'],
            'responsibility_center' => ['cell' => 'D13', 'type' => 'string'],
            'mfo_pap'               => ['cell' => 'E13', 'type' => 'string'],
            'gross_amount'          => ['cell' => 'F13', 'type' => 'number'],
            'tax_label'             => ['cell' => 'E14', 'type' => 'string'],
            'tax_withheld'          => ['cell' => 'F14', 'type' => 'number'],
            'net_amount'            => ['cell' => 'F15', 'type' => 'number'],
            'amount_in_words'       => ['cell' => 'B17', 'type' => 'string'],
            'reference_no'          => ['cell' => 'C19', 'type' => 'string'],
            'abc_amount'            => ['cell' => 'F19', 'type' => 'number'],
            'realized_savings'      => ['cell' => 'F20', 'type' => 'number'],
            'certified_a_name'      => ['cell' => 'B24', 'type' => 'string'],
            'certified_a_position'  => ['cell' => 'B25', 'type' => 'string'],
            'approved_by_name'      => ['cell' => 'E24', 'type' => 'string'],
            'approved_by_position'  => ['cell' => 'E25', 'type' => 'string'],
        ],
    ];
}

/**
 * Resolves worksheet names inside an `.xlsx` archive to their internal XML paths
 * (e.g. "BURS" => "xl/worksheets/sheet1.xml").
 *
 * @param ZipArchive $zip Open ZipArchive handle for the `.xlsx` file.
 * @return array<string, string> Map of worksheet name => zip entry path.
 */
function resolveWorksheetPaths(ZipArchive $zip) {
    $workbookXml = $zip->getFromName('xl/workbook.xml');
    $relsXml     = $zip->getFromName('xl/_rels/workbook.xml.rels');

    if ($workbookXml === false || $relsXml === false) {
        return [];
    }

    // Parse relationship IDs -> target paths
    $relTargets = [];
    $relDoc = new DOMDocument();
    $relDoc->loadXML($relsXml);
    foreach ($relDoc->getElementsByTagName('Relationship') as $rel) {
        $id     = $rel->getAttribute('Id');
        $target = ltrim($rel->getAttribute('Target'), '/');
        if (strpos($target, 'xl/') !== 0) {
            $target = 'xl/' . $target;
        }
        $relTargets[$id] = $target;
    }

    // Parse sheet names -> relationship IDs
    $sheetPaths = [];
    $wbDoc = new DOMDocument();
    $wbDoc->loadXML($workbookXml);
    foreach ($wbDoc->getElementsByTagName('sheet') as $sheet) {
        $name = $sheet->getAttribute('name');
        $rId  = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        if ($rId === '') {
            $rId = $sheet->getAttribute('r:id');
        }
        if (isset($relTargets[$rId])) {
            $sheetPaths[$name] = $relTargets[$rId];
        }
    }

    return $sheetPaths;
}

/**
 * Sets or creates a cell value inside an OOXML worksheet DOMDocument while
 * preserving the existing cell style attribute (`s="..."`).
 *
 * @param DOMDocument $doc       Loaded worksheet XML document.
 * @param string      $cellRef   Excel A1 cell coordinate (e.g. "F14").
 * @param mixed       $value     Deterministic value to write.
 * @param string      $valueType Either 'number' or 'string'.
 * @return void
 */
function setWorksheetCellValue(DOMDocument $doc, $cellRef, $value, $valueType = 'string') {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('s', $ns);

    $cellRef = strtoupper(trim($cellRef));
    preg_match('/^([A-Z]+)(\d+)$/', $cellRef, $matches);
    if (count($matches) !== 3) {
        return;
    }
    $rowNumber = (int)$matches[2];

    // Locate existing <c r="CELLREF"> node, or create it inside <row r="ROWNUMBER">
    $cellNodes = $xpath->query("//s:sheetData/s:row/s:c[@r='{$cellRef}']");
    $cellNode  = ($cellNodes && $cellNodes->length > 0) ? $cellNodes->item(0) : null;

    if (!$cellNode) {
        $sheetDataList = $xpath->query('//s:sheetData');
        if (!$sheetDataList || $sheetDataList->length === 0) {
            return;
        }
        $sheetData = $sheetDataList->item(0);

        $rowNodes = $xpath->query("//s:sheetData/s:row[@r='{$rowNumber}']");
        if ($rowNodes && $rowNodes->length > 0) {
            $rowNode = $rowNodes->item(0);
        } else {
            $rowNode = $doc->createElementNS($ns, 'row');
            $rowNode->setAttribute('r', (string)$rowNumber);
            $sheetData->appendChild($rowNode);
        }

        $cellNode = $doc->createElementNS($ns, 'c');
        $cellNode->setAttribute('r', $cellRef);
        $rowNode->appendChild($cellNode);
    }

    // Clear any existing child value/formula nodes (<v>, <is>, <f>) while keeping style attribute `s`
    while ($cellNode->firstChild) {
        $cellNode->removeChild($cellNode->firstChild);
    }

    if ($valueType === 'number' && $value !== null && $value !== '' && is_numeric($value)) {
        $cellNode->removeAttribute('t');
        $vNode = $doc->createElementNS($ns, 'v', (string)round((float)$value, 2));
        $cellNode->appendChild($vNode);
    } else {
        // Use OOXML inlineStr so we never have to rewrite xl/sharedStrings.xml
        $cellNode->setAttribute('t', 'inlineStr');
        $isNode = $doc->createElementNS($ns, 'is');
        $tNode  = $doc->createElementNS($ns, 't');
        $strVal = ($value === null) ? '' : (string)$value;
        // Preserve leading/trailing whitespace cleanly if present
        if ($strVal !== '' && (trim($strVal) !== $strVal || strpos($strVal, "\n") !== false)) {
            $tNode->setAttribute('xml:space', 'preserve');
        }
        $tNode->appendChild($doc->createTextNode($strVal));
        $isNode->appendChild($tNode);
        $cellNode->appendChild($isNode);
    }
}

/**
 * Generates a populated `.xlsx` binary file in a temporary path by cloning the
 * official CHR BURS & DV Excel template and filling deterministic field values.
 *
 * Used by: api/documents/generate_burs_dv.php
 * Database table affected: None.
 *
 * @param string $templatePath Absolute path to `templates/chr_burs_dv_template.xlsx`.
 * @param array  $fieldValues  Associative array of deterministic field values.
 * @return array{ok: bool, file_path: string|null, error: string|null}
 */
function populateBursDvTemplate($templatePath, $fieldValues) {
    if (!class_exists('ZipArchive')) {
        return [
            'ok'        => false,
            'file_path' => null,
            'error'     => 'PHP ZipArchive extension (php_zip) is not enabled. Enable extension=zip in php.ini to generate Excel files.',
        ];
    }

    if (!is_readable($templatePath)) {
        return [
            'ok'        => false,
            'file_path' => null,
            'error'     => 'CHR BURS & DV Excel template not found at: ' . $templatePath,
        ];
    }

    $tempFile = tempnam(sys_get_temp_dir(), 'chr_burs_dv_');
    if ($tempFile === false || !copy($templatePath, $tempFile)) {
        return [
            'ok'        => false,
            'file_path' => null,
            'error'     => 'Unable to create temporary workbook copy for Excel generation.',
        ];
    }

    $zip = new ZipArchive();
    if ($zip->open($tempFile) !== true) {
        @unlink($tempFile);
        return [
            'ok'        => false,
            'file_path' => null,
            'error'     => 'Failed to open the CHR BURS & DV Excel template archive.',
        ];
    }

    $sheetPaths = resolveWorksheetPaths($zip);
    $cellMap    = getBursDvCellMap();

    foreach ($cellMap as $sheetName => $fields) {
        if (!isset($sheetPaths[$sheetName])) {
            continue;
        }
        $xmlPath = $sheetPaths[$sheetName];
        $sheetXml = $zip->getFromName($xmlPath);
        if ($sheetXml === false) {
            continue;
        }

        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;
        if (!$doc->loadXML($sheetXml)) {
            continue;
        }

        foreach ($fields as $fieldKey => $mapping) {
            if (!array_key_exists($fieldKey, $fieldValues)) {
                continue;
            }
            setWorksheetCellValue($doc, $mapping['cell'], $fieldValues[$fieldKey], $mapping['type']);
        }

        $updatedXml = $doc->saveXML();
        if ($updatedXml !== false) {
            $zip->addFromString($xmlPath, $updatedXml);
        }
    }

    // Remove calcChain.xml if present so Excel recalculates cleanly on open
    if ($zip->locateName('xl/calcChain.xml') !== false) {
        $zip->deleteName('xl/calcChain.xml');
    }

    $zip->close();

    return [
        'ok'        => true,
        'file_path' => $tempFile,
        'error'     => null,
    ];
}
