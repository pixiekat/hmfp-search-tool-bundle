<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Enum;

use Pixiekat\HMFPSearchToolBundle\Enum\PhysicianVocabulary;

/**
 * The physician fields that may be changed through the override layer.
 *
 * This is deliberately an allow list rather than a deny list: the specification
 * names four fields as non-editable, and any new field added to the schema is
 * non-editable until someone deliberately adds it here.
 */
enum EditableField: string {

  /**
   * Free-text biography.
   */
  case Bio = 'bio';

  /**
   * Clinical interests.
   */
  case ClinicalInterests = 'clinical_interests';

  /**
   * Research interests.
   *
   * Taxonomy-backed like ClinicalInterests, writing into its own vocabulary.
   * Unlike clinical interests there is no import feed. The sources are a
   * claimed physician (or an editor) filling in the profile form, and the
   * PubMed command. That command goes through the same edit path, so its
   * suggestions are reviewed and audited like any other edit.
   *
   * @see \Pixiekat\HMFPSearchToolBundle\Command\HarvestPubMedInterestsCommand
   */
  case ResearchInterests = 'research_interests';

  /**
   * Procedures performed.
   *
   * Taxonomy-backed, writing into PhysicianVocabulary::Procedure. Seeded from
   * CMS claims data (Medicare + Medicaid) by `hmfp:interests:harvest
   * --source=cms`, through the same edit path as everything else, so every
   * suggestion is reviewed and audited.
   *
   * Not yet in PhysicianProfileController::TERM_FIELDS, so physicians cannot
   * edit it from their profile form; reviewers manage it from the queue. Add
   * it there when the profile is ready to show procedures.
   *
   * @see \Pixiekat\HMFPSearchToolBundle\Command\HarvestInterestsCommand
   */
  case Procedures = 'procedures';

  /**
   * Human-readable name, for form labels and the review queue.
   */
  public function label(): string {
    return match ($this) {
      self::Bio               => 'Biography',
      self::ClinicalInterests => 'Clinical interests',
      self::ResearchInterests => 'Research interests',
      self::Procedures        => 'Procedures',
    };
  }

  /**
   * Whether this field holds a single value or a set of taxonomy terms.
   *
   * The difference decides how an approved edit is applied: a scalar is read
   * straight back out of the edit, while a taxonomy edit has to be projected
   * into physician_terms before search can see it.
   */
  public function isTaxonomy(): bool {
    return match ($this) {
      self::Bio               => false,
      self::ClinicalInterests => true,
      self::ResearchInterests => true,
      self::Procedures        => true,
    };
  }

  /**
   * The vocabulary a taxonomy-backed field writes into, or null for scalars.
   */
  public function vocabulary(): ?PhysicianVocabulary {
    return match ($this) {
      self::Bio               => null,
      self::ClinicalInterests => PhysicianVocabulary::ClinicalInterest,
      self::ResearchInterests => PhysicianVocabulary::ResearchInterest,
      self::Procedures        => PhysicianVocabulary::Procedure,
    };
  }

  /**
   * The fields wired end to end today.
   *
   * Same split as PhysicianVocabulary::active(): the cases above describe the
   * intended model, this is what actually works. Keeps the enum honest as
   * documentation without exposing half-built fields in a UI.
   *
   * @return list<self>
   */
  public static function active(): array {
    // Procedures is active so hmfp:projections:rebuild covers it. It is
    // deliberately NOT on the profile form yet; see the case's docblock.
    return [self::Bio, self::ClinicalInterests, self::ResearchInterests, self::Procedures];
  }
}
