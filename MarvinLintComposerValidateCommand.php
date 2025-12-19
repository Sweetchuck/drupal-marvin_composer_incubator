<?php

declare(strict_types=1);

namespace Drush\Commands\marvin_composer_incubator;

use Drupal\marvin\Lint\CommandEvent as LintCommandEvent;
use Drupal\marvin\CommandEvent as BaseCommandEvent;
use Drupal\marvin\MarvinTaskDefinitionCommandTrait;
use Drupal\marvin\Utils;
use Drupal\marvin_composer\ComposerCommandTrait;
use Drupal\marvin_git\GitHook\CommandEvent as GitHookActionEvent;
use Drupal\marvin_incubator\ContainerInitializer;
use Drupal\marvin_incubator\Package\Handler as PackageHandler;
use Drush\Boot\DrupalBootLevels;
use Drush\Attributes\Bootstrap as CliBootstrap;
use Drush\Commands\AutowireTrait;
use Drush\Config\DrushConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Robo\Collection\CallableTask;
use Robo\Collection\CollectionBuilder;
use Robo\Collection\Tasks as ForEachTaskLoader;
use Robo\Contract\BuilderAwareInterface;
use Robo\State\Data as RoboState;
use Robo\TaskAccessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
  name: self::NAME,
  description: 'Runs "composer validate" in the directory of the given packages.',
)]
#[CliBootstrap(level: DrupalBootLevels::NONE)]
class MarvinLintComposerValidateCommand extends Command implements BuilderAwareInterface {

  use AutowireTrait {
    create as protected autowireCreate;
  }
  use TaskAccessor;
  use ForEachTaskLoader;
  use ComposerCommandTrait;
  use MarvinTaskDefinitionCommandTrait;

  public const string NAME = 'marvin:lint:composer-validate';

  protected ?array $packages = NULL;

  protected function getPackages(): array {
    if (!$this->packages) {
      $this->packages = $this->packageHandler->collect(
        '.',
        $this->utils->getComposerJsonFileName(),
      );
    }

    return $this->packages;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    ContainerInitializer::initialize($container);

    return self::autowireCreate($container);
  }

  public function __construct(
    #[Autowire('config')]
    protected DrushConfig $drushConfig,
    #[Autowire('eventDispatcher')]
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(Utils::class)]
    protected Utils $utils,
    #[Autowire(PackageHandler::class)]
    protected PackageHandler $packageHandler,
    #[Autowire(LoggerInterface::class)]
    protected LoggerInterface $logger,
  ) {
    parent::__construct();
    $this->eventDispatcher->addListener(
      LintCommandEvent::EVENT_RUN_TASKS_COLLECT,
      $this->onEventMarvinLintTasksCollect(...),
    );

    $this->eventDispatcher->addListener(
      GitHookActionEvent::EVENT_PRE_COMMIT_TASKS_COLLECT,
      $this->onEventMarvinGitHookPreCommitTasksCollect(...),
    );
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  protected function configure(): void {
    parent::configure();
    $this
      ->addArgument(
        'packageNames',
        InputArgument::IS_ARRAY,
        'Package names. Run "drush marvin:mde:list" to see the list of available packages.',
      )
      ->addUsage('First ::addUsage() goes into /dev/null')
      ->addUsage('my_module_01 drupal/my_module_02');
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function execute(InputInterface $input, OutputInterface $output): int {
    try {
      $this->validate($input, $output);
    }
    catch (\Throwable $exception) {
      $this->logger->error($exception->getMessage());

      return self::FAILURE;
    }

    $event = new LintCommandEvent(
      $input,
      $output,
      NULL,
      $this->collectionBuilder(),
      [],
    );
    $event->taskDefinitions += $this->getTaskDefsInitStateData($event);
    $event->taskDefinitions += $this->getTaskDefsRunComposerValidate($event);

    return $this->mtdRun(
      self::NAME,
      $event->collectionBuilder,
      $event->taskDefinitions,
    );
  }

  protected function validate(InputInterface $input, OutputInterface $output): void {
    $packageNames = $this
      ->packageHandler
      ->normalizePackageNames($input->getArgument('packageNames'));

    $packages = $this->getPackages();
    $unknownPackageNames = array_diff(
      $packageNames,
      array_keys($packages),
    );

    if ($unknownPackageNames) {
      throw new \InvalidArgumentException(sprintf(
        'Unknown packages: %s',
        implode(', ', $unknownPackageNames),
      ));
    }
  }

  public function onEventMarvinLintTasksCollect(LintCommandEvent $event): void {
    $event->taskDefinitions += $this->getTaskDefsRunComposerValidate($event);
  }

  public function onEventMarvinGitHookPreCommitTasksCollect(GitHookActionEvent $event): void {
    $event->taskDefinitions += $this->getTaskDefsRunComposerValidate($event);
  }

  protected function getTaskDefsInitStateData(BaseCommandEvent $event): array {
    $task = new CallableTask(
      function (RoboState $state) use ($event): int {
        $state['input'] = $event->input;
        $state['output'] = $event->output;

        $packages = $this->getPackages();
        $packageNames = $event->input->getArgument('packageNames');
        $packageNames = $this->packageHandler->normalizePackageNames($packageNames);
        $state['packages'] = $packageNames
          ? array_intersect_key($packages, array_flip($packageNames))
          : $packages;

        return 0;
      },
      $event->collectionBuilder,
    );

    return [
      'Init-StateData.marvin_composer_incubator' => [
        'weight' => -998,
        'description' => 'Initializes incubator related state variables.',
        'task' => $task,
      ],
    ];
  }

  protected function getTaskDefsRunComposerValidate(BaseCommandEvent $event): array {
    $taskForEach = $this->taskForEach();
    $taskForEach
      ->iterationMessage('Runs "composer validate" in {key}')
      ->deferTaskConfiguration('setIterable', 'packages')
      ->withBuilder(function (
        CollectionBuilder $builder,
        string $packageName,
        array $package,
      ): void {
        $builder->addTask($this->getTaskComposerValidate($package['path']));
      });

    return [
      'Execute-ComposerValidate.marvin_composer_incubator' => [
        'weight' => 10,
        'description' => 'Runs "composer validate".',
        'task' => $taskForEach,
      ],
    ];
  }

}
