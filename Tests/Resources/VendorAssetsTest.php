<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Resources/public only contains the assets of Resources/vendor-assets.json (unchanged, see
 * bin/update-vendor-assets.php) and the bundle's own files, and the templates only reference existing assets.
 */
class VendorAssetsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../';
    private const string PUBLIC_DIR = self::ROOT.'Resources/public/';
    private const string ASSET_PREFIX = 'bundles/dukecitycommandscheduler/';

    /**
     * @return array{vendor: array<string, array{package: string, version: string, license: string, source: string, sha256: string}>, own: list<string>}
     */
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(self::ROOT.'Resources/vendor-assets.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string> paths relative to Resources/public
     */
    private static function publicFiles(): array
    {
        $files = [];
        foreach (new Finder()->files()->in(self::PUBLIC_DIR) as $file) {
            $files[] = str_replace('\\', '/', $file->getRelativePathname());
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<string> asset paths (relative to Resources/public) referenced by the templates
     */
    private static function templateAssets(): array
    {
        $assets = [];
        foreach (new Finder()->files()->in(self::ROOT.'Resources/views')->name('*.twig') as $template) {
            preg_match_all("~asset\\(\\s*'".preg_quote(self::ASSET_PREFIX, '~')."([^']+)'~", $template->getContents(), $matches);
            array_push($assets, ...$matches[1]);
        }

        return array_values(array_unique($assets));
    }

    public function testVendorAssetsAreUnchanged(): void
    {
        foreach (self::manifest()['vendor'] as $path => $asset) {
            $this->assertFileExists(self::PUBLIC_DIR.$path);
            $this->assertSame(
                $asset['sha256'],
                hash_file('sha256', self::PUBLIC_DIR.$path),
                sprintf('%s was changed: update it with bin/update-vendor-assets.php', $path)
            );
            $this->assertStringStartsWith('https://', $asset['source']);
            $this->assertStringContainsString('{version}', $asset['source']);
            $this->assertNotSame('', $asset['license']);
        }
    }

    public function testEveryPublicFileIsListed(): void
    {
        $manifest = self::manifest();
        $listed = array_merge(array_keys($manifest['vendor']), $manifest['own']);
        sort($listed);

        $this->assertSame($listed, self::publicFiles(), 'Resources/public and Resources/vendor-assets.json differ');
    }

    /**
     * Source maps are not shipped: a sourceMappingURL would only produce 404s in the browser.
     */
    public function testNoSourceMapReferences(): void
    {
        foreach (self::publicFiles() as $path) {
            if (preg_match('/\.(css|js)$/', $path)) {
                $this->assertStringNotContainsString('sourceMappingURL', (string) file_get_contents(self::PUBLIC_DIR.$path), $path);
            }
        }
    }

    public function testTemplatesOnlyReferenceExistingAssets(): void
    {
        $assets = self::templateAssets();

        $this->assertNotEmpty($assets);
        foreach ($assets as $asset) {
            $this->assertFileExists(self::PUBLIC_DIR.$asset);
        }
    }

    /**
     * Unused files are removed, not shipped (the fonts are referenced by bootstrap-icons.css).
     */
    public function testEveryPublicFileIsUsed(): void
    {
        $used = self::templateAssets();

        foreach (self::publicFiles() as $path) {
            if (!str_ends_with($path, '.css')) {
                continue;
            }
            preg_match_all('~url\(\s*["\']?\./([^"\'?)]+)~', (string) file_get_contents(self::PUBLIC_DIR.$path), $matches);
            foreach ($matches[1] as $url) {
                $used[] = dirname($path).'/'.$url;
            }
        }

        foreach (self::publicFiles() as $path) {
            $this->assertContains($path, $used, sprintf('%s is not used by a template or stylesheet', $path));
        }
    }

    public function testNoJquery(): void
    {
        foreach (new Finder()->files()->in(self::ROOT.'Resources/views')->name('*.twig') as $template) {
            $this->assertDoesNotMatchRegularExpression('/jquery|select2|\$\(/i', $template->getContents(), $template->getRelativePathname());
        }
    }
}
