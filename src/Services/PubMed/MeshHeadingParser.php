<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\PubMed;

/**
 * Pulls the MAJOR MeSH headings out of a PubMed efetch XML document.
 *
 * Pure: XML in, arrays out, no network and no database. That is what lets
 * the rules below be pinned by unit tests rather than discovered in
 * production.
 *
 * What "major" means
 *   PubMed marks a heading as a major topic of an article (the asterisk in the
 *   web and MEDLINE displays, e.g. `*Heart Failure` or `Heart Failure/*therapy`)
 *   with MajorTopicYN="Y" in the XML. It can sit on the descriptor itself OR on
 *   any one of its qualifiers; either way, the DESCRIPTOR is what the article
 *   is substantially about. So a heading counts as major when the descriptor or
 *   any qualifier carries the flag, and it is the descriptor's name we keep.
 *
 * Why the asterisk is still stripped
 *   The XML never puts `*` inside a name — it uses the attribute. But the same
 *   code may one day be fed MEDLINE text or a hand-pasted list, and a term
 *   saved as "*Neoplasms" would create a separate, broken taxonomy row that
 *   search could never match. cleanName() removes it unconditionally: cheap,
 *   and it closes the door for good.
 *
 * @see https://www.nlm.nih.gov/bsd/licensee/elements_descriptions.html#meshheadinglist
 */
final class MeshHeadingParser {

  /**
   * Parses an efetch (db=pubmed, retmode=xml) response.
   *
   * @param string $xml The raw response body.
   *
   * @return array<string, list<array{ui: string, name: string}>> PMID → that
   *   article's major descriptors, de-duplicated within the article. An article
   *   with no major headings (common for very new, not-yet-indexed papers) is
   *   present with an empty list, so the caller can still count it.
   *
   * @throws \RuntimeException When the body is not parseable XML.
   */
  public function parse(string $xml): array {
    // LIBXML_NONET: never let a response make libxml fetch anything — the
    // efetch body carries a DOCTYPE pointing at NLM's DTD, and an external
    // document should not be able to make this process go out to the network.
    // External entity loading is already off by default since PHP 8.0; this is
    // belt and braces. Errors are collected rather than emitted as warnings so
    // one bad response is reported cleanly instead of as a stack of notices.
    $previous = libxml_use_internal_errors(true);

    try {
      $doc = simplexml_load_string($xml, \SimpleXMLElement::class, \LIBXML_NONET | \LIBXML_NOCDATA);
    }
    finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }

    if ($doc === false) {
      throw new \RuntimeException('PubMed returned a response that is not valid XML.');
    }

    $articles = [];

    foreach ($doc->xpath('//PubmedArticle') ?: [] as $article) {
      $pmid = trim((string) ($article->MedlineCitation->PMID ?? ''));

      if ($pmid === '') {
        continue;
      }

      $headings = [];

      foreach ($article->xpath('MedlineCitation/MeshHeadingList/MeshHeading') ?: [] as $heading) {
        if (!$this->isMajor($heading)) {
          continue;
        }

        $descriptor = $heading->DescriptorName;
        $name       = $this->cleanName((string) $descriptor);

        if ($name === '') {
          continue;
        }

        // Keyed by the descriptor UI (e.g. D006333) where available, so the
        // same descriptor appearing twice in one article — once on its own
        // and once with a qualifier — counts ONCE. Ranking is "how many of
        // this person's papers are about X", not "how many times was X
        // tagged".
        $ui = trim((string) ($descriptor['UI'] ?? ''));
        $key = $ui !== '' ? $ui : mb_strtolower($name);

        $headings[$key] = ['ui' => $ui, 'name' => $name];
      }

      $articles[$pmid] = array_values($headings);
    }

    return $articles;
  }

  /**
   * Whether a MeshHeading is a major topic of its article.
   *
   * @param \SimpleXMLElement $heading One <MeshHeading> element.
   *
   * @return bool True when the descriptor or any qualifier is flagged major.
   */
  private function isMajor(\SimpleXMLElement $heading): bool {
    if (strtoupper((string) ($heading->DescriptorName['MajorTopicYN'] ?? 'N')) === 'Y') {
      return true;
    }

    foreach ($heading->QualifierName ?? [] as $qualifier) {
      if (strtoupper((string) ($qualifier['MajorTopicYN'] ?? 'N')) === 'Y') {
        return true;
      }
    }

    return false;
  }

  /**
   * Strips major-topic asterisks and collapses whitespace.
   *
   * Public so the command can apply the SAME cleaning to anything it is handed
   * from elsewhere; one definition of "clean" is the whole point.
   *
   * @param string $name A heading as PubMed presents it, e.g. "*Neoplasms".
   *
   * @return string The bare name, e.g. "Neoplasms". May be empty.
   */
  public function cleanName(string $name): string {
    $name = str_replace('*', '', $name);

    return trim((string) preg_replace('/\s+/u', ' ', $name));
  }
}
