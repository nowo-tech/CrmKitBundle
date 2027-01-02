<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function array_diff;
use function array_keys;
use function array_values;
use function basename;
use function glob;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;
use function preg_replace;
use function sort;
use function sprintf;

/**
 * Guards against untranslated strings: in every non-en catalogue (all domains) a key must exist, and a value identical to
 * the English one (any length, ignoring values without letters once placeholders are removed) must be listed in
 * ALLOWED_IDENTICAL for that locale. An allow-list entry that is no longer identical to English is reported as stale.
 */
final class TranslationCatalogueTest extends TestCase
{
    private const DIR = __DIR__ . '/../../src/Resources/translations';

    /**
     * Keys that are correctly identical to English in a locale (brands, product and technical names, codes, loanwords
     * and cognates), per locale.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_IDENTICAL = [
        'de' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.month.4',
            'forecast.month.8',
            'forecast.month.9',
            'forecast.month.11',
            // 0.23.0: "Q4 2026" in both languages.
            'forecast.period.quarter',
            'forecast.category.pipeline',
            'forecast.category.commit',
            'goal.form.name',
            'goal.form.actor',
            'goal.form.team',
            // 0.17.0: report types and HubSpot teams.
            'import.hubspot.forecast.label',
            'import.hubspot.forecast.teams',
            'import.hubspot.forecast.teams_caption',
            'report_kit.param.assignee_team',
            'report_kit.col.name',
            'report_kit.col.person',
            'report_kit.category.pipeline',
            'report_kit.scope.rep',
            'report_kit.scope.team',
            'quote.send.to_name',
            'quote.status_label',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.status',
            'product.form.name',
            'product.form.sku',
            'line_item.form.name',
            'template.scope.shared',
            'template.form.name',
            'template.form.text',
            'activity_log.kind.meeting',
            'activity_log.filter.person',
            'activity_log.filter.kind_meeting',
            'notify.category.crm',
            'import.hubspot.form.label',
            'import.hubspot.card.label',
            'import.hubspot.card.status',
            'import.hubspot.card.scopes',
            'board.title',
            'colour.orange',
            'consent.purpose.newsletter',
            'consent.source.api',
            'consent.source.import',
            'deal.status_label',
            'deals.title',
            'field.contact_name',
            'field.form.position',
            'field.name',
            'field.region',
            'field.tags',
            'field.website',
            'field_type.text',
            'field_type.url',
            'funnel.form.name',
            'funnel.kind.deal',
            'import.form.format',
            'import.form.subject',
            'import.format.csv',
            'import.format.vcard',
            'import.show_title',
            'import.title',
            'list.filter.name',
            'list.filter.tag',
            'nav.deals',
            'nav.label',
            'nav.tags',
            'record.details',
            'record.vcard',
            'role.partner',
            'search.group.deals',
            'stage.form.name',
            'stats.csv.count',
            'tag.edit_title',
            'tag.form.name',
            'tags.form.tags',
            'tags.title',
            'tags.title_record',
            'type.deal',
        ],
        'es' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.category.pipeline',
            'forecast.total',
            'goal.final',
            // 0.17.0: report types and HubSpot teams.
            'report_kit.col.total',
            'report_kit.scope.tenant',
            'report_kit.line.total',
            'quote.gross',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.form.sku',
            'activity_log.minutes',
            'notify.category.crm',
            'consent.source.api',
            'field.roles',
            'import.format.csv',
            'import.format.vcard',
            'nav.label',
            'purpose.general',
            'record.vcard',
            'value.no',
        ],
        'fr' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.category.pipeline',
            'forecast.total',
            'forecast.pager',
            // 0.17.0: report types and HubSpot teams.
            'report_kit.col.total',
            'report_kit.category.pipeline',
            'report_kit.scope.tenant',
            'report_kit.line.total',
            'report_kit.kind.email',
            'quote.revision',
            'quote.issued',
            'quote.send.message',
            'import.hubspot.form.catalog',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.form.sku',
            'product.form.description',
            'line_item.net',
            'line_item.actions',
            'template.scope.shared',
            'mail.form.text',
            'activity_log.minutes',
            'activity_log.kind.note',
            'activity_log.kind.email',
            'activity_log.filter.kind',
            'activity_log.filter.kind_note',
            'activity_log.filter.kind_email',
            'activity_log.form.contacts',
            'activity_log.form.notes',
            'notify.category.crm',
            'import.hubspot.object.contacts',
            'import.hubspot.status.active',
            'colour.orange',
            'consent.source.api',
            'consent.source.import',
            'deal.form.contact',
            'deal.history.via',
            'field.description',
            'field.email',
            'field.form.position',
            'field.form.type',
            'field.mobile',
            'field_type.date',
            'field_type.email',
            'import.form.format',
            'import.format.csv',
            'import.format.vcard',
            'import.subject.contacts',
            'link.form.type',
            'list.title.contact',
            'nav.contacts',
            'nav.label',
            'note.form.body',
            'note.title',
            'record.contacts',
            'record.vcard',
            'search.group.contacts',
            'type.contact',
        ],
        'it' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.category.pipeline',
            'goal.form.team',
            // 0.17.0: report types and HubSpot teams.
            'report_kit.category.pipeline',
            'report_kit.scope.team',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.form.sku',
            'activity_log.minutes',
            'activity_log.kind.email',
            'notify.category.crm',
            'consent.purpose.newsletter',
            'consent.source.api',
            'field.email',
            'field_type.email',
            'field_type.url',
            'import.form.file',
            'import.format.csv',
            'import.format.vcard',
            'import.step.file',
            'list.filter.tag',
            'nav.label',
            'record.vcard',
            'role.partner',
            'tag.edit_title',
            'value.no',
        ],
        'nl' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.category.pipeline',
            'goal.form.team',
            // 0.17.0: report types and HubSpot teams.
            'import.hubspot.forecast.label',
            'import.hubspot.forecast.teams',
            'import.hubspot.forecast.teams_caption',
            'report_kit.param.assignee_team',
            'report_kit.scope.team',
            'report_kit.kind.email',
            'quote.status_label',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.status',
            'product.form.sku',
            'line_item.form.product',
            'mail.form.deal',
            'activity_log.minutes',
            'activity_log.kind.email',
            'activity_log.kind.host',
            'activity_log.filter.kind_email',
            'activity_log.filter.kind_host',
            'notify.category.crm',
            'import.hubspot.card.status',
            'import.hubspot.card.scopes',
            'import.hubspot.col.object',
            'activity.host',
            'activity.via_token',
            'consent.source.api',
            'consent.source.import',
            'deal.form.contact',
            'deal.history.via',
            'deal.status.open',
            'deal.status_label',
            'deals.title',
            'field.email',
            'field.form.label',
            'field.form.type',
            'field.tags',
            'field.website',
            'field_type.email',
            'field_type.url',
            'funnel.kind.deal',
            'import.format.csv',
            'import.format.vcard',
            'import.show_title',
            'link.form.label',
            'link.form.object',
            'link.form.type',
            'list.filter.tag',
            'lost_reason.timing',
            'nav.deals',
            'nav.label',
            'nav.tags',
            'next_action.status.open',
            'record.details',
            'record.vcard',
            'role.partner',
            'search.group.deals',
            'stage.kind.open',
            'stats.csv.count',
            'tag.edit_title',
            'tags.form.tags',
            'tags.title',
            'tags.title_record',
            'type.contact',
            'type.deal',
        ],
        'pt' => [
            // 0.17.0: forecast and goal pages (the same word in this language).
            'forecast.category.pipeline',
            'forecast.total',
            'goal.final',
            // 0.17.0: report types and HubSpot teams.
            'report_kit.col.total',
            'report_kit.scope.tenant',
            'report_kit.line.total',
            'report_kit.kind.email',
            'quote.gross',
            'stats.csv.mrr',
            'stats.csv.arr',
            'product.form.sku',
            'activity_log.minutes',
            'activity_log.kind.email',
            'activity_log.filter.kind_email',
            'notify.category.crm',
            'consent.source.api',
            'deal.history.via',
            'field.email',
            'field_type.email',
            'import.format.csv',
            'import.format.vcard',
            'nav.label',
            'record.vcard',
        ],
    ];

    /** @return iterable<string, array{string, string}> */
    public static function catalogues(): iterable
    {
        $files = glob(self::DIR . '/*.yaml') ?: [];
        sort($files);

        foreach ($files as $file) {
            if (preg_match('/^(.+)\.([a-z]{2})\.yaml$/', basename($file), $m) === 1 && $m[2] !== 'en') {
                yield basename($file) => [$m[1], $m[2]];
            }
        }
    }

    #[DataProvider('catalogues')]
    public function testLocaleHasEveryEnglishKey(string $domain, string $locale): void
    {
        $missing = array_values(array_diff(array_keys($this->load($domain, 'en')), array_keys($this->load($domain, $locale))));

        self::assertSame([], $missing, sprintf('Keys of %s.en.yaml missing in %s.%s.yaml', $domain, $domain, $locale));
    }

    #[DataProvider('catalogues')]
    public function testNoUntranslatedEnglishValues(string $domain, string $locale): void
    {
        $english = $this->load($domain, 'en');
        $target  = $this->load($domain, $locale);
        $allowed = self::ALLOWED_IDENTICAL[$locale] ?? [];
        $gaps    = [];

        foreach ($english as $key => $value) {
            if (!isset($target[$key]) || $target[$key] !== $value || in_array($key, $allowed, true)) {
                continue;
            }

            if (preg_match('/[^\W\d_]/u', (string) preg_replace('/%[^%\s]+%|\{[^}]+\}/', '', $value)) === 1) {
                $gaps[] = $key;
            }
        }

        self::assertSame([], $gaps, sprintf('Values identical to English in %s.%s.yaml (translate or allow-list)', $domain, $locale));
    }

    public function testAllowListHasNoStaleEntries(): void
    {
        $english = [];
        $locales = [];

        foreach (self::catalogues() as [$domain, $locale]) {
            $english += $this->load($domain, 'en');
            $locales[$locale] = ($locales[$locale] ?? []) + $this->load($domain, $locale);
        }

        $stale = [];

        foreach (self::ALLOWED_IDENTICAL as $locale => $keys) {
            foreach ($keys as $key) {
                if (!isset($english[$key]) || ($locales[$locale][$key] ?? null) !== $english[$key]) {
                    $stale[] = $locale . ':' . $key;
                }
            }
        }

        self::assertSame([], $stale, 'Allow-list entries that no longer exist or are no longer identical to English');
    }

    /** @return array<string, string> */
    private function load(string $domain, string $locale): array
    {
        $data = Yaml::parseFile(sprintf('%s/%s.%s.yaml', self::DIR, $domain, $locale));

        return $this->flatten(is_array($data) ? $data : []);
    }

    /**
     * @param array<mixed> $tree
     *
     * @return array<string, string>
     */
    private function flatten(array $tree, string $prefix = ''): array
    {
        $out = [];

        foreach ($tree as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;

            if (is_array($value)) {
                $out += $this->flatten($value, $path);
            } else {
                $out[$path] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $out;
    }
}
