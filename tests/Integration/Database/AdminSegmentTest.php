<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Integration\Database;

use Nowo\CrmKitBundle\Domain\Enum\FieldType;
use Nowo\CrmKitBundle\Domain\Enum\SubjectType;
use Nowo\CrmKitBundle\Domain\Service\FieldServiceInterface;
use Nowo\CrmKitBundle\Domain\Service\TagServiceInterface;
use Nowo\CrmKitBundle\Tests\Fixtures\TestContext;

/**
 * 0.20.0 `ui.admin_segment` (Beacon D-20261226-14, "linear menu URLs") end to end: with `settings` the administration
 * pages answer under `/crm/settings/{tags,fields,funnels,general}`, the links of the pages follow (route names), the old
 * `/crm/admin/…` addresses redirect (301 GET / HEAD, 308 POST, query string and parameters kept) after exactly the
 * access checks of the old pages, and `ui.admin_redirects: false` drops the redirects.
 */
final class AdminSegmentTest extends CrmTestCase
{
    public function testTheSettingsSegment(): void
    {
        $this->boot(['pipeline' => ['enabled' => true], 'ui' => ['admin_segment' => 'settings']]);
        $this->admin();
        $tag   = $this->service(TagServiceInterface::class)->create('VIP', 'red');
        $field = $this->service(FieldServiceInterface::class)->define(SubjectType::Company, 'tier', 'Tier', FieldType::Text, [], false, 1);

        foreach (['/crm/settings/tags', '/crm/settings/tags/' . $tag, '/crm/settings/fields', '/crm/settings/fields/' . $field, '/crm/settings/general', '/crm/settings/funnels'] as $page) {
            self::assertSame(200, $this->httpStatus('GET', $page), $page);
        }
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('href="/crm/settings/general"', $html, 'the Settings tab follows the route');
        self::assertStringContainsString('href="/crm/settings/tags"', $html);
        self::assertStringNotContainsString('/crm/admin/', $html);
        self::assertSame(404, $this->httpStatus('GET', '/crm/settings'), 'the host keeps <ui.path>/settings');

        $this->client->request('GET', '/crm/admin/tags?q=vip');
        self::assertSame(301, $this->client->getResponse()->getStatusCode());
        self::assertSame('/crm/settings/tags?q=vip', $this->client->getResponse()->headers->get('Location'));
        $this->client->request('HEAD', '/crm/admin/tags/' . $tag);
        self::assertSame(301, $this->client->getResponse()->getStatusCode());
        self::assertSame('/crm/settings/tags/' . $tag, $this->client->getResponse()->headers->get('Location'));
        $this->client->request('POST', '/crm/admin/settings', ['crm_settings' => ['trashDays' => '30']]);
        self::assertSame(308, $this->client->getResponse()->getStatusCode());
        self::assertSame('/crm/settings/general', $this->client->getResponse()->headers->get('Location'));
        $this->client->request('GET', '/crm/admin/fields?for=contacts');
        self::assertSame('/crm/settings/fields?for=contacts', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(405, $this->httpStatus('PUT', '/crm/admin/tags'), 'only the methods of the old route');
        self::assertSame(404, $this->httpStatus('GET', '/crm/admin/tags/not-an-id'), 'the old requirements');

        // Exactly the access checks of the old pages: the area check runs before the redirect.
        $old = '/crm/admin/tags';
        $new = '/crm/settings/tags';
        foreach (['viewer' => [['view'], 301, 403], 'nothing' => [[], 403, 403]] as $actor => [$grants, $oldStatus, $newStatus]) {
            $this->ctx()->grants['acme'][$actor] = $grants;
            $this->ctx()->actor                  = $actor;
            self::assertSame($oldStatus, $this->httpStatus('GET', $old), $actor . ' old');
            self::assertSame($newStatus, $this->httpStatus('GET', $new), $actor . ' new');
        }
        $this->ctx()->grants['acme']['manager'] = ['view', 'edit', 'manage'];
        foreach (['tenant' => static function (TestContext $ctx): void { $ctx->tenant = null; }, 'feature' => static function (TestContext $ctx): void { $ctx->enabled['acme'] = false; }, 'actor' => static function (TestContext $ctx): void { $ctx->actor = null; }] as $what => $break) {
            $this->ctx()->tenant  = 'acme';
            $this->ctx()->enabled = [];
            $this->ctx()->actor   = 'manager';
            $break($this->ctx());
            foreach ([$old, $new] as $page) {
                $status = $this->httpStatus('GET', $page);
                self::assertSame($what === 'actor' ? 401 : 404, $status, 'no ' . $what . ' ' . $page);
                self::assertNull($this->client->getResponse()->headers->get('Location'), 'nothing leaks before the checks');
            }
        }
    }

    public function testRedirectsSwitchedOff(): void
    {
        $this->boot(['ui' => ['admin_segment' => 'crm-admin', 'admin_redirects' => false]]);
        $this->admin();
        self::assertSame(200, $this->httpStatus('GET', '/crm/crm-admin/general'));
        foreach (['/crm/admin/tags', '/crm/admin/settings', '/crm/settings'] as $page) {
            self::assertSame(404, $this->httpStatus('GET', $page), $page);
        }
    }

    public function testTheDefaultSegmentIsUnchanged(): void
    {
        $this->boot();
        $this->admin();
        self::assertSame(200, $this->httpStatus('GET', '/crm/admin/settings'));
        self::assertStringContainsString('href="/crm/admin/tags"', (string) $this->client->getResponse()->getContent());
        self::assertSame(404, $this->httpStatus('GET', '/crm/settings/general'));
    }
}
