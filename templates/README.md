# Protected Master Excel Template Directory

Place the official, unmodified CHR master Excel workbook here before running Excel exports:

```
templates/BURs_and_DV.xlsx
```

*(The generator also checks `templates/BURs and DV.xlsx` as an automatic fallback if you keep spaces in the filename.)*

## Important Rules
1. **Never overwrite this master file**: `api/documents/export_documents.php` loads this file in read-only mode into memory via PhpSpreadsheet, populates a fresh copy, and streams the copy to the browser.
2. **Inspect the workbook after placing it**:
   ```bash
   php api/documents/inspect_template.php
   ```
   This prints all worksheet names, merged cell ranges, formula cells, number formats, print areas, page setup, comments, and metadata so you can confirm every cell coordinate in `api/documents/template_mapping.php`.
3. **Never serve this folder directly**: Keep this folder outside public web access (protected by `.htaccess` on Apache and never referenced by frontend URLs).
