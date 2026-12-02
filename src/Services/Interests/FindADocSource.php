<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * STUB: clinical interests from BIDMC's "Find a Doctor" profiles.
 *
 * Why this is the best clinical-interest source
 *   Those profiles already carry clinical interests that physicians or
 *   marketing wrote and approved, in patient-facing language. Anything we
 *   infer from billing or publications is a guess at what they wrote.
 *
 * How it should get the data (decide before building)
 *   1. Preferred: an export or feed from the bidmc.org web team (their CMS
 *      will have one). Then prepare() reads `--file`, like the CMS source.
 *   2. Only with the web team's OK: fetch profile pages. Respect robots.txt,
 *      rate-limit like PubMedClient, and identify the tool. It is our own
 *      institution's site, but an unannounced crawler is still a surprise to
 *      whoever runs it.
 *
 * What to build
 *   - prepare(): load the export, index it by NPI (preferred — we have one
 *     for every physician) or by the site's own provider id.
 *   - suggest(): return each listed interest as a SuggestedTerm. There is no
 *     natural score, so use 1 for all and keep the profile's own order by
 *     returning them in that order (the command's ranking is the source's
 *     job; nothing re-sorts them).
 *   - Split multi-value fields on whatever the export uses (";" or newlines)
 *     and trim; the edit manager already de-duplicates case-insensitively.
 */
#[AsTaggedItem('findadoc')]
final class FindADocSource implements InterestSourceInterface {

  public function label(): string {
    return 'Find a Doctor';
  }

  public function field(): EditableField {
    return EditableField::ClinicalInterests;
  }

  /**
   * Curated terms all score 1, so 1 keeps every one.
   */
  public function defaultMinScore(): int {
    return 1;
  }

  public function prepare(array $files, array $npis, array $options = []): void {
    throw new \RuntimeException(
      'The findadoc source is not built yet: it is waiting on an export of Find a Doctor profiles from the web team. See src/Services/Interests/FindADocSource.php.',
    );
  }

  public function suggest(Physician $physician, int $top, float|int $minScore): array {
    return [];
  }

  public function notes(): array {
    return [];
  }
}
