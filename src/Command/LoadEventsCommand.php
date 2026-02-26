<?php

declare(strict_types=1);

namespace App\Command;

use App\Contract\EventLoaderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:load-events',
    description: 'Start the event loading loop',
)]
final class LoadEventsCommand extends Command implements SignalableCommandInterface
{
    public function __construct(
        private readonly EventLoaderInterface $loader,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Starting event loader...');

        $this->loader->run();

        return Command::SUCCESS;
    }

    public function getSubscribedSignals(): array
    {
        return [\SIGINT, \SIGTERM];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->loader->stop();

        return false;
    }
}
