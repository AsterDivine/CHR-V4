<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: api/helpers/burs_dv_calculator.php
 * =============================================================================
 *
 * Pure deterministic mathematical helper for CHR BURS (Budget Utilization
 * Request and Status) and DV (Disbursement Voucher) calculations.
 *
 * IMPORTANT:
 * All financial figures, tax deductions, net payables, savings, and peso-word
 * conversions are computed strictly using deterministic PHP arithmetic —
 * NEVER artificial intelligence.
 */

/**
 * Computes deterministic BURS & DV financial amounts from procurement figures.
 *
 * Formulas:
 * - Gross Amount = Awarded Amount (when awarded), otherwise Approved Budget (ABC)
 * - Tax Withheld = round(Gross Amount * (Tax Rate / 100), 2)
 * - Net Amount Payable = round(Gross Amount - Tax Withheld, 2)
 * - Realized Savings = round(ABC - Awarded Amount, 2) when awarded
 *
 * Used by: api/documents/get_voucher_data.php and api/documents/generate_burs_dv.php
 * Database table affected: None (pure arithmetic helper).
 *
 * @param float      $abc           Approved Budget for the Contract (ABC).
 * @param float|null $awardedAmount Awarded contract price, or null if not yet awarded.
 * @param float      $taxRate       Optional withholding tax percentage (0 to 30).
 * @return array Deterministic financial breakdown.
 */
function calculateBursDvAmounts($abc, $awardedAmount = null, $taxRate = 0.0) {
    $safeAbc = max(0.0, round((float)$abc, 2));
    $hasAward = ($awardedAmount !== null && $awardedAmount !== '' && is_numeric($awardedAmount));
    $safeAwarded = $hasAward ? max(0.0, round((float)$awardedAmount, 2)) : null;

    // Clamp tax rate to sensible Philippine withholding range (0% - 30%)
    $safeTaxRate = max(0.0, min(30.0, round((float)$taxRate, 2)));

    // Use awarded contract price when available; fall back to ABC for pre-award BURS drafts
    $grossAmount = $safeAwarded !== null ? $safeAwarded : $safeAbc;
    $amountBasis = $safeAwarded !== null ? 'Awarded Contract Amount' : 'Approved Budget (ABC - Pre-Award Draft)';

    $taxWithheld = round($grossAmount * ($safeTaxRate / 100.0), 2);
    $netAmount   = round($grossAmount - $taxWithheld, 2);

    $realizedSavings = $safeAwarded !== null ? round($safeAbc - $safeAwarded, 2) : null;
    $savingsRate     = ($realizedSavings !== null && $safeAbc > 0)
        ? round(($realizedSavings / $safeAbc) * 100.0, 2)
        : null;

    return [
        'abc'              => $safeAbc,
        'awarded_amount'   => $safeAwarded,
        'amount_basis'     => $amountBasis,
        'gross_amount'     => $grossAmount,
        'tax_rate'         => $safeTaxRate,
        'tax_withheld'     => $taxWithheld,
        'net_amount'       => $netAmount,
        'realized_savings' => $realizedSavings,
        'savings_rate'     => $savingsRate,
    ];
}

/**
 * Formats a numeric value as Philippine Peso text for Excel cells (e.g. PHP 142,500.00).
 *
 * @param float|null $amount Numeric amount.
 * @return string
 */
function formatPhpCurrencyText($amount) {
    if ($amount === null || !is_numeric($amount)) {
        return 'N/A';
    }
    return 'PHP ' . number_format((float)$amount, 2, '.', ',');
}

/**
 * Converts a non-negative integer (< 1,000,000,000) into English words deterministically.
 * Used internally by convertAmountToPesoWords().
 *
 * @param int $number
 * @return string
 */
function integerToWords($number) {
    $ones = [
        0 => 'Zero', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four',
        5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine',
        10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen',
        14 => 'Fourteen', 15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen',
        18 => 'Eighteen', 19 => 'Nineteen',
    ];
    $tens = [
        2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty',
        6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety',
    ];

    $n = (int)$number;
    if ($n < 20) {
        return $ones[$n];
    }
    if ($n < 100) {
        $t = intdiv($n, 10);
        $r = $n % 10;
        return $tens[$t] . ($r > 0 ? '-' . $ones[$r] : '');
    }
    if ($n < 1000) {
        $h = intdiv($n, 100);
        $r = $n % 100;
        return $ones[$h] . ' Hundred' . ($r > 0 ? ' ' . integerToWords($r) : '');
    }
    if ($n < 1000000) {
        $th = intdiv($n, 1000);
        $r  = $n % 1000;
        return integerToWords($th) . ' Thousand' . ($r > 0 ? ' ' . integerToWords($r) : '');
    }
    if ($n < 1000000000) {
        $m = intdiv($n, 1000000);
        $r = $n % 1000000;
        return integerToWords($m) . ' Million' . ($r > 0 ? ' ' . integerToWords($r) : '');
    }

    return number_format($n);
}

/**
 * Converts a peso amount into standard Philippine government voucher wording
 * (e.g., "One Hundred Thirty-Five Thousand Three Hundred Seventy-Five Pesos and 00/100 Only").
 *
 * @param float $amount
 * @return string
 */
function convertAmountToPesoWords($amount) {
    $rounded  = max(0.0, round((float)$amount, 2));
    $pesos    = (int)floor($rounded);
    $centavos = (int)round(($rounded - $pesos) * 100);

    if ($centavos >= 100) {
        $pesos += 1;
        $centavos = 0;
    }

    $pesoLabel = ($pesos === 1) ? 'Peso' : 'Pesos';
    return sprintf('%s %s and %02d/100 Only', integerToWords($pesos), $pesoLabel, $centavos);
}
