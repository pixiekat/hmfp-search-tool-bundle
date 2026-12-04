<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\Interests;

use Doctrine\ORM\EntityManagerInterface;
use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\Enum\PhysicianVocabulary;
use Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException;
use Pixiekat\HMFPSearchToolBundle\Interfaces\Services\ClaudeInterestClientInterface;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Pixiekat\HMFPSearchToolBundle\Services\Interests\ClaudeSource;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianTaxonomyManager;
use Pixiekat\SymfonyHelpers\Entity\Term;
use Pixiekat\SymfonyHelpers\Entity\Vocabulary;
use PHPUnit\Framework\TestCase;

/**
 * Pins the safety rules around Claude's answers, with a fake client: no API
 * key, no network, no cost.
 */
final class ClaudeSourceTest extends TestCase {

  public function testKeepsOnlyInterestsCitingRealEvidence(): void {
    $client = $this->fakeClient(['interests' => [
      ['name' => 'Cataracts', 'based_on' => ['Removal of cataract with insertion of lens', 'Cataract']],
      ['name' => 'Invented topic', 'based_on' => ['Something we never sent']],
      ['name' => 'Glaucoma', 'based_on' => ['  glaucoma ']],
    ]]);

    $source = new ClaudeSource($client, $this->taxonomy());
    $terms  = $source->suggest($this->ophthalmologist(), top: 10, minScore: 1);

    // Invented topic is dropped; Cataracts cites two real items so ranks first.
    $this->assertSame(['Cataracts', 'Glaucoma'], array_map(static fn (SuggestedTerm $t): string => $t->name, $terms));
    $this->assertSame([2, 1], array_map(static fn (SuggestedTerm $t): int|float => $t->score, $terms));
    $this->assertStringStartsWith('1 ', $source->notes()['Dropped: ungrounded']);
  }

  public function testNeverSendsNamesAndNeverRestatesTheSpecialty(): void {
    $client = $this->fakeClient(['interests' => [
      ['name' => 'Ophthalmology', 'based_on' => ['Ophthalmology']],
    ]]);

    $source = new ClaudeSource($client, $this->taxonomy());
    $this->assertSame([], $source->suggest($this->ophthalmologist(), 10, 1));

    // Only terms were sent: the physician's name appears nowhere.
    $this->assertStringNotContainsString('Jane', json_encode($client->lastEvidence, \JSON_THROW_ON_ERROR));
    $this->assertSame(['specialties', 'procedures', 'research_topics'], array_keys($client->lastEvidence));
  }

  public function testSkipsWithoutCallingWhenOnlySpecialtyIsKnown(): void {
    $client = $this->fakeClient(['interests' => []]);

    $physician = (new Physician())->setLegalName('Jane Doe');
    $physician->addTerm($this->term(PhysicianVocabulary::Specialty, 'Ophthalmology'));

    $source = new ClaudeSource($client, $this->taxonomy());

    $this->assertSame([], $source->suggest($physician, 10, 1));
    $this->assertSame(0, $client->calls);
  }

  /**
   * "Anesthesia for knee replacement" must not become "Knee replacement".
   */
  public function testAnesthesiaForSomeoneElsesOperationIsNeverSent(): void {
    $client    = $this->fakeClient(['interests' => []]);
    $source    = new ClaudeSource($client, $this->taxonomy());
    $physician = (new Physician())->setLegalName('Jane Doe');
    $physician->addTerm($this->term(PhysicianVocabulary::Procedure, 'Anesthesia for procedure for total knee joint replacement'));

    // Nothing else to go on: skipped, no call made.
    $this->assertSame([], $source->suggest($physician, 10, 1));
    $this->assertSame(0, $client->calls);

    // With procedures of their own, only those are sent.
    $physician->addTerm($this->term(PhysicianVocabulary::Procedure, 'Manipulation of knee joint under anesthesia'));
    $source->suggest($physician, 10, 1);
    $this->assertSame(['procedures' => ['Manipulation of knee joint under anesthesia']], $client->lastEvidence);
  }

  /**
   * Existing interests are sent so they are not reworded, but Claude's own
   * earlier answers must never count as evidence for new ones.
   */
  public function testExistingInterestsAreSentButCannotBeCited(): void {
    $client = $this->fakeClient(['interests' => [
      ['name' => 'Eye surgery', 'based_on' => ['Cataracts']],
      ['name' => 'Glaucoma', 'based_on' => ['Glaucoma']],
    ]]);

    $physician = $this->ophthalmologist();
    $physician->addTerm($this->term(PhysicianVocabulary::ClinicalInterest, 'Cataracts'));

    $source = new ClaudeSource($client, $this->taxonomy());
    $terms  = $source->suggest($physician, 10, 1);

    $this->assertSame(['Cataracts'], $client->lastListed);
    $this->assertArrayNotHasKey('clinical_interests', $client->lastEvidence);
    $this->assertSame(['Glaucoma'], array_map(static fn (SuggestedTerm $t): string => $t->name, $terms));
    $this->assertStringStartsWith('1 ', $source->notes()['Dropped: ungrounded']);
  }

  public function testMinScoreRequiresMoreEvidence(): void {
    $client = $this->fakeClient(['interests' => [
      ['name' => 'Cataracts', 'based_on' => ['Removal of cataract with insertion of lens', 'Cataract']],
      ['name' => 'Glaucoma', 'based_on' => ['Glaucoma']],
    ]]);

    $terms = (new ClaudeSource($client, $this->taxonomy()))->suggest($this->ophthalmologist(), 10, 2);

    $this->assertSame(['Cataracts'], array_map(static fn (SuggestedTerm $t): string => $t->name, $terms));
  }

  public function testRefusalAndFailureAreCountedNotFatal(): void {
    $refusing = new ClaudeSource($this->fakeClient(['interests' => []], refused: true), $this->taxonomy());
    $this->assertSame([], $refusing->suggest($this->ophthalmologist(), 10, 1));
    $this->assertSame('1', $refusing->notes()['Refused']);

    $failing = new ClaudeSource($this->fakeClient(throw: new \RuntimeException('500')), $this->taxonomy());
    $this->assertSame([], $failing->suggest($this->ophthalmologist(), 10, 1));
    $this->assertSame('1', $failing->notes()['Failed requests']);
  }

  public function testOutOfCreditStopsTheRun(): void {
    $this->expectException(HarvestAbortedException::class);

    $source = new ClaudeSource($this->fakeClient(throw: new HarvestAbortedException('no credit')), $this->taxonomy());
    $source->suggest($this->ophthalmologist(), 10, 1);
  }

  /**
   * A physician with specialty, procedure and research evidence.
   */
  private function ophthalmologist(): Physician {
    $physician = (new Physician())->setLegalName('Jane Doe');
    $physician->addTerm($this->term(PhysicianVocabulary::Specialty, 'Ophthalmology'));
    $physician->addTerm($this->term(PhysicianVocabulary::Procedure, 'Removal of cataract with insertion of lens'));
    $physician->addTerm($this->term(PhysicianVocabulary::ResearchInterest, 'Cataract'));
    $physician->addTerm($this->term(PhysicianVocabulary::ResearchInterest, 'Glaucoma'));

    return $physician;
  }

  private function term(PhysicianVocabulary $vocabulary, string $name): Term {
    $vocab = new Vocabulary();
    $vocab->setName($vocabulary->value);

    $term = new Term();
    $term->setVocabulary($vocab);
    $term->setName($name);

    return $term;
  }

  /**
   * termsFor() never touches the EntityManager, so a mock is enough.
   */
  private function taxonomy(): PhysicianTaxonomyManager {
    return new PhysicianTaxonomyManager($this->createStub(EntityManagerInterface::class));
  }

  /**
   * A client that returns a canned reply (or throws) and records what it
   * was sent.
   *
   * @param array{interests: list<array{name: string, based_on: list<string>}>} $reply
   */
  private function fakeClient(array $reply = ['interests' => []], bool $refused = false, ?\Throwable $throw = null): ClaudeInterestClientInterface {
    return new class($reply, $refused, $throw) implements ClaudeInterestClientInterface {
      public int $calls = 0;

      /** @var array<string, list<string>> */
      public array $lastEvidence = [];

      /** @var list<string> */
      public array $lastListed = [];

      public function __construct(private array $reply, private bool $refused, private ?\Throwable $throw) {  }

      public function isConfigured(): bool {
        return true;
      }

      public function model(): string {
        return 'claude-opus-5-5';
      }

      public function suggest(array $evidence, int $max, array $alreadyListed = []): array {
        $this->calls++;
        $this->lastEvidence = $evidence;
        $this->lastListed   = $alreadyListed;

        if ($this->throw !== null) {
          throw $this->throw;
        }

        return $this->reply + ['refused' => $this->refused, 'inputTokens' => 1000, 'outputTokens' => 200];
      }
    };
  }
}
