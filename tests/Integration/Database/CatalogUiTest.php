<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Application\Catalog\LineItemInput;
use Nowo\CrmKitBundle\Application\Catalog\ProductInput;
use Nowo\CrmKitBundle\Application\Pipeline\FunnelService;
use Nowo\CrmKitBundle\Domain\Enum\FunnelKind;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Value\MinorMoney;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Controller\CatalogController;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Form\LineItemType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;

use function is_array;
use function json_decode;
use function sprintf;

/**
 * 0.14.0 (C-1): the products page (list, create / edit dialogs on demand), the line items section of a deal page
 * (add / edit dialogs, remove), the funnel switch "deal amount from line items" and the MRR / ARR of the statistics.
 */
final class CatalogUiTest extends CatalogTestCase
{
    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1'];

    public function testTheProductsPage(): void
    {
        $this->boot();
        $this->seller();
        $page = $this->client->request('GET', '/crm/products');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('No products yet', $page->text());
        self::assertCount(1, $page->filter('dialog#' . CatalogController::DIALOG));
        self::assertGreaterThanOrEqual(1, $page->filter('a[href="/crm/products"]')->count(), 'the area tab');

        $fragment = $this->client->request('GET', '/crm/products/new', [], [], self::DIALOG);
        $form     = $fragment->filter('form[name="crm_product"]')->form();
        $this->client->submit($form, ['crm_product[name]' => 'Seat', 'crm_product[unit_price]' => '12.505', 'crm_product[currency]' => 'EUR', 'crm_product[tax_rate]' => '21'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($form, ['crm_product[name]' => 'Seat', 'crm_product[sku]' => 'S1', 'crm_product[unit_price]' => '12.50', 'crm_product[currency]' => 'EUR', 'crm_product[tax_rate]' => '21', 'crm_product[recurring_period]' => 'monthly'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $full = $this->client->request('GET', '/crm/products/new');
        $this->client->submit($full->filter('form[name="crm_product"]')->form(), ['crm_product[name]' => 'Other', 'crm_product[sku]' => 'S1', 'crm_product[unit_price]' => '1', 'crm_product[currency]' => 'EUR']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Another product already has this SKU.', (string) $this->client->getResponse()->getContent());
        $this->client->submit($full->filter('form[name="crm_product"]')->form(), ['crm_product[name]' => 'Other', 'crm_product[unit_price]' => '1', 'crm_product[currency]' => 'eur']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $page = $this->client->request('GET', '/crm/products');
        self::assertStringContainsString('12.50 EUR', $page->text());
        self::assertStringContainsString('Monthly', $page->text());
        $edit = $page->filter('[data-testid="crm-product-edit"]')->attr('href');
        self::assertIsString($edit);
        $form = $this->client->request('GET', $edit, [], [], self::DIALOG)->filter('form[name="crm_product"]')->form();
        $this->client->submit($form, ['crm_product[archived]' => '1'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->client->submit($form, ['crm_product[name]' => 'Stale'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'a stale version');
        self::assertStringContainsString('No products yet', $this->client->request('GET', '/crm/products')->text());
        self::assertStringContainsString('Archived', $this->client->request('GET', '/crm/products?archived=1&q=se')->text());

        // Without manage / amounts: no create, no forms.
        $this->actAs('bob', 'view');
        self::assertCount(0, $this->client->request('GET', '/crm/products')->filter('[data-testid="crm-product-new"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/products/new'));
    }

    public function testTheProductsListPagesAndFilters(): void
    {
        $this->boot(['ui' => ['page_size' => 10]]);
        $this->seller();
        for ($i = 0; $i < 23; ++$i) {
            $this->product(sprintf('Item %02d', $i), 100 + $i, 'EUR', null, 'SKU-' . $i);
        }
        $first = $this->client->request('GET', '/crm/products');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Item 00', $first->text());
        self::assertStringNotContainsString('Item 10', $first->text());
        $third = $this->client->request('GET', '/crm/products?page=3');
        self::assertStringContainsString('Item 22', $third->text(), 'the 21st onwards are reachable');
        self::assertStringNotContainsString('Item 09', $third->text());
        self::assertStringContainsString('Item 22', $this->client->request('GET', '/crm/products?page=99')->text(), 'past the end: the last page');
        $filtered = $this->client->request('GET', '/crm/products?q=sku-2');
        self::assertStringContainsString('Item 02', $filtered->text());
        self::assertStringContainsString('Item 20', $filtered->text());
        self::assertStringNotContainsString('Item 03', $filtered->text());
        $none = $this->client->request('GET', '/crm/products?q=nothing-matches');
        self::assertCount(1, $none->filter('[data-testid="crm-list-clear-filters"]'));
        self::assertCount(1, $this->client->request('GET', '/crm/products?q=nothing&archived=1')->filter('[data-testid="crm-list-clear-filters"][href="/crm/products?archived=1"]'));
    }

    public function testTheProductPickerSearchesOnTheServer(): void
    {
        $this->boot();
        $this->seller();
        for ($i = 0; $i < 205; ++$i) {
            $this->product(sprintf('Bulk %03d', $i), 100, 'EUR');
        }
        $late     = $this->product('Zebra seat', 2500, 'EUR', null, 'ZS-1');
        $archived = $this->product('Zebra old', 100, 'EUR');
        $version  = $this->int('SELECT version FROM nowo_crm_product WHERE id = ?', [$archived]);
        $this->products()->update($archived, new ProductInput(null, null, null, null, null, null, true, ['archived']), $version);

        $this->client->request('GET', '/crm/products/search?q=zebra');
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $json = json_decode((string) $response->getContent(), true);
        self::assertSame([['label' => 'Products', 'options' => [['value' => $late, 'label' => 'Zebra seat', 'description' => 'ZS-1 · 25.00 EUR']]]], is_array($json) ? $json['groups'] : null, 'the 206th product, never an archived one');
        $this->client->request('GET', '/crm/products/search?q=z');
        self::assertSame('{"groups":[]}', $this->client->getResponse()->getContent(), 'below the minimum length');
        $this->client->request('GET', '/crm/products/search?q=bulk&limit=500');
        $json = json_decode($this->client->getResponse()->getContent(), true);
        self::assertCount(20, is_array($json) && is_array($json['groups'][0] ?? null) ? $json['groups'][0]['options'] : [], 'at most 20');

        // The line form: a picked id, an exact SKU or name, the only match; several or none is an error.
        $funnel = $this->funnel();
        $deal   = $this->deal($funnel);
        $page   = $this->client->request('GET', '/crm/deals/' . $deal . '/line-items/new');
        self::assertCount(1, $page->filter('[data-nowo-ui-combobox-url="/crm/products/search"]'));
        foreach ([$late, 'ZS-1', 'Zebra seat', 'zebra s'] as $value) {
            $form = $this->client->request('GET', '/crm/deals/' . $deal . '/line-items/new', [], [], self::DIALOG)->filter('form[name="crm_line_item"]')->form();
            $this->client->submit($form, ['crm_line_item[product]' => $value, 'crm_line_item[quantity]' => '1'], self::DIALOG);
            self::assertSame(204, $this->client->getResponse()->getStatusCode(), $value);
        }
        self::assertSame(4, $this->int('SELECT COUNT(*) FROM nowo_crm_line_item WHERE product_id = ?', [$late]));
        foreach (['Bulk', 'Zebra old', 'nothing'] as $value) {
            $form = $this->client->request('GET', '/crm/deals/' . $deal . '/line-items/new', [], [], self::DIALOG)->filter('form[name="crm_line_item"]')->form();
            $this->client->submit($form, ['crm_line_item[product]' => $value, 'crm_line_item[quantity]' => '1'], self::DIALOG);
            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $value);
            self::assertStringContainsString('No active product matches', (string) $this->client->getResponse()->getContent());
        }

        self::assertNull($this->productReader()->resolve('   '), 'nothing typed: a free line');
        $plain = $this->service(FormFactoryInterface::class)->create(LineItemType::class);
        self::assertInstanceOf(TextType::class, $plain->get('product')->getConfig()->getType()->getInnerType(), 'without a picker URL: a text field');

        // Without amounts_view (prices are part of the answer) or in another tenant: refused.
        $this->actAs('bob', 'view');
        self::assertSame(403, $this->httpStatus('GET', '/crm/products/search?q=zebra'));
        $this->ctx()->tenant = 'beta';
        $this->ctx()->grant('beta', 'bob', 'view', 'amounts_view');
        $this->client->request('GET', '/crm/products/search?q=zebra');
        self::assertSame('{"groups":[]}', $this->client->getResponse()->getContent(), 'another tenant sees none of these');
    }

    public function testTheDealPageLinesAndTheFunnelSwitch(): void
    {
        $this->boot();
        $this->seller();
        $funnel  = $this->funnel();
        $deal    = $this->deal($funnel);
        $product = $this->product('Seat', 1000, 'EUR', RecurringPeriod::Monthly);
        $page    = $this->client->request('GET', '/crm/deals/' . $deal);
        self::assertStringContainsString('No line items yet.', $page->text());
        self::assertSame('/crm/deals/' . $deal . '/line-items/new', $page->filter('[data-testid="crm-line-item-new"]')->attr('href'));

        $form = $this->client->request('GET', '/crm/deals/' . $deal . '/line-items/new', [], [], self::DIALOG)->filter('form[name="crm_line_item"]')->form();
        $this->client->submit($form, ['crm_line_item[product]' => $product, 'crm_line_item[quantity]' => '0'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->submit($form, ['crm_line_item[product]' => $product, 'crm_line_item[quantity]' => '2', 'crm_line_item[discount_percent]' => '10', 'crm_line_item[discount_amount]' => '1'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'one discount only');
        $this->client->submit($form, ['crm_line_item[product]' => $product, 'crm_line_item[quantity]' => '2', 'crm_line_item[discount_percent]' => '10', 'crm_line_item[discount_amount]' => ''], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['crm_line_item[product]' => '', 'crm_line_item[name]' => 'Setup', 'crm_line_item[quantity]' => '', 'crm_line_item[discount_percent]' => '', 'crm_line_item[unit_price]' => '99', 'crm_line_item[currency]' => 'USD'], self::DIALOG);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'another currency');
        self::assertStringContainsString('use EUR', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['crm_line_item[product]' => '', 'crm_line_item[name]' => 'Setup', 'crm_line_item[unit_price]' => '99', 'crm_line_item[currency]' => 'EUR', 'crm_line_item[discount_amount]' => '9', 'crm_line_item[recurring_period]' => 'none'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());

        $page = $this->client->request('GET', '/crm/deals/' . $deal);
        self::assertSame('108.00 EUR', $page->filter('[data-testid="crm-line-items-total"]')->text());
        self::assertSame('18.00 EUR', $page->filter('[data-testid="crm-line-items-mrr"]')->text());
        self::assertSame('216.00 EUR', $page->filter('[data-testid="crm-line-items-arr"]')->text());
        self::assertStringContainsString('10 %', $page->text());
        self::assertStringContainsString('9.00 EUR', $page->text());
        $edit = $page->filter('[data-testid="crm-line-item-edit"]')->first()->attr('href');
        self::assertIsString($edit);
        $form = $this->client->request('GET', $edit, [], [], self::DIALOG)->filter('form[name="crm_line_item"]')->form();
        $this->client->submit($form, ['crm_line_item[quantity]' => '3'], self::DIALOG);
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(404, $this->httpStatus('GET', '/crm/line-items/' . $this->lineReader()->items($deal)->items[0]->id . '?deal=' . $this->deal($funnel, 'Other')));

        // The funnel switch.
        $funnelPage = $this->client->request('GET', '/crm/admin/funnels/' . $funnel);
        self::assertSame('0', $funnelPage->filter('[data-testid="crm-funnel-amount-source"]')->attr('data-on'));
        $token = (string) $funnelPage->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        $this->client->request('POST', '/crm/admin/funnels/' . $funnel . '/amount/on', ['crm_action' => ['_token' => $token]]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertSame('1', $this->client->request('GET', '/crm/admin/funnels/' . $funnel)->filter('[data-testid="crm-funnel-amount-source"]')->attr('data-on'));
        self::assertCount(1, $this->client->request('GET', '/crm/deals/' . $deal)->filter('[data-testid="crm-line-items-amount"]'));
        $stats = $this->client->request('GET', '/crm/funnels/' . $funnel . '/stats');
        self::assertStringContainsString('27.00 EUR', $stats->filter('[data-testid="crm-stats-mrr"]')->first()->text());
        $this->client->request('GET', '/crm/funnels/' . $funnel . '/stats.csv');
        self::assertStringContainsString('"MRR","ARR"', (string) $this->client->getResponse()->getContent());

        // A lifecycle funnel has no amount switch.
        $party = $this->service(FunnelService::class)->create(FunnelKind::Party, SubjectType::Company, 'Customers');
        self::assertCount(0, $this->client->request('GET', '/crm/admin/funnels/' . $party)->filter('[data-testid="crm-funnel-amount-source"]'));
        // Remove; a forged token is refused.
        $page  = $this->client->request('GET', '/crm/deals/' . $deal);
        $line  = $this->lineReader()->items($deal)->items[0];
        $token = (string) $page->filter('input[name="crm_action[_token]"]')->first()->attr('value');
        $url   = '/crm/line-items/' . $line->id . '/remove?deal=' . $deal . '&version=' . $line->version;
        $this->client->request('POST', $url, ['crm_action' => ['_token' => 'forged']]);
        self::assertCount(2, $this->lineReader()->items($deal)->items);
        $this->client->request('POST', $url, ['crm_action' => ['_token' => $token]]);
        self::assertCount(1, $this->lineReader()->items($deal)->items);
        $this->client->request('POST', '/crm/line-items/01900000-0000-7000-8000-000000000001/remove?deal=' . $deal, ['crm_action' => ['_token' => $token]]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        // A reader without amounts sees the lines without prices and no actions.
        $this->lines()->add($deal, new LineItemInput(null, 'Extra', null, new MinorMoney(1, 'EUR'), fields: ['name', 'unit_price']));
        $this->actAs('bob', 'view', 'edit');
        $page = $this->client->request('GET', '/crm/deals/' . $deal);
        self::assertCount(2, $page->filter('[data-testid="crm-line-item"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-line-items-totals"]'));
        self::assertCount(0, $page->filter('[data-testid="crm-line-item-new"]'));
        self::assertSame(403, $this->httpStatus('GET', '/crm/deals/' . $deal . '/line-items/new'));
    }
}
