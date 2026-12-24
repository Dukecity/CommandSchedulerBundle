<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * bin/update-vendor-assets.php, run in a temporary copy with local files as "downloads".
 */
class UpdateVendorAssetsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/vendor_assets_'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->copy(__DIR__.'/../../bin/update-vendor-assets.php', $this->root.'/bin/update-vendor-assets.php');
        $files->dumpFile($this->root.'/source/1.0/a.js', 'a1');
        $files->dumpFile($this->root.'/source/1.0/b.js', 'b1');
        $files->dumpFile($this->root.'/Resources/public/js/a.js', 'old a');
        $files->dumpFile($this->root.'/Resources/public/js/b.js', 'old b');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testMatchingFilesAreWritten(): void
    {
        $this->writeManifest(hash('sha256', 'a1'), hash('sha256', 'b1'));

        $this->assertSame(0, $this->runScript()->getExitCode());
        $this->assertSame('a1', $this->publicFile('a.js'));
        $this->assertSame('b1', $this->publicFile('b.js'));
        $this->assertSame(0, $this->runScript('--check')->getExitCode());
    }

    public function testMissingHashIsRecorded(): void
    {
        $this->writeManifest(null, hash('sha256', 'b1'));

        $this->assertSame(1, $this->runScript('--check')->getExitCode());
        $this->assertSame(0, $this->runScript()->getExitCode());
        $this->assertStringContainsString(hash('sha256', 'a1'), (string) file_get_contents($this->root.'/Resources/vendor-assets.json'));
        $this->assertSame(0, $this->runScript('--check')->getExitCode());
    }

    public function testChangedContentIsRefusedAndNothingIsWritten(): void
    {
        $this->writeManifest(null, hash('sha256', 'expected'));
        $manifest = file_get_contents($this->root.'/Resources/vendor-assets.json');

        $process = $this->runScript();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('js/b.js: the content of', $process->getErrorOutput());
        $this->assertSame('old a', $this->publicFile('a.js'));
        $this->assertSame('old b', $this->publicFile('b.js'));
        $this->assertSame($manifest, file_get_contents($this->root.'/Resources/vendor-assets.json'));
    }

    private function writeManifest(?string $hashA, ?string $hashB): void
    {
        $vendor = [];
        foreach (['a.js' => $hashA, 'b.js' => $hashB] as $name => $hash) {
            $vendor['js/'.$name] = array_filter([
                'version' => '1.0',
                'source' => 'file://'.$this->root.'/source/{version}/'.$name,
                'sha256' => $hash,
            ]);
        }

        new Filesystem()->dumpFile($this->root.'/Resources/vendor-assets.json', json_encode(['vendor' => $vendor, 'own' => []], JSON_THROW_ON_ERROR));
    }

    private function runScript(string ...$arguments): Process
    {
        $process = new Process([PHP_BINARY, $this->root.'/bin/update-vendor-assets.php', ...array_values($arguments)]);
        $process->run();

        return $process;
    }

    private function publicFile(string $name): string
    {
        return (string) file_get_contents($this->root.'/Resources/public/js/'.$name);
    }
}
