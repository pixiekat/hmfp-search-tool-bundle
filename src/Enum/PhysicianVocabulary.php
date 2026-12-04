<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Enum;

/**
 * The vocabularies HMFP attaches to a physician.
 *
 * The helpers bundle's shared taxonomy is generic; this enum is HMFP's definition
 * of what it means. The vocabulary names are the machine names used in the database,
 * and the labels are the human-readable names used in forms and templates.
 */
enum PhysicianVocabulary: string {

  /**
   * Clinical specialty, e.g. "Internal Medicine", "Radiology-Diagnostic Radiology".
   */
  case Specialty = 'specialty';

  /**
   * Languages a provider practices in, beyond English.
   */
  case Language = 'language';

  /**
   * Conditions treated. Term::$code is intended to carry the SNOMED code.
   */
  case Condition = 'condition';

  /**
   * Procedures performed.
   */
  case Procedure = 'procedure';

  /**
   * Board certifications held.
   */
  case BoardCertification = 'board_certification';

  /**
   * Narrower clinical interests, typically sitting beneath a Specialty via
   * Term::$parent.
   */
  case ClinicalInterest = 'clinical_interest';

  /**
   * Research topics, e.g. "Heart failure outcomes".
   *
   * A separate vocabulary from ClinicalInterest rather than a flag on it: the
   * same words can legitimately mean "I treat this" in one and "I study this"
   * in the other, and a patient filtering by clinical interest should not land
   * on someone who only researches it. Written only through physician edits
   * (EditableField::ResearchInterests), from two sources: claimed physicians
   * using the profile form, and the PubMed command, which suggests terms from
   * the major MeSH headings of a physician's papers.
   *
   * @see \Pixiekat\HMFPSearchToolBundle\Command\HarvestPubMedInterestsCommand
   */
  case ResearchInterest = 'research_interest';

  /**
   * The human-readable name for the Vocabulary row and for form labels.
   */
  public function label(): string {
    return match ($this) {
      self::Specialty          => 'Specialty',
      self::Language           => 'Language',
      self::Condition          => 'Condition',
      self::Procedure          => 'Procedure',
      self::BoardCertification => 'Board certification',
      self::ClinicalInterest   => 'Clinical interest',
      self::ResearchInterest   => 'Research interest',
    };
  }

  /**
   * The label used for a filter control on the search form.
   *
   * Separate from label() because a form control reads better in the plural
   * ("All specialties") than the singular name of the vocabulary.
   */
  public function pluralLabel(): string {
    return match ($this) {
      self::Specialty          => 'Specialties',
      self::Language           => 'Languages',
      self::Condition          => 'Conditions',
      self::Procedure          => 'Procedures',
      self::BoardCertification => 'Board certifications',
      self::ClinicalInterest   => 'Clinical interests',
      self::ResearchInterest   => 'Research interests',
    };
  }

  /**
   * The vocabularies currently wired end to end.
   *
   * The cases above describe the intended model; this is what actually has data
   * and a filter today. Keeping the two apart means the enum can document the
   * full plan without the search page sprouting five empty dropdowns.
   *
   * @return list<self>
   */
  public static function active(): array {
    return [
      self::Specialty,
      self::ClinicalInterest,
      self::ResearchInterest,
      self::Condition,
      self::Procedure,
      self::BoardCertification,
      self::Language,
    ];
  }

  /**
   * Whether a free-text query is matched against this vocabulary's terms.
   */
  public function isFreeTextSearchable(): bool {
    return match ($this) {
      // ResearchInterest is searchable like ClinicalInterest. Because it is not
      // Specialty, PhysicianRepository::matchTerms() scores its matches in the
      // same "interest" tier as clinical interests.
      self::Specialty, self::ClinicalInterest, self::ResearchInterest,
      self::Condition, self::Procedure => true,
      self::Language, self::BoardCertification => false,
    };
  }

  /**
   * Whether this vocabulary's term NAMES may be shown on public search pages:
   * as a filter dropdown, or as type-ahead suggestions.
   *
   * Separate from isFreeTextSearchable(). Procedure is searchable but not
   * listed: typing "cataract" still finds the surgeons who do it, without
   * printing the term itself. Its names are Medicare's billing descriptions,
   * which are long, read badly, and are partly CPT text owned by the AMA.
   *
   * To show procedures, return true for it here, AFTER billing/compliance has
   * confirmed the CPT licence covers public display. Nothing else on the
   * search page needs to change.
   *
   * This does not control the profile page, which lists only the vocabularies
   * its template asks for.
   */
  public function isPubliclyListed(): bool {
    return match ($this) {
      self::Procedure => false,
      self::Specialty, self::Language, self::Condition, self::BoardCertification,
      self::ClinicalInterest, self::ResearchInterest => true,
    };
  }

  /**
   * The wording for the "no filter applied" option on a select.
   */
  public function anyOptionLabel(): string {
    return match ($this) {
      self::Specialty          => 'All specialties',
      self::ClinicalInterest   => 'Any clinical interest',
      self::ResearchInterest   => 'Any research interest',
      self::Condition          => 'Any condition',
      self::Procedure          => 'Any procedure',
      self::BoardCertification => 'Any board certification',
      self::Language           => 'Any language',
    };
  }

  /**
   * The request parameter and filter key for this vocabulary.
   */
  public function filterKey(): string {
    return $this->value;
  }

  /**
   * The vocabularies free-text search should match against.
   *
   * @return list<self>
   */
  public static function searchable(): array {
    return array_values(array_filter(self::active(), static fn (self $v): bool => $v->isFreeTextSearchable()));
  }

  /**
   * The vocabularies offered as search filters.
   *
   * @return list<self>
   */
  public static function filterable(): array {
    return array_values(array_filter(self::active(), static fn (self $v): bool => $v->isPubliclyListed()));
  }

  /**
   * The vocabularies type-ahead may suggest terms from.
   *
   * Always a subset of searchable(), so a suggestion can never lead to a
   * search that finds nothing.
   *
   * @return list<self>
   */
  public static function suggestable(): array {
    return array_values(array_filter(self::searchable(), static fn (self $v): bool => $v->isPubliclyListed()));
  }
}
