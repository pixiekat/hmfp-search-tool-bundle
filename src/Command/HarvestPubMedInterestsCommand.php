<?php
declare(strict_types=1);
namespace Pixiekat\HMFPSearchToolBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Pixiekat\HMFPSearchToolBundle\Entity;
use Pixiekat\HMFPSearchToolBundle\Enum\EditableField;
use Pixiekat\HMFPSearchToolBundle\Enum\PhysicianVocabulary;
use Pixiekat\HMFPSearchToolBundle\Repository\PhysicianRepository;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianEditManager;
use Pixiekat\HMFPSearchToolBundle\Services\PhysicianTaxonomyManager;
use Pixiekat\HMFPSearchToolBundle\Services\PubMed\MeshHeadingParser;
use Pixiekat\HMFPSearchToolBundle\Services\PubMed\MeshTermRanker;
use Pixiekat\HMFPSearchToolBundle\Services\PubMed\PubMedQuery;
use Pixiekat\HMFPSearchToolBundle\Services\PubMed\PubMedClient;
use Pixiekat\SymfonyHelpers\Services\AuditLogManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Suggests research interests for physicians from their PubMed publications.
 *
 * The pipeline, per physician
 *   1. Build a PubMed query: full author name AND affiliation, limited to the
 *      last N years by publication date.
 *   2. esearch → PMIDs.
 *   3. efetch → full records → the MAJOR MeSH headings of each article
 *      (MeshHeadingParser; asterisks stripped).
 *   4. Rank headings by how many articles carry them; keep those on at least
 *      --min-count articles, up to --top of them (MeshTermRanker).
 *   5. MERGE with the physician's current research interests — their own
 *      terms are kept, PubMed terms are appended — and record the result as an
 *      ordinary physician edit through PhysicianEditManager::proposeTerms().
 *
 * Why step 5 goes through the edit manager rather than writing terms directly
 *   That is what makes the run "audited": every change is a PhysicianEdit row
 *   labelled with this run's id, it lands in the admin review queue as
 *   Unreviewed, it writes a physician_edit.published audit entry, and a
 *   reviewer can reject it to revert the physician to their previous terms.
 *   A side door into physician_terms would have none of that.
 *
 * The run id and the terms file
 *   Each run gets a short random id. It appears in every edit's label, every
 *   audit entry, and the name of the terms file —
 *     var/pubmed/terms.<runid>.<YYYYMMDD>.txt
 *   — which lists, one per line, every unique term this run selected across
 *   all physicians. That file is the place to vet the vocabulary as a whole
 *   ("why is 'Mice' a research interest?") and grep it back to the edits.
 *   var/ is outside the public/ web root and gitignored, so the file is never
 *   served or committed.
 */
#[AsCommand(
  name: 'hmfp:pubmed:research-interests',
  description: 'Suggests physician research interests from the major MeSH terms of their PubMed papers.',
)]
final class HarvestPubMedInterestsCommand extends Command {

  /**
   * Physicians processed between flush/clear cycles. Small, because each one
   * spends far longer waiting on PubMed than on the database, and a crash
   * should lose as little finished work as possible.
   */
  private const BATCH_SIZE = 25;

  /**
   * Consecutive PubMed failures after which the run stops. One failure is a
   * blip and is skipped; five in a row means NCBI is down or we are blocked,
   * and carrying on would just mark every remaining physician as failed.
   */
  private const MAX_CONSECUTIVE_FAILURES = 5;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly PhysicianRepository $physicians,
    private readonly PhysicianEditManager $editManager,
    private readonly PhysicianTaxonomyManager $taxonomy,
    private readonly AuditLogManager $auditLogManager,
    private readonly PubMedClient $pubMed,
    private readonly MeshHeadingParser $parser,
    private readonly MeshTermRanker $ranker,
    // Shared with the profile's PubMed link, so both name authors the same way.
    private readonly PubMedQuery $pubMedQuery,
    #[Autowire('%kernel.project_dir%')]
    private readonly string $projectDir,
  ) {
    parent::__construct();
  }

  protected function configure(): void {
    $this
      ->addOption('years', null, InputOption::VALUE_REQUIRED, 'How many years back to search, by publication date.', '5')
      ->addOption('affiliation', null, InputOption::VALUE_REQUIRED, 'Affiliation text the paper must mention.', 'Beth Israel Deaconess Medical')
      ->addOption('top', null, InputOption::VALUE_REQUIRED, 'The most PubMed terms to add per physician.', '10')
      ->addOption('min-count', null, InputOption::VALUE_REQUIRED, 'The fewest papers a term must appear on to count.', '2')
      ->addOption('max-articles', null, InputOption::VALUE_REQUIRED, 'Skip a physician whose search finds more papers than this (probably a name clash).', '300')
      ->addOption('physician', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this physician id (repeatable).')
      ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'Skip the first N physicians (by id). For resuming a run that stopped.', '0')
      ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Process at most N physicians.')
      ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Where to write the terms file. Default: var/pubmed under the project.')
      ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Search and rank, write the terms file, but change no physician.')
      ->setHelp(<<<'HELP'
        Searches PubMed for each physician's papers, ranks the MAJOR MeSH
        headings across them, and MERGES the most frequent into the physician's
        research interests as a normal, reviewable edit.

        Always start with a dry run on a few people and read the output:

          <info>php bin/console hmfp:pubmed:research-interests --dry-run --limit=20 -v</info>

        Then a real run, 10 years back:

          <info>php bin/console hmfp:pubmed:research-interests --years=10</info>

        Every edit is labelled "PubMed import · run <runid>" and appears in the
        admin review queue as Unreviewed. Rejecting one reverts that physician
        to their previous research interests.

        A full run is slow by design — NCBI allows 3 requests a second, or 10
        with an API key. Set <comment>NCBI_API_KEY</comment> (and ideally
        <comment>NCBI_EMAIL</comment>, a shared team mailbox) in .env.local.
        If a run stops, resume it with <comment>--offset</comment>; re-running
        a physician is harmless, because merge never adds a term twice.
        HELP)
    ;
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);

    // Options, validated up front
    // A typo'd number should stop the run before it spends an hour on PubMed,
    // not halfway through.
    $years       = $this->positiveInt($input->getOption('years'), 'years', 1, 50);
    $top         = $this->positiveInt($input->getOption('top'), 'top', 1, 100);
    $minCount    = $this->positiveInt($input->getOption('min-count'), 'min-count', 1, 1000);
    $maxArticles = $this->positiveInt($input->getOption('max-articles'), 'max-articles', 1, 10000);
    $offset      = $this->positiveInt($input->getOption('offset'), 'offset', 0, PHP_INT_MAX);
    $limit       = $input->getOption('limit') === null ? null : $this->positiveInt($input->getOption('limit'), 'limit', 1, PHP_INT_MAX);
    $affiliation = $this->pubMedQuery->sanitise((string) $input->getOption('affiliation'));
    $dryRun      = (bool) $input->getOption('dry-run');
    $outputDir   = rtrim((string) ($input->getOption('output-dir') ?? $this->projectDir . '/var/pubmed'), '/');

    if ($affiliation === '') {
      $io->error('--affiliation cannot be empty; without it every common name matches thousands of strangers.');
      return Command::INVALID;
    }

    // A short id that is unique enough to tell runs apart in a filename and a
    // review queue. Not a security token, so 8 hex characters is plenty.
    $runId = bin2hex(random_bytes(4));
    $today = new \DateTimeImmutable('today');
    $from  = $today->modify(sprintf('-%d years', $years));
    $label = sprintf('PubMed import · run %s', $runId);

    $termsFile = sprintf('%s/terms.%s.%s.txt', $outputDir, $runId, $today->format('Ymd'));

    $io->title('PubMed research interests');
    $io->definitionList(
      ['Run id'      => $runId . ($dryRun ? '   [DRY RUN]' : '')],
      ['Window'      => sprintf('%s → %s (%d years)', $from->format('Y-m-d'), $today->format('Y-m-d'), $years)],
      ['Affiliation' => $affiliation],
      ['Ranking'     => sprintf('top %d major MeSH terms on ≥ %d paper(s)', $top, $minCount)],
      ['Rate'        => $this->pubMed->hasApiKey() ? '10 req/s (API key set)' : '3 req/s (no NCBI_API_KEY — slow)'],
      ['Terms file'  => $termsFile],
    );

    $ids = $this->physicianIds((array) $input->getOption('physician'), $offset, $limit);

    if ($ids === []) {
      $io->warning('No physicians matched. Nothing to do.');
      return Command::SUCCESS;
    }

    // Built from the WHOLE roster, not just this run's --physician/--limit
    // selection: a clash with someone outside the selection is still a clash.
    $sharedNames = $this->sharedAuthorNames();

    // Tallies, and the run-wide unique term list
    $totals = [
      'processed'   => 0,
      'updated'     => 0,
      'unchanged'   => 0,
      'no_papers'   => 0,
      'no_terms'    => 0,
      'ambiguous'   => 0,
      'shared_name' => 0,
      'bad_name'    => 0,
      'failed'      => 0,
    ];
    $skipped = [];

    // Keyed by lowercase name so "Heart Failure" from two physicians is one
    // line in the file; the value keeps PubMed's own capitalisation.
    $allTerms = [];

    $consecutiveFailures = 0;
    $aborted             = false;

    // Where the batch currently in flight began, as an --offset value. If
    // anything throws, that whole batch is rolled back by the flush failing,
    // so this is exactly where a re-run should resume.
    $batchOffset = $offset;
    $completed   = false;

    $io->progressStart(count($ids));

    // try/finally so the terms file is written even if the run dies halfway:
    // whatever was gathered is still worth having, and the run id ties it to
    // whatever edits did get flushed.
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

          $name = $this->pubMedQuery->authorName($physician->getLegalName());
          if ($name === null) {
            $totals['bad_name']++;
            $skipped[] = [$id, $physician->getLegalName(), 'Name has no separate first and last part'];
            continue;
          }

          // Two physicians on our own roster with the same PubMed author name
          // (e.g. a dermatologist and a vascular neurologist, both "Kumar,
          // Sandeep") get the SAME search results, and nothing in PubMed says
          // whose papers are whose. Guessing would put one person's research,
          // and then Claude's clinical interests built from it, on the other's
          // public profile. So neither gets any; a person decides.
          $others = array_values(array_diff($sharedNames[mb_strtolower($name)] ?? [], [$id]));
          if ($others !== []) {
            $totals['shared_name']++;
            $skipped[] = [$id, $physician->getLegalName(), sprintf(
              'Shares the PubMed name "%s" with physician #%s',
              $name,
              implode(', #', $others),
            )];
            continue;
          }

          // The query, mirroring the web search a person would type, except
          // with [Full Author Name] — "Quintana, Yuri" rather than
          // "Quintana Y" — to cut down same-initial clashes. Full names are
          // indexed for papers from 2002 on, which covers any window here.
          $query = sprintf('"%s"[Full Author Name] AND "%s"[Affiliation]', $name, $affiliation);

          try {
            $search = $this->pubMed->search($query, $from, $today, $maxArticles + 1);

            if ($search['count'] === 0) {
              $totals['no_papers']++;
              $consecutiveFailures = 0;
              continue;
            }

            if ($search['count'] > $maxArticles) {
              // Too many hits for one person in the window almost always means
              // two people share the name. Guessing would put someone else's
              // research on this profile, so this is a human's call.
              $totals['ambiguous']++;
              $skipped[] = [$id, $physician->getLegalName(), sprintf('%d papers — likely a name clash', $search['count'])];
              $consecutiveFailures = 0;
              continue;
            }

            $articles = [];
            foreach ($this->pubMed->fetch($search['ids']) as $xml) {
              $articles += $this->parser->parse($xml);
            }

            $consecutiveFailures = 0;
          }
          catch (\RuntimeException $e) {
            $totals['failed']++;
            $skipped[] = [$id, $physician->getLegalName(), 'PubMed error: ' . $e->getMessage()];

            // Only leave the INNER loop: the flush below must still run, or
            // edits made earlier in this batch would be silently lost.
            if (++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
              $aborted = true;
              break;
            }
            continue;
          }

          $ranked = $this->ranker->rank($articles, $top, $minCount);

          if ($ranked === []) {
            $totals['no_terms']++;
            continue;
          }

          $pubMedNames = array_map(static fn (array $row): string => $row['name'], $ranked);

          foreach ($pubMedNames as $termName) {
            $allTerms[mb_strtolower($termName)] ??= $termName;
          }

          // Merge: their current terms first, in their own order, then any
          // PubMed term they do not already have. Compared case-insensitively
          // and whitespace-collapsed, the same way the taxonomy matches names.
          $current = array_map(
            static fn ($term): string => (string) $term->getName(),
            $this->taxonomy->termsFor($physician, PhysicianVocabulary::ResearchInterest),
          );

          $merged = $this->merge($current, $pubMedNames);
          $added  = array_slice($merged, count($current));

          if ($io->isVerbose()) {
            $io->writeln('');
            $io->writeln(sprintf(
              '  <info>%s</info> — %d paper(s); +%d: %s',
              $physician->getLegalName(),
              count($articles),
              count($added),
              implode('; ', array_map(static fn (array $r): string => sprintf('%s (%d)', $r['name'], $r['count']), $ranked)),
            ));
          }

          if ($added === []) {
            // Already has every term PubMed suggested — the expected result
            // of re-running. Writing an identical edit would only add noise to
            // the review queue.
            $totals['unchanged']++;

            // No edit, but still record MeSH codes: this is how a re-run
            // backfills terms created before codes were stored.
            if (!$dryRun) {
              $this->tagMeshCodes($physician, $ranked);
            }
            continue;
          }

          $totals['updated']++;

          if ($dryRun) {
            continue;
          }

          // The audited write. editedBy is null (no person did this) and the
          // label carries the run id instead — the PhysicianEdit constructor
          // refuses an anonymous edit, so the label is not optional.
          $this->editManager->proposeTerms($physician, EditableField::ResearchInterests, $merged, null, $label);
          $this->tagMeshCodes($physician, $ranked);

          // A second, PubMed-specific audit entry. physician_edit.published
          // (written by proposeTerms) records WHAT changed; this records WHY —
          // the exact query, window and papers — so a reviewer can re-run the
          // search and see the evidence for themselves.
          $this->auditLogManager->log('pubmed.research_interests.harvested', $physician, [
            'runId'        => $runId,
            'query'        => $query,
            'from'         => $from->format('Y-m-d'),
            'to'           => $today->format('Y-m-d'),
            'articleCount' => count($articles),
            'pmids'        => array_keys($articles),
            'ranked'       => $ranked,
            'added'        => $added,
          ], flush: false);
        }

        if (!$dryRun) {
          $this->entityManager->flush();
        }

        // Clear every batch for memory, and drop the taxonomy cache alongside
        // because it holds Vocabulary entities clear() has just detached. See
        // PhysicianTaxonomyManager::forget().
        $this->entityManager->clear();
        $this->taxonomy->forget();

        if ($aborted) {
          break;
        }
      }

      $completed = true;
    }
    finally {
      if ($completed) {
        $io->progressFinish();
      }
      else {
        // NOT progressFinish(): that forces the bar to 100%, which on a crash
        // claims the whole run finished when it may have died a tenth of the
        // way in. Leave the bar where it stopped and say how to pick up.
        $io->newLine(2);
        $io->error(sprintf(
          'Run %s stopped part-way. Batches before this one are saved; the failing batch was rolled back. Resume with --offset=%d (and the same --years).',
          $runId,
          $batchOffset,
        ));
      }

      // Written either way. On a crash it may include terms from the batch
      // that rolled back, so treat a partial run's file as a draft.
      $written = $this->writeTermsFile($termsFile, $allTerms);
    }

    // Summary
    $io->table(['Outcome', 'Physicians'], [
      ['Processed',                       number_format($totals['processed'])],
      [$dryRun ? 'Would update' : 'Updated', number_format($totals['updated'])],
      ['Already had every term',          number_format($totals['unchanged'])],
      ['No papers in window',             number_format($totals['no_papers'])],
      ['Papers, but no term met the bar', number_format($totals['no_terms'])],
      ['Skipped: likely name clash',      number_format($totals['ambiguous'])],
      ['Skipped: name shared on roster',  number_format($totals['shared_name'])],
      ['Skipped: unusable name',          number_format($totals['bad_name'])],
      ['Failed: PubMed error',            number_format($totals['failed'])],
    ]);

    if ($skipped !== []) {
      $io->section('Skipped / failed — for a human to check');
      $io->table(['Id', 'Name', 'Reason'], $skipped);
    }

    if ($written) {
      $io->text(sprintf('Wrote %s unique term(s) to %s', number_format(count($allTerms)), $termsFile));
    }
    else {
      $io->warning(sprintf('Could not write the terms file to %s.', $termsFile));
    }

    if (!$dryRun) {
      // One run-level entry, so "what did run a1b2c3d4 do?" has a single
      // answer without adding up hundreds of per-physician rows.
      $this->auditLogManager->log('pubmed.research_interests.run', null, [
        'runId'     => $runId,
        'years'     => $years,
        'top'       => $top,
        'minCount'  => $minCount,
        'totals'    => $totals,
        'termsFile' => $written ? $termsFile : null,
        'aborted'   => $aborted,
      ]);
    }

    if ($aborted) {
      $io->error(sprintf(
        'Stopped after %d PubMed failures in a row. Resume with --offset=%d once PubMed is reachable.',
        self::MAX_CONSECUTIVE_FAILURES,
        $offset + $totals['processed'] - self::MAX_CONSECUTIVE_FAILURES,
      ));
      return Command::FAILURE;
    }

    $io->success($dryRun
      ? sprintf('Dry run %s complete — nothing written to physicians.', $runId)
      : sprintf('Run %s complete. %s edit(s) are waiting in the review queue.', $runId, number_format($totals['updated'])));

    return Command::SUCCESS;
  }

  /**
   * The physician ids to process, in id order so --offset is stable.
   *
   * @param list<string> $only Explicit ids from --physician.
   *
   * @return list<int>
   */
  private function physicianIds(array $only, int $offset, ?int $limit): array {
    $ids = array_map(
      static fn (array $row): int => (int) $row['id'],
      $this->entityManager->getConnection()
        ->executeQuery('SELECT id FROM physicians ORDER BY id')
        ->fetchAllAssociative(),
    );

    if ($only !== []) {
      $wanted = array_flip(array_map('intval', $only));
      $ids    = array_values(array_filter($ids, static fn (int $id): bool => isset($wanted[$id])));
    }

    return array_slice($ids, $offset, $limit);
  }

  /**
   * PubMed author names that more than one physician on the roster maps to.
   *
   * One query for every physician's id and legal name, run once per command.
   * Names go through the same PubMedQuery::authorName() the search uses, so
   * "a clash" means exactly "these two would get identical search results".
   *
   * Known gap: a physician whose namesake is NOT on our roster (a researcher
   * at another hospital, or one who left) cannot be detected this way. The
   * affiliation filter and --max-articles are the guards there.
   *
   * @return array<string, list<int>> lowercase author name → physician ids,
   *   only for names held by two or more.
   */
  private function sharedAuthorNames(): array {
    $byName = [];

    $rows = $this->entityManager->getConnection()
      ->executeQuery('SELECT id, legal_name FROM physicians')
      ->fetchAllAssociative();

    foreach ($rows as $row) {
      $author = $this->pubMedQuery->authorName((string) $row['legal_name']);

      if ($author !== null) {
        $byName[mb_strtolower($author)][] = (int) $row['id'];
      }
    }

    return array_filter($byName, static fn (array $ids): bool => count($ids) > 1);
  }

  /**
   * Stores each ranked heading's MeSH descriptor UI (e.g. D012559) on the
   * matching research-interest Term, where the Term has no code yet.
   *
   * Why: the profile's "PubMed" link searches a term as [MeSH Terms] only
   * when it KNOWS the term is a MeSH heading, and the code is how it knows
   * (PubMedQuery::isMeshCode()). Terms are created by the edit manager from
   * names alone, so this is the one place that has the UI to hand.
   *
   * Runs for "unchanged" physicians too, so re-running the command backfills
   * codes on terms created before this existed. Never overwrites a code that
   * is already set. Does not flush; the batch flush writes it.
   *
   * @param list<array{ui: string, name: string, count: int}> $ranked
   */
  private function tagMeshCodes(Entity\Physician $physician, array $ranked): void {
    $uiByName = [];
    foreach ($ranked as $row) {
      if ($row['ui'] !== '') {
        $uiByName[mb_strtolower(trim($row['name']))] = $row['ui'];
      }
    }

    // termsFor() reads the physician's in-memory collection, which already
    // includes terms proposeTerms() has just attached; no query needed.
    foreach ($this->taxonomy->termsFor($physician, PhysicianVocabulary::ResearchInterest) as $term) {
      $ui = $uiByName[mb_strtolower(trim((string) $term->getName()))] ?? null;

      if ($ui !== null && $term->getCode() === null) {
        $term->setCode($ui);
      }
    }
  }

  /**
   * Appends new names to existing ones, skipping case/whitespace duplicates.
   *
   * @param list<string> $current The physician's terms, kept first and as-is.
   * @param list<string> $incoming PubMed's ranked names.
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
   *
   * @return bool Whether the file was written.
   */
  private function writeTermsFile(string $path, array $terms): bool {
    $dir = \dirname($path);

    // 0750: readable by the deploy user and its group, not the world. The
    // list is not sensitive on its own, but there is no reason for it to be
    // public either.
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
      return false;
    }

    $lines = array_values($terms);
    natcasesort($lines);

    return file_put_contents($path, implode("\n", $lines) . ($lines === [] ? '' : "\n"), \LOCK_EX) !== false;
  }

  /**
   * Parses an integer option within bounds, or fails the run with a clear
   * message.
   */
  private function positiveInt(mixed $value, string $name, int $min, int $max): int {
    $int = filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

    if ($int === false) {
      throw new \InvalidArgumentException(sprintf('--%s must be a whole number from %d to %s.', $name, $min, number_format($max)));
    }

    return $int;
  }
}
