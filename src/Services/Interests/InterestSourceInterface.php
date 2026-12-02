<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A place `hmfp:interests:harvest` can get physician terms from.
 *
 * A source answers ONE question: "what terms does this physician have, and how
 * strong is the evidence?" Everything else — choosing physicians, merging with
 * what they already have, writing reviewable edits, auditing, the terms file,
 * the summary — belongs to the command, so it is written once no matter how
 * many sources there are.
 *
 * Adding a source
 *   1. Create a class in this folder implementing this interface.
 *   2. Give it `#[AsTaggedItem('yourkey')]`. The key becomes `--source=yourkey`.
 *   That is all: AutoconfigureTag below tags every implementation, and the
 *   command receives them through a service locator. No YAML, no registry.
 *
 * Lifecycle within one run
 *   prepare() once, with every NPI in the run → suggest() per physician →
 *   notes() once for the summary.
 *
 *   prepare() exists for bulk sources (CMS files are gigabytes): read the
 *   files ONCE, keep only what concerns our physicians, then answer suggest()
 *   from memory. A per-physician API source can leave prepare() empty.
 */
#[AutoconfigureTag('hmfp.interest_source')]
interface InterestSourceInterface {

  /**
   * Human-readable name, used in the edit label ("CMS claims import · run
   * a1b2c3d4"), the audit log and the console.
   */
  public function label(): string;

  /**
   * The profile field this source writes into.
   *
   * Fixed per source rather than chosen on the command line, because WHAT the
   * data means decides where it belongs: billing codes are procedures, a
   * physician's own write-up is clinical interests. Letting a flag send claims
   * data into clinical interests is how "Colposcopy" ends up described to
   * patients as an interest.
   */
  public function field(): EditableField;

  /**
   * The --min-score used when the command line does not give one.
   *
   * Per source because "score" means something different in each: CMS
   * scores are patient counts (11 matches CMS's own privacy floor), Claude's
   * are the number of evidence items an interest cites (1 = at least one).
   * A single shared default would be wrong for all but one source.
   */
  public function defaultMinScore(): float|int;

  /**
   * Loads whatever the source needs, once, before any suggest() call.
   *
   * @param list<string> $files Paths from `--file` (repeatable). Their meaning
   *   is the source's to define; it should say so in its docblock.
   * @param array<string, int> $npis NPI → physician id for every physician in
   *   this run, so a bulk source can discard everyone else's rows while
   *   reading.
   * @param array{since?: int|null} $options Shared command options. `since`
   *   is the earliest year to count, where the source has dates.
   *
   * @throws \RuntimeException With a message fit for the console when the
   *   source cannot run (missing file, unrecognised columns, not built yet).
   */
  public function prepare(array $files, array $npis, array $options = []): void;

  /**
   * The physician's terms, strongest first, at most $top of them.
   *
   * A source should handle a failure for ONE physician itself (count it in
   * notes() and return []), and throw HarvestAbortedException only when no
   * further physician could succeed either.
   *
   * @throws \Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException
   *
   * @param int $top The most terms to return.
   * @param float|int $minScore Drop anything weaker than this.
   *
   * @return list<SuggestedTerm>
   */
  public function suggest(Physician $physician, int $top, float|int $minScore): array;

  /**
   * Source-specific lines for the end-of-run summary, e.g. rows read, codes
   * excluded. Label → value, both already formatted for display.
   *
   * @return array<string, string>
   */
  public function notes(): array;
}
