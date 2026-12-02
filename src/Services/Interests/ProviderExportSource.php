<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * STUB: clinical interests from a column in the hospital's provider export.
 *
 * The export (owned by the hospital export team; see the Importer section of
 * the README) has no clinical-interests column today. This source exists so
 * the request for one can point at a working consumer, and so wiring it up is
 * a fill-in-the-blanks job when the column arrives.
 *
 * Why a source and not part of hmfp:import:physicians
 *   The importer OVERWRITES the fields it owns on every run. Clinical
 *   interests are editable by physicians, so an import overwrite would undo
 *   their edits each time. Going through this command instead makes the
 *   export's interests a reviewable, mergeable SUGGESTION, like PubMed's.
 *
 * What to build when the column exists
 *   - prepare(): read `--file` (the same pipe-delimited extract the importer
 *     reads; reuse its header-by-name approach), keep rows whose NPI is in
 *     $npis, and split the column on its separator. Repeat rows per
 *     department will repeat the interests; de-duplicate per NPI.
 *   - suggest(): score 1 each, in the export's order.
 */
#[AsTaggedItem('export')]
final class ProviderExportSource implements InterestSourceInterface {

  public function label(): string {
    return 'Provider export';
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
      'The export source is not built yet: the provider export has no clinical-interests column. See src/Services/Interests/ProviderExportSource.php.',
    );
  }

  public function suggest(Physician $physician, int $top, float|int $minScore): array {
    return [];
  }

  public function notes(): array {
    return [];
  }
}
