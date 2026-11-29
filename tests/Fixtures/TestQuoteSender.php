<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Nowo\CrmKitBundle\Domain\Port\CrmMailSenderInterface;
use Nowo\CrmKitBundle\Domain\Value\CrmOutgoingMail;
use Nowo\CrmKitBundle\Domain\Value\CrmSentMailRef;
use RuntimeException;

use function count;
use function preg_match;

/**
 * A mail sender for the quote tests: keeps every mail; `$fail` throws.
 */
final class TestQuoteSender implements CrmMailSenderInterface
{
    public bool $fail = false;

    /** @var list<CrmOutgoingMail> */
    public array $mails = [];

    public function send(CrmOutgoingMail $mail): CrmSentMailRef
    {
        if ($this->fail) {
            throw new RuntimeException('transport down');
        }
        $this->mails[] = $mail;

        return new CrmSentMailRef('q-' . count($this->mails));
    }

    /**
     * The answer token of the last mail (the last line's path segment).
     */
    public function token(): string
    {
        $mail = $this->mails[count($this->mails) - 1] ?? null;
        if ($mail === null || preg_match('#/quote/([A-Za-z0-9_-]{43})#', $mail->text, $m) !== 1) {
            throw new RuntimeException('no link');
        }

        return $m[1];
    }
}
