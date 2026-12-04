<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Entity\Physician;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Pixiekat\HMFPSearchToolBundle\Services\Interests\CmsClaimsSource;
use Pixiekat\HMFPSearchToolBundle\Services\Interests\HcpcsFilter;
use PHPUnit\Framework\TestCase;

/**
 * Pins how CMS files become a ranked procedure list.
 *
 * Fixtures are tiny CSVs with the real header names and invented numbers,
 * written to the system temp dir and removed afterwards.
 */
final class CmsClaimsSourceTest extends TestCase {

  private const OURS   = '1111111111';
  private const OTHER  = '9999999999';
  private const GROUP  = '5555555555';

  /** @var list<string> */
  private array $tempFiles = [];

  protected function tearDown(): void {
    foreach ($this->tempFiles as $file) {
      @unlink($file);
    }
  }

  public function testCombinesMedicareAndMedicaidAndRanks(): void {
    $source = $this->prepared();

    $terms = $source->suggest($this->physician(self::OURS), top: 10, minScore: 11);

    // Cataract: 40 Medicare + (15 + 20) Medicaid = 75, first.
    // Knee: 30 Medicare only.
    // The office visit is filtered; the low-volume code is under min-score.
    $this->assertSame(['Cataract surgery', 'Knee arthroscopy'], array_map(static fn (SuggestedTerm $t): string => $t->name, $terms));
    $this->assertSame([75, 30], array_map(static fn (SuggestedTerm $t): int|float => $t->score, $terms));
    $this->assertSame('66984', $terms[0]->code);
  }

  public function testUsesServicingNpiNotBillingNpi(): void {
    $source = $this->prepared();

    // The group NPI only ever appears as the BILLING provider.
    $this->assertSame([], $source->suggest($this->physician(self::GROUP), 10, 0));
  }

  public function testSinceDropsEarlierMedicaidMonths(): void {
    $source = $this->prepared(since: 2023);

    $terms = $source->suggest($this->physician(self::OURS), 10, 11);

    // The 2021 Medicaid row (15) no longer counts: 40 + 20 = 60.
    $this->assertSame(60, $terms[0]->score);
  }

  public function testMedicaidOnlyCodeIsSkippedAndReported(): void {
    $source = $this->prepared();

    $names = array_map(static fn (SuggestedTerm $t): string => $t->name, $source->suggest($this->physician(self::OURS), 10, 0));

    $this->assertNotContains('', $names);
    $this->assertStringStartsWith('1 ', $source->notes()['Codes with no name']);
  }

  /**
   * The Medicaid file's patient column has been published under two names.
   * The other tests use TOTAL_UNIQUE_BENEFICIARIES; this is the other header,
   * copied from the real download.
   */
  public function testAcceptsTheTotalPatientsMedicaidHeader(): void {
    $medicare = $this->csv("Rndrng_NPI,HCPCS_Cd,HCPCS_Desc,Tot_Benes,HCPCS_Drug_Ind\n" . self::OURS . ",66984,Cataract surgery,40,N\n");
    $medicaid = $this->csv(
      "BILLING_PROVIDER_NPI_NUM,SERVICING_PROVIDER_NPI_NUM,HCPCS_CODE,CLAIM_FROM_MONTH,TOTAL_PATIENTS,TOTAL_CLAIM_LINES,TOTAL_PAID\n"
      . self::GROUP . ',' . self::OURS . ",66984,2023-03,15,99,1000.00\n",
    );

    $source = new CmsClaimsSource(new HcpcsFilter());
    $source->prepare([$medicaid, $medicare], [self::OURS => 1]);

    // 40 + 15 patients; the 99 claim lines must not be what gets counted.
    $this->assertSame(55, $source->suggest($this->physician(self::OURS), 10, 11)[0]->score);
  }

  /**
   * A name the database column cannot hold is skipped and counted, and does
   * not use up one of the physician's slots. 255 fits; 256 does not.
   */
  public function testSkipsNamesTooLongToSave(): void {
    $fits = str_repeat('a', 255);
    $file = $this->csv(
      "Rndrng_NPI,HCPCS_Cd,HCPCS_Desc,Tot_Benes,HCPCS_Drug_Ind\n"
      . self::OURS . ',66984,' . str_repeat('b', 256) . ",90,N\n"
      . self::OURS . ',29881,' . $fits . ",40,N\n",
    );

    $source = new CmsClaimsSource(new HcpcsFilter());
    $source->prepare([$file], [self::OURS => 1]);
    $terms = $source->suggest($this->physician(self::OURS), top: 1, minScore: 11);

    $this->assertSame([$fits], array_map(static fn (SuggestedTerm $t): string => $t->name, $terms));
    $this->assertStringStartsWith('1 ', $source->notes()['Names too long']);
  }

  public function testRejectsAnUnrecognisedFile(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('neither a Medicare');

    (new CmsClaimsSource(new HcpcsFilter()))->prepare([$this->csv("a,b,c\n1,2,3\n")], [self::OURS => 1]);
  }

  /**
   * A source prepared from one Medicare and one Medicaid fixture.
   */
  private function prepared(?int $since = null): CmsClaimsSource {
    // Passed Medicaid FIRST on purpose: the source must still read Medicare
    // first so descriptions exist when Medicaid rows are counted.
    $medicaid = $this->csv(implode("\n", [
      'BILLING_PROVIDER_NPI_NUM,SERVICING_PROVIDER_NPI_NUM,HCPCS_CODE,CLAIM_FROM_MONTH,TOTAL_UNIQUE_BENEFICIARIES,TOTAL_CLAIMS,TOTAL_PAID',
      self::GROUP . ',' . self::OURS . ',66984,2021-03,15,15,100',
      self::GROUP . ',' . self::OURS . ',66984,2024-05,20,20,100',
      self::GROUP . ',' . self::OURS . ',T1015,2024-05,500,500,100',
      self::GROUP . ',' . self::OURS . ',X9999,2024-05,50,50,100',
      self::GROUP . ',' . self::OTHER . ',66984,2024-05,900,900,100',
    ]) . "\n");

    $medicare = $this->csv("\xEF\xBB\xBF" . implode("\n", [
      'Rndrng_NPI,Rndrng_Prvdr_Last_Org_Name,HCPCS_Cd,HCPCS_Desc,HCPCS_Drug_Ind,Place_Of_Srvc,Tot_Benes',
      self::OURS . ',Doe,66984,Cataract surgery,N,F,40',
      self::OURS . ',Doe,29881,Knee arthroscopy,N,O,30',
      self::OURS . ',Doe,99213,"Office visit, established",N,O,900',
      self::OURS . ',Doe,11042,Wound debridement,N,O,5',
    ]) . "\n");

    $source = new CmsClaimsSource(new HcpcsFilter());
    $source->prepare([$medicaid, $medicare], [self::OURS => 1, self::GROUP => 2], ['since' => $since]);

    return $source;
  }

  private function physician(string $npi): Physician {
    return (new Physician())->setNpi($npi);
  }

  private function csv(string $content): string {
    // tempnam() creates the file itself; writing to that exact path (no added
    // extension) means tearDown() removes everything this test made.
    $path = tempnam(sys_get_temp_dir(), 'cms-test-');
    file_put_contents($path, $content);
    $this->tempFiles[] = $path;

    return $path;
  }
}
