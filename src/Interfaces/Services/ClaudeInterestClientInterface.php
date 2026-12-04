<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Interfaces\Services;

/**
 * The one call ClaudeSource makes to Claude, behind an interface.
 *
 * Why an interface for a single implementation
 *   So ClaudeSourceTest can hand the source a fake that returns canned
 *   answers. The checks that matter — every interest must cite real evidence,
 *   refusals and failures are counted, not crashed on — are then tested for
 *   free, without spending API credit or needing a key. Symfony aliases the
 *   one implementation (Services\Interests\ClaudeInterestClient) to this
 *   interface automatically.
 */
interface ClaudeInterestClientInterface {

  /**
   * Whether an API key is set. Checked once, before a run starts.
   */
  public function isConfigured(): bool;

  /**
   * The model id in use, for the console and the audit log.
   */
  public function model(): string;

  /**
   * Asks Claude for patient-friendly clinical interests grounded in $evidence.
   *
   * @param array<string, list<string>> $evidence Evidence kind (e.g.
   *   "procedures") → items. Never names or ids: only terms.
   * @param int $max The most NEW interests to ask for.
   * @param list<string> $alreadyListed Clinical interests already on the
   *   profile, so Claude does not repeat or reword them. Context only: they
   *   are not evidence, and must not be accepted as citations.
   *
   * @return array{
   *   interests: list<array{name: string, based_on: list<string>}>,
   *   refused: bool,
   *   inputTokens: int,
   *   outputTokens: int,
   * }
   *
   * @throws \Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException
   *   When no later call could succeed either (bad key, no credit).
   * @throws \RuntimeException For a failure of THIS call only.
   */
  public function suggest(array $evidence, int $max, array $alreadyListed = []): array;
}
