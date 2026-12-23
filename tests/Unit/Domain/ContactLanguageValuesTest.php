<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotMapper;
use Nowo\CrmKitBundle\Application\ImportMapping;
use Nowo\CrmKitBundle\Application\PartyCatalogue;
use Nowo\CrmKitBundle\Application\RecordValidator;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Model\Contact;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotProperty;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotRecord;
use Nowo\CrmKitBundle\Domain\Service\ListQuery;
use Nowo\CrmKitBundle\Domain\Value\HubSpotKey;
use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;
use Nowo\CrmKitBundle\Domain\Value\LocaleCode;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

use function array_map;
use function chr;
use function intdiv;
use function is_string;
use function range;
use function str_repeat;

/**
 * 0.19.0 (spec 008): the contact's preferred language: BCP 47 well-formedness and case normalisation, the
 * `contact_locales` option, the validator, the list filter value, the CSV aliases and the HubSpot `hs_language` rule.
 */
final class ContactLanguageValuesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wellFormed(): iterable
    {
        yield 'language' => ['es', 'es'];
        yield 'upper language' => ['ES', 'es'];
        yield 'region' => ['pt-pt', 'pt-PT'];
        yield 'underscore' => ['pt_PT', 'pt-PT'];
        yield 'spaces' => [' en-gb ', 'en-GB'];
        yield 'three letters' => ['AST', 'ast'];
        yield 'script' => ['sr-latn', 'sr-Latn'];
        yield 'script and region' => ['ZH-HANT-tw', 'zh-Hant-TW'];
        yield 'numeric region' => ['es-419', 'es-419'];
        yield 'variant' => ['de-CH-1996', 'de-CH-1996'];
        yield 'long variant' => ['sl-ROZAJ', 'sl-rozaj'];
        yield 'two variants' => ['sl-rozaj-biske', 'sl-rozaj-biske'];
    }

    #[DataProvider('wellFormed')]
    public function testWellFormedTagsAreCaseNormalised(string $raw, string $canonical): void
    {
        self::assertSame($canonical, LocaleCode::normalize($raw));
        self::assertTrue(LocaleCode::isValid($raw));
        self::assertSame($canonical, (new LocaleCode($raw))->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
        yield 'one letter' => ['e'];
        yield 'four letters' => ['engl'];
        yield 'digits' => ['12'];
        yield 'trailing separator' => ['es-'];
        yield 'double separator' => ['pt--PT'];
        yield 'punctuation' => ['es.ES'];
        yield 'non-ascii' => ['é'];
        yield 'extension' => ['en-US-u-ca-gregory'];
        yield 'private use' => ['x-klingon'];
        yield 'private use suffix' => ['en-x-pirate'];
        yield 'extlang' => ['zh-yue'];
        yield 'repeated variant' => ['sl-rozaj-rozaj'];
        yield 'three-letter region' => ['en-USA'];
        yield 'too long' => ['de-abcdefgh-bcdefghi-cdefghij-defghijk'];
    }

    #[DataProvider('malformed')]
    public function testMalformedTagsAreRefused(string $raw): void
    {
        self::assertNull(LocaleCode::normalize($raw));
        self::assertFalse(LocaleCode::isValid($raw));
        $this->expectException(InvalidArgumentException::class);
        new LocaleCode($raw);
    }

    public function testThePrimaryLanguage(): void
    {
        self::assertSame('pt', (new LocaleCode('pt-BR'))->language());
        self::assertSame('zh', (new LocaleCode('zh-Hant-TW'))->language());
        self::assertSame('es', (new LocaleCode('es'))->language());
    }

    public function testTheCatalogueAllowsAnyTagWhenEmptyAndResolvesLenientValues(): void
    {
        $any = new PartyCatalogue();
        self::assertSame([], $any->locales());
        self::assertTrue($any->allowsLocale('tlh'));
        self::assertSame('pt-BR', $any->resolveLocale('pt-br'));
        self::assertNull($any->resolveLocale('not a tag'));

        $beacon = new PartyCatalogue(locales: ['en', 'es', 'de', 'fr', 'it', 'nl', 'pt', 'pt-PT']);
        self::assertSame(['en', 'es', 'de', 'fr', 'it', 'nl', 'pt', 'pt-PT'], $beacon->locales());
        self::assertTrue($beacon->allowsLocale('pt-PT'));
        self::assertFalse($beacon->allowsLocale('pt-BR'));
        self::assertFalse($beacon->allowsLocale('PT-PT'), 'canonical tags only');
        self::assertSame('pt-PT', $beacon->resolveLocale('pt_pt'), 'an allowed tag is kept');
        self::assertSame('pt', $beacon->resolveLocale('pt-br'), 'else its primary language when allowed');
        self::assertSame('en', $beacon->resolveLocale('en-us'));
        self::assertNull($beacon->resolveLocale('ja'), 'neither: dropped');
        self::assertNull($beacon->resolveLocale('ja-JP'));
        self::assertNull($beacon->resolveLocale('xx_'));
    }

    public function testTheValidatorNormalisesAndChecksTheAllowedLanguages(): void
    {
        self::assertSame(['language' => 'pt-PT'], RecordValidator::values(SubjectType::Contact, ['language' => ' PT_pt '], false));
        self::assertSame(['language' => null], RecordValidator::values(SubjectType::Contact, ['language' => ''], false));
        self::assertSame(['language' => 'es'], RecordValidator::values(SubjectType::Contact, ['language' => 'ES'], false, ['en', 'es']));
        self::assertSame(['language' => null], RecordValidator::values(SubjectType::Contact, ['language' => null], false, ['en']), 'clearing is always allowed');
        self::assertSame(['language' => 'error.language'], $this->errors(['language' => 'english']));
        self::assertSame(['language' => 'error.language'], $this->errors(['language' => 'en-US-u-ca-gregory']));
        self::assertSame(['language' => 'error.too_long'], $this->errors(['language' => str_repeat('a', 36)]));
        self::assertSame(['language' => 'error.language_not_allowed'], $this->errors(['language' => 'ja'], ['en', 'es']));
        self::assertSame(['language' => 'error.language_not_allowed'], $this->errors(['language' => 'pt-BR'], ['pt']), 'no fallback in a form, the API or a CSV file');
        self::assertSame(['language' => 'error.unknown_field'], $this->errors(['language' => 'es'], [], SubjectType::Company), 'contacts only');
        self::assertNull(RecordValidator::check('pt-PT', 35, 'locale'));
        self::assertSame('error.language', RecordValidator::check('pt PT', 35, 'locale'));
    }

    public function testTheContactKeepsAndErasesItsLanguage(): void
    {
        $contact = new Contact('c1', 'acme', new DateTimeImmutable('2026-12-23 10:00:00'));
        self::assertSame(['last_name', 'language'], $contact->apply(['last_name' => 'L', 'language' => 'es']));
        self::assertSame('es', $contact->value('language'));
        self::assertSame('es', $contact->values()['language']);
        self::assertSame([], $contact->apply(['language' => 'es']), 'unchanged');
        $contact->erase('Erased', new DateTimeImmutable('2026-12-23 11:00:00'), 'ana');
        self::assertNull($contact->value('language'), 'erasure removes the language like every personal value');
    }

    public function testTheListFilterValue(): void
    {
        $query = new ListQuery(SubjectType::Contact, language: 'pt_pt');
        self::assertSame('pt-PT', $query->language);
        self::assertFalse($query->languageNone);
        $none = new ListQuery(SubjectType::Contact, language: 'anything', languageNone: true);
        self::assertNull($none->language, '"none" wins');
        self::assertTrue($none->languageNone);
        self::assertNull((new ListQuery(SubjectType::Contact))->language);
        $mine = (new ListQuery(SubjectType::Contact, ownerMe: true, language: 'es', languageNone: false))->forActor('ana');
        self::assertSame(['ana', 'es', false], [$mine->ownerId, $mine->language, $mine->languageNone], 'forActor keeps the language filter');
        $mineNone = (new ListQuery(SubjectType::Contact, ownerMe: true, languageNone: true))->forActor('ana');
        self::assertTrue($mineNone->languageNone);

        try {
            new ListQuery(SubjectType::Contact, language: 'not a tag');
            self::fail('refused');
        } catch (InvalidInputException $e) {
            self::assertSame(['language' => 'error.language'], $e->errors);
        }
    }

    public function testCsvColumnsMapToTheLanguage(): void
    {
        $targets = ImportMapping::targets(SubjectType::Contact, []);
        self::assertContains('language', $targets);
        foreach (['Language', 'lang', 'Locale', 'Preferred language', 'hs_language'] as $column) {
            self::assertSame([$column => 'language'], ImportMapping::detect([$column], $targets), $column);
        }
        self::assertSame(['Language' => ''], ImportMapping::detect(['Language'], ImportMapping::targets(SubjectType::Company, [])), 'companies have none');
    }

    public function testHubSpotLanguageIsMappedNormalisedAndDroppedWithANote(): void
    {
        self::assertSame(['hs_language' => 'language'], HubSpotMapper::defaults(HubSpotObject::Contact, [new HubSpotProperty(new HubSpotKey('hs_language'), 'Preferred language', 'enumeration')]));
        self::assertContains('language', HubSpotMapper::targets(HubSpotObject::Contact, []));
        $map     = ['lastname' => 'last_name', 'hs_language' => 'language', 'country' => 'country'];
        $beacon  = new PartyCatalogue(locales: ['en', 'es', 'pt']);
        $mapped  = static fn (array $properties, PartyCatalogue $catalogue = new PartyCatalogue()): array => HubSpotMapper::map(HubSpotObject::Contact, self::record($properties), $map, $catalogue);
        $variant = $mapped(['lastname' => 'L', 'hs_language' => 'pt-br'], $beacon);
        self::assertSame(['last_name' => 'L', 'language' => 'pt'], $variant['values']);
        self::assertNull($variant['note']);
        self::assertSame(['last_name' => 'L', 'language' => 'pt-BR'], $mapped(['lastname' => 'L', 'hs_language' => 'pt-br'])['values'], 'any tag without contact_locales');
        $dropped = $mapped(['lastname' => 'L', 'hs_language' => 'ja'], $beacon);
        self::assertSame(['values' => ['last_name' => 'L'], 'note' => HubSpotMapper::LANGUAGE_DROPPED], ['values' => $dropped['values'], 'note' => $dropped['note']]);
        self::assertSame(HubSpotMapper::LANGUAGE_DROPPED, $mapped(['lastname' => 'L', 'hs_language' => 'not a tag'])['note']);
        self::assertSame(['last_name' => 'L'], $mapped(['lastname' => 'L', 'hs_language' => ' '])['values'], 'empty maps to nothing');
        self::assertSame(HubSpotMapper::COUNTRY_UNKNOWN, $mapped(['lastname' => 'L', 'hs_language' => 'ja', 'country' => 'Spain'], $beacon)['note'], 'the country note wins');
        self::assertSame(HubSpotMapper::COUNTRY_UNKNOWN, HubSpotMapper::map(HubSpotObject::Contact, new HubSpotRecord(new HubSpotObjectId('2001'), ['country' => 'Spain', 'hs_language' => 'ja']), ['country' => 'country', 'hs_language' => 'language'], $beacon)['note'], 'whatever the order');
    }

    public function testTheContactLocalesOption(): void
    {
        self::assertSame([], $this->process([])['contact_locales'] ?? null, 'any well-formed tag by default');
        self::assertSame(['en', 'es', 'pt-PT', 'zh-Hant'], $this->process(['contact_locales' => ['EN', 'es', 'pt_pt', 'zh-hant']])['contact_locales'] ?? null);
        foreach ([['english'], ['es', 'ES'], ['pt-PT', 'pt_pt'], [5], array_map(static fn (int $i): string => 'a' . chr(97 + intdiv($i, 26)) . chr(97 + $i % 26), range(0, 64))] as $invalid) {
            try {
                $this->process(['contact_locales' => $invalid]);
                self::fail('refused');
            } catch (InvalidConfigurationException $e) {
                self::assertStringContainsString('contact_locales holds at most 64 distinct BCP 47 language tags', $e->getMessage());
            }
        }
    }

    /**
     * A HubSpot contact with these properties.
     *
     * @param array<array-key, mixed> $properties
     */
    private static function record(array $properties): HubSpotRecord
    {
        $clean = [];
        foreach ($properties as $name => $value) {
            $clean[(string) $name] = is_string($value) ? $value : null;
        }

        return new HubSpotRecord(new HubSpotObjectId('2001'), $clean);
    }

    /**
     * @param array<string, string|null> $raw
     * @param list<string> $locales
     *
     * @return array<string, string>
     */
    private function errors(array $raw, array $locales = [], SubjectType $type = SubjectType::Contact): array
    {
        try {
            RecordValidator::values($type, $raw, false, $locales);
        } catch (InvalidInputException $e) {
            return $e->errors;
        }
        self::fail('accepted');
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_crm_kit');
        ConfigurationTree::define($tree->getRootNode());

        /** @var array<string, mixed> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }
}
