<?php

declare(strict_types=1);

namespace Drush\Commands\marvin_composer_incubator;

use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Drupal\marvin_incubator\Attributes\ValidatePackageNames;
use Drupal\marvin_incubator\CommandsBaseTrait;
use Drush\Attributes as CLI;
use Drush\Boot\DrupalBootLevels;
use Drush\Commands\marvin_composer\ComposerCommandsBase;
use Robo\Collection\CollectionBuilder;
use Symfony\Component\Console\Input\InputInterface;

class ComposerValidateCommands extends ComposerCommandsBase {

  use CommandsBaseTrait;

  /**
   * @phpstan-return array<string, marvin-task-definition>
   */
  #[CLI\Hook(
    type: HookManager::ON_EVENT,
    target: 'marvin:git-hook:pre-commit',
  )]
  public function onEventMarvinGitHookPreCommit(InputInterface $input): array {
    $package = $this->normalizeManagedDrupalExtensionName($input->getArgument('packagePath'));

    return [
      'marvin:lint:composer-validate' => [
        'task' => $this->composerValidate([$package['name']]),
      ],
    ];
  }

  /**
   * @param string[] $packageNames
   */
  #[CLI\Command(name: 'marvin:lint:composer-validate')]
  #[CLI\Help(
    description: 'Runs `composer validate`.',
  )]
  #[CLI\Bootstrap(level: DrupalBootLevels::NONE)]
  #[CLI\Argument(
    name: 'packageNames',
    description: 'Package names.',
  )]
  #[ValidatePackageNames(
    locators: [
      [
        'type' => 'argument',
        'name' => 'packageNames',
      ],
    ],
  )]
  public function composerValidate(array $packageNames): CollectionBuilder {
    $cb = $this->collectionBuilder();

    $managedDrupalExtensions = $this->getManagedDrupalExtensions();
    foreach ($packageNames as $packageName) {
      $package = $managedDrupalExtensions[$packageName];
      $cb->addTask($this->getTaskComposerValidate($package['path']));
    }

    return $cb;
  }

}
