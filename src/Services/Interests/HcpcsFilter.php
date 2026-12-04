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
    // Anesthesia (00100–01999). Named after SOMEONE ELSE'S operation:
    // "Anesthesia for … total knee joint replacement" would make the
    // anesthesiologist look like a knee surgeon. Their own procedures (nerve
    // blocks, spinal injections) have ordinary surgical codes and are kept.
    [100, 1999, 'Anesthesia'],
    // Evaluation & management: office/hospital/nursing-home visits,
    // consultations, care management. Every clinician bills these.
    [99202, 99499, 'Visits (E/M)'],
    // Pathology and laboratory. Ordered by everyone, performed by the lab.
    [80000, 89999, 'Lab'],
    // Vaccines, toxoids and their administration.
    [90281, 90749, 'Vaccines'],
    // General eye exams: the ophthalmologist's equivalent of an office visit.
    [92002, 92014, 'Visits (E/M)'],
    // Moderate sedation, billed alongside whatever the actual procedure was.
    [99151, 99157, 'Sedation'],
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
    // Brief questionnaire scoring (PHQ-9 and similar), done in any clinic.
    '96127' => 'Screening / counselling',

    // G codes are listed one by one, never by prefix: the same letter covers
    // real procedures (G0105 and G0121 screening colonoscopy, G0339 robotic
    // radiosurgery, G0289 knee arthroscopy) that must be kept.
    'G0008' => 'Vaccines',
    'G0009' => 'Vaccines',
    'G0010' => 'Vaccines',
    // Home health / hospice certification and oversight: paperwork.
    'G0179' => 'Care paperwork',
    'G0180' => 'Care paperwork',
    'G0181' => 'Care paperwork',
    'G0182' => 'Care paperwork',
    // Prolonged-visit add-ons.
    'G0316' => 'Visits (E/M)',
    'G0317' => 'Visits (E/M)',
    'G0318' => 'Visits (E/M)',
    'G2212' => 'Visits (E/M)',
    // "Welcome to Medicare" exam, its ECGs, and annual wellness visits.
    'G0402' => 'Visits (E/M)',
    'G0403' => 'Routine ECG',
    'G0404' => 'Routine ECG',
    'G0405' => 'Routine ECG',
    'G0438' => 'Visits (E/M)',
    'G0439' => 'Visits (E/M)',
    // Follow-up inpatient and telehealth consultations.
    'G0406' => 'Visits (E/M)',
    'G0407' => 'Visits (E/M)',
    'G0408' => 'Visits (E/M)',
    'G0425' => 'Visits (E/M)',
    'G0426' => 'Visits (E/M)',
    'G0427' => 'Visits (E/M)',
    // Annual preventive screening and counselling, billed across primary care.
    'G0442' => 'Screening / counselling',
    'G0443' => 'Screening / counselling',
    'G0444' => 'Screening / counselling',
    'G0445' => 'Screening / counselling',
    'G0446' => 'Screening / counselling',
    'G0447' => 'Screening / counselling',
    'G0473' => 'Screening / counselling',
    'G0500' => 'Sedation',
    // Virtual check-ins and emailed photos.
    'G2010' => 'Visits (E/M)',
    'G2012' => 'Visits (E/M)',
    'G2250' => 'Visits (E/M)',
    'G2251' => 'Visits (E/M)',
    'G2252' => 'Visits (E/M)',
    // "Visit complexity": an add-on to an ordinary office visit.
    'G2211' => 'Visits (E/M)',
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
