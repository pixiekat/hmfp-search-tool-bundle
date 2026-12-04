<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Procedures each physician performs, from CMS claims data.
 *
 * Reads two public, NPI-keyed datasets and adds their patient counts together:
 *
 *   Medicare  "Physician & Other Practitioners — by Provider and Service"
 *             (data.cms.gov). One file per year; one row per NPI × code ×
 *             place of service. Patients 65+ and disability, so thin on
 *             paediatrics and obstetrics.
 *   Medicaid  "Medicaid Provider Spending" (opendata.hhs.gov, Feb 2026).
 *             One national file, 2018–2024; one row per billing NPI ×
 *             servicing NPI × code × month. Fills exactly the gaps above.
 *
 * Pass each with `--file`. Which is which is worked out from the header row,
 * so order and file names do not matter. `.gz` files are read directly.
 *
 * How a physician's list is built
 *   1. Keep rows whose NPI is one of ours (Medicare: Rndrng_NPI; Medicaid:
 *      the SERVICING NPI — the billing NPI is usually the group practice and
 *      would credit every procedure to "HMFP").
 *   2. Drop codes HcpcsFilter excludes (visits, labs, drugs…).
 *   3. Sum patients per code across files: Medicare Tot_Benes + Medicaid
 *      TOTAL_PATIENTS (TOTAL_UNIQUE_BENEFICIARIES in some releases).
 *   4. Name each code from Medicare's HCPCS_Desc. The Medicaid file has no
 *      descriptions, so a code that appears ONLY in Medicaid data, and in no
 *      Medicare file passed, cannot be named and is skipped (counted in the
 *      summary). Passing more Medicare years fills more names.
 *   5. Rank by patients, strongest first; ties by name, so re-runs agree.
 *
 * Known approximations — fine for ranking, wrong as statistics
 *   - Medicaid counts patients per MONTH, so summing months counts a patient
 *     seen in March and May twice. Medicaid procedures are therefore somewhat
 *     inflated against Medicare ones. Treat the score as "how much of their
 *     practice", never as a head count.
 *   - Medicare rows split by place of service (facility / office) are summed,
 *     with the same small double-count risk.
 *   - Both datasets suppress low-volume provider/code pairs for privacy, so a
 *     rare procedure someone does a handful of times will never appear.
 *
 * Licensing
 *   Medicare's HCPCS_Desc text for Level I codes is CPT, owned by the AMA.
 *   CMS distributes it under licence; showing it in our UI may need the
 *   hospital's own CPT licence. Confirm with billing/compliance before these
 *   terms go public.
 */
#[AsTaggedItem('cms')]
final class CmsClaimsSource implements InterestSourceInterface {

  /**
   * Header names, as published. Matched case-insensitively.
   *
   * A list means the column has been published under more than one name; the
   * first one present in the file is used.
   */
  private const MEDICARE_COLUMNS = [
    'npi'      => 'Rndrng_NPI',
    'code'     => 'HCPCS_Cd',
    'desc'     => 'HCPCS_Desc',
    'patients' => 'Tot_Benes',
    'drug'     => 'HCPCS_Drug_Ind',
  ];

  private const MEDICAID_COLUMNS = [
    'npi'      => 'SERVICING_PROVIDER_NPI_NUM',
    'code'     => 'HCPCS_CODE',
    'patients' => ['TOTAL_PATIENTS', 'TOTAL_UNIQUE_BENEFICIARIES'],
    'month'    => 'CLAIM_FROM_MONTH',
  ];

  /**
   * The longest name that fits vocabulary_terms.name (VARCHAR 255).
   *
   * CMS cuts its own descriptions off at 256 characters, so one that is too
   * long is also usually chopped mid-sentence. It is skipped, not trimmed.
   */
  private const MAX_NAME_LENGTH = 255;

  /**
   * How often, in rows, the progress callback fires. Medicaid is hundreds of
   * millions of rows; a heartbeat every million keeps the console honest.
   */
  private const PROGRESS_EVERY = 1_000_000;

  /**
   * NPI → code → ['medicare' => int, 'medicaid' => int].
   *
   * @var array<string, array<string, array{medicare: int, medicaid: int}>>
   */
  private array $patients = [];

  /**
   * HCPCS code → description, from Medicare files.
   *
   * @var array<string, string>
   */
  private array $descriptions = [];

  /**
   * Run statistics for notes().
   *
   * @var array{files: list<string>, rows: int, kept: int, excluded: array<string, int>, unnamed: array<string, true>, tooLong: array<string, true>}
   */
  private array $stats = ['files' => [], 'rows' => 0, 'kept' => 0, 'excluded' => [], 'unnamed' => [], 'tooLong' => []];

  public function __construct(
    private readonly HcpcsFilter $filter,
  ) {  }

  public function label(): string {
    return 'CMS claims';
  }

  public function field(): EditableField {
    return EditableField::Procedures;
  }

  /**
   * 11 patients: CMS suppresses anything below that for privacy anyway, so a
   * lower bar only admits Medicaid month-sums of tiny counts.
   */
  public function defaultMinScore(): int {
    return 11;
  }

  /**
   * Reads every file once, keeping only our physicians' rows.
   *
   * Medicare files are read FIRST regardless of the order given, so their
   * descriptions are known before Medicaid rows are counted. (Order does not
   * affect the counts, only the clarity of the reasoning.)
   *
   * @param array{since?: int|null, progress?: callable(string, int): void} $options
   *   `since`: earliest claim year, applied to Medicaid's CLAIM_FROM_MONTH.
   *   Medicare files are already one year each, so choose those by file.
   *   `progress`: called with (file, rowsSoFar) every PROGRESS_EVERY rows.
   */
  public function prepare(array $files, array $npis, array $options = []): void {
    if ($files === []) {
      throw new \RuntimeException(
        'The cms source needs at least one --file: a Medicare "by Provider and Service" CSV and/or the Medicaid Provider Spending CSV.',
      );
    }

    // Classify every file before reading any, so a typo in the last path
    // fails in a second rather than after an hour of reading the first.
    $classified = ['medicare' => [], 'medicaid' => []];
    foreach ($files as $file) {
      [$kind, $columns] = $this->classify($file);
      $classified[$kind][] = [$file, $columns];
    }

    $since    = $options['since'] ?? null;
    $progress = $options['progress'] ?? null;

    foreach ([...$classified['medicare'], ...$classified['medicaid']] as [$file, $columns]) {
      $this->read($file, $columns, $npis, $since, $progress);
    }
  }

  public function suggest(Physician $physician, int $top, float|int $minScore): array {
    $npi = (string) $physician->getNpi();

    $candidates = [];
    foreach ($this->patients[$npi] ?? [] as $code => $counts) {
      $total = $counts['medicare'] + $counts['medicaid'];

      if ($total < $minScore) {
        continue;
      }

      $name = $this->descriptions[$code] ?? null;
      if ($name === null) {
        $this->stats['unnamed'][$code] = true;
        continue;
      }

      // Skipped before the top-N cut, so the next procedure takes the slot.
      // Saving it would fail the whole batch with "Data too long".
      if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
        $this->stats['tooLong'][$code] = true;
        continue;
      }

      $candidates[] = new SuggestedTerm(
        name: $name,
        score: $total,
        code: (string) $code,
        evidence: sprintf('%s patients (Medicare %s, Medicaid %s)',
          number_format($total), number_format($counts['medicare']), number_format($counts['medicaid'])),
      );
    }

    usort(
      $candidates,
      static fn (SuggestedTerm $a, SuggestedTerm $b): int
        => [$b->score, $a->name] <=> [$a->score, $b->name],
    );

    return array_slice($candidates, 0, max(0, $top));
  }

  public function notes(): array {
    $notes = [
      'Files read'           => implode(', ', $this->stats['files']),
      'Rows read'            => number_format($this->stats['rows']),
      'Rows for our NPIs'    => number_format($this->stats['kept']),
      'Codes with no name'   => number_format(count($this->stats['unnamed'])) . ' (Medicaid-only; add a Medicare year to name them)',
      'Names too long'       => number_format(count($this->stats['tooLong'])) . sprintf(' code(s) skipped (over %d characters)', self::MAX_NAME_LENGTH),
    ];

    arsort($this->stats['excluded']);
    foreach ($this->stats['excluded'] as $reason => $count) {
      $notes['Excluded: ' . $reason] = number_format($count) . ' rows';
    }

    return $notes;
  }

  /**
   * Works out whether a file is Medicare or Medicaid from its header.
   *
   * @return array{0: 'medicare'|'medicaid', 1: array<string, int>} The kind,
   *   and logical column → index.
   */
  private function classify(string $file): array {
    $handle = $this->open($file);

    try {
      $header = $this->readHeader($handle);
    }
    finally {
      fclose($handle);
    }

    foreach (['medicare' => self::MEDICARE_COLUMNS, 'medicaid' => self::MEDICAID_COLUMNS] as $kind => $wanted) {
      $indexes = [];
      foreach ($wanted as $key => $names) {
        foreach ((array) $names as $name) {
          $index = array_search(strtolower($name), $header, true);
          if ($index !== false) {
            $indexes[$key] = $index;
            break;
          }
        }

        // A required column is missing under every known name: not this kind.
        if (!isset($indexes[$key])) {
          continue 2;
        }
      }

      return [$kind, $indexes];
    }

    // Neither matched. Show what WAS there: a wrong file and a renamed column
    // look identical from here, and the header is how a person tells them apart.
    throw new \RuntimeException(sprintf(
      '%s is neither a Medicare "by Provider and Service" file nor the Medicaid Provider Spending file. Its first columns are: %s',
      basename($file),
      implode(', ', array_slice($header, 0, 8)),
    ));
  }

  /**
   * Streams one file into $this->patients.
   *
   * @param array<string, int> $columns logical column → index.
   * @param array<string, int> $npis
   * @param callable(string, int): void|null $progress
   */
  private function read(string $file, array $columns, array $npis, ?int $since, ?callable $progress): void {
    $isMedicare = isset($columns['desc']);
    $source     = $isMedicare ? 'medicare' : 'medicaid';
    $handle     = $this->open($file);
    $rows       = 0;

    $this->stats['files'][] = basename($file) . ' (' . ucfirst($source) . ')';

    try {
      $this->readHeader($handle);

      // Escape '' : the RFC 4180 behaviour, and PHP 8.4+ deprecates relying
      // on the old backslash default.
      while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
        $rows++;

        if ($progress !== null && $rows % self::PROGRESS_EVERY === 0) {
          $progress(basename($file), $rows);
        }

        // The cheap test first: almost every row in a national file is someone
        // else's, and an isset() is the fastest way to say so.
        $npi = trim((string) ($row[$columns['npi']] ?? ''));
        if (!isset($npis[$npi])) {
          continue;
        }

        if ($since !== null && isset($columns['month'])) {
          $year = (int) substr(trim((string) ($row[$columns['month']] ?? '')), 0, 4);
          if ($year !== 0 && $year < $since) {
            continue;
          }
        }

        $code   = strtoupper(trim((string) ($row[$columns['code']] ?? '')));
        $isDrug = $isMedicare && strtoupper(trim((string) ($row[$columns['drug']] ?? ''))) === 'Y';

        $reason = $this->filter->excludedBecause($code, $isDrug);
        if ($reason !== null) {
          $this->stats['excluded'][$reason] = ($this->stats['excluded'][$reason] ?? 0) + 1;
          continue;
        }

        // Counts may be published with thousands separators; strip them
        // rather than letting (int) "1,204" quietly become 1.
        $patients = (int) str_replace(',', '', (string) ($row[$columns['patients']] ?? '0'));

        $this->patients[$npi][$code] ??= ['medicare' => 0, 'medicaid' => 0];
        $this->patients[$npi][$code][$source] += $patients;

        if ($isMedicare) {
          $description = trim((string) ($row[$columns['desc']] ?? ''));
          if ($description !== '') {
            $this->descriptions[$code] ??= $description;
          }
        }

        $this->stats['kept']++;
      }
    }
    finally {
      fclose($handle);
      $this->stats['rows'] += $rows;
    }
  }

  /**
   * Opens a CSV, transparently decompressing .gz.
   *
   * @return resource
   */
  private function open(string $file) {
    if (!is_file($file) || !is_readable($file)) {
      throw new \RuntimeException(sprintf('Cannot read %s.', $file));
    }

    $handle = fopen(str_ends_with(strtolower($file), '.gz') ? 'compress.zlib://' . $file : $file, 'rb');

    if ($handle === false) {
      throw new \RuntimeException(sprintf('Cannot open %s.', $file));
    }

    return $handle;
  }

  /**
   * Reads the header row, lowercased and with any UTF-8 BOM removed.
   *
   * @param resource $handle
   *
   * @return list<string>
   */
  private function readHeader($handle): array {
    $header = fgetcsv($handle, null, ',', '"', '');

    if ($header === false || $header === [null]) {
      throw new \RuntimeException('The file is empty.');
    }

    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

    return array_map(static fn ($h): string => strtolower(trim((string) $h)), $header);
  }
}
