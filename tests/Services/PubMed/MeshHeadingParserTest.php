<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\PubMed;

use Pixiekat\HMFPSearchToolBundle\Services\PubMed\MeshHeadingParser;
use PHPUnit\Framework\TestCase;

/**
 * Pins what counts as a "major" MeSH heading, and that names are saved clean.
 *
 * The fixture is a trimmed efetch response: real element names and
 * attributes, made-up articles.
 */
final class MeshHeadingParserTest extends TestCase {

  private const XML = <<<'XML'
    <?xml version="1.0" ?>
    <!DOCTYPE PubmedArticleSet PUBLIC "-//NLM//DTD PubMedArticle, 1st January 2025//EN" "https://dtd.nlm.nih.gov/ncbi/pubmed/out/pubmed_250101.dtd">
    <PubmedArticleSet>
      <PubmedArticle>
        <MedlineCitation>
          <PMID Version="1">111</PMID>
          <MeshHeadingList>
            <MeshHeading><DescriptorName UI="D006801" MajorTopicYN="N">Humans</DescriptorName></MeshHeading>
            <MeshHeading><DescriptorName UI="D006333" MajorTopicYN="Y">Heart Failure</DescriptorName></MeshHeading>
            <MeshHeading>
              <DescriptorName UI="D006333" MajorTopicYN="N">Heart Failure</DescriptorName>
              <QualifierName UI="Q000628" MajorTopicYN="Y">therapy</QualifierName>
            </MeshHeading>
            <MeshHeading>
              <DescriptorName UI="D009369" MajorTopicYN="N">Neoplasms</DescriptorName>
              <QualifierName UI="Q000000" MajorTopicYN="N">diagnosis</QualifierName>
              <QualifierName UI="Q000188" MajorTopicYN="Y">drug therapy</QualifierName>
            </MeshHeading>
          </MeshHeadingList>
        </MedlineCitation>
      </PubmedArticle>
      <PubmedArticle>
        <MedlineCitation>
          <PMID Version="1">222</PMID>
        </MedlineCitation>
      </PubmedArticle>
    </PubmedArticleSet>
    XML;

  public function testKeepsOnlyMajorHeadingsOncePerArticle(): void {
    $articles = (new MeshHeadingParser())->parse(self::XML);

    // Humans (minor) dropped; Heart Failure counted once despite two
    // headings; Neoplasms major via its qualifier.
    $this->assertSame(['Heart Failure', 'Neoplasms'], array_column($articles['111'], 'name'));
  }

  public function testUnindexedArticleIsPresentButEmpty(): void {
    $articles = (new MeshHeadingParser())->parse(self::XML);

    $this->assertArrayHasKey('222', $articles);
    $this->assertSame([], $articles['222']);
  }

  public function testStripsAsterisks(): void {
    $parser = new MeshHeadingParser();

    $this->assertSame('Neoplasms', $parser->cleanName('*Neoplasms'));
    $this->assertSame('Heart Failure', $parser->cleanName('  Heart  Failure* '));
  }

  public function testRejectsNonXml(): void {
    $this->expectException(\RuntimeException::class);

    (new MeshHeadingParser())->parse('<html>Service Unavailable');
  }
}
