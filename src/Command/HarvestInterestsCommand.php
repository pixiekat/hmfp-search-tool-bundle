<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Pixiekat\HMFPSearchToolBundle\Exception\HarvestAbortedException;
use Pixiekat\HMFPSearchToolBundle\ReadModel\SuggestedTerm;
use Pixiekat\HMFPSearchToolBundle\Repository\PhysicianRepository;
use Pixiekat\HMFPSearchToolBundle\Services\Interests\InterestSourceInterface;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianEditManager;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianTaxonomyManager;
use Pixiekat\SymfonyHelpers\Services\AuditLogManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Suggests physician terms from a pluggable source, as reviewable edits.
 *
 * The command owns everything that is the same for every source:
 *   choosing physicians → asking the source → merging with what they already
 *   have → writing a PhysicianEdit through PhysicianEditManager::proposeTerms()
 *   → auditing → the terms file → the summary.
 * A source (Services/Interests/*) owns only "what terms, how strong". Which
 * profile field they land in is also the source's call; see
 * InterestSourceInterface::field() for why that is not a flag.
 *
 * PubMed is NOT a source here by choice; it has its own command
 * (hmfp:pubmed:research-interests). The two share the same audit and merge
 * semantics, so behaviour is consistent even though the code is not shared
 * yet.
 *
 * Merge semantics (identical to the PubMed command)
 *   The physician's current terms stay first and as they are; new terms are
 *   appended; names compare case- and whitespace-insensitively. A physician
 *   with nothing new gets no edit, so re-running is safe and quiet.
 */
#[AsCommand(
  name: 'hmfp:interests:harvest',
  description: 'Suggests physician procedures or clinical interests from an external source (default: CMS claims).',
)]
final class HarvestInterestsCommand extends Command {

  /**
   * Physicians per flush/clear cycle. Larger than PubMed's 25 because there
   * is no network wait per physician — suggest() answers from memory.
   */
  private const BATCH_SIZE = 200;

  /**
   * @param ServiceLocator<InterestSourceInterface> $sources Every class tagged
   *   hmfp.interest_source, keyed by its #[AsTaggedItem] name.
   */
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly PhysicianRepository $physicians,
    private readonly PhysicianEditManager $editManager,
    private readonly PhysicianTaxonomyManager $taxonomy,
    private readonly AuditLogManager $auditLogManager,
    #[AutowireLocator('hmfp.interest_source')]
    private readonly ServiceLocator $sources,
    #[Autowire('%kernel.project_dir%')]
    private readonly string $projectDir,
  ) {
    parent::__construct();
  }

  protected function configure(): void {
    $this
      ->addOption('source', 's', InputOption::VALUE_REQUIRED, 'Where to get terms from: ' . implode(', ', $this->sourceKeys()) . '.', 'cms')
      ->addOption('file', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Input file for the source (repeatable).')
      ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Earliest year to count, where the source has dates.')
      ->addOption('top', null, InputOption::VALUE_REQUIRED, 'The most terms to add per physician.', '10')
      ->addOption('min-score', null, InputOption::VALUE_REQUIRED, 'Drop terms weaker than this. Default depends on the source (cms: 11 patients; claude: 1 evidence item).')
      ->addOption('physician', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this physician id (repeatable).')
      ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'Skip the first N physicians (by id). For resuming.', '0')
      ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Process at most N physicians.')
      ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Where to write the terms file. Default: var/interests under the project.')
      ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read and rank, write the terms file, change no physician.')
      ->setHelp(<<<'HELP'
        Suggests terms for physicians from an external source and records them
        as normal, reviewable profile edits, merged with what each physician
        already has.

        Sources
          <info>cms</info>       Procedures, from Medicare + Medicaid claims (default)
          <info>findadoc</info>  Clinical interests from Find a Doctor (not built yet)
          <info>export</info>    Clinical interests from the provider export (not built yet)

        Always dry-run first:

          <info>php bin/console hmfp:interests:harvest --dry-run -v --limit=50 \
            -f var/cms/medicare-2023.csv -f var/cms/medicaid-provider-spending.csv</info>

        Every edit is labelled "<Source> import · run <runid>" and lands in the
        review queue as Unreviewed. Re-running is safe: a physician with
        nothing new gets no edit.
        HELP)
    ;
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);

    $key = (string) $input->getOption('source');
    if (!$this->sources->has($key)) {
      $io->error(sprintf('Unknown --source "%s". Choose one of: %s.', $key, implode(', ', $this->sourceKeys())));
      return Command::INVALID;
    }

    /** @var InterestSourceInterface $source */
    $source = $this->sources->get($key);
    $field  = $source->field();

    $top      = $this->intOption($input->getOption('top'), 'top', 1, 100);
    $minScore = $input->getOption('min-score') === null
      ? $source->defaultMinScore()
      : $this->intOption($input->getOption('min-score'), 'min-score', 0, PHP_INT_MAX);
    $offset   = $this->intOption($input->getOption('offset'), 'offset', 0, PHP_INT_MAX);
    $limit    = $input->getOption('limit') === null ? null : $this->intOption($input->getOption('limit'), 'limit', 1, PHP_INT_MAX);
    $since    = $input->getOption('since') === null ? null : $this->intOption($input->getOption('since'), 'since', 1990, 2100);
    $dryRun   = (bool) $input->getOption('dry-run');
    $files    = array_values(array_map('strval', (array) $input->getOption('file')));
    $outDir   = rtrim((string) ($input->getOption('output-dir') ?? $this->projectDir . '/var/interests'), '/');

    $runId     = bin2hex(random_bytes(4));
    $label     = sprintf('%s import · run %s', $source->label(), $runId);
    $termsFile = sprintf('%s/terms.%s.%s.%s.txt', $outDir, $key, $runId, (new \DateTimeImmutable('today'))->format('Ymd'));

    $io->title('Harvest physician terms');
    $io->definitionList(
      ['Run id'     => $runId . ($dryRun ? '   [DRY RUN]' : '')],
      ['Source'     => sprintf('%s (%s)', $source->label(), $key)],
      ['Writes to'  => $field->label()],
      ['Ranking'    => sprintf('top %d, score ≥ %s', $top, number_format($minScore))],
      ['Since'      => $since === null ? 'all years in the data' : (string) $since],
      ['Terms file' => $termsFile],
    );

    // Physicians, as id → NPI, in id order so --offset is stable
    $rows = $this->physicianRows((array) $input->getOption('physician'), $offset, $limit);
    if ($rows === []) {
      $io->warning('No physicians matched. Nothing to do.');
      return Command::SUCCESS;
    }

    $npis = [];
    foreach ($rows as $id => $npi) {
      if ($npi !== '') {
        $npis[$npi] = $id;
      }
    }

    // Let the source load its data once
    $io->section('Loading source data');
    try {
      $source->prepare($files, $npis, [
        'since'    => $since,
        'progress' => static function (string $file, int $count) use ($io): void {
          $io->text(sprintf('  %s — %s rows read…', $file, number_format($count)));
        },
      ]);
    }
    catch (\RuntimeException $e) {
      $io->error($e->getMessage());
      return Command::FAILURE;
    }

    // Per physician: suggest → merge → propose
    $totals   = ['processed' => 0, 'updated' => 0, 'unchanged' => 0, 'nothing' => 0];
    $allTerms = [];
    $ids      = array_keys($rows);

    $batchOffset = $offset;
    $completed   = false;

    // Set when a source says the whole run must stop (HarvestAbortedException):
    // the message, and the --offset of the physician it stopped on.
    $abortedBecause = null;
    $abortedAt      = null;

    $io->section('Suggesting');
    $io->progressStart(count($ids));

    try {
      foreach (array_chunk($ids, self::BATCH_SIZE) as $chunkIndex => $chunk) {
        $batchOffset = $offset + ($chunkIndex * self::BATCH_SIZE);

        foreach ($chunk as $id) {
          $io->progressAdvance();
          $totals['processed']++;

          $physician = $this->physicians->find($id);
          if ($physician === null) {
            continue;
          }

          try {
            $suggested = $source->suggest($physician, $top, $minScore);
          }
          catch (HarvestAbortedException $e) {
            // Leave the INNER loop only, so the flush below still saves this
            // batch's earlier physicians — for a paid source, already paid for.
            // This physician was not processed, so resuming starts at them.
            $abortedBecause = $e->getMessage();
            $abortedAt      = $offset + $totals['processed'] - 1;
            $totals['processed']--;
            break;
          }

          if ($suggested === []) {
            $totals['nothing']++;
            continue;
          }

          $names = array_map(static fn (SuggestedTerm $t): string => $t->name, $suggested);
          foreach ($names as $name) {
            $allTerms[mb_strtolower($name)] ??= $name;
          }

          $current = array_map(
            static fn ($term): string => (string) $term->getName(),
            $this->taxonomy->termsFor($physician, $field->vocabulary()),
          );

          $merged = $this->merge($current, $names);
          $added  = array_slice($merged, count($current));

          if ($io->isVerbose()) {
            $io->writeln('');
            $io->writeln(sprintf('  <info>%s</info> — +%d', $physician->getLegalName(), count($added)));
            foreach ($suggested as $term) {
              $io->writeln(sprintf('      %s [%s] %s', $term->name, $term->code ?? '-', $term->evidence));
            }
          }

          if ($added === []) {
            $totals['unchanged']++;
            continue;
          }

          $totals['updated']++;

          if ($dryRun) {
            continue;
          }

          // The audited write, exactly as the PubMed command does it.
          $this->editManager->proposeTerms($physician, $field, $merged, null, $label);

          // The evidence entry: what the source said and how strongly, so a
          // reviewer can check the suggestion without re-running anything.
          $this->auditLogManager->log('interests.harvested', $physician, [
            'runId'     => $runId,
            'source'    => $key,
            'field'     => $field->value,
            'suggested' => array_map(static fn (SuggestedTerm $t): array => $t->toArray(), $suggested),
            'added'     => $added,
          ], flush: false);
        }

        if (!$dryRun) {
          $this->entityManager->flush();
        }

        // Memory, and the taxonomy cache holds entities clear() detaches.
        $this->entityManager->clear();
        $this->taxonomy->forget();

        if ($abortedBecause !== null) {
          break;
        }
      }

      $completed = true;
    }
    finally {
      if ($completed && $abortedBecause !== null) {
        // A clean stop, not a crash: everything up to here IS saved.
        $io->newLine(2);
        $io->error(sprintf(
          "Run %s stopped: %s\nEverything before this point is saved. Fix the cause, then resume with --offset=%d.",
          $runId,
          $abortedBecause,
          $abortedAt,
        ));
      }
      elseif ($completed) {
        $io->progressFinish();
      }
      else {
        // Not progressFinish(): it would claim 100% on a crash. See the same
        // block in HarvestPubMedInterestsCommand.
        $io->newLine(2);
        $io->error(sprintf(
          'Run %s stopped part-way. Earlier batches are saved; the failing batch was rolled back. Resume with --offset=%d.',
          $runId,
          $batchOffset,
        ));
      }

      $written = $this->writeTermsFile($termsFile, $allTerms);
    }

    // Summary
    $io->table(['Outcome', 'Physicians'], [
      ['Processed',                         number_format($totals['processed'])],
      [$dryRun ? 'Would update' : 'Updated', number_format($totals['updated'])],
      ['Already had every term',            number_format($totals['unchanged'])],
      ['Nothing from this source',          number_format($totals['nothing'])],
    ]);

    $notes = $source->notes();
    if ($notes !== []) {
      $io->table(['Source detail', ''], array_map(null, array_keys($notes), array_values($notes)));
    }

    $io->text($written
      ? sprintf('Wrote %s unique term(s) to %s', number_format(count($allTerms)), $termsFile)
      : sprintf('<error>Could not write the terms file to %s.</error>', $termsFile));

    if (!$dryRun) {
      $this->auditLogManager->log('interests.run', null, [
        'runId'     => $runId,
        'source'    => $key,
        'field'     => $field->value,
        'files'     => array_map('basename', $files),
        'since'     => $since,
        'top'       => $top,
        'minScore'  => $minScore,
        'totals'    => $totals,
        'termsFile' => $written ? $termsFile : null,
        'aborted'   => $abortedBecause,
      ]);
    }

    if ($abortedBecause !== null) {
      return Command::FAILURE;
    }

    $io->success($dryRun
      ? sprintf('Dry run %s complete — nothing written to physicians.', $runId)
      : sprintf('Run %s complete. %s edit(s) are waiting in the review queue.', $runId, number_format($totals['updated'])));

    return Command::SUCCESS;
  }

  /**
   * Registered source keys, for help text and errors.
   *
   * @return list<string>
   */
  private function sourceKeys(): array {
    $keys = array_keys($this->sources->getProvidedServices());
    sort($keys);

    return $keys;
  }

  /**
   * Physician id → NPI ('' when missing), in id order.
   *
   * @param list<string> $only Explicit ids from --physician.
   *
   * @return array<int, string>
   */
  private function physicianRows(array $only, int $offset, ?int $limit): array {
    $rows = $this->entityManager->getConnection()
      ->executeQuery('SELECT id, npi FROM physicians ORDER BY id')
      ->fetchAllAssociative();

    $byId = [];
    foreach ($rows as $row) {
      $byId[(int) $row['id']] = trim((string) ($row['npi'] ?? ''));
    }

    if ($only !== []) {
      $byId = array_intersect_key($byId, array_flip(array_map('intval', $only)));
    }

    return array_slice($byId, $offset, $limit, preserve_keys: true);
  }

  /**
   * Appends new names to existing ones, skipping case/whitespace duplicates.
   * Same rule as HarvestPubMedInterestsCommand::merge().
   *
   * @param list<string> $current
   * @param list<string> $incoming
   *
   * @return list<string>
   */
  private function merge(array $current, array $incoming): array {
    $seen   = [];
    $merged = [];

    foreach ([...$current, ...$incoming] as $name) {
      $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

      if ($key === '' || isset($seen[$key])) {
        continue;
      }

      $seen[$key] = true;
      $merged[]   = $name;
    }

    return $merged;
  }

  /**
   * Writes the run's unique terms, one per line, sorted.
   *
   * @param array<string, string> $terms lowercase key → display name.
   */
  private function writeTermsFile(string $path, array $terms): bool {
    $dir = \dirname($path);

    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
      return false;
    }

    $lines = array_values($terms);
    natcasesort($lines);

    return file_put_contents($path, implode("\n", $lines) . ($lines === [] ? '' : "\n"), \LOCK_EX) !== false;
  }

  /**
   * Parses an integer option within bounds, or stops the run with a clear
   * message.
   */
  private function intOption(mixed $value, string $name, int $min, int $max): int {
    $int = filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

    if ($int === false) {
      throw new \InvalidArgumentException(sprintf('--%s must be a whole number from %s to %s.', $name, number_format($min), number_format($max)));
    }

    return $int;
  }
}
