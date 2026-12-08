<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\CommandRunner;
use PHPUnit\Framework\TestCase;

class CommandRunnerTest extends TestCase
{
    public function testFindsInstalledExecutablesOnly(): void
    {
        $this->assertNotNull(CommandRunner::find('sh'));
        $this->assertNull(CommandRunner::find('no-such-converter-' . uniqid()));
    }

    public function testReturnsOutputWithoutAShell(): void
    {
        $echo = (string) CommandRunner::find('echo');

        // The argument is passed as is: no shell expands the variable or runs the second command
        $this->assertSame("\$HOME; rm -rf x\n", CommandRunner::run([$echo, '$HOME; rm -rf x']));
    }

    public function testFailureAndTimeoutReturnNull(): void
    {
        $this->assertNull(CommandRunner::run([(string) CommandRunner::find('false')]));
        $this->assertNull(CommandRunner::run([(string) CommandRunner::find('sleep'), '5'], 1));
    }
}
