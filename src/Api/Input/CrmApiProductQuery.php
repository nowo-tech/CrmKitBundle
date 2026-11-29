<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use Nowo\CrmKitBundle\Api\CrmApiRefusal;

use function mb_strlen;
use function preg_match;

/**
 * A product search (0.14.0, `crm_product_search`): text in the name or the SKU (≤ 100, untrusted), archived ones too;
 * by name.
 */
final readonly class CrmApiProductQuery
{
    /**
     * Wires the query.
     */
    public function __construct(
        public ?string $text = null,
        public bool $archived = false,
        public CrmApiPageRequest $page = new CrmApiPageRequest(),
    ) {
        if ($text !== null && (preg_match('//u', $text) !== 1 || mb_strlen($text) > 100)) {
            throw CrmApiRefusal::malformed('q');
        }
    }

    /**
     * The filters, without the page (the cursor's filter hash).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return ['q' => $this->text, 'archived' => $this->archived];
    }
}
