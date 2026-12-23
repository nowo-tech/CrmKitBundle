<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\HubSpot\HubSpotMapper;
use Nowo\CrmKitBundle\Domain\Enum\DuplicatePolicy;
use Nowo\CrmKitBundle\Domain\Enum\ImportFormat;
use Nowo\CrmKitBundle\Domain\Enum\ImportStatus;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;

/**
 * 0.19.0 (spec 008): the contact's preferred language in the CSV import (a mapped column, validated like the form)
 * and the HubSpot import (`hs_language` by default, normalised, a primary-language fallback, dropped with a counted row
 * note when not offered, never a failure).
 */
final class ContactLanguageImportTest extends HubSpotTestCase
{
    private const LOCALES = ['contact_locales' => ['en', 'es', 'de', 'fr', 'it', 'nl', 'pt']];

    public function testTheCsvImportMapsNormalisesAndValidatesTheLanguage(): void
    {
        $this->boot(self::LOCALES);
        $this->admin();
        $imports = $this->imports();
        $id      = $imports->upload(SubjectType::Contact, ImportFormat::Csv, 'people.csv', "last_name,email,Language\nAda,ada@x.test,ES\nBob,bob@x.test,pt_br\nCyd,cyd@x.test,\nDee,dee@x.test,klingon\n");
        $preview = $imports->preview($id);
        self::assertSame('language', $preview->mapping['Language']);
        self::assertSame(['language' => 'error.language_not_allowed'], $preview->rows[1]->errors, 'no fallback for a file');
        self::assertSame(['language' => 'error.language'], $preview->rows[3]->errors);
        $imports->confirm($id, $preview->mapping, DuplicatePolicy::Skip, $preview->version);
        self::assertTrue($imports->run($id));
        $done = $imports->preview($id);
        self::assertSame(['created' => 2, 'updated' => 0, 'duplicate' => 0, 'invalid' => 2, 'limit' => 0], $done->counts);
        self::assertSame([], $done->warnings, 'a file reports invalid rows, not notes');
        self::assertSame('es', $this->text("SELECT language FROM nowo_crm_contact WHERE email_key = 'ada@x.test'"));
        self::assertSame('', $this->text("SELECT COALESCE(language, '') FROM nowo_crm_contact WHERE email_key = 'cyd@x.test'"));

        // The update policy writes the language of existing contacts.
        $again = $imports->upload(SubjectType::Contact, ImportFormat::Csv, 'people.csv', "email,last_name,locale\ncyd@x.test,Cyd,de\n");
        $imports->confirm($again, $imports->preview($again)->mapping, DuplicatePolicy::Update, 1);
        self::assertTrue($imports->run($again));
        self::assertSame('de', $this->text("SELECT language FROM nowo_crm_contact WHERE email_key = 'cyd@x.test'"));
    }

    public function testHubSpotLanguagesAreNormalisedFallBackOrAreDroppedWithACountedNote(): void
    {
        $fake                           = $this->hubspot(self::LOCALES);
        $fake->properties['contacts'][] = ['name' => 'hs_language', 'label' => 'Preferred language', 'type' => 'enumeration'];
        $fake->seedContacts(5);
        $fake->contacts[2001] = ['hs_language' => 'es'] + $fake->contacts[2001];
        $fake->contacts[2002] = ['hs_language' => 'pt-br'] + $fake->contacts[2002];
        $fake->contacts[2003] = ['hs_language' => 'ja'] + $fake->contacts[2003];
        $fake->contacts[2004] = ['hs_language' => 'not a tag'] + $fake->contacts[2004];
        $this->connect($fake);
        $id = $this->startAndConfirm();
        while (!$this->imports()->run($id, 5)) {
            // one request at a time
        }
        $done = $this->imports()->preview($id, 100);
        self::assertSame(ImportStatus::Done, $done->status);
        self::assertSame(['created' => 5, 'updated' => 0, 'duplicate' => 0, 'invalid' => 0, 'limit' => 0], $done->counts, 'a dropped language never fails a row');
        self::assertSame([HubSpotMapper::LANGUAGE_DROPPED => 2], $done->warnings, 'counted');
        self::assertSame(['es', 'pt', '', '', ''], $this->languages());
        $page = $this->client->request('GET', '/crm/import/' . $id);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Language not set (not a language tag, or not offered): 2', $page->filter('[data-testid="crm-import-warnings"]')->text());

        // A re-run updates; an empty or dropped value never clears a stored language.
        $fake->contacts[2001] = ['hs_language' => ''] + $fake->contacts[2001];
        $fake->contacts[2002] = ['hs_language' => 'xx-unknown-tag-zz'] + $fake->contacts[2002];
        $fake->contacts[2005] = ['hs_language' => 'EN-gb'] + $fake->contacts[2005];
        $second               = $this->startAndConfirm();
        self::assertTrue($this->imports()->run($second));
        $view = $this->imports()->preview($second);
        self::assertSame(['created' => 0, 'updated' => 5, 'duplicate' => 0, 'invalid' => 0, 'limit' => 0], $view->counts);
        self::assertSame(['es', 'pt', '', '', 'en'], $this->languages());
        self::assertSame(3, $view->warnings[HubSpotMapper::LANGUAGE_DROPPED] ?? 0);
    }

    /**
     * Languages of the HubSpot contacts 2001-2005 ('' when not set).
     *
     * @return list<string>
     */
    private function languages(): array
    {
        $out = [];
        foreach (['2001', '2002', '2003', '2004', '2005'] as $hid) {
            $out[] = $this->text("SELECT COALESCE(c.language, '') FROM nowo_crm_contact c JOIN nowo_crm_external_ref r ON r.target_id = c.id WHERE r.external_id = ?", [$hid]);
        }

        return $out;
    }
}
