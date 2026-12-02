<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\PubMed;

/**
 * Builds PubMed search terms and links. Pure: strings in, strings out.
 *
 * One definition of "how we name a physician to PubMed", shared by the harvest
 * command (HarvestPubMedInterestsCommand, which searches the API) and the
 * profile page (the "PubMed" link beside each research interest, through
 * PubMedExtension). If those two drifted apart, the link would show different
 * papers from the ones the interests were drawn from.
 *
 * @see https://pubmed.ncbi.nlm.nih.gov/help/#search-tags
 */
final class PubMedQuery {

  /**
   * PubMed's web search. The query goes in ?term=.
   */
  private const WEB_URL = 'https://pubmed.ncbi.nlm.nih.gov/';

  /**
   * A MeSH descriptor UI: "D" then 6 or 9 digits (e.g. D012559). This is what
   * the PubMed harvest stores in Term::$code, so it marks a term as a known
   * MeSH heading.
   */
  private const MESH_UI = '/^D\d{6}(\d{3})?$/';

  /**
   * A legal name as PubMed's full-author form, "Last, First".
   *
   * Physician::$legalName is "first middle last" with no field boundaries (see
   * ImportPhysiciansCommand::buildLegalName()), so: first token = given name,
   * last token = surname, middle ignored. A multi-word surname ("De La Cruz")
   * comes out as its last word only — usually a miss, never a wrong person.
   *
   * @return string|null e.g. "Quintana, Yuri"; null for a one-word name.
   */
  public function authorName(string $legalName): ?string {
    $parts = preg_split('/\s+/u', $this->sanitise($legalName), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

    if (count($parts) < 2) {
      return null;
    }

    return sprintf('%s, %s', end($parts), $parts[0]);
  }

  /**
   * Whether a term code is a MeSH descriptor UI.
   */
  public function isMeshCode(?string $code): bool {
    return $code !== null && preg_match(self::MESH_UI, $code) === 1;
  }

  /**
   * The search: this physician as author AND this topic.
   *
   * A known MeSH heading is searched with [MeSH Terms], which matches papers
   * indexed under it (and its narrower headings). Anything else goes in
   * unquoted and untagged, so PubMed's automatic term mapping can still find
   * the MeSH heading behind plain wording — quoting it would turn that off.
   *
   * @return string|null The query, or null when the name is unusable.
   */
  public function authorTopicQuery(string $legalName, string $topic, bool $isMesh): ?string {
    $author = $this->authorName($legalName);
    $topic  = $this->sanitise($topic);

    if ($author === null || $topic === '') {
      return null;
    }

    $topicClause = $isMesh ? sprintf('"%s"[MeSH Terms]', $topic) : $topic;

    return sprintf('"%s"[Full Author Name] AND %s', $author, $topicClause);
  }

  /**
   * The PubMed web URL for authorTopicQuery(), or null when there is none.
   */
  public function authorTopicUrl(string $legalName, string $topic, bool $isMesh): ?string {
    $query = $this->authorTopicQuery($legalName, $topic, $isMesh);

    return $query === null ? null : self::WEB_URL . '?' . http_build_query(['term' => $query], '', '&', \PHP_QUERY_RFC3986);
  }

  /**
   * Removes characters that would let a value break out of a quoted phrase or
   * change the query's structure, and collapses whitespace.
   *
   * Values come from a hospital export, a command line or a term name — none
   * hostile, but a stray quote or bracket should give a failed match, not a
   * different query.
   */
  public function sanitise(string $value): string {
    $value = str_replace(['"', '[', ']', '(', ')', '*'], ' ', $value);

    return trim((string) preg_replace('/\s+/u', ' ', $value));
  }
}
