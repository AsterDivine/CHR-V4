# Protected Master Excel Template Directory

The authoritative CHR master Excel workbook is stored here for local development:

```
templates/BURs_and_DV.xlsx
```

## Storing the Master Workbook Outside the Public Webroot (Recommended)
To prevent direct HTTP access on any web server (including `php -S localhost:8000` or Apache), move `BURs_and_DV.xlsx` to a private directory outside the project root and configure `CHR_EXCEL_TEMPLATE_PATH` in your server environment or local `.env`:

```bash
CHR_EXCEL_TEMPLATE_PATH=/absolute/path/outside/webroot/BURs_and_DV.xlsx
```

`api/documents/template_mapping.php` resolves the master workbook in this priority order:
1. `CHR_EXCEL_TEMPLATE_PATH` environment variable / `.env` entry (validated `.xlsx` file).
2. Sibling private directory outside project root (`../chr_private_templates/BURs_and_DV.xlsx`), if present.
3. Protected project `/templates/BURs_and_DV.xlsx` (guarded by `.htaccess` `Require all denied`).

## Verification Commands
1. **Never overwrite this master file**: `api/documents/export_documents.php` loads it read-only into PhpSpreadsheet, populates a fresh copy, and streams the copy to the browser.
2. **Audit cell mappings & merged anchors locally**:
   ```bash
   php api/documents/inspect_template.php
   ```
   Verifies every worksheet, merged-cell anchor, original formula (`BURs!M43`, `DV!AB27`, `DV!R37`, `DV!Z38`, `DV!Z39`, `DV!AC39`), and prefilled sample cell against `api/documents/template_mapping.php`.
