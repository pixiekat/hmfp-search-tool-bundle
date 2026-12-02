<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\PubMed;

use Pixiekat\HMFPSearchToolBundle\Services\PubMed\PubMedQuery;
use PHPUnit\Framework\TestCase;

/**
 * Pins how physicians and topics are written as PubMed searches. The harvest
 * command and the profile link both depend on this.
 */
final class PubMedQueryTest extends TestCase {

  public function testAuthorNameIsLastCommaFirst(): void {
    $query = new PubMedQuery();

    $this->assertSame('Torous, John', $query->authorName('John B. Torous'));
    $this->assertSame('Quintana, Yuri', $query->authorName('  Yuri   Quintana '));
    $this->assertNull($query->authorName('Cher'));
  }

  public function testMeshTermsAreTaggedPlainTermsAreNot(): void {
    $query = new PubMedQuery();

    $this->assertSame(
      '"Torous, John"[Full Author Name] AND "Schizophrenia"[MeSH Terms]',
      $query->authorTopicQuery('John B. Torous', 'Schizophrenia', isMesh: true),
    );

    // Unquoted and untagged, so PubMed's automatic term mapping still applies.
    $this->assertSame(
      '"Torous, John"[Full Author Name] AND Digital psychiatry',
      $query->authorTopicQuery('John B. Torous', 'Digital psychiatry', isMesh: false),
    );
  }

  public function testUrlIsEncodedForPubMedWebSearch(): void {
    $url = (new PubMedQuery())->authorTopicUrl('John B. Torous', 'Schizophrenia', true);

    $this->assertStringStartsWith('https://pubmed.ncbi.nlm.nih.gov/?term=', (string) $url);
    $this->assertSame(
      '"Torous, John"[Full Author Name] AND "Schizophrenia"[MeSH Terms]',
      rawurldecode(substr((string) $url, strlen('https://pubmed.ncbi.nlm.nih.gov/?term='))),
    );
  }

  public function testQuotesAndBracketsCannotChangeTheQuery(): void {
    $query = (new PubMedQuery())->authorTopicQuery('John B. Torous', 'Heart" OR "x[au]', true);

    $this->assertSame('"Torous, John"[Full Author Name] AND "Heart OR x au"[MeSH Terms]', $query);
  }

  public function testRecognisesMeshDescriptorCodes(): void {
    $query = new PubMedQuery();

    $this->assertTrue($query->isMeshCode('D012559'));
    $this->assertTrue($query->isMeshCode('D000086382'));
    $this->assertFalse($query->isMeshCode(null));
    $this->assertFalse($query->isMeshCode('66984'));
    $this->assertFalse($query->isMeshCode('Q000628'));
  }

  public function testNoUrlWithoutAUsableName(): void {
    $this->assertNull((new PubMedQuery())->authorTopicUrl('Cher', 'Singing', false));
  }
}
