<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Pixiekat\HMFPSearchToolBundle\Enum\PhysicianVocabulary;
use Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException;
use Pixiekat\HMFPSearchToolBundle\Interfaces\Services\ClaudeInterestClientInterface;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianTaxonomyManager;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Clinical interests written by Claude, from evidence we already hold.
 *
 * This is a TRANSLATOR, not a researcher. Claude is never asked "what does
 * Dr X treat?" — it is not told who anyone is, and could only guess. Instead it
 * is given the physician's existing, sourced data and asked to say it in the
 * words a patient would search for:
 *
 *   evidence in                                   interests out
 *   procedures  "Removal of cataract with insertion   "Cataracts"
 *               of lens" (from --source=cms)
 *   research    "Glaucoma" (from PubMed)              "Glaucoma"
 *   specialty   "Ophthalmology" (from the import)     (context only)
 *
 * So run the cms source and/or the PubMed command FIRST: this source is only
 * as good as the evidence they have put on each physician.
 *
 * The grounding check (the part that makes this safe to put in front of
 * patients)
 *   Claude must cite, for each interest, the exact evidence items it came
 *   from. Every citation is checked against the evidence actually sent; an
 *   interest with no valid citation is DROPPED and counted, never saved. The
 *   score is the number of valid citations, so --min-score 2 means "supported
 *   by at least two pieces of evidence".
 *
 * Cost control
 *   - A physician with no procedure, research or condition evidence is skipped
 *     without a call: a specialty alone would only invite a guess.
 *   - --limit and --dry-run work as for every source; a dry run DOES call
 *     Claude (that is the point of it) but writes nothing.
 *   - notes() reports tokens used and, for known models, an estimated cost.
 *
 * No --file is used.
 */
#[AsTaggedItem('claude')]
final class ClaudeSource implements InterestSourceInterface {

  /**
   * The evidence sent, in this order. Label → vocabulary.
   *
   * Clinical interests are NOT evidence: Claude could then justify a new
   * interest with one of its own earlier answers. They are sent separately, as
   * "already listed"; see suggest().
   */
  private const EVIDENCE = [
    'specialties'          => PhysicianVocabulary::Specialty,
    'board_certifications' => PhysicianVocabulary::BoardCertification,
    'procedures'           => PhysicianVocabulary::Procedure,
    'conditions'           => PhysicianVocabulary::Condition,
    'research_topics'      => PhysicianVocabulary::ResearchInterest,
  ];

  /**
   * Evidence kinds substantial enough to justify a call. Specialty and board
   * certification only tell us the field, not the focus within it.
   */
  private const SUBSTANTIVE = ['procedures', 'conditions', 'research_topics'];

  /**
   * Procedures starting with this are never sent to Claude.
   *
   * They are named after another physician's operation, so "Anesthesia for
   * procedure for total knee joint replacement" came back as "Knee
   * replacement" on an anesthesiologist's profile. The citation was real, so
   * the grounding check could not catch it; withholding the evidence can.
   *
   * HcpcsFilter now keeps these codes out of new CMS runs. This covers terms
   * saved before that, and any other route they might arrive by. The full
   * prefix matters: "Manipulation of knee joint under anesthesia" is the
   * surgeon's own procedure and must still be sent.
   */
  private const ANESTHESIA_PREFIX = 'anesthesia for ';

  /**
   * Approximate USD per million tokens [input, output], for the cost estimate
   * in notes() ONLY. Prices change: check the Anthropic pricing page before
   * relying on these, and add a model here when you switch to it.
   */
  private const PRICES = [
    'claude-opus-5-5'   => [4.00, 20.00],
    'claude-sonnet-5-5' => [2.00, 10.00],
    'claude-haiku-5-5'  => [0.10, 0.50],
  ];

  /**
   * @var array{called: int, skipped: int, refused: int, failed: int, dropped: int, input: int, output: int}
   */
  private array $stats = ['called' => 0, 'skipped' => 0, 'refused' => 0, 'failed' => 0, 'dropped' => 0, 'input' => 0, 'output' => 0];

  public function __construct(
    private readonly ClaudeInterestClientInterface $claude,
    private readonly PhysicianTaxonomyManager $taxonomy,
  ) {  }

  public function label(): string {
    return 'Claude';
  }

  public function field(): EditableField {
    return EditableField::ClinicalInterests;
  }

  /**
   * 1: at least one valid piece of evidence. The grounding check already
   * guarantees that much, so this keeps every interest that survives it.
   */
  public function defaultMinScore(): int {
    return 1;
  }

  /**
   * Nothing to load; only fails fast when no key is configured, before any
   * physician is touched.
   */
  public function prepare(array $files, array $npis, array $options = []): void {
    if (!$this->claude->isConfigured()) {
      throw new \RuntimeException('The claude source needs ANTHROPIC_API_KEY in .env.local.');
    }
  }

  public function suggest(Physician $physician, int $top, float|int $minScore): array {
    $evidence = $this->evidenceFor($physician);

    $hasSubstance = array_intersect_key($evidence, array_flip(self::SUBSTANTIVE)) !== [];
    if (!$hasSubstance) {
      $this->stats['skipped']++;
      return [];
    }

    $this->stats['called']++;

    try {
      // The existing interests go along so a re-run adds only what is new. The
      // merge step catches exact repeats, but not "Vascular grafting" beside
      // "Vascular bypass graft surgery". They are not in $evidence, so
      // grounded() rejects any interest that cites only them.
      $reply = $this->claude->suggest(
        $evidence,
        $top,
        $this->termNames($physician, PhysicianVocabulary::ClinicalInterest),
      );
    }
    // Bad key / no credit: must reach the command so the whole run stops
    // cleanly. Caught first only so the broader catch below cannot swallow it.
    catch (HarvestAbortedException $e) {
      throw $e;
    }
    // This physician's call failed; count it and carry on.
    catch (\RuntimeException) {
      $this->stats['failed']++;
      return [];
    }

    $this->stats['input']  += $reply['inputTokens'];
    $this->stats['output'] += $reply['outputTokens'];

    if ($reply['refused']) {
      $this->stats['refused']++;
      return [];
    }

    return $this->grounded($reply['interests'], $evidence, $top, $minScore);
  }

  public function notes(): array {
    $notes = [
      'Model'                       => $this->claude->model(),
      'Claude calls'                => number_format($this->stats['called']),
      'Skipped: no usable evidence' => number_format($this->stats['skipped']),
      'Refused'                     => number_format($this->stats['refused']),
      'Failed requests'             => number_format($this->stats['failed']),
      'Dropped: ungrounded'         => number_format($this->stats['dropped']) . ' interest(s) citing no real evidence',
      'Tokens (in / out)'           => number_format($this->stats['input']) . ' / ' . number_format($this->stats['output']),
    ];

    $prices = self::PRICES[$this->claude->model()] ?? null;
    if ($prices !== null) {
      $cost = ($this->stats['input'] * $prices[0] + $this->stats['output'] * $prices[1]) / 1_000_000;
      $notes['Estimated cost'] = sprintf('$%.2f (≈ $%.4f per call)', $cost, $this->stats['called'] > 0 ? $cost / $this->stats['called'] : 0);
    }

    return $notes;
  }

  /**
   * The physician's evidence, by kind, omitting empty kinds.
   *
   * Anesthesia lines are left out (see ANESTHESIA_PREFIX). A physician with
   * nothing else is then skipped without a call, like anyone without evidence.
   *
   * @return array<string, list<string>>
   */
  private function evidenceFor(Physician $physician): array {
    $evidence = [];

    foreach (self::EVIDENCE as $label => $vocabulary) {
      $names = $this->termNames($physician, $vocabulary);

      if ($vocabulary === PhysicianVocabulary::Procedure) {
        $names = array_values(array_filter(
          $names,
          fn (string $name): bool => !str_starts_with($this->normalise($name), self::ANESTHESIA_PREFIX),
        ));
      }

      if ($names !== []) {
        $evidence[$label] = $names;
      }
    }

    return $evidence;
  }

  /**
   * The names of a physician's terms in one vocabulary.
   *
   * @return list<string>
   */
  private function termNames(Physician $physician, PhysicianVocabulary $vocabulary): array {
    return array_values(array_map(
      static fn ($term): string => (string) $term->getName(),
      $this->taxonomy->termsFor($physician, $vocabulary),
    ));
  }

  /**
   * Keeps only interests that cite evidence actually sent, scored by how much.
   *
   * @param list<array{name: string, based_on: list<string>}> $interests
   * @param array<string, list<string>> $evidence
   *
   * @return list<SuggestedTerm>
   */
  private function grounded(array $interests, array $evidence, int $top, float|int $minScore): array {
    // Every evidence item, normalised, for the citation check.
    $known = [];
    foreach ($evidence as $items) {
      foreach ($items as $item) {
        $known[$this->normalise($item)] = $item;
      }
    }

    // Specialty names are context, not interests: "Ophthalmology" on an
    // ophthalmologist's interest list tells a patient nothing.
    $specialties = array_flip(array_map($this->normalise(...), $evidence['specialties'] ?? []));

    $terms = [];
    foreach ($interests as $interest) {
      $name = trim((string) preg_replace('/\s+/u', ' ', str_replace('*', '', $interest['name'])));

      if ($name === '' || isset($specialties[$this->normalise($name)])) {
        continue;
      }

      $cited = [];
      foreach ($interest['based_on'] as $citation) {
        $key = $this->normalise($citation);
        if (isset($known[$key])) {
          $cited[$key] = $known[$key];
        }
      }

      if ($cited === []) {
        // The model named something we never gave it. Not saved, ever.
        $this->stats['dropped']++;
        continue;
      }

      if (count($cited) < $minScore) {
        continue;
      }

      $terms[] = new SuggestedTerm(
        name: $name,
        score: count($cited),
        code: null,
        evidence: 'from: ' . implode('; ', $cited),
      );
    }

    // Stronger support first. usort is stable (PHP 8+), so ties keep Claude's
    // own strongest-first order.
    usort($terms, static fn (SuggestedTerm $a, SuggestedTerm $b): int => $b->score <=> $a->score);

    return array_slice($terms, 0, max(0, $top));
  }

  /**
   * Case- and whitespace-insensitive comparison key.
   */
  private function normalise(string $value): string {
    return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
  }
}
