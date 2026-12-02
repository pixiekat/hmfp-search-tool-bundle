<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Twig;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Services\PubMed\PubMedQuery;
use Pixiekat\SymfonyHelpers\Entity\Term;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `hmfp_pubmed_url(physician, term)` for templates.
 *
 * Returns the PubMed search for "this physician's papers on this topic", or
 * null when the physician's name cannot be turned into a PubMed author (the
 * template then simply shows no link).
 *
 * Uses the term's NAME, not its label: an admin may give a term a friendlier
 * display label, but the name is the MeSH heading PubMed indexes by.
 */
final class PubMedExtension extends AbstractExtension {

  public function __construct(
    private readonly PubMedQuery $pubMed,
  ) {  }

  public function getFunctions(): array {
    return [
      new TwigFunction('hmfp_pubmed_url', $this->url(...)),
    ];
  }

  public function url(Physician $physician, Term $term): ?string {
    return $this->pubMed->authorTopicUrl(
      $physician->getLegalName(),
      (string) $term->getName(),
      $this->pubMed->isMeshCode($term->getCode()),
    );
  }
}
