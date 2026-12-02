<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\PubMed;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A deliberately small client for NCBI's E-utilities: esearch and efetch.
 *
 * The web URL a person would use —
 *   pubmed.ncbi.nlm.nih.gov/?term=(Beth Israel Deaconess Medical[Affiliation]) AND Quintana Y[author]&filter=datesearch.y_5
 * — is the same search the API runs here: esearch takes the identical `term`
 * syntax and returns PMIDs; efetch then returns the full records, MeSH
 * headings included. The web page is never scraped.
 *
 * Rate limits (NCBI policy, enforced by them with HTTP 429)
 *   3 requests/second without an API key, 10/second with one. The throttle
 *   below spaces EVERY request by the matching interval, so a 10,000-physician
 *   run stays inside policy without relying on retries to get it there.
 *
 * Configuration — all optional, all from the environment (.env.local):
 *   NCBI_API_KEY  raises the limit to 10/s. Free from an NCBI account.
 *   NCBI_TOOL     identifies this application to NCBI. Defaults to
 *                 "hmfp-search-tool".
 *   NCBI_EMAIL    a contact NCBI can use if the tool misbehaves. NCBI asks for
 *                 one; it is not sent unless someone has chosen to set it.
 *                 Use a team/shared mailbox rather than a personal address.
 *
 * @see https://www.ncbi.nlm.nih.gov/books/NBK25497/ E-utilities usage policy
 * @see https://www.ncbi.nlm.nih.gov/books/NBK25499/ esearch / efetch parameters
 */
final class PubMedClient {

  private const BASE_URL = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/';

  /**
   * efetch accepts many ids per call; 200 keeps a POST body and the XML
   * response comfortably sized while still meaning one call for nearly
   * everyone.
   */
  public const FETCH_BATCH = 200;

  /**
   * How many times one request is retried on 429 / 5xx / transport failure
   * before the error is allowed to reach the caller.
   */
  private const MAX_ATTEMPTS = 4;

  /**
   * microtime(true) of the last request sent, for the throttle.
   */
  private float $lastRequestAt = 0.0;

  public function __construct(
    private readonly HttpClientInterface $httpClient,
    #[Autowire('%env(default::NCBI_API_KEY)%')]
    private readonly ?string $apiKey = null,
    #[Autowire('%env(default::NCBI_TOOL)%')]
    private readonly ?string $tool = null,
    #[Autowire('%env(default::NCBI_EMAIL)%')]
    private readonly ?string $email = null,
  ) {  }

  /**
   * Whether an API key is configured — reported by the command so a slow run
   * explains itself.
   */
  public function hasApiKey(): bool {
    return $this->apiKey !== null && trim($this->apiKey) !== '';
  }

  /**
   * Runs an esearch and returns matching PMIDs.
   *
   * @param string $term The PubMed query, in the same syntax as the web search box.
   * @param \DateTimeImmutable $from Earliest publication date (inclusive).
   * @param \DateTimeImmutable $to Latest publication date (inclusive).
   * @param int $retmax The most ids to return. The TOTAL is always reported,
   *   so the caller can tell "200 papers" from "200 of 4,000 papers".
   *
   * @return array{count: int, ids: list<string>}
   */
  public function search(string $term, \DateTimeImmutable $from, \DateTimeImmutable $to, int $retmax): array {
    $body = $this->request('esearch.fcgi', [
      'db'       => 'pubmed',
      'term'     => $term,
      // pdat = publication date — the same date the web "Publication date"
      // filter (datesearch.y_5 / y_10) uses.
      'datetype' => 'pdat',
      'mindate'  => $from->format('Y/m/d'),
      'maxdate'  => $to->format('Y/m/d'),
      'retmax'   => (string) $retmax,
      'retmode'  => 'json',
    ]);

    try {
      $data = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \RuntimeException('PubMed esearch returned invalid JSON.', 0, $e);
    }

    $result = $data['esearchresult'] ?? null;

    if (!is_array($result)) {
      throw new \RuntimeException('PubMed esearch response had no esearchresult.');
    }

    // NCBI reports query problems (an unknown field tag, say) inside a 200
    // response. Surfacing them beats silently treating them as "no papers".
    if (isset($result['ERROR'])) {
      throw new \RuntimeException('PubMed esearch error: ' . (string) $result['ERROR']);
    }

    $ids = array_values(array_filter(
      array_map('strval', (array) ($result['idlist'] ?? [])),
      static fn (string $id): bool => ctype_digit($id),
    ));

    return ['count' => (int) ($result['count'] ?? 0), 'ids' => $ids];
  }

  /**
   * Fetches full PubMed records as XML, one batch at a time.
   *
   * @param list<string> $pmids
   *
   * @return \Generator<int, string> One XML document per batch.
   */
  public function fetch(array $pmids): \Generator {
    foreach (array_chunk($pmids, self::FETCH_BATCH) as $batch) {
      // POST rather than GET: 200 ids in a query string is a long URL, and
      // NCBI recommends POST for anything beyond a handful.
      yield $this->request('efetch.fcgi', [
        'db'      => 'pubmed',
        'id'      => implode(',', $batch),
        'retmode' => 'xml',
      ], post: true);
    }
  }

  /**
   * Sends one throttled request, retrying transient failures.
   *
   * @param string $endpoint e.g. "esearch.fcgi".
   * @param array<string, string> $params
   * @param bool $post Send as a form POST instead of a GET.
   *
   * @return string The response body.
   */
  private function request(string $endpoint, array $params, bool $post = false): string {
    $params += $this->identity();

    $lastError = null;

    for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
      $this->throttle();

      try {
        $response = $post
          ? $this->httpClient->request('POST', self::BASE_URL . $endpoint, ['body' => $params, 'timeout' => 60])
          : $this->httpClient->request('GET', self::BASE_URL . $endpoint, ['query' => $params, 'timeout' => 60]);

        $status = $response->getStatusCode();

        if ($status === 200) {
          return $response->getContent();
        }

        // 429 = over the rate limit, 5xx = NCBI having a moment. Both are
        // worth waiting out; anything else (400, 414…) is our fault and will
        // fail identically on retry, so stop now.
        if ($status !== 429 && $status < 500) {
          throw new \RuntimeException(sprintf('PubMed %s returned HTTP %d.', $endpoint, $status));
        }

        $lastError = new \RuntimeException(sprintf('PubMed %s returned HTTP %d.', $endpoint, $status));
      }
      catch (TransportExceptionInterface $e) {
        $lastError = new \RuntimeException(sprintf('PubMed %s could not be reached: %s', $endpoint, $e->getMessage()), 0, $e);
      }

      // Exponential backoff: 1s, 2s, 4s. Generous on purpose — a run takes
      // hours either way, and hammering a rate-limited API only extends the
      // penalty.
      if ($attempt < self::MAX_ATTEMPTS) {
        sleep(2 ** ($attempt - 1));
      }
    }

    throw $lastError ?? new \RuntimeException(sprintf('PubMed %s failed.', $endpoint));
  }

  /**
   * Holds each request back until the per-key rate interval has passed.
   */
  private function throttle(): void {
    // A little under the limit (0.35s ≈ 2.9/s, 0.11s ≈ 9/s) because NCBI
    // counts on their clock, not ours, and network jitter can bunch requests.
    $interval = $this->hasApiKey() ? 0.11 : 0.35;
    $wait     = ($this->lastRequestAt + $interval) - microtime(true);

    if ($wait > 0) {
      usleep((int) ceil($wait * 1_000_000));
    }

    $this->lastRequestAt = microtime(true);
  }

  /**
   * The identification parameters NCBI asks every client to send.
   *
   * Only parameters that are actually configured are sent; nothing personal
   * goes out by default.
   *
   * @return array<string, string>
   */
  private function identity(): array {
    $identity = ['tool' => trim((string) $this->tool) !== '' ? trim((string) $this->tool) : 'hmfp-search-tool'];

    if (trim((string) $this->email) !== '') {
      $identity['email'] = trim((string) $this->email);
    }

    if ($this->hasApiKey()) {
      $identity['api_key'] = trim((string) $this->apiKey);
    }

    return $identity;
  }
}
