-- =============================================================================
-- CHR-CAR Centralized Procurement Tracking and Financial Monitoring System
-- File: database/seeds/offline_demo_scenarios.sql
-- =============================================================================
--
-- PURPOSE:
-- Non-destructive SQL seed script adding 5 clearly fictional demonstration
-- procurement records (CHR-CAR-DEMO-2026-001 through CHR-CAR-DEMO-2026-005)
-- for capstone defense demonstrations in both Online AI Mode and Offline Demo Mode.
--
-- SCENARIOS INCLUDED:
--   1. CHR-CAR-DEMO-2026-001 : Consistent financial information (Awarded, valid BURS/DV)
--   2. CHR-CAR-DEMO-2026-002 : Amount exceeding the Approved Budget for the Contract (ABC)
--   3. CHR-CAR-DEMO-2026-003 : Incomplete BURS and DV document information
--   4. CHR-CAR-DEMO-2026-004 : Inconsistent contract, BURS, and DV payable amounts
--   5. CHR-CAR-DEMO-2026-005 : Completed procurement transaction with payment & receipt
--
-- NON-DESTRUCTIVE SAFETY GUARANTEE:
-- - Does NOT execute DROP TABLE, TRUNCATE, DELETE, or UPDATE on existing rows.
-- - Uses `INSERT IGNORE` on `procurements` (keyed by UNIQUE `reference_no`) and
--   `WHERE NOT EXISTS` guards on `bids`, `transaction_history`, and
--   `procurement_document_details` so running this script multiple times is safe
--   and never overwrites or removes your existing procurement records.
--
-- PRIVACY NOTICE:
-- - All supplier names, addresses, TINs, bank accounts, and signatory names
--   below are strictly fictional placeholder data for academic capstone defense.
--   Zero real or confidential CHR personnel or supplier data is used.
--
-- PREREQUISITES:
--   1. `database/schema.sql` has been imported.
--   2. `database/migrations/001_document_details.sql` has been imported.
--
-- USAGE:
--   mysql -u root -p chr_procurement < database/seeds/offline_demo_scenarios.sql
-- =============================================================================

USE chr_procurement;

-- =============================================================================
-- SCENARIO 1: Consistent Financial Information
-- Reference No.: CHR-CAR-DEMO-2026-001
-- ABC = 120,000.00 | Awarded = 112,500.00 | Savings = 7,500.00
-- BURS Utilization = 112,500.00 | DV Gross = 112,500.00 | Non-VAT Tax (5%) = 5,625.00
-- DV Net Amount Due = 106,875.00 | Balanced Accounting Entry
-- =============================================================================
INSERT IGNORE INTO procurements (
    reference_no,
    title,
    description,
    procurement_type,
    abc,
    budget_source,
    deadline,
    status,
    awarded_amount,
    savings,
    created_at
) VALUES (
    'CHR-CAR-DEMO-2026-001',
    '[DEMO] Supply of Archival Boxes and Acid-Free Case Folders',
    'Fictional demonstration scenario with consistent ABC, awarded contract amount, realized savings, and balanced BURS/DV draft entries.',
    'NP-53.9 Small Value Procurement',
    120000.00,
    'GAA 2026 - General Administration and Support (DEMO)',
    '2026-06-30',
    'Awarded',
    112500.00,
    7500.00,
    '2026-03-02 09:00:00'
);

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder A1 (Fictional)', 'Pinewood Archival Supply Co. (Fictional)', 112500.00,
       'Compliant fictional quotation within ABC; delivery within 10 calendar days.', 'Selected', '2026-03-08 10:15:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-001'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Pinewood Archival Supply Co. (Fictional)'
  );

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder A2 (Fictional)', 'Cordillera Paperworks Trading (Fictional)', 118000.00,
       'Compliant fictional quotation; higher total bid price.', 'Not Selected', '2026-03-09 14:20:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-001'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Cordillera Paperworks Trading (Fictional)'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Procurement Created', NULL, 'Open',
       'Fictional Scenario 1 created for offline/online AI demonstration.', '2026-03-02 09:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-001'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Procurement Created'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Contract Awarded', 'For Evaluation', 'Awarded',
       'Awarded to Pinewood Archival Supply Co. (Fictional). Realized savings: PHP 7,500.00.', '2026-03-12 15:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-001'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Contract Awarded'
  );

INSERT INTO procurement_document_details (
    procurement_id,
    burs_serial_no, burs_date, fund_cluster, payee_name, payee_office, payee_address,
    responsibility_center, particulars, mfo_pap, uacs_object_code, utilization_amount,
    dv_number, dv_date, mode_of_payment, tin_or_employee_no, ors_burs_number, gross_payment_amount,
    tax_applicable, tax_classification, tax_base_amount, vat_withheld_amount, ewt_withheld_amount,
    total_withholding_amount, net_amount_due,
    accounting_account_title, accounting_uacs_code, accounting_debit_amount,
    accounting_due_to_bir_amount, accounting_cash_in_bank_amount, jev_number, accounting_notes,
    burs_cert_a_name, burs_cert_a_position, burs_cert_b_name, burs_cert_b_position,
    dv_supervisor_name, dv_supervisor_position, dv_accounting_cert_name, dv_accounting_cert_position,
    dv_approver_name, dv_approver_position,
    payee_confirmed, amount_confirmed, signatories_confirmed
)
SELECT
    p.id,
    '02-101101-2026-03-0001', '2026-03-14', '01 - Regular Agency Fund',
    'Pinewood Archival Supply Co. (Fictional)', 'Main Demo Branch', '100 Sample Street, Baguio City (Fictional)',
    '00-001-00-00001', 'To payment for the supply and delivery of archival boxes and acid-free case folders per Demo PO No. 2026-001.',
    '100000100001000', '5020301000', 112500.00,
    '101-26-03-001', '2026-03-15', 'MDS Check', '000-100-001-000', '02-101101-2026-03-0001', 112500.00,
    1, 'Non-VAT', 112500.00, 3375.00, 2250.00, 5625.00, 106875.00,
    'Office Supplies Expenses', '5020301000', 112500.00, 5625.00, 106875.00, 'JEV-DEMO-2026-001',
    'Balanced Non-VAT entry (3% percentage tax + 2% EWT = PHP 5,625.00).',
    'Sample Requesting Officer (Fictional)', 'Administrative Officer V (Demo)',
    'Sample Budget Officer (Fictional)', 'Budget Officer III (Demo)',
    'Sample Division Chief (Fictional)', 'Chief Administrative Officer (Demo)',
    'Sample Accountant (Fictional)', 'Accountant III (Demo)',
    'Sample Regional Director (Fictional)', 'Regional Director (Demo)',
    1, 1, 1
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-001'
  AND NOT EXISTS (
      SELECT 1 FROM procurement_document_details d WHERE d.procurement_id = p.id
  );


-- =============================================================================
-- SCENARIO 2: Amount Exceeding the Approved Budget (ABC)
-- Reference No.: CHR-CAR-DEMO-2026-002
-- ABC = 200,000.00 | Awarded = 218,500.00 (EXCEEDS ABC!) | Savings = -18,500.00
-- BURS Utilization = 218,500.00 | DV Gross = 218,500.00 (Both exceed ABC)
-- =============================================================================
INSERT IGNORE INTO procurements (
    reference_no,
    title,
    description,
    procurement_type,
    abc,
    budget_source,
    deadline,
    status,
    awarded_amount,
    savings,
    created_at
) VALUES (
    'CHR-CAR-DEMO-2026-002',
    '[DEMO] Regional Conference Audio-Visual Equipment Package',
    'Fictional demonstration scenario where the recorded winning bid, awarded amount, BURS utilization, and DV gross amount exceed the Approved Budget for the Contract (ABC).',
    'NP-53.9 Small Value Procurement',
    200000.00,
    'GAA 2026 - Human Rights Promotion Program (DEMO)',
    '2026-07-15',
    'Awarded',
    218500.00,
    -18500.00,
    '2026-03-05 10:00:00'
);

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder B1 (Fictional)', 'Cordillera Sound & Visuals (Fictional)', 218500.00,
       'Fictional bid intentionally above ABC to demonstrate budget-ceiling validation errors.', 'Selected', '2026-03-10 11:30:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-002'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Cordillera Sound & Visuals (Fictional)'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Procurement Created', NULL, 'Open',
       'Fictional Scenario 2 created to demonstrate ABC overrun detection.', '2026-03-05 10:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-002'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Procurement Created'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Contract Awarded', 'For Evaluation', 'Awarded',
       'Demo award recorded at PHP 218,500.00 against PHP 200,000.00 ABC for error testing.', '2026-03-14 16:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-002'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Contract Awarded'
  );

INSERT INTO procurement_document_details (
    procurement_id,
    burs_serial_no, burs_date, fund_cluster, payee_name, payee_office, payee_address,
    responsibility_center, particulars, mfo_pap, uacs_object_code, utilization_amount,
    dv_number, dv_date, mode_of_payment, tin_or_employee_no, ors_burs_number, gross_payment_amount,
    tax_applicable, tax_classification, tax_base_amount, vat_withheld_amount, ewt_withheld_amount,
    total_withholding_amount, net_amount_due,
    accounting_account_title, accounting_uacs_code, accounting_debit_amount,
    accounting_due_to_bir_amount, accounting_cash_in_bank_amount,
    payee_confirmed, amount_confirmed, signatories_confirmed
)
SELECT
    p.id,
    '02-101101-2026-03-0002', '2026-03-16', '01 - Regular Agency Fund',
    'Cordillera Sound & Visuals (Fictional)', 'AV Division Demo', '202 Sample Avenue, Baguio City (Fictional)',
    '00-001-00-00002', 'To payment for conference audio-visual equipment package per Demo PO No. 2026-002.',
    '310100100002000', '5020321000', 218500.00,
    '101-26-03-002', '2026-03-16', 'MDS Check', '000-200-002-000', '02-101101-2026-03-0002', 218500.00,
    1, 'Non-VAT', 218500.00, 6555.00, 4370.00, 10925.00, 207575.00,
    'Semi-Expendable ICT Equipment', '5020321000', 218500.00, 10925.00, 207575.00,
    1, 1, 0
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-002'
  AND NOT EXISTS (
      SELECT 1 FROM procurement_document_details d WHERE d.procurement_id = p.id
  );


-- =============================================================================
-- SCENARIO 3: Incomplete BURS and DV Information
-- Reference No.: CHR-CAR-DEMO-2026-003
-- ABC = 85,000.00 | Awarded = 79,000.00 | Savings = 6,000.00
-- Partial BURS/DV draft missing required dates, codes, DV numbers, tax, accounting, signatories
-- =============================================================================
INSERT IGNORE INTO procurements (
    reference_no,
    title,
    description,
    procurement_type,
    abc,
    budget_source,
    deadline,
    status,
    awarded_amount,
    savings,
    created_at
) VALUES (
    'CHR-CAR-DEMO-2026-003',
    '[DEMO] Printing of Human Rights Information Booklets',
    'Fictional demonstration scenario with valid procurement financial values but an incomplete BURS and DV draft requiring manual completion prior to Excel export.',
    'NP-53.9 Small Value Procurement',
    85000.00,
    'GAA 2026 - Public Information & Advocacy (DEMO)',
    '2026-07-20',
    'Awarded',
    79000.00,
    6000.00,
    '2026-03-08 08:45:00'
);

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder C1 (Fictional)', 'Highland Printworks Cooperative (Fictional)', 79000.00,
       'Compliant fictional print quotation within ABC.', 'Selected', '2026-03-11 09:50:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-003'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Highland Printworks Cooperative (Fictional)'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Procurement Created', NULL, 'Open',
       'Fictional Scenario 3 created to demonstrate incomplete BURS/DV detection.', '2026-03-08 08:45:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-003'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Procurement Created'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Contract Awarded', 'For Evaluation', 'Awarded',
       'Awarded to Highland Printworks Cooperative (Fictional). BURS/DV draft still in progress.', '2026-03-15 11:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-003'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Contract Awarded'
  );

INSERT INTO procurement_document_details (
    procurement_id,
    burs_serial_no,
    payee_name,
    particulars,
    utilization_amount,
    payee_confirmed,
    amount_confirmed,
    signatories_confirmed
)
SELECT
    p.id,
    '02-101101-2026-03-0003',
    'Highland Printworks Cooperative (Fictional)',
    'Draft particulars for printing of human rights information booklets (incomplete BURS/DV fields for demo).',
    79000.00,
    0,
    0,
    0
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-003'
  AND NOT EXISTS (
      SELECT 1 FROM procurement_document_details d WHERE d.procurement_id = p.id
  );


-- =============================================================================
-- SCENARIO 4: Inconsistent Contract and Payable Amounts
-- Reference No.: CHR-CAR-DEMO-2026-004
-- ABC = 95,000.00 | Awarded = 88,000.00 | Stored Savings = 5,000.00 (Expected 7,000.00)
-- BURS Utilization = 88,000.00 | DV Gross = 92,500.00 (Exceeds BURS & Awarded!)
-- DV Net = 89,000.00 (Exceeds Gross - Tax = 87,875.00) | Accounting Unbalanced
-- =============================================================================
INSERT IGNORE INTO procurements (
    reference_no,
    title,
    description,
    procurement_type,
    abc,
    budget_source,
    deadline,
    status,
    awarded_amount,
    savings,
    created_at
) VALUES (
    'CHR-CAR-DEMO-2026-004',
    '[DEMO] Preventive Maintenance of Regional Backup Generator',
    'Fictional demonstration scenario with conflicting contract award, stored savings, BURS utilization, DV gross payment, net amount due, and accounting totals.',
    'NP-53.9 Small Value Procurement',
    95000.00,
    'GAA 2026 - Facilities Maintenance Fund (DEMO)',
    '2026-07-25',
    'In Progress',
    88000.00,
    5000.00,
    '2026-03-10 13:15:00'
);

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder D1 (Fictional)', 'Summit Power Systems (Fictional)', 88000.00,
       'Compliant fictional maintenance bid at PHP 88,000.00.', 'Selected', '2026-03-13 15:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-004'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Summit Power Systems (Fictional)'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Procurement Created', NULL, 'Open',
       'Fictional Scenario 4 created to demonstrate contract vs payable amount discrepancies.', '2026-03-10 13:15:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-004'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Procurement Created'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Contract Awarded', 'For Evaluation', 'Awarded',
       'Awarded to Summit Power Systems (Fictional) for PHP 88,000.00.', '2026-03-16 10:30:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-004'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Contract Awarded'
  );

INSERT INTO procurement_document_details (
    procurement_id,
    burs_serial_no, burs_date, fund_cluster, payee_name, payee_office, payee_address,
    responsibility_center, particulars, mfo_pap, uacs_object_code, utilization_amount,
    dv_number, dv_date, mode_of_payment, tin_or_employee_no, ors_burs_number, gross_payment_amount,
    tax_applicable, tax_classification, tax_base_amount, vat_withheld_amount, ewt_withheld_amount,
    total_withholding_amount, net_amount_due,
    accounting_account_title, accounting_uacs_code, accounting_debit_amount,
    accounting_due_to_bir_amount, accounting_cash_in_bank_amount,
    burs_cert_a_name, burs_cert_a_position, burs_cert_b_name, burs_cert_b_position,
    dv_supervisor_name, dv_supervisor_position, dv_accounting_cert_name, dv_accounting_cert_position,
    dv_approver_name, dv_approver_position,
    payee_confirmed, amount_confirmed, signatories_confirmed
)
SELECT
    p.id,
    '02-101101-2026-03-0004', '2026-03-17', '01 - Regular Agency Fund',
    'Summit Power Systems (Fictional)', 'Service Operations Demo', '404 Sample Road, La Trinidad (Fictional)',
    '00-001-00-00004', 'To payment for preventive maintenance of backup generator per Demo Work Order No. 2026-004.',
    '100000100001000', '5021305000', 88000.00,
    '101-26-03-004', '2026-03-18', 'MDS Check', '000-400-004-000', '02-101101-2026-03-0004', 92500.00,
    1, 'Non-VAT', 92500.00, 2775.00, 1850.00, 4625.00, 89000.00,
    'Repairs and Maintenance - Machinery and Equipment', '5021305000', 92500.00, 4625.00, 89000.00,
    'Sample Requesting Officer (Fictional)', 'Administrative Officer V (Demo)',
    'Sample Budget Officer (Fictional)', 'Budget Officer III (Demo)',
    'Sample Division Chief (Fictional)', 'Chief Administrative Officer (Demo)',
    'Sample Accountant (Fictional)', 'Accountant III (Demo)',
    'Sample Regional Director (Fictional)', 'Regional Director (Demo)',
    1, 1, 1
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-004'
  AND NOT EXISTS (
      SELECT 1 FROM procurement_document_details d WHERE d.procurement_id = p.id
  );


-- =============================================================================
-- SCENARIO 5: Completed Procurement Transaction
-- Reference No.: CHR-CAR-DEMO-2026-005
-- ABC = 180,000.00 | Awarded = 168,000.00 | Savings = 12,000.00
-- VAT Calculation: Tax Base = 150,000.00 | 5% VAT = 7,500.00 | 2% EWT = 3,000.00
-- Total Tax = 10,500.00 | Net Due = 157,500.00 | Complete Payment & Receipt Details
-- =============================================================================
INSERT IGNORE INTO procurements (
    reference_no,
    title,
    description,
    procurement_type,
    abc,
    budget_source,
    deadline,
    status,
    awarded_amount,
    savings,
    created_at
) VALUES (
    'CHR-CAR-DEMO-2026-005',
    '[DEMO] Renewal of Annual Office Internet and Firewall Subscription',
    'Fictional demonstration scenario showing a fully completed procurement transaction with VAT withholding computation, balanced accounting entries, ADA payment reference, and official receipt details.',
    'Direct Contracting',
    180000.00,
    'GAA 2026 - ICT Operations & Connectivity (DEMO)',
    '2026-06-15',
    'Completed',
    168000.00,
    12000.00,
    '2026-02-10 08:30:00'
);

INSERT INTO bids (procurement_id, bidder_name, company_name, bid_amount, remarks, status, submitted_at)
SELECT p.id, 'Sample Bidder E1 (Fictional)', 'Northern Fiber Connectivity Corp. (Fictional)', 168000.00,
       'Compliant annual enterprise fiber renewal quotation within ABC.', 'Selected', '2026-02-14 11:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-005'
  AND NOT EXISTS (
      SELECT 1 FROM bids b WHERE b.procurement_id = p.id AND b.company_name = 'Northern Fiber Connectivity Corp. (Fictional)'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Procurement Created', NULL, 'Open',
       'Fictional Scenario 5 created for completed transaction demonstration.', '2026-02-10 08:30:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-005'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Procurement Created'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Contract Awarded', 'For Evaluation', 'Awarded',
       'Awarded to Northern Fiber Connectivity Corp. (Fictional). Realized savings: PHP 12,000.00.', '2026-02-20 14:00:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-005'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.action = 'Contract Awarded'
  );

INSERT INTO transaction_history (procurement_id, action, old_value, new_value, remarks, created_at)
SELECT p.id, 'Status Changed', 'Awarded', 'Completed',
       'Service renewed, ADA payment released (ADA-DEMO-2026-005), and Official Receipt recorded.', '2026-03-21 16:45:00'
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-005'
  AND NOT EXISTS (
      SELECT 1 FROM transaction_history h WHERE h.procurement_id = p.id AND h.new_value = 'Completed'
  );

INSERT INTO procurement_document_details (
    procurement_id,
    burs_serial_no, burs_date, fund_cluster, payee_name, payee_office, payee_address,
    responsibility_center, particulars, mfo_pap, uacs_object_code, utilization_amount,
    dv_number, dv_date, mode_of_payment, tin_or_employee_no, ors_burs_number, gross_payment_amount,
    tax_applicable, tax_classification, tax_base_amount, vat_withheld_amount, ewt_withheld_amount,
    total_withholding_amount, net_amount_due,
    accounting_account_title, accounting_uacs_code, accounting_debit_amount,
    accounting_due_to_bir_amount, accounting_cash_in_bank_amount, jev_number, accounting_notes,
    check_ada_reference_no, payment_date, bank_name_account_no, receipt_reference, receipt_date, receipt_printed_name,
    burs_cert_a_name, burs_cert_a_position, burs_cert_b_name, burs_cert_b_position,
    dv_supervisor_name, dv_supervisor_position, dv_accounting_cert_name, dv_accounting_cert_position,
    dv_approver_name, dv_approver_position,
    payee_confirmed, amount_confirmed, signatories_confirmed
)
SELECT
    p.id,
    '02-101101-2026-03-0005', '2026-03-18', '01 - Regular Agency Fund',
    'Northern Fiber Connectivity Corp. (Fictional)', 'Enterprise Accounts Demo', '505 Sample Boulevard, Baguio City (Fictional)',
    '00-001-00-00005', 'To payment for annual office internet and firewall subscription renewal per Demo Contract No. 2026-005.',
    '100000100001000', '5020503000', 168000.00,
    '101-26-03-005', '2026-03-19', 'ADA', '000-500-005-000', '02-101101-2026-03-0005', 168000.00,
    1, 'VAT', 150000.00, 7500.00, 3000.00, 10500.00, 157500.00,
    'Internet Subscription Expenses', '5020503000', 168000.00, 10500.00, 157500.00, 'JEV-DEMO-2026-005',
    'Balanced VAT entry (Tax Base PHP 150,000.00; 5% VAT PHP 7,500.00 + 2% EWT PHP 3,000.00).',
    'ADA-DEMO-2026-005', '2026-03-20', 'Demo Government Bank (Account 0000-0000-05)',
    'OR-DEMO-2026-00412', '2026-03-21', 'Sample Payee Representative E (Fictional)',
    'Sample Requesting Officer (Fictional)', 'Administrative Officer V (Demo)',
    'Sample Budget Officer (Fictional)', 'Budget Officer III (Demo)',
    'Sample Division Chief (Fictional)', 'Chief Administrative Officer (Demo)',
    'Sample Accountant (Fictional)', 'Accountant III (Demo)',
    'Sample Regional Director (Fictional)', 'Regional Director (Demo)',
    1, 1, 1
FROM procurements p
WHERE p.reference_no = 'CHR-CAR-DEMO-2026-005'
  AND NOT EXISTS (
      SELECT 1 FROM procurement_document_details d WHERE d.procurement_id = p.id
  );
