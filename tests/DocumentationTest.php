<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The documents name classes of four packages. A name that does not exist fails nowhere:
 * a binding of it is a binding nobody asks for.
 */
#[Test]
#[CoversNothing]
final class DocumentationTest
{
    private const array DOCUMENTS = [
        'README.md',
        'README.ru.md',
        'llms.txt',
        'resources/skills/rasuvaeff-yii3-ab-testing-db/SKILL.md',
    ];

    /** Classes of the application that reads the document: they are not installed here. */
    private const array NAMESPACES_OF_THE_APPLICATION = ['App\\'];

    /** Named as namespaces: of the migrations for `sourceNamespaces`, of the commands. */
    private const array NAMESPACES = [
        'Rasuvaeff\Yii3AbTestingDb\Migration',
        'Rasuvaeff\Yii3AbTestingDb\Console',
    ];

    /**
     * What a `use` of a PHP example imports is a class, an interface or an enum.
     */
    #[DataProvider('documentsProvider')]
    public function everyImportedNameExists(string $document): void
    {
        Assert::same(array_filter(self::imports($document), self::isMissing(...)), []);
    }

    /**
     * The same for a full name anywhere else in the text.
     */
    #[DataProvider('documentsProvider')]
    public function everyFullNameOfTheFamilyExists(string $document): void
    {
        preg_match_all('/Rasuvaeff(?:\\\\{1,2}[A-Za-z0-9]+)+/', self::read($document), $found);
        $names = array_diff(array_unique(str_replace('\\\\', '\\', $found[0])), self::NAMESPACES);

        Assert::same(array_filter($names, self::isMissing(...)), []);
    }

    public static function documentsProvider(): iterable
    {
        foreach (self::DOCUMENTS as $document) {
            yield $document => [$document];
        }
    }

    /**
     * The checks above are worth what they find.
     */
    public function theImportsAreFound(): void
    {
        foreach (['README.md', 'README.ru.md', 'llms.txt'] as $document) {
            $imports = self::imports($document);

            Assert::true(\in_array(AssignmentStore::class, $imports, strict: true));
            Assert::true(\in_array(DbAssignmentStore::class, $imports, strict: true));
        }

        Assert::true(self::isMissing('Rasuvaeff\AbTesting\Storage\AssignmentStore'));
    }

    /**
     * @return list<string>
     */
    private static function imports(string $document): array
    {
        preg_match_all('/^```php\n(.*?)^```/ms', self::read($document), $examples);
        preg_match_all('/^use ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?: as \w+)?;/m', implode("\n", $examples[1]), $imports);

        return array_values(array_filter(
            $imports[1],
            static fn(string $name): bool => array_filter(
                self::NAMESPACES_OF_THE_APPLICATION,
                static fn(string $namespace): bool => str_starts_with($name, $namespace),
            ) === [],
        ));
    }

    private static function isMissing(string $name): bool
    {
        return !class_exists($name) && !interface_exists($name) && !enum_exists($name);
    }

    private static function read(string $document): string
    {
        $text = (string) file_get_contents(__DIR__ . '/../' . $document);
        Assert::notSame($text, '');

        return $text;
    }
}
