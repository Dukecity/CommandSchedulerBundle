<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Service\TailOutput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

class TailOutputTest extends TestCase
{
    public function testOutputIsPassedOnAndKept(): void
    {
        $inner = new BufferedOutput();
        $output = new TailOutput($inner, 100);

        $output->write('Hello ');
        $output->writeln('<info>world</info>');
        $output->writeln('<foo>not a style</foo>', OutputInterface::OUTPUT_RAW);

        $this->assertSame("Hello world\n<foo>not a style</foo>\n", $inner->fetch());
        $this->assertSame("Hello world\n<foo>not a style</foo>", $output->getTail());
        $this->assertFalse($output->isDecorated());
    }

    public function testNothingWritten(): void
    {
        $output = new TailOutput(new NullOutput(), 100);
        $this->assertNull($output->getTail());

        $output->writeln("  \n");
        $this->assertNull($output->getTail());
    }

    public function testOnlyTheEndIsKept(): void
    {
        $output = new TailOutput(new NullOutput(), 5);
        $output->write('abcdefghij');

        $this->assertSame('…ghij', $output->getTail());
    }

    /**
     * Commands writing a lot: only the last bytes stay in memory, cut UTF-8 characters are dropped.
     */
    public function testLargeOutputIsCutInMemory(): void
    {
        $output = new TailOutput(new NullOutput(), 10);
        for ($i = 0; $i < 1000; ++$i) {
            $output->writeln(str_repeat('ä', 20).$i);
        }

        $this->assertSame('…ääääää999', $output->getTail());

        $output = new TailOutput(new NullOutput(), 3000);
        $output->write(str_repeat('x', 30000));
        $output->write('end');
        $this->assertSame(3000, mb_strlen((string) $output->getTail()));
        $this->assertStringStartsWith('…x', (string) $output->getTail());
    }

    public function testControlSequencesAndLineEndings(): void
    {
        $output = new TailOutput(new NullOutput(), 100);
        $output->write("\e[32mgreen\e[0m\r\nprogress 10%\rprogress 100%\e[2K\n", false, OutputInterface::OUTPUT_RAW);

        $this->assertSame("green\nprogress 10%\nprogress 100%", $output->getTail());
    }

    public function testVerbosity(): void
    {
        $inner = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $output = new TailOutput($inner, 100);

        $output->writeln('normal');
        $output->writeln('verbose', OutputInterface::VERBOSITY_VERBOSE);

        $this->assertSame('normal', $output->getTail());
        $this->assertSame("normal\n", $inner->fetch(), 'the verbosity of the tail output decides');
    }

    public function testLengthMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TailOutput(new NullOutput(), 0);
    }
}
