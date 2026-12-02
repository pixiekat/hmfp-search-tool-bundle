<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\ReadModel;

/**
 * One term a harvest source suggests for one physician.
 *
 * Immutable, built by hand inside a source, never a container service (the
 * ReadModel/ folder is excluded in config/services.php for exactly that
 * reason).
 *
 * $score is source-defined but always "bigger means stronger evidence": for
 * CMS it is a patient count, for a curated source like Find a Doc it may
 * simply be 1. It is recorded in the audit entry so a reviewer can see WHY a
 * term was suggested, and it orders the list when a source caps it at --top.
 */
final readonly class SuggestedTerm {

  /**
   * @param string $name The display name saved as the term, e.g.
   *   "Removal of cataract with insertion of lens".
   * @param float|int $score Strength of evidence; higher is stronger.
   * @param string|null $code The source's own code, e.g. HCPCS "66984", kept
   *   for the audit trail. Not yet stored on the Term.
   * @param string $evidence One short human-readable line for reviewers,
   *   e.g. "412 patients (Medicare 380, Medicaid 32)".
   */
  public function __construct(
    public string $name,
    public float|int $score,
    public ?string $code = null,
    public string $evidence = '',
  ) {  }

  /**
   * The audit-log shape: plain arrays only, so it JSON-encodes cleanly.
   *
   * @return array{name: string, code: string|null, score: float|int, evidence: string}
   */
  public function toArray(): array {
    return [
      'name'     => $this->name,
      'code'     => $this->code,
      'score'    => $this->score,
      'evidence' => $this->evidence,
    ];
  }
}
