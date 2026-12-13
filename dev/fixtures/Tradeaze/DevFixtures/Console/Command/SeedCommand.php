<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Tradeaze\DevFixtures\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Validation\ValidationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tradeaze\DevFixtures\Model\SeedRunner;

/**
 * Seeds the dev store with the fixture data the Tradeaze carrier needs.
 *
 * Idempotent: re-running plans no writes when the store already matches.
 * Pass --verify to assert the state without writing anything, which is what
 * CI uses to distinguish "the fixtures are wrong" from "the carrier is wrong".
 *
 * The work lives in SeedRunner, injected as a Proxy (see etc/di.xml).
 */
class SeedCommand extends Command
{
    private const OPTION_VERIFY = 'verify';

    /**
     * Build the command
     *
     * @param SeedRunner $runner
     * @param string|null $name
     */
    public function __construct(
        private readonly SeedRunner $runner,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * Declare the command name, description and options.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('tradeaze:dev:seed')
            ->setDescription('Seed the dev store with Tradeaze-enabled fixture products and a GB pickup source')
            ->addOption(
                self::OPTION_VERIFY,
                null,
                InputOption::VALUE_NONE,
                'Verify the fixture state without writing anything; exits non-zero if anything is missing'
            );
        parent::configure();
    }

    /**
     * Apply the fixture plan (unless --verify) and report the resulting state.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->runner->prepareAreaAndScope();
        $output->writeln('API target: ' . $this->runner->describeApiTarget());

        try {
            if (!$input->getOption(self::OPTION_VERIFY)) {
                $this->runner->applyPlan(static function (string $line) use ($output): void {
                    $output->writeln($line);
                });
            }

            $problems = $this->runner->verify();
        } catch (ValidationException $e) {
            $output->writeln("<error>Validation failed: {$e->getMessage()}</error>");
            foreach ($e->getErrors() as $error) {
                $output->writeln("  - {$error}");
            }
            return Command::FAILURE;
        } catch (LocalizedException $e) {
            $output->writeln("<error>{$e->getMessage()}</error>");
            return Command::FAILURE;
        }

        if ($problems !== []) {
            $output->writeln('<error>Fixture state is NOT correct:</error>');
            foreach ($problems as $problem) {
                $output->writeln("  - {$problem}");
            }
            return Command::FAILURE;
        }

        $output->writeln('<info>Tradeaze dev fixtures verified: source, products and stock are all in place.</info>');

        return Command::SUCCESS;
    }
}
