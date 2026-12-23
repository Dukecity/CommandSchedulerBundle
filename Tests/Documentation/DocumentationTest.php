<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Documentation;

use Dukecity\CommandSchedulerBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Finder\Finder;

/**
 * Keeps README.md, UPGRADE.md and CHANGELOG.md in step with the code: links between them resolve, every migration and
 * every option is documented.
 */
class DocumentationTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    private static function read(string $file): string
    {
        $content = file_get_contents(self::ROOT.'/'.$file);
        self::assertIsString($content, $file);

        return $content;
    }

    /**
     * The anchors GitHub generates for the headings: lower case, without punctuation, spaces become "-", repeated
     * headings get "-1", "-2", ...
     *
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        // headings in code blocks (e.g. "# or: ...") are no headings
        $markdown = (string) preg_replace('/^```.*?^```/ms', '', self::read($file));
        preg_match_all('/^#{1,6} (.+)$/m', $markdown, $matches);

        $anchors = [];
        foreach ($matches[1] as $heading) {
            $anchor = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower(trim($heading))));
            $unique = $anchor;
            for ($i = 1; in_array($unique, $anchors, true); ++$i) {
                $unique = $anchor.'-'.$i;
            }
            $anchors[] = $unique;
        }

        return $anchors;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDocuments(): iterable
    {
        foreach (['README.md', 'UPGRADE.md', 'CHANGELOG.md'] as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('provideDocuments')]
    public function testLinksToHeadingsResolve(string $file): void
    {
        preg_match_all('/\]\(((?:README|UPGRADE|CHANGELOG)\.md)?#([^)]+)\)/', self::read($file), $links, PREG_SET_ORDER);

        foreach ($links as [$link, $target, $anchor]) {
            $this->assertContains($anchor, self::anchors('' !== $target ? $target : $file), sprintf('%s: %s', $file, $link));
        }
        $this->addToAssertionCount(1);
    }

    #[DataProvider('provideDocuments')]
    public function testLinkedFilesExist(string $file): void
    {
        preg_match_all('/\]\((?!https?:|#|mailto:)([^)#]+)/', self::read($file), $links);

        foreach ($links[1] as $path) {
            $this->assertFileExists(self::ROOT.'/'.$path, $file);
        }
        $this->addToAssertionCount(1);
    }

    public function testEveryMigrationIsInTheUpgradeGuide(): void
    {
        $upgrade = self::read('UPGRADE.md');
        $migrations = new Finder()->files()->in(self::ROOT.'/Migrations')->name('Version*.php');

        $this->assertNotEmpty(iterator_to_array($migrations));
        foreach ($migrations as $migration) {
            $class = 'Migrations\\'.basename($migration->getPath()).'\\'.$migration->getBasename('.php');
            $this->assertStringContainsString($class, $upgrade);
        }
    }

    public function testEveryOptionIsInTheReadme(): void
    {
        $readme = self::read('README.md');
        $tree = new Configuration()->getConfigTreeBuilder()->buildTree();
        $this->assertInstanceOf(ArrayNode::class, $tree);

        foreach (array_keys($tree->getChildren()) as $option) {
            $this->assertMatchesRegularExpression('/\b'.preg_quote($option, '/').'\b/', $readme, sprintf('The option "%s" is not documented in the README.', $option));
        }
    }
}
