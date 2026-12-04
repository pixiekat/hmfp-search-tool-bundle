<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Enum;

use Pixiekat\HMFPSearchToolBundle\Enum\PhysicianVocabulary;
use PHPUnit\Framework\TestCase;

/**
 * Pins which vocabularies the public search page may name.
 *
 * If testProceduresAreSearchableButNeverListed() fails because someone chose to
 * show procedures, check the CPT licence question has been answered first. See
 * PhysicianVocabulary::isPubliclyListed().
 */
final class PhysicianVocabularyTest extends TestCase {

  public function testProceduresAreSearchableButNeverListed(): void {
    $this->assertContains(PhysicianVocabulary::Procedure, PhysicianVocabulary::searchable());
    $this->assertNotContains(PhysicianVocabulary::Procedure, PhysicianVocabulary::filterable());
    $this->assertNotContains(PhysicianVocabulary::Procedure, PhysicianVocabulary::suggestable());
  }

  public function testEveryOtherActiveVocabularyIsStillAFilter(): void {
    $expected = array_values(array_filter(
      PhysicianVocabulary::active(),
      static fn (PhysicianVocabulary $v): bool => $v !== PhysicianVocabulary::Procedure,
    ));

    $this->assertSame($expected, PhysicianVocabulary::filterable());
  }

  public function testSuggestionsAreAlwaysSearchable(): void {
    foreach (PhysicianVocabulary::suggestable() as $vocabulary) {
      $this->assertTrue($vocabulary->isFreeTextSearchable(), $vocabulary->value);
    }
  }
}
