<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Translation\Loader\XliffFileLoader;

/**
 * The translation files: every language has every message of the English file, keeps its placeholders, and every
 * message is used (no dead keys, no key used in a template without a translation).
 */
class TranslationFilesTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../';
    private const string DIR = self::ROOT.'Resources/translations/';
    private const array DOMAINS = ['DukecityCommandScheduler', 'validators'];
    private const array LANGUAGES = ['de', 'es', 'fr', 'nl', 'pt-br'];

    /**
     * @return array<string, string>
     */
    private static function messages(string $domain, string $language): array
    {
        $messages = new XliffFileLoader()->load(self::DIR.$domain.'.'.$language.'.xlf', $language, $domain)->all($domain);

        $result = [];
        foreach ($messages as $key => $message) {
            $result[(string) $key] = is_string($message) ? $message : '';
        }

        return $result;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTranslations(): iterable
    {
        foreach (self::DOMAINS as $domain) {
            foreach (self::LANGUAGES as $language) {
                yield $domain.'.'.$language => [$domain, $language];
            }
        }
    }

    #[DataProvider('provideTranslations')]
    public function testEveryMessageIsTranslated(string $domain, string $language): void
    {
        $english = self::messages($domain, 'en');
        $translated = self::messages($domain, $language);

        $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($translated))), 'missing');
        $this->assertSame([], array_values(array_diff(array_keys($translated), array_keys($english))), 'not in the English file');
        $this->assertSame([], array_keys(array_filter($translated, static fn (string $message): bool => '' === trim($message))), 'empty');
    }

    #[DataProvider('provideTranslations')]
    public function testPlaceholdersAreKept(string $domain, string $language): void
    {
        $translated = self::messages($domain, $language);

        foreach (self::messages($domain, 'en') as $key => $message) {
            $this->assertSame(self::placeholders($message), self::placeholders($translated[$key] ?? ''), $key);
        }
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $message): array
    {
        preg_match_all('/%\w+%|\{\{ ?\w+ ?\}\}/', $message, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }

    /**
     * The keys of the GUI: in templates, forms and controllers. A key without a translation would be shown as such, a
     * message without a key is dead.
     */
    public function testEveryKeyIsUsedAndEveryUsedKeyExists(): void
    {
        $sources = '';
        foreach (new Finder()->files()->in([self::ROOT.'Resources/views', self::ROOT.'Form', self::ROOT.'Controller'])->name(['*.twig', '*.php']) as $file) {
            $sources .= $file->getContents();
        }

        preg_match_all('/[\'"]((?:action|confirm|detail|flash|history|label|list)\.[\w.]+)[\'"]/', $sources, $matches);
        $used = array_unique([...$matches[1], 'name', 'dateFormat']);
        $english = array_keys(self::messages('DukecityCommandScheduler', 'en'));

        sort($used);
        sort($english);
        $this->assertSame([], array_values(array_diff($used, $english)), 'used without a translation');
        $this->assertSame([], array_values(array_diff($english, $used)), 'translated but not used');
    }

    /**
     * Symfony translates a violation with its message as key: the sources of "validators" are the messages of the
     * constraints of the bundle.
     */
    public function testValidatorMessagesAreTheConstraintMessages(): void
    {
        $messages = [];
        foreach (new Finder()->files()->in(self::ROOT.'Validator/Constraints')->name('*.php') as $file) {
            if (preg_match('/public string \$message = \'(.+)\';/', $file->getContents(), $match)) {
                $messages[] = $match[1];
            }
        }
        $sources = array_keys(self::messages('validators', 'en'));

        sort($messages);
        sort($sources);
        $this->assertNotEmpty($messages);
        $this->assertSame($messages, $sources);
    }
}
