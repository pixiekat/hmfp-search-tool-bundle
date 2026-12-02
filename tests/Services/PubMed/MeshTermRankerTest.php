<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\PubMed;

use Pixiekat\HMFPSearchToolBundle\Services\PubMed\MeshTermRanker;
use PHPUnit\Framework\TestCase;

/**
 * Pins the ranking rule: count articles, enforce the minimum, sort stably,
 * cap at top-N.
 */
final class MeshTermRankerTest extends TestCase {

  /**
   * @return array<string, list<array{ui: string, name: string}>>
   */
  private function articles(): array {
    $hf  = ['ui' => 'D006333', 'name' => 'Heart Failure'];
    $neo = ['ui' => 'D009369', 'name' => 'Neoplasms'];
    $ai  = ['ui' => 'D001185', 'name' => 'Artificial Intelligence'];
    $one = ['ui' => 'D000001', 'name' => 'One-off Topic'];

    return [
      '1' => [$hf, $neo, $ai],
      '2' => [$hf, $neo, $ai],
      '3' => [$hf, $one],
    ];
  }

  public function testDropsTermsBelowMinimumAndRanksByCount(): void {
    $ranked = (new MeshTermRanker())->rank($this->articles(), top: 10, minCount: 2);

    // Heart Failure (3) first; the two 2s tie and fall back to name order;
    // the one-off is dropped.
    $this->assertSame(
      ['Heart Failure', 'Artificial Intelligence', 'Neoplasms'],
      array_column($ranked, 'name'),
    );
    $this->assertSame([3, 2, 2], array_column($ranked, 'count'));
  }

  public function testCapsAtTop(): void {
    $ranked = (new MeshTermRanker())->rank($this->articles(), top: 1, minCount: 2);

    $this->assertSame(['Heart Failure'], array_column($ranked, 'name'));
  }

  public function testMinimumOfOneKeepsSingleHits(): void {
    $ranked = (new MeshTermRanker())->rank($this->articles(), top: 10, minCount: 1);

    $this->assertContains('One-off Topic', array_column($ranked, 'name'));
  }
}
