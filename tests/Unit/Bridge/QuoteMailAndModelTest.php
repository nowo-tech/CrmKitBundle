<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Unit\Bridge;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Bridge\MailKit\MailKitCrmMailSender;
use Nowo\CrmKitBundle\Domain\Enum\QuoteDecision;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteAnswer;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteFile;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLine;
use Nowo\CrmKitBundle\Domain\Model\Quote\QuoteLink;
use Nowo\CrmKitBundle\Domain\Value\ActorRef;
use Nowo\CrmKitBundle\Domain\Value\CrmMailAttachment;
use Nowo\CrmKitBundle\Domain\Value\CrmOutgoingMail;
use Nowo\CrmKitBundle\Domain\Value\DocumentHash;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\QuoteSignatureRequest;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Port\OwnLinkSignatureProvider;
use Nowo\CrmKitBundle\Tests\Fixtures\TestMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function str_repeat;

/**
 * The quote mail's attachment, the kit's own answer link and the quote rows' accessors (0.16.0).
 */
final class QuoteMailAndModelTest extends TestCase
{
    public function testTheMailCarriesThePdfAndTheLinkIsAbsolute(): void
    {
        $mailer = new TestMailer();
        (new MailKitCrmMailSender($mailer))->send(new CrmOutgoingMail(new TenantRef('acme'), new ActorRef('ana'), new EmailAddress('b@example.test'), 'B', 'Quote', 'Text', attachments: [new CrmMailAttachment('quote.pdf', 'application/pdf', '%PDF-1.4')]));
        $attachments = $mailer->sent[0]->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame('quote.pdf', $attachments[0]->getFilename());

        $routes = new RouteCollection();
        $routes->add(OwnLinkSignatureProvider::ROUTE, new Route('/quote/{token}'));
        $provider = new OwnLinkSignatureProvider(new UrlGenerator($routes, new RequestContext('', 'GET', 'crm.example.test', 'https')));
        $token    = str_repeat('a', 43);
        self::assertSame('link', $provider->key());
        $request = new QuoteSignatureRequest(new TenantRef('acme'), 'q1', 'Q1', 1, new EmailAddress('b@example.test'), DocumentHash::of('x'), $token);
        self::assertSame('https://crm.example.test/quote/' . $token, $provider->answerUrl($request));
        $based = new OwnLinkSignatureProvider(new UrlGenerator($routes, new RequestContext('', 'GET', 'evil.example.test', 'http')), 'https://quotes.example.test/');
        self::assertSame('https://quotes.example.test/quote/' . $token, $based->answerUrl($request), 'quotes.public_base_url wins over the request');
    }

    public function testTheRowsAccessors(): void
    {
        $now    = new DateTimeImmutable('2026-11-18 10:00:00');
        $answer = new QuoteAnswer('a1', 'acme', 'q1', QuoteDecision::Accepted, 'Bea', 'b@example.test', $now, '10.0.0.1', 'UA', str_repeat('a', 64), null, 'link');
        self::assertSame(['a1', 'acme', 'q1', 'link'], [$answer->getId(), $answer->getTenantId(), $answer->getQuoteId(), $answer->getProvider()]);
        self::assertTrue($answer->redact($now));
        self::assertFalse($answer->redact($now));
        $line = new QuoteLine('l1', 'acme', 'q1', 0, null, 'Seat', null, '10000', '100', null, null, 0, null, '100', '0', '100');
        self::assertSame(['l1', 'acme', 'q1'], [$line->getId(), $line->getTenantId(), $line->getQuoteId()]);
        $file = new QuoteFile('q1', 'acme', str_repeat('b', 64), '%PDF', 4, $now);
        self::assertSame([4, $now], [$file->getByteSize(), $file->getCreatedAt()]);
        $link = new QuoteLink('k1', 'acme', 'q1', str_repeat('c', 64), 'b@example.test', $now, $now);
        self::assertSame(['k1', $now, $now], [$link->getId(), $link->getExpiresAt(), $link->getCreatedAt()]);
    }
}
