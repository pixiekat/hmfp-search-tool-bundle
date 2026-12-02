<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

/**
 * Decides which billing codes say something about what a physician DOES.
 *
 * Most billed codes are not interests. Office visits (99213), blood draws
 * (36415), lab panels and flu shots are billed by nearly everyone, in volumes
 * that would push every real procedure off the top 10. This filter removes
 * them so the ranking is left with codes that distinguish one physician from
 * another.
 *
 * The lists below are a starting point to TUNE, not settled policy. Run with
 * `--dry-run -v`, read what comes out, and add to them. Each entry says why it
 * is there, so the next person can tell a deliberate exclusion from an
 * accident.
 *
 * Pure: no I/O, so the rules are pinned by HcpcsFilterTest.
 *
 * Background
 *   HCPCS Level I codes are CPT: five digits, or four digits + F (quality
 *   measures) / T (emerging technology). Level II codes are a letter + four
 *   digits (J = drugs, A = supplies, E = equipment…).
 *
 * @see https://www.cms.gov/medicare/coding-billing/healthcare-common-procedure-system
 */
final class HcpcsFilter {

  /**
   * Numeric CPT ranges to exclude, inclusive. [from, to, reason].
   */
  private const EXCLUDED_RANGES = [
    // Evaluation & management: office/hospital/nursing-home visits,
    // consultations, care management. Every clinician bills these.
    [99202, 99499, 'Visits (E/M)'],
    // Pathology and laboratory. Ordered by everyone, performed by the lab.
    [80000, 89999, 'Lab'],
    // Vaccines, toxoids and their administration.
    [90281, 90749, 'Vaccines'],
  ];

  /**
   * Single codes to exclude. code → reason.
   */
  private const EXCLUDED_CODES = [
    '36415' => 'Blood draw',
    '36416' => 'Blood draw',
    '96372' => 'Injection admin',
    '93000' => 'Routine ECG',
    '93005' => 'Routine ECG',
    '93010' => 'Routine ECG',
  ];

  /**
   * Level II prefixes to exclude. letter → reason.
   */
  private const EXCLUDED_PREFIXES = [
    'A' => 'Supplies / transport',
    'E' => 'Durable equipment',
    'J' => 'Drugs',
    'K' => 'Durable equipment',
    'L' => 'Orthotics / prosthetics',
    'Q' => 'Drugs / supplies',
    // T codes are Medicaid state-specific service codes (e.g. T1015 clinic
    // visit) — administrative, not procedures.
    'T' => 'Medicaid state codes',
  ];

  /**
   * Why a code is excluded, or null when it should be kept.
   *
   * @param string $code The HCPCS code as it appears in the file.
   * @param bool $isDrug Medicare's HCPCS_Drug_Ind; true for drug codes the
   *   prefix rules might miss.
   *
   * @return string|null A short reason, grouped in the run summary.
   */
  public function excludedBecause(string $code, bool $isDrug = false): ?string {
    $code = strtoupper(trim($code));

    if (!preg_match('/^[0-9A-Z]{5}$/', $code)) {
      return 'Malformed code';
    }

    if ($isDrug) {
      return 'Drugs';
    }

    // Category II (####F): quality-reporting codes, never a service.
    if (str_ends_with($code, 'F') && ctype_digit(substr($code, 0, 4))) {
      return 'Quality reporting (Cat II)';
    }

    if (isset(self::EXCLUDED_CODES[$code])) {
      return self::EXCLUDED_CODES[$code];
    }

    if (isset(self::EXCLUDED_PREFIXES[$code[0]])) {
      return self::EXCLUDED_PREFIXES[$code[0]];
    }

    if (ctype_digit($code)) {
      $number = (int) $code;

      foreach (self::EXCLUDED_RANGES as [$from, $to, $reason]) {
        if ($number >= $from && $number <= $to) {
          return $reason;
        }
      }
    }

    return null;
  }
}
