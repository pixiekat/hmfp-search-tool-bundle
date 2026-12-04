<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Tests\Services\Interests;

use Pixiekat\HMFPSearchToolBundle\Services\Interests\HcpcsFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins which billing codes are treated as noise. When the lists in
 * HcpcsFilter are tuned, the matching case here should change with them.
 */
final class HcpcsFilterTest extends TestCase {

  #[DataProvider('codes')]
  public function testClassifiesCodes(string $code, bool $isDrug, ?string $expected): void {
    $this->assertSame($expected, (new HcpcsFilter())->excludedBecause($code, $isDrug));
  }

  /**
   * @return iterable<string, array{string, bool, string|null}>
   */
  public static function codes(): iterable {
    // Kept: real procedures.
    yield 'cataract surgery kept'      => ['66984', false, null];
    yield 'colonoscopy G-code kept'    => ['G0105', false, null];
    yield 'emerging tech (Cat III) kept' => ['0042T', false, null];
    yield 'lower case is normalised'   => ['g0105', false, null];

    yield 'radiosurgery G-code kept'   => ['G0339', false, null];
    yield 'corneal topography kept (next to the eye exams)' => ['92025', false, null];

    yield 'spinal injection kept'      => ['64483', false, null];

    // Excluded: named after another physician's operation.
    yield 'anesthesia for knee replacement' => ['01402', false, 'Anesthesia'];
    yield 'first anesthesia code'      => ['00100', false, 'Anesthesia'];

    // Excluded: billed by everyone.
    yield 'office visit'               => ['99213', false, 'Visits (E/M)'];
    yield 'range start inclusive'      => ['99202', false, 'Visits (E/M)'];
    yield 'lab panel'                  => ['80053', false, 'Lab'];
    yield 'flu vaccine'                => ['90686', false, 'Vaccines'];
    yield 'flu shot administration'    => ['G0008', false, 'Vaccines'];
    yield 'annual wellness visit'      => ['G0439', false, 'Visits (E/M)'];
    yield 'visit complexity add-on'    => ['G2211', false, 'Visits (E/M)'];
    yield 'routine eye exam'           => ['92014', false, 'Visits (E/M)'];
    yield 'home health certification'  => ['G0180', false, 'Care paperwork'];
    yield 'depression screening'       => ['G0444', false, 'Screening / counselling'];
    yield 'questionnaire scoring'      => ['96127', false, 'Screening / counselling'];
    yield 'moderate sedation'          => ['99152', false, 'Sedation'];
    yield 'blood draw'                 => ['36415', false, 'Blood draw'];
    yield 'quality code'               => ['3074F', false, 'Quality reporting (Cat II)'];
    yield 'drug J-code'                => ['J1100', false, 'Drugs'];
    yield 'Medicaid T-code'            => ['T1015', false, 'Medicaid state codes'];
    yield 'drug flag beats the code'   => ['66984', true, 'Drugs'];
    yield 'malformed'                  => ['123', false, 'Malformed code'];
  }
}
