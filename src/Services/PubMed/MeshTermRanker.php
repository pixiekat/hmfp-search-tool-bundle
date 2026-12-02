<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\PubMed;

/**
 * Ranks major MeSH headings by how many of a physician's papers carry them.
 *
 * Pure, like MeshHeadingParser — no I/O — so the thresholds that decide what
 * lands on a public profile can be tested directly.
 *
 * The rule
 *   1. Count, per descriptor, the number of ARTICLES it is a major topic of.
 *      (The parser has already de-duplicated within an article.)
 *   2. Drop anything below $minCount. At the default of 2, a heading seen on a
 *      single paper — a one-off collaboration, a methods paper — is not
 *      treated as a research interest.
 *   3. Sort by count descending, then by name so ties are stable between runs.
 *      A stable order matters: re-running on unchanged data must produce the
 *      same list, or every run would look like an edit to a reviewer.
 *   4. Keep the first $top.
 */
final class MeshTermRanker {

  /**
   * @param array<string, list<array{ui: string, name: string}>> $articles PMID → major headings, from MeshHeadingParser::parse().
   * @param int $top The most terms to return.
   * @param int $minCount The fewest articles a heading must appear on.
   *
   * @return list<array{ui: string, name: string, count: int}> Ranked, best first.
   */
  public function rank(array $articles, int $top = 10, int $minCount = 2): array {
    $tally = [];

    foreach ($articles as $headings) {
      foreach ($headings as $heading) {
        $key = $heading['ui'] !== '' ? $heading['ui'] : mb_strtolower($heading['name']);

        $tally[$key] ??= ['ui' => $heading['ui'], 'name' => $heading['name'], 'count' => 0];
        $tally[$key]['count']++;
      }
    }

    $ranked = array_values(array_filter(
      $tally,
      static fn (array $row): bool => $row['count'] >= $minCount,
    ));

    usort(
      $ranked,
      static fn (array $a, array $b): int
        => [$b['count'], $a['name']] <=> [$a['count'], $b['name']],
    );

    return array_slice($ranked, 0, max(0, $top));
  }
}
