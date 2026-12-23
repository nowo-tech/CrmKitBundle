<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database\Api;

use Doctrine\DBAL\Schema\Column;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use Nowo\CrmKitBundle\Api\CrmApiCode;
use Nowo\CrmKitBundle\Domain\Enum\ConsentSource;
use Nowo\CrmKitBundle\Domain\Enum\RecordStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\CrmKitBundle\Domain\Exception\InvalidInputException;
use Nowo\CrmKitBundle\Domain\Exception\NotAvailableException;
use Nowo\CrmKitBundle\Domain\Read\RecordView;
use Nowo\CrmKitBundle\Domain\Service\ConsentServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmBatchLookupInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmCatalogueInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmPersonalDataInterface;
use Nowo\CrmKitBundle\Domain\Service\CrmReaderInterface;
use Nowo\CrmKitBundle\Domain\Service\ListQuery;
use Nowo\CrmKitBundle\Domain\Service\RecordInput;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Tests\Fixtures\QueryLog;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function file_get_contents;
use function is_array;
use function is_string;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function trim;

/**
 * 0.19.0 (spec 008, Beacon 2026-12-23): the contact's preferred language end to end: the services, the form and
 * detail page, the list filter and column, the JSON API, resource scoping, GDPR export and erasure, the host jobs'
 * batch read with consents (one query, no N+1) and the documented migration up and down.
 */
final class ContactLanguageTest extends ApiTestCase
{
    /** Beacon's languages. */
    private const BEACON = ['contact_locales' => ['en', 'es', 'de', 'fr', 'it', 'nl', 'pt']];

    public function testTheServicesNormaliseRefuseAndKeepAStoredTagThatIsNoLongerOffered(): void
    {
        $this->bootApi(self::BEACON);
        self::assertSame(['en', 'es', 'de', 'fr', 'it', 'nl', 'pt'], $this->service(CrmCatalogueInterface::class)->locales());
        $ada = $this->contact('Ada', 'Lovelace', null, ['language' => 'PT']);
        self::assertSame('pt', $this->view($ada)->values['language']);
        self::assertSame('pt', $this->text('SELECT language FROM nowo_crm_contact WHERE id = ?', [$ada]));
        $this->refusedWith('error.language_not_allowed', fn (): int => $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['language' => 'ja'], setOwner: false), $this->view($ada)->version));
        $this->refusedWith('error.language', fn (): int => $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['language' => 'portuguese'], setOwner: false), $this->view($ada)->version));
        $this->refusedWith('error.language_not_allowed', fn (): string => $this->contact('Bob', 'Byte', null, ['language' => 'pt-BR']));

        // A tag stored before contact_locales changed stays while the contact is edited, and cannot come back.
        $this->connection()->executeStatement("UPDATE nowo_crm_contact SET language = 'ja' WHERE id = ?", [$ada]);
        $this->em()->clear();
        $version = $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['job_title' => 'Countess', 'language' => 'ja'], setOwner: false), $this->view($ada)->version);
        self::assertSame(['ja', 'Countess'], [$this->view($ada)->values['language'], $this->view($ada)->values['job_title']]);
        $version = $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['language' => 'FR'], setOwner: false), $version);
        self::assertSame('fr', $this->view($ada)->values['language']);
        $this->refusedWith('error.language_not_allowed', fn (): int => $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['language' => 'ja'], setOwner: false), $version));
        $this->records()->update($ada, new RecordInput(SubjectType::Contact, ['language' => null], setOwner: false), $version);
        self::assertNull($this->view($ada)->values['language'], 'cleared');
    }

    public function testAnyWellFormedTagWithoutContactLocales(): void
    {
        $this->bootApi();
        self::assertSame([], $this->service(CrmCatalogueInterface::class)->locales());
        $id = $this->contact('Ada', 'Lovelace', null, ['language' => 'zh_hant_tw']);
        self::assertSame('zh-Hant-TW', $this->view($id)->values['language']);
        $this->refusedWith('error.language', fn (): string => $this->contact('Bob', 'Byte', null, ['language' => 'en-US-u-ca-gregory']));
        // The form is a text field and the filter a text field taking a tag or "none".
        $form = $this->client->request('GET', '/crm/contacts/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $form->filter('input[name="crm_record[language]"][maxlength="35"]'));
        self::assertCount(0, $form->filter('select[name="crm_record[language]"]'));
        $list = $this->client->request('GET', '/crm/contacts');
        self::assertCount(1, $list->filter('input[name="language"]'));
        self::assertSame([$id], $this->listed('/crm/contacts?language=ZH-hant-tw'));
        $this->contact('Cyd', 'Cloud');
        self::assertSame(['Cyd Cloud'], $this->listedLabels('/crm/contacts?language=none'));
        self::assertCount(2, $this->listed('/crm/contacts?language=not+a+tag'), 'a value that is not a tag is ignored, like an unknown tag');
    }

    public function testTheFormDetailPageListFilterAndColumn(): void
    {
        $this->bootApi(self::BEACON);
        $form   = $this->client->request('GET', '/crm/contacts/new');
        $select = $form->filter('select[name="crm_record[language]"]');
        self::assertCount(1, $select);
        self::assertSame(['', 'en', 'es', 'de', 'fr', 'it', 'nl', 'pt'], $select->filter('option')->each(static fn ($o): string => (string) $o->attr('value')));
        self::assertStringContainsString('Preferred language', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form->filter('form[name="crm_record"]')->form(), ['crm_record[first_name]' => 'Ada', 'crm_record[last_name]' => 'Lovelace', 'crm_record[language]' => 'es']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $ada = $this->reader()->list(new ListQuery(SubjectType::Contact, 'Ada'))->rows[0]->id;
        self::assertSame('es', $this->view($ada)->values['language']);

        // The detail page names the field; the edit form keeps a tag that is no longer offered selectable.
        $show = $this->client->request('GET', '/crm/contacts/' . $ada);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Preferred language', $show->text());
        $this->connection()->executeStatement("UPDATE nowo_crm_contact SET language = 'ja' WHERE id = ?", [$ada]);
        $this->em()->clear();
        $edit = $this->client->request('GET', '/crm/contacts/' . $ada . '/edit');
        self::assertSame('ja', $edit->filter('select[name="crm_record[language]"] option[selected]')->attr('value'));
        $this->client->submit($edit->filter('form[name="crm_record"]')->form(), ['crm_record[job_title]' => 'Countess']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode(), 'editing another field keeps the stored tag');
        self::assertSame(['ja', 'Countess'], [$this->view($ada)->values['language'], $this->view($ada)->values['job_title']]);
        $this->connection()->executeStatement("UPDATE nowo_crm_contact SET language = 'es' WHERE id = ?", [$ada]);
        $this->em()->clear();

        // Filter and column.
        $bob = $this->contact('Bob', 'Byte', null, ['language' => 'en']);
        $this->contact('Cyd', 'Cloud');
        $list   = $this->client->request('GET', '/crm/contacts');
        $filter = $list->filter('select[name="language"]');
        self::assertCount(1, $filter);
        self::assertSame(['', 'en', 'es', 'de', 'fr', 'it', 'nl', 'pt', 'none'], $filter->filter('option')->each(static fn ($o): string => (string) $o->attr('value')));
        self::assertSame('No language set', trim($filter->filter('option[value="none"]')->text()));
        self::assertStringContainsString('Preferred language', $list->filter('[data-testid="crm-list-contact"]')->text(), 'the column header');
        self::assertSame([$ada], $this->listed('/crm/contacts?language=es'));
        self::assertSame([$bob], $this->listed('/crm/contacts?language=EN'));
        self::assertSame(['Cyd Cloud'], $this->listedLabels('/crm/contacts?language=none'));
        self::assertCount(3, $this->listed('/crm/contacts?language=xx_'), 'ignored');
        // The CSV export of the list keeps the filter and carries the column.
        $this->actAs('ana', 'view', 'edit', 'manage', 'export');
        $this->client->request('GET', '/crm/contacts/export.csv?language=es');
        $csv = $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('"country","language","owner"', $csv);
        self::assertStringContainsString('Ada', $csv);
        self::assertFalse(str_contains($csv, 'Bob'));
        // Companies have no language.
        self::assertCount(0, $this->client->request('GET', '/crm/companies')->filter('[name="language"]'));
        self::assertCount(0, $this->client->request('GET', '/crm/companies/new')->filter('[name="crm_record[language]"]'));
    }

    public function testTheLabelsAreTranslatedInEveryShippedLanguage(): void
    {
        $this->bootApi(self::BEACON);
        $expected   = ['en' => 'Preferred language', 'es' => 'Idioma preferido', 'de' => 'Bevorzugte Sprache', 'fr' => 'Langue préférée', 'it' => 'Lingua preferita', 'nl' => 'Voorkeurstaal', 'pt' => 'Idioma preferido'];
        $translator = $this->kernel->getContainer()->get('translator');
        self::assertInstanceOf(TranslatorInterface::class, $translator);
        foreach ($expected as $locale => $label) {
            self::assertSame($label, $translator->trans('field.language', [], 'NowoCrmKitBundle', $locale), $locale);
            foreach (['field.language_none', 'field.language_help', 'list.filter.language', 'list.filter.any_language', 'list.filter.language_none', 'error.language', 'error.language_not_allowed', 'import.hubspot.language_dropped', 'import.warnings'] as $key) {
                self::assertNotSame($key, $translator->trans($key, [], 'NowoCrmKitBundle', $locale), $locale . ' ' . $key);
            }
        }
    }

    public function testTheJsonApiReadsAndWritesTheLanguage(): void
    {
        $this->bootApi(self::BEACON);
        $this->as($this->principal());
        $made = $this->api('POST', '/contacts', ['last_name' => 'Lovelace', 'language' => 'pt_pt'], ['Idempotency-Key' => 'l1']);
        self::assertSame(422, $this->httpCode(), 'pt-PT is not offered');
        self::assertSame(CrmApiCode::INPUT_REFUSED, $made['code'] ?? null);
        $made = $this->api('POST', '/contacts', ['last_name' => 'Lovelace', 'language' => 'PT'], ['Idempotency-Key' => 'l2']);
        self::assertSame(201, $this->httpCode());
        $record = is_array($made['record'] ?? null) ? $made['record'] : [];
        $id     = is_string($record['id'] ?? null) ? $record['id'] : '';
        $get    = $this->api('GET', '/contacts/' . $id);
        $record = is_array($get['record'] ?? null) ? $get['record'] : $get;
        $text   = is_array($record['text'] ?? null) ? $record['text'] : [];
        self::assertSame('pt', is_array($text['values'] ?? null) ? $text['values']['language'] ?? null : null, 'values.language');
        $this->api('PATCH', '/contacts/' . $id, ['language' => 'de'], ['Idempotency-Key' => 'l3', 'If-Match' => '"1"']);
        self::assertSame(200, $this->httpCode());
        $this->api('PATCH', '/contacts/' . $id, ['language' => 5], ['Idempotency-Key' => 'l4', 'If-Match' => '"2"']);
        self::assertSame([400, CrmApiCode::INPUT_MALFORMED], [$this->httpCode(), $this->header('X-Error-Code')]);
        $this->api('PATCH', '/contacts/' . $id, ['language' => str_repeat('a', 36)], ['Idempotency-Key' => 'l5', 'If-Match' => '"2"']);
        self::assertSame(422, $this->httpCode(), 'longer than the field');
        self::assertSame('de', $this->view($id)->values['language']);
        $this->api('POST', '/companies', ['name' => 'Acme', 'language' => 'es'], ['Idempotency-Key' => 'l6']);
        self::assertSame([400, CrmApiCode::INPUT_MALFORMED], [$this->httpCode(), $this->header('X-Error-Code')], 'companies have no language');
        // A principal that may not read the contact never gets it (the field follows the record's access).
        $this->as($this->principal(tenants: ['other']));
        $this->api('GET', '/contacts/' . $id);
        self::assertSame(404, $this->httpCode());
    }

    public function testResourceScopingAppliesToTheFilterAndTheField(): void
    {
        $this->bootApi(self::BEACON + ['security' => ['resource_scoping' => true]]);
        $leos = $this->records()->create(new RecordInput(SubjectType::Contact, ['first_name' => 'Leo', 'last_name' => 'Owned', 'language' => 'es'], owner: 'leo'));
        $open = $this->records()->create(new RecordInput(SubjectType::Contact, ['first_name' => 'No', 'last_name' => 'Owner', 'language' => 'es']));
        $this->actAs('bob', 'view');
        $listed = array_map(static fn (RecordView $v): string => $v->id, $this->reader()->list(new ListQuery(SubjectType::Contact, language: 'es'))->rows);
        self::assertSame([$open], $listed, 'only what bob may see');
        self::assertSame(1, $this->reader()->list(new ListQuery(SubjectType::Contact, language: 'es'))->total);
        self::assertNotContains($leos, array_map(static fn (RecordView $v): string => $v->id, $this->reader()->list(new ListQuery(SubjectType::Contact, languageNone: false))->rows));
        // Without edit, the language cannot be changed.
        $this->refusedAccess(fn (): int => $this->records()->update($open, new RecordInput(SubjectType::Contact, ['language' => 'en'], setOwner: false), 1));
    }

    public function testGdprExportAndErasure(): void
    {
        $this->bootApi(self::BEACON);
        $this->actAs('ana', 'view', 'edit', 'manage', 'export', 'erase');
        $ada     = $this->contact('Ada', 'Lovelace', 'ada@x.test', ['language' => 'es']);
        $export  = $this->service(CrmPersonalDataInterface::class)->export($ada);
        $contact = is_array($export['contact'] ?? null) ? $export['contact'] : [];
        self::assertSame('es', is_array($contact['values'] ?? null) ? $contact['values']['language'] ?? null : null);
        $this->service(CrmPersonalDataInterface::class)->erase($ada);
        self::assertSame('', $this->text("SELECT COALESCE(language, '') FROM nowo_crm_contact WHERE id = ?", [$ada]), 'erasure clears it like every personal value');
        self::assertSame(RecordStatus::Erased->value, $this->text('SELECT status FROM nowo_crm_contact WHERE id = ?', [$ada]));
    }

    public function testHostJobsReadLanguagesOfConsentingContactsInOneQuery(): void
    {
        $this->bootApi(self::BEACON);
        $this->actAs('ana', 'view', 'create', 'edit', 'manage', 'delete', 'erase');
        $consents = $this->service(ConsentServiceInterface::class);
        $ids      = [];
        $langs    = ['es', 'en', null, 'de', 'fr', 'it', 'nl', 'pt'];
        for ($i = 0; $i < 24; ++$i) {
            $id = $this->contact('P' . $i, 'Person', 'p' . $i . '@x.test', ['language' => $langs[$i % 8]]);
            // Even contacts consent; every fourth then withdraws (the latest decision counts).
            if ($i % 2 === 0) {
                $consents->record($id, 'marketing_email', true, ConsentSource::Manual, null);
            }
            if ($i % 4 === 0) {
                $this->clock()->sleep(1);
                $consents->record($id, 'marketing_email', false, ConsentSource::Manual, null);
            }
            if ($i === 1) {
                // Withdrawn, then granted again within the same second: the later row (by id) wins.
                $consents->record($id, 'marketing_email', false, ConsentSource::Manual, null);
                $consents->record($id, 'marketing_email', true, ConsentSource::Manual, null);
            }
            $ids[] = $id;
        }
        $trashed = $ids[2];
        $this->records()->trash(SubjectType::Contact, $trashed, $this->view($trashed)->version);
        $other = new TenantRef('other');
        $batch = $this->service(CrmBatchLookupInterface::class);
        $log   = $this->queries();
        $acme  = new TenantRef('acme');

        $log->take();
        $all = $batch->contactLanguagesOf($acme, [...$ids, 'not-a-uuid', $ids[0]]);
        self::assertCount(1, $log->take(), 'one query for 24 contacts');
        self::assertSame(array_values(array_filter($ids, static fn (string $id): bool => $id !== $trashed)), array_keys($all), 'input order, active contacts only');
        self::assertSame(['es', 'en'], [$all[$ids[0]], $all[$ids[1]]]);
        self::assertArrayHasKey($ids[10], $all);
        self::assertNull($all[$ids[10]], 'not set');

        $log->take();
        $consenting = $batch->contactLanguagesOf($acme, $ids, 'marketing_email');
        self::assertCount(1, $log->take(), 'consents in the same query');
        $expected = [];
        foreach ($ids as $i => $id) {
            if ($id !== $trashed && ($i === 1 || ($i % 2 === 0 && $i % 4 !== 0))) {
                $expected[$id] = $langs[$i % 8];
            }
        }
        self::assertSame($expected, $consenting, 'granted now; withdrawn or never asked are left out');
        self::assertSame([], $batch->contactLanguagesOf($acme, $ids, 'newsletter'), 'nobody consented to it');
        self::assertSame([], $batch->contactLanguagesOf($other, $ids), 'another tenant');
        self::assertSame([], $batch->contactLanguagesOf($acme, []));
        $this->expectException(InvalidArgumentException::class);
        $batch->contactLanguagesOf($acme, $ids, 'Bad Purpose');
    }

    public function testTheContactListReadsTheLanguageWithoutExtraQueries(): void
    {
        $this->bootApi(self::BEACON);
        $count = function (int $contacts): int {
            foreach (array_keys(array_fill(0, $contacts, true)) as $i) {
                $this->contact('Q' . $i, 'Count', null, ['language' => $i % 2 === 0 ? 'es' : 'en']);
            }
            $this->em()->clear();
            $log = $this->queries();
            $log->take();
            $result = $this->reader()->list(new ListQuery(SubjectType::Contact, perPage: 100));
            foreach ($result->rows as $row) {
                self::assertContains($row->values['language'], ['es', 'en']);
            }

            return count($log->take());
        };
        $few  = $count(3);
        $many = $count(30);
        self::assertSame($few, $many, 'the language comes with the rows: the query count does not grow with the page');
    }

    public function testTheDocumentedMigrationRunsUpAndDown(): void
    {
        $this->bootApi(self::BEACON);
        $doc = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/UPGRADING.md');
        self::assertSame(1, preg_match('/## To 0\.19\.0(.*?)\n## To 0\.18\.1/s', $doc, $section));
        preg_match_all('/^\s*(ALTER TABLE nowo_crm_contact [^;]+;)/m', $section[1], $statements);
        self::assertCount(2, $statements[1], 'up and down');
        [$up, $down] = $statements[1];
        self::assertStringContainsString('ADD language', $up);
        self::assertStringContainsString('DROP COLUMN language', $down);
        $db = $this->connection();
        $id = $this->contact('Ada', 'Lovelace', null, ['language' => 'es']);

        $db->executeStatement($down);
        self::assertNotContains('language', $this->columns(), 'down');
        $db->executeStatement($up);
        self::assertContains('language', $this->columns(), 'up');
        self::assertSame('', $this->text("SELECT COALESCE(language, '') FROM nowo_crm_contact WHERE id = ?", [$id]), 'existing contacts start without a language');
        self::assertSame([], array_values(array_filter($this->pendingSchema(), static fn (string $sql): bool => str_contains($sql, 'nowo_crm_contact'))), 'the schema matches the mapping again');
        $this->em()->clear();
        $this->records()->update($id, new RecordInput(SubjectType::Contact, ['language' => 'nl'], setOwner: false), $this->view($id)->version);
        self::assertSame('nl', $this->view($id)->values['language']);
    }

    private function view(string $id): RecordView
    {
        return $this->reader()->record(SubjectType::Contact, $id);
    }

    private function reader(): CrmReaderInterface
    {
        return $this->service(CrmReaderInterface::class);
    }

    private function queries(): QueryLog
    {
        $log = $this->kernel->getContainer()->get('test.queries');
        self::assertInstanceOf(QueryLog::class, $log);

        return $log;
    }

    /**
     * Ids of the listed rows of a list page.
     *
     * @return list<string>
     */
    private function listed(string $path): array
    {
        $page = $this->client->request('GET', $path);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);

        $ids = $page->filter('[data-testid="crm-list-contact"] a[href^="/crm/contacts/"]')->each(static function ($a): string {
            $href = (string) $a->attr('href');

            return preg_match('#\A/crm/contacts/([0-9a-f-]{36})\z#', $href, $m) === 1 ? $m[1] : '';
        });

        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
    }

    /**
     * @return list<string>
     */
    private function listedLabels(string $path): array
    {
        return array_map(fn (string $id): string => $this->view($id)->label, $this->listed($path));
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return array_map(static fn (Column $c): string => $c->getName(), array_values($this->connection()->createSchemaManager()->listTableColumns('nowo_crm_contact')));
    }

    /**
     * @return list<string>
     */
    private function pendingSchema(): array
    {
        $em       = $this->em();
        $metadata = array_values(array_filter($em->getMetadataFactory()->getAllMetadata(), static fn (ClassMetadata $c): bool => str_starts_with($c->getName(), 'Nowo\CrmKitBundle\\') && !$c->isMappedSuperclass));

        return (new SchemaTool($em))->getUpdateSchemaSql($metadata);
    }

    private function refusedWith(string $error, callable $call): void
    {
        try {
            $call();
        } catch (InvalidInputException $e) {
            self::assertSame(['language' => $error], $e->errors);

            return;
        }
        self::fail('not refused: ' . $error);
    }

    private function refusedAccess(callable $call): void
    {
        try {
            $call();
        } catch (AccessDeniedException|NotAvailableException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('not refused');
    }
}
