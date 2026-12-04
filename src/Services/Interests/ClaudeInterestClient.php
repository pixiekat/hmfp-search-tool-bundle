<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Services\Interests;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException;
use Pixiekat\HMFPSearchToolBundle\Interfaces\Services\ClaudeInterestClientInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Calls the Claude Messages API, through Anthropic's official PHP SDK
 * (anthropic-ai/sdk), to turn a physician's evidence into clinical interests.
 *
 * Configuration (.env.local):
 *   ANTHROPIC_API_KEY  Required. Swapping the key is all it takes to move from
 *                      a personal test key to an institutional one.
 *   CLAUDE_MODEL       Optional. Defaults to claude-opus-5-5. For a cheap
 *                      whole-roster run, claude-haiku-5-5 is about 40× cheaper
 *                      per token; compare on a --limit sample first.
 *   CLAUDE_EFFORT      Optional: low | medium | high. Defaults to low: this is
 *                      a grounded mapping task, not open reasoning, and effort
 *                      is the main driver of thinking-token spend.
 *
 * What is sent: ONLY terms (specialty names, procedure names, MeSH research
 * topics, and the clinical interests already listed). Never the physician's name, NPI, or any id. Claude cannot
 * look anyone up, and nothing identifying leaves the building.
 *
 * Request shape, and why
 *   - Structured output (outputConfig.format json_schema): the reply is
 *     guaranteed to parse into the shape below, so there is no "Claude wrote
 *     prose instead of JSON" failure to handle.
 *   - Refusal fallback (fallbacks: "default", beta server-side-fallback):
 *     if the model declines for a policy reason, Anthropic retries on the
 *     model's default fallback model instead of returning nothing. On a model
 *     without fallback support the request simply runs as normal.
 *   - Thinking left at the model default (adaptive); depth is set by effort.
 *   - The SDK itself retries 429 / 5xx / connection errors twice.
 *
 * @see https://platform.claude.com/docs/en/build-with-claude/structured-outputs
 * @see https://platform.claude.com/docs/en/build-with-claude/refusals-and-fallback
 */
final class ClaudeInterestClient implements ClaudeInterestClientInterface {

  private const DEFAULT_MODEL  = 'claude-opus-5-5';
  private const DEFAULT_EFFORT = 'low';

  /**
   * The instructions. Kept constant (no dates, no per-physician text) so every
   * request starts with identical bytes, which is what prompt caching needs
   * if it is switched on later.
   */
  private const SYSTEM_PROMPT = <<<'PROMPT'
    You write the "clinical interests" list on a physician's public profile at an
    academic medical center. Patients read it to decide whether this physician
    treats what they have.

    You are given evidence about ONE physician: their specialties, procedures they
    perform (from insurance claims), and topics of their published research (MeSH
    terms). You are not told who they are.

    Write clinical interests that are:
    - Grounded. Every interest must follow from the evidence. In "based_on", copy
      the exact evidence items it comes from, character for character. Never add
      an interest the evidence does not support. Never guess from the specialty
      alone.
    - Clinical and specific. Every interest must be ONE of: a specific condition
      ("Schizophrenia", "Cataracts", "Heart failure"), a specific procedure
      ("Knee replacement"), or a specific way of delivering care
      ("Telepsychiatry"). Nothing else qualifies:
        - Broad service categories are not interests: "Mental health care",
          "Primary care", "Surgical care", "Preventive care".
        - Broad condition groups are not interests when anything narrower is in
          the evidence: "Mental disorders", "Mental health conditions",
          "Eye diseases", "Cancer".
        - Research-only topics with no patient meaning are not interests:
          "Mobile Applications", "Retrospective Studies", "Mice".
      Three specific interests are better than ten that include vague ones.
    - Not a diagnosis read into a test. Scans, imaging, ultrasounds, biopsies,
      endoscopies and other diagnostic tests are used for many conditions, so a
      test on its own NEVER supports a condition:
        - "Mri scan of brain" does not support "Brain tumors".
        - "Exam of visual field" does not support "Glaucoma".
        - "Ultrasound of heart" does not support "Heart valve disease".
      A test supports only the test itself, in plain words ("Cardiac MRI",
      "Echocardiography", "Upper endoscopy"). Name a condition only when the
      evidence has a treatment for it, or a condition or research topic that
      names it.
    - Not a routine step. Things done in passing during other care are not
      interests: placing arterial, central venous or urinary catheters, taking
      samples, removing stitches, image guidance.
    - In plain US English a patient would type into a search box. Prefer the
      condition over the billing wording ("Cataracts", not "Removal of cataract
      with insertion of lens").
    - Not the specialty. Do not restate it ("Ophthalmology", "Psychiatry").
    - Just the name. A short noun phrase a patient would search for, with no
      parentheses, explanations or examples: "Telepsychiatry", not
      "Telepsychiatry (online mental health care)".
    - Distinct. No near-duplicates.
    - New. The message may include "Already listed": interests already on this
      profile. Return only what they do not cover. Before returning an interest,
      compare it with each one listed, and leave it out if a patient would see
      the two as the same thing:
        - a rewording: "Vascular grafting" when "Vascular bypass graft surgery"
          is listed; "Critical limb ischemia" when "Chronic limb-threatening
          ischemia" is listed
        - a broader version of a listed interest: "Stroke care" when "Ischemic
          stroke" is listed
      A treatment for a listed condition is new only if patients would search
      for it by name ("Deep brain stimulation" when "Parkinson disease" is
      listed). Already listed items are NOT evidence: never put them in
      "based_on".
    - Sentence case. Capitalise only the first word and proper names:
      "Autism spectrum disorder", "Prader-Willi syndrome".

    Return at most the number of interests asked for, strongest evidence first.
    If the evidence supports none, return an empty list. That is a correct answer.
    PROMPT;

  /**
   * The reply shape. additionalProperties false + required is what makes the
   * structured-output guarantee strict.
   */
  private const SCHEMA = [
    'type'       => 'object',
    'properties' => [
      'interests' => [
        'type'  => 'array',
        'items' => [
          'type'       => 'object',
          'properties' => [
            'name'     => ['type' => 'string', 'description' => 'The clinical interest, in plain language.'],
            'based_on' => [
              'type'        => 'array',
              'items'       => ['type' => 'string'],
              'description' => 'Evidence items supporting it, copied exactly.',
            ],
          ],
          'required'             => ['name', 'based_on'],
          'additionalProperties' => false,
        ],
      ],
    ],
    'required'             => ['interests'],
    'additionalProperties' => false,
  ];

  /**
   * Built on first use, so a run that never reaches Claude (no key, dry
   * validation failure) never constructs it.
   */
  private ?Client $client = null;

  public function __construct(
    #[Autowire('%env(default::ANTHROPIC_API_KEY)%')]
    private readonly ?string $apiKey = null,
    #[Autowire('%env(default::CLAUDE_MODEL)%')]
    private readonly ?string $modelOverride = null,
    #[Autowire('%env(default::CLAUDE_EFFORT)%')]
    private readonly ?string $effortOverride = null,
  ) {  }

  public function isConfigured(): bool {
    return trim((string) $this->apiKey) !== '';
  }

  public function model(): string {
    return trim((string) $this->modelOverride) !== '' ? trim((string) $this->modelOverride) : self::DEFAULT_MODEL;
  }

  public function suggest(array $evidence, int $max, array $alreadyListed = []): array {
    // The physician's evidence and the cap, as data. JSON rather than prose so
    // the "copy items exactly" instruction has unambiguous strings to copy.
    $userContent = sprintf(
      "Return at most %d clinical interests.\n\nEvidence:\n%s",
      $max,
      json_encode($evidence, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
    );

    // After the evidence and under its own heading, so it cannot be mistaken
    // for something to cite. Left out entirely for a profile with none.
    if ($alreadyListed !== []) {
      $userContent .= "\n\nAlready listed:\n"
        . json_encode($alreadyListed, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    try {
      $message = $this->client()->beta->messages->create(
        maxTokens: 16000,
        model: $this->model(),
        system: self::SYSTEM_PROMPT,
        messages: [['role' => 'user', 'content' => $userContent]],
        outputConfig: [
          'effort' => $this->effort(),
          'format' => ['type' => 'json_schema', 'schema' => self::SCHEMA],
        ],
        fallbacks: 'default',
        betas: ['server-side-fallback-2026-07-01'],
      );
    }
    // Most specific first. These three mean every later call will fail too,
    // so the run stops (cleanly, saving its batch) instead of failing 10,000
    // physicians one by one.
    catch (AuthenticationException $e) {
      throw new HarvestAbortedException('Claude rejected the API key (ANTHROPIC_API_KEY). Check or replace it.', 0, $e);
    }
    catch (PaymentRequiredException $e) {
      throw new HarvestAbortedException('The Claude account is out of credit. Top it up or swap the API key.', 0, $e);
    }
    catch (PermissionDeniedException $e) {
      throw new HarvestAbortedException('This API key may not use ' . $this->model() . '. Set CLAUDE_MODEL or use another key.', 0, $e);
    }
    // Anything else (a 400 for this request, retries exhausted on 5xx) is this
    // one call's problem.
    catch (AnthropicException $e) {
      throw new \RuntimeException('Claude request failed: ' . $e->getMessage(), 0, $e);
    }

    $result = [
      'interests'    => [],
      'refused'      => $message->stopReason === 'refusal',
      'inputTokens'  => $message->usage->inputTokens,
      'outputTokens' => $message->usage->outputTokens,
    ];

    // Check stop_reason BEFORE reading content: a refusal or a truncated reply
    // has no usable JSON.
    if ($result['refused']) {
      return $result;
    }

    if ($message->stopReason === 'max_tokens') {
      throw new \RuntimeException('Claude ran out of output tokens before finishing.');
    }

    foreach ($message->content as $block) {
      if ($block->type !== 'text') {
        continue;
      }

      try {
        $decoded = json_decode($block->text, true, 512, \JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $e) {
        throw new \RuntimeException('Claude returned unreadable JSON.', 0, $e);
      }

      foreach ((array) ($decoded['interests'] ?? []) as $interest) {
        if (!is_array($interest) || !is_string($interest['name'] ?? null)) {
          continue;
        }

        $result['interests'][] = [
          'name'     => $interest['name'],
          'based_on' => array_values(array_filter((array) ($interest['based_on'] ?? []), 'is_string')),
        ];
      }

      break;
    }

    return $result;
  }

  /**
   * The effort level, restricted to the values this task should use.
   *
   * xhigh / max are deliberately not allowed from the environment: they cost
   * far more per physician and buy nothing on a grounded mapping task. A typo
   * falls back to the default rather than failing every request with a 400.
   */
  private function effort(): string {
    $effort = strtolower(trim((string) $this->effortOverride));

    return in_array($effort, ['low', 'medium', 'high'], true) ? $effort : self::DEFAULT_EFFORT;
  }

  /**
   * The SDK client, built once per process.
   */
  private function client(): Client {
    if (!$this->isConfigured()) {
      throw new HarvestAbortedException('ANTHROPIC_API_KEY is not set. Add it to .env.local.');
    }

    return $this->client ??= new Client(apiKey: trim((string) $this->apiKey));
  }
}
